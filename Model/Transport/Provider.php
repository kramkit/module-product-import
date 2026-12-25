<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Transport;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Feed\Reader;

class Provider
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    public function cloud(#[\SensitiveParameter] array $settings, #[\SensitiveParameter] array $headers, $out, bool $probe = false): void
    {
        $id = $settings['file_id'] ?? '';
        if ($settings['type'] === 'dropbox') {
            $path = $settings['path'] ?? '';
            if (!is_string($path) || !str_starts_with($path, '/') || strlen($path) > 2048) {
                throw new InvalidArgumentException('Set a Dropbox file path starting with a slash.');
            }
            $headers[] = 'Dropbox-API-Arg: ' . json_encode(['path' => $path], JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type:';
            $url = 'https://content.dropboxapi.com/2/files/download';
            if ($probe) {
                $this->http->probe($url, $headers, '');
            } else {
                $this->http->request($url, $headers, $out, '');
            }
            return;
        }
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9!_-]{1,256}$/D', $id)) {
            throw new InvalidArgumentException('Enter the cloud drive file identifier.');
        }
        if ($settings['type'] === 'google_drive') {
            $url = 'https://www.googleapis.com/drive/v3/files/' . $id . '?alt=media';
            if ($probe) {
                $this->http->probe($url, $headers);
            } else {
                $this->http->download($url, $headers, $out);
            }
            return;
        }
        $meta = $this->json('https://graph.microsoft.com/v1.0/me/drive/items/' . rawurlencode($id)
            . '?select=id,@microsoft.graph.downloadUrl', $headers);
        $url = $meta['@microsoft.graph.downloadUrl'] ?? null;
        if (
            !is_string($url) || !in_array(
                strtolower((string)parse_url($url, PHP_URL_HOST)),
                $settings['download_hosts'] ?? [],
                true
            )
        ) {
            throw new InvalidArgumentException('Configure the exact OneDrive content hosts in deployment settings.');
        }
        // A preauthenticated download link must not receive the Graph bearer token.
        $this->http->request($url, [], $out);
    }

    public function pages(array $settings, string $filename, #[\SensitiveParameter] array $headers, $out, int $since): void
    {
        $url = $settings['url'] ?? '';
        if (!is_string($url) || !$url || !str_ends_with($filename, '.json')) {
            throw new InvalidArgumentException('Paginated imports need an HTTPS endpoint and a JSON inbox.');
        }
        $graph = $settings['type'] === 'graphql';
        $query = $settings['query'] ?? '';
        if (
            $graph && (!is_string($query) || !preg_match('/^\s*query\b/i', $query)
            || preg_match('/\b(?:mutation|subscription)\b/i', $query))
        ) {
            throw new InvalidArgumentException('Configure a read-only GraphQL query.');
        }
        $size = max(1, min(2000, (int)($settings['page_size'] ?? 250)));
        $limit = max(1, min(10000, (int)($settings['page_limit'] ?? 1000)));
        $cursor = null;
        $written = 0;
        $tokens = [];
        $last = null;
        LocalFile::write($out, '[');
        for ($page = 1; $page <= $limit; ++$page) {
            $args = $graph ? ['first' => $size, 'after' => $cursor] : [($settings['size_param'] ?? 'limit') => $size];
            if (!$graph) {
                if (empty($settings['next_path'])) {
                    $args[$settings['page_param'] ?? 'page'] = $page;
                } elseif ($cursor !== null) {
                    $args[$settings['cursor_param'] ?? 'cursor'] = $cursor;
                }
            }
            if ($since && !empty($settings['since_param'])) {
                $args[$settings['since_param']] = gmdate('Y-m-d\TH:i:s\Z', max(0, $since - 60));
            }
            $payload = $graph
                ? $this->json(
                    $url,
                    [...$headers, 'Content-Type: application/json'],
                    json_encode(['query' => $query, 'variables' => $args], JSON_THROW_ON_ERROR)
                )
                : $this->json($url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args, '', '&', PHP_QUERY_RFC3986), $headers);
            if (!empty($payload['errors']) || !empty($payload['error'])) {
                throw new InvalidArgumentException('Provider returned an error or partial response.');
            }
            $rows = $this->at($payload, $settings['items_path'] ?? 'items');
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new InvalidArgumentException('Check the API item path. A list of records is required.');
            }
            $fingerprint = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
            if ($last === $fingerprint) {
                throw new InvalidArgumentException('The API repeated a page.');
            }
            $last = $fingerprint;
            foreach ($rows as $row) {
                if (!is_array($row) || array_is_list($row) || ++$written > Reader::MAX_INPUT_RECORDS) {
                    throw new InvalidArgumentException('Check API records and pagination limits.');
                }
                LocalFile::write($out, ($written === 1 ? '' : ',') . json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                if (ftell($out) >= Reader::MAX_INPUT_BYTES) {
                    throw new InvalidArgumentException('Combined API response too large.');
                }
            }
            if (!empty($settings['next_path'])) {
                $cursor = $this->at($payload, $settings['next_path']);
                $more = !empty($settings['more_path']) ? $this->at($payload, $settings['more_path']) : $cursor !== null && $cursor !== '';
                if (
                    !is_bool($more) || ($more && ((!is_int($cursor) && !is_string($cursor)) || (string)$cursor === ''
                    || strlen((string)$cursor) > 2048 || isset($tokens[$cursor])))
                ) {
                    throw new InvalidArgumentException('Missing or repeated API cursor.');
                }
                if ($more) {
                    $tokens[$cursor] = true;
                }
            } else {
                $more = $rows !== [];
                if ($graph) {
                    throw new InvalidArgumentException('Configure GraphQL cursor and page information paths.');
                }
            }
            if (!$more) {
                LocalFile::write($out, ']');
                return;
            }
        }
        throw new InvalidArgumentException('Pagination exceeded the configured limit. No partial delivery was published.');
    }

    private function at(array $data, string $path): mixed
    {
        $value = $data;
        foreach ($path === '' ? [] : explode('.', $path) as $component) {
            if (!is_array($value) || !array_key_exists($component, $value)) {
                throw new InvalidArgumentException('Check the configured response paths.');
            }
            $value = $value[$component];
        }
        return $value;
    }

    private function json(string $url, #[\SensitiveParameter] array $headers, ?string $body = null): array
    {
        $file = LocalFile::temporary();
        try {
            $this->http->request($url, $headers, $file, $body, 4194304);
            rewind($file);
            $result = json_decode(stream_get_contents($file), true, 48, JSON_BIGINT_AS_STRING);
            if (!is_array($result)) {
                throw new InvalidArgumentException('Invalid API response.');
            }
            return $result;
        } finally {
            fclose($file);
        }
    }
}
