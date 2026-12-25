<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Transport;

use InvalidArgumentException;

class RemoteFeed
{
    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly HttpClient $http,
        private readonly SftpClient $sftp,
        private readonly S3Request $s3,
        private readonly ?Refresh $refresh = null
    ) {
    }

    /** @param resource $destination */
    public function download(string $alias, string $filename, $destination, int $since = 0, bool $snapshot = false): void
    {
        $settings = $this->config->get($alias);
        $token = null;
        if (!empty($settings['token_url'])) {
            if (!$this->refresh) {
                throw new InvalidArgumentException('The OAuth refresh service is unavailable.');
            }
            $token = $this->refresh->token($alias, $settings);
        }
        switch ($settings['type'] ?? '') {
            case 'https':
                [$url, $headers] = $this->https($settings, $token);
                $this->http->download($url, $headers, $destination);
                break;
            case 'google_sheets':
                [$url, $headers] = $this->googleSheets($settings, $filename, $token);
                $this->http->download($url, $headers, $destination);
                break;
            case 'rest':
            case 'graphql':
                if ($snapshot && !empty($settings['since_param'])) {
                    throw new InvalidArgumentException('Full supplier snapshots require a complete API delivery.');
                }
                [, $headers] = $this->https($settings, $token);
                (new Provider($this->http))->pages($settings, $filename, $headers, $destination, $since);
                break;
            case 'soap':
                [$url, $headers] = $this->https($settings, $token);
                $body = $settings['request'] ?? '';
                $action = $settings['action'] ?? '';
                if (
                    !is_string($body) || !$body || !is_string($action) || str_contains($action, '"')
                    || preg_match('/<!(?:DOCTYPE|ENTITY)/i', $body) || !str_ends_with($filename, '.xml')
                    || ($settings['read_only'] ?? null) !== true
                ) {
                    throw new InvalidArgumentException('Configure a trusted read-only SOAP request and XML destination.');
                }
                $headers[] = 'Content-Type: text/xml; charset=utf-8';
                $headers[] = 'SOAPAction: "' . $action . '"';
                $this->http->request($url, $headers, $destination, $body, \KramKit\ProductImport\Model\Feed\Reader::MAX_INPUT_BYTES, false);
                break;
            case 'google_drive':
            case 'dropbox':
            case 'onedrive':
                $token ??= $this->config->secret($settings, 'bearer_token');
                (new Provider($this->http))->cloud($settings, ['Authorization: Bearer ' . $token], $destination);
                break;
            case 's3':
                [$url, $headers] = $this->amazon($settings);
                $this->http->download($url, $headers, $destination);
                break;
            case 'sftp':
                [$credential, $passphrase, $key] = $this->sftpCredentials($settings);
                $this->sftp->download($settings, $credential, $passphrase, $key, $destination);
                break;
            default:
                throw new InvalidArgumentException('Choose a supported supplier connection type.');
        }
    }

    public function probe(#[\SensitiveParameter] array $settings): void
    {
        switch ($settings['type']) {
            case 'https':
                [$url, $headers] = $this->https($settings, null);
                break;
            case 'google_sheets':
                [$url, $headers] = $this->googleSheets($settings, 'supplier.csv', null);
                break;
            case 's3':
                [$url, $headers] = $this->amazon($settings);
                break;
            case 'sftp':
                [$credential, $passphrase, $key] = $this->sftpCredentials($settings);
                $this->sftp->probe($settings, $credential, $passphrase, $key);
                return;
            case 'google_drive':
            case 'dropbox':
                $token = $this->config->secret($settings, 'bearer_token');
                (new Provider($this->http))->cloud($settings, ['Authorization: Bearer ' . $token], null, true);
                return;
            default:
                throw new InvalidArgumentException('This supplier connection does not support an Admin connection test.');
        }
        $this->http->probe($url, $headers);
    }

    /** @return array{string,list<string>} */
    private function amazon(#[\SensitiveParameter] array $settings): array
    {
        return $this->s3->signed(
            $settings,
            $this->config->secret($settings, 'access_key_id'),
            $this->config->secret($settings, 'secret_access_key'),
            $this->config->secret($settings, 'session_token', false)
        );
    }

    /** @return array{string,?string,bool} */
    private function sftpCredentials(#[\SensitiveParameter] array $settings): array
    {
        $privateKey = $this->config->secret($settings, 'private_key', false);
        $password = $this->config->secret($settings, 'password', false);
        $passphrase = $this->config->secret($settings, 'key_passphrase', false);
        if (($privateKey === null) === ($password === null) || ($privateKey === null && $passphrase !== null)) {
            throw new InvalidArgumentException('Configure either a private key or a password for the SFTP connection.');
        }
        return [$privateKey ?? $password, $passphrase, $privateKey !== null];
    }

    /** @return array{string,list<string>} */
    private function https(#[\SensitiveParameter] array $settings, #[\SensitiveParameter] ?string $token): array
    {
        $url = $settings['url'] ?? null;
        if (!is_string($url)) {
            throw new InvalidArgumentException('Configure the supplier HTTPS URL.');
        }
        $headers = [];
        $token ??= $this->config->secret($settings, 'bearer_token', false);
        $password = $this->config->secret($settings, 'password', false);
        $username = $settings['username'] ?? null;
        if ($password !== null || $username !== null) {
            if (
                $token !== null || $password === null || !is_string($username) || $username === ''
                || strlen($username) > 256 || preg_match('/[:\x00-\x1f\x7f]/', $username)
            ) {
                throw new InvalidArgumentException('Configure valid Basic authentication or a bearer token for the HTTPS supplier.');
            }
            $headers[] = 'Authorization: Basic ' . base64_encode($username . ':' . $password);
        } elseif ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        return [$url, $headers];
    }

    /** @return array{string,list<string>} */
    private function googleSheets(#[\SensitiveParameter] array $settings, string $filename, #[\SensitiveParameter] ?string $token): array
    {
        $spreadsheet = $settings['spreadsheet_id'] ?? '';
        if (!str_ends_with($filename, '.csv') || !is_string($spreadsheet) || !preg_match('/^[a-zA-Z0-9_-]{20,128}$/D', $spreadsheet)) {
            throw new InvalidArgumentException('Configure a Google spreadsheet ID and a CSV inbox filename.');
        }
        $url = 'https://www.googleapis.com/drive/v3/files/' . $spreadsheet . '/export?mimeType=text%2Fcsv';
        return [$url, ['Authorization: Bearer ' . ($token ?? $this->config->secret($settings, 'bearer_token'))]];
    }
}
