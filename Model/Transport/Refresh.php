<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Transport;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Mutex;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;

class Refresh
{
    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly HttpClient $http,
        private readonly EncryptorInterface $encryptor,
        private readonly ResourceConnection $resource,
        private readonly Mutex $mutex
    ) {
    }

    public function token(string $alias, array $settings): string
    {
        $url = $settings['token_url'] ?? '';
        if (!is_string($url) || !$url) {
            throw new InvalidArgumentException('Configure the provider token endpoint.');
        }
        $id = hash('sha256', json_encode(
            [$alias, $url, $settings['client_id'] ?? '', $settings['credential_version'] ?? 1],
            JSON_THROW_ON_ERROR
        ));
        return $this->mutex->exclusive(function () use ($settings, $url, $id) {
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('kramkit_import_token');
            $saved = $db->fetchOne($db->select()->from($table, 'token')->where('connection_id = ?', $id));
            $refresh = $saved ? $this->encryptor->decrypt($saved) : $this->config->secret($settings, 'refresh_token');
            if (!$refresh || empty($settings['client_id'])) {
                throw new InvalidArgumentException('Check the OAuth client and refresh credentials.');
            }
            $fields = ['grant_type' => 'refresh_token', 'client_id' => $settings['client_id'],
                'client_secret' => $this->config->secret($settings, 'client_secret'), 'refresh_token' => $refresh];
            $file = LocalFile::temporary();
            try {
                $this->http->request(
                    $url,
                    ['Content-Type: application/x-www-form-urlencoded'],
                    $file,
                    http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
                    131072,
                    false
                );
                rewind($file);
                $data = json_decode(stream_get_contents($file), true, 8);
            } finally {
                fclose($file);
            }
            $access = $data['access_token'] ?? null;
            $new = $data['refresh_token'] ?? null;
            if ($new !== null && $new !== $refresh) {
                if (!is_string($new) || $new === '' || strlen($new) > 32768) {
                    throw new InvalidArgumentException('Provider returned an invalid refresh token.');
                }
                $db->insertOnDuplicate($table, ['connection_id' => $id, 'token' => $this->encryptor->encrypt($new)], ['token']);
            }
            if (!is_string($access) || $access === '' || strlen($access) > 32768 || preg_match('/[\x00-\x20\x7f]/', $access)) {
                throw new InvalidArgumentException('Could not renew the supplier access token.');
            }
            return $access;
        }, 'oauth_' . substr($id, 0, 24));
    }
}
