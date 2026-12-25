<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Transport\ConnectionConfig;
use KramKit\ProductImport\Model\Transport\HttpClient;
use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use KramKit\ProductImport\Model\Transport\Refresh;

class ConnectorPull
{
    public function __construct(
        private readonly ConnectionConfig $connections,
        private readonly HttpClient $http,
        private readonly NetworkPolicy $network,
        private readonly Refresh $refresh,
        private readonly Connector $connector
    ) {
    }

    public function rows(string $alias, int $profileId, array $options): iterable
    {
        $settings = $this->connections->get($alias);
        $format = $settings['connector'] ?? '';
        $url = $settings['url'] ?? '';
        if (($settings['type'] ?? '') !== 'exchange' || ($settings['read_only'] ?? false) !== true
            || ($settings['profile_id'] ?? null) !== $profileId
            || !in_array($format, Connector::FORMATS, true) || !is_string($url)) {
            throw new InvalidArgumentException('Configure a read-only exchange connection for this import profile.');
        }
        $host = $this->network->httpsHost($url);
        $pageSize = $settings['page_size'] ?? 100;
        $maxPages = $settings['max_pages'] ?? 10;
        if (!is_int($pageSize) || $pageSize < 1 || $pageSize > 250 || !is_int($maxPages) || $maxPages < 1 || $maxPages > 25) {
            throw new InvalidArgumentException('Configure a page size of 1 to 250 and a page limit of 1 to 25.');
        }
        [$url, $headers] = $this->credentials($alias, $settings, $url);
        $next = $url;
        $seen = [];
        for ($page = 0; $page < $maxPages; ++$page) {
            $body = null;
            if ($format === 'odoo') {
                if ($page === 0) {
                    $headers = $this->odooHeaders($url, $headers, $settings);
                }
                $body = $this->odooBody($settings, $pageSize, $page * $pageSize);
            } elseif ($format === 'pimcore') {
                $body = $this->pimcoreBody($settings, $pageSize, $page * $pageSize);
            }
            $response = $this->request($next, $headers, $body);
            $count = 0;
            foreach ($this->connector->normalize($format, $response, $options) as $row) {
                ++$count;
                yield $row;
            }
            if ($format === 'odoo') {
                if ($count < $pageSize) {
                    return;
                }
                continue;
            }
            if ($format === 'pimcore') {
                $path = $options['items_path'] ?? 'data.getProductListing.edges';
                $parent = substr($path, 0, (int) strrpos($path, '.'));
                $total = Connector::at($response, $parent . '.totalCount');
                $offset = $page * $pageSize;
                if (!is_int($total) || $total < 0 || $count !== min($pageSize, max(0, $total - $offset))) {
                    throw new InvalidArgumentException('Pimcore must return a consistent totalCount and the requested listing page.');
                }
                if ($offset + $count >= $total) {
                    return;
                }
                continue;
            }
            $next = $format === 'akeneo' ? ($response['_links']['next']['href'] ?? null) : ($response['@odata.nextLink'] ?? null);
            if ($next === null) {
                return;
            }
            if (!is_string($next) || strlen($next) > 8192 || isset($seen[$next]) || $next === $url
                || $this->network->httpsHost($next) !== $host
                || parse_url($next, PHP_URL_PATH) !== parse_url($url, PHP_URL_PATH)) {
                throw new InvalidArgumentException('The connector returned an invalid or repeated continuation link.');
            }
            $seen[$next] = true;
        }
        throw new InvalidArgumentException('The exchange exceeded the configured page limit. No partial delivery was published.');
    }

    private function credentials(string $alias, #[\SensitiveParameter] array $settings, string $url): array
    {
        $headers = ['Accept: application/json'];
        if (($settings['connector'] ?? '') === 'pimcore') {
            $apiKey = $this->connections->secret($settings, 'api_key', false);
            if ($apiKey !== null) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                if (isset($query['apikey']) || !empty($settings['token_url']) || !empty($settings['bearer_token_env'])
                    || !empty($settings['bearer_token_encrypted'])) {
                    throw new InvalidArgumentException('Choose one Pimcore credential source and omit the key from the endpoint.');
                }
                return [$url . (str_contains($url, '?') ? '&' : '?') . 'apikey=' . rawurlencode($apiKey), $headers];
            }
        }
        $grant = $settings['token_grant'] ?? 'refresh_token';
        $token = match (true) {
            $grant === 'client_credentials' => $this->applicationToken($settings),
            $grant !== 'refresh_token' => throw new InvalidArgumentException('Choose a supported connector OAuth grant.'),
            !empty($settings['token_url']) => $this->refresh->token($alias, $settings),
            default => $this->connections->secret($settings, 'bearer_token'),
        };
        return [$url, [...$headers, 'Authorization: Bearer ' . $token]];
    }

    private function applicationToken(#[\SensitiveParameter] array $settings): string
    {
        $url = $settings['token_url'] ?? '';
        $id = $settings['client_id'] ?? '';
        $scope = $settings['token_scope'] ?? (($settings['connector'] ?? '') === 'dynamics'
            ? 'https://api.businesscentral.dynamics.com/.default' : '');
        if (!is_string($url) || $url === '' || !is_string($id) || $id === '' || strlen($id) > 256
            || !is_string($scope) || strlen($scope) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $id . $scope)) {
            throw new InvalidArgumentException('Configure a valid OAuth token endpoint, application identifier and scope.');
        }
        $params = ['grant_type' => 'client_credentials', 'client_id' => $id,
            'client_secret' => $this->connections->secret($settings, 'client_secret')];
        if ($scope !== '') {
            $params['scope'] = $scope;
        }
        $file = LocalFile::temporary();
        try {
            $this->http->request($url, ['Content-Type: application/x-www-form-urlencoded'], $file,
                http_build_query($params, '', '&', PHP_QUERY_RFC3986), 131072, false);
            $token = Normalizer::document($file)['access_token'] ?? '';
            if (!is_string($token) || $token === '' || strlen($token) > 32768 || preg_match('/[\x00-\x20\x7f]/', $token)) {
                throw new InvalidArgumentException('The OAuth provider did not return a usable access token.');
            }
            return $token;
        } finally {
            fclose($file);
        }
    }

    private function request(string $url, #[\SensitiveParameter] array $headers, ?string $body): array
    {
        $input = LocalFile::temporary();
        try {
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            $this->http->request($url, $headers, $input, $body, Reader::MAX_BYTES, false);
            return Normalizer::document($input);
        } finally {
            fclose($input);
        }
    }

    private function odooHeaders(string $url, array $headers, array $settings): array
    {
        if (parse_url($url, PHP_URL_PATH) !== '/json/2/product.product/search_read') {
            throw new InvalidArgumentException('Set the Odoo JSON-2 product.product search_read endpoint.');
        }
        $database = $settings['database'] ?? '';
        if (!is_string($database) || strlen($database) > 128 || !preg_match('/^[A-Za-z0-9_.-]*$/D', $database)) {
            throw new InvalidArgumentException('Configure an optional Odoo database name.');
        }
        if ($database !== '') {
            $headers[] = 'X-Odoo-Database: ' . $database;
        }
        return $headers;
    }

    private function odooBody(array $settings, int $limit, int $offset): string
    {
        $fields = $settings['fields'] ?? ['default_code', 'name', 'description_sale', 'lst_price', 'weight', 'qty_available'];
        $domain = $settings['domain'] ?? [['default_code', '!=', false]];
        if (!is_array($fields) || !array_is_list($fields) || !in_array('default_code', $fields, true)
            || !is_array($domain) || !array_is_list($domain)) {
            throw new InvalidArgumentException('Configure an Odoo field list with default_code and an optional domain.');
        }
        return json_encode(['fields' => $fields, 'domain' => $domain, 'limit' => $limit, 'offset' => $offset, 'order' => 'id asc'], JSON_THROW_ON_ERROR);
    }

    private function pimcoreBody(array $settings, int $limit, int $offset): string
    {
        $query = $settings['query'] ?? null;
        if (!is_string($query) || strlen($query) > 12000 || !preg_match('/^\s*query\s+[A-Za-z_]/', $query)
            || preg_match('/\b(?:mutation|subscription)\b/i', $query)) {
            throw new InvalidArgumentException('Configure a named read-only Pimcore GraphQL listing query.');
        }
        return json_encode(['query' => $query, 'variables' => ['first' => $limit, 'after' => $offset]], JSON_THROW_ON_ERROR);
    }
}
