<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Mutex;
use KramKit\ProductImport\Model\Transport\ConnectionConfig;
use KramKit\ProductImport\Model\Transport\ConnectionFields;
use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use KramKit\ProductImport\Model\Transport\SftpClient;
use Magento\Store\Model\StoreManagerInterface;

class Channels
{
    public function __construct(
        private readonly Storage $storage,
        private readonly ConnectionConfig $connections,
        private readonly ConnectionFields $fields,
        private readonly NetworkPolicy $network,
        private readonly SftpClient $sftp,
        private readonly StoreManagerInterface $stores,
        private readonly Mutex $mutex
    ) {
    }

    public static function lockName(int $website, string $supplier): string
    {
        return 'fulfill_out_' . substr(hash('sha256', $website . ':' . $supplier), 0, 32);
    }

    public function get(int $website, string $supplier): array
    {
        Files::validateScope($website, $supplier);
        return $this->storage->find('channel', ['website_id' => $website, 'supplier_code' => $supplier]);
    }

    public function save(int $website, string $supplier, string $channel, string $destination, string $callback, bool $inbox): void
    {
        Files::validateScope($website, $supplier);
        $this->stores->getWebsite($website);
        if (!in_array($channel, ['manual', 'api', 'sftp', 'email'], true)) {
            throw new InvalidArgumentException('Choose a supported supplier delivery channel.');
        }
        if ($callback !== '' && strcasecmp($callback, $destination) === 0) {
            throw new InvalidArgumentException('Use a separate callback credential connection.');
        }
        $row = [
            'website_id' => $website, 'supplier_code' => $supplier, 'channel' => $channel,
            'destination' => $channel === 'manual' ? '' : $destination, 'callback' => $callback,
            'inbox_enabled' => (int)$inbox,
        ];
        $this->mutex->exclusive(function () use ($website, $supplier, $row): void {
            $this->mutex->exclusive(fn () => $this->write($row), self::lockName($website, $supplier));
        }, 'fulfillment_channels');
    }

    private function write(array $row): void
    {
        if ($row['channel'] !== 'manual') {
            $this->destination($row);
        }
        $db = $this->storage->db();
        $table = $this->storage->table('channel');
        if ($row['callback'] !== '') {
            $this->callbackSecret($row['callback']);
            $duplicate = $db->select()->from($table, 'callback')->where('callback = ?', $row['callback'])
                ->where('(website_id <> ? OR supplier_code <> ' . $db->quote($row['supplier_code']) . ')', $row['website_id']);
            if ($db->fetchOne($duplicate->limit(1))) {
                throw new InvalidArgumentException('Use a callback credential alias dedicated to this website and supplier.');
            }
        }
        $db->insertOnDuplicate($table, $row, ['channel', 'destination', 'callback', 'inbox_enabled']);
    }

    public function destination(array $route): array
    {
        $channel = $route['channel'];
        $destination = $route['destination'];
        if ($channel === 'email') {
            if (strlen($destination) > 254 || !filter_var($destination, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Enter a single valid supplier email address.');
            }
            $store = $this->stores->getWebsite((int)$route['website_id'])->getDefaultStore();
            if (!$store) {
                throw new InvalidArgumentException('Choose a website with a default store.');
            }
            return ['key' => $this->key($channel, [$destination, (int)$store->getId()]), 'email' => $destination,
                'store_id' => (int)$store->getId()];
        }

        $settings = $this->connections->get($destination);
        if ($channel === 'api' && ($settings['type'] ?? '') === 'https' && ($settings['auth'] ?? '') === 'bearer') {
            $url = $settings['url'] ?? '';
            if (!is_string($url) || str_contains($url, '?')) {
                throw new InvalidArgumentException('Use a direct HTTPS purchase API URL without query parameters.');
            }
            $this->network->httpsHost($url);
            $this->fields->enforceDestination($settings);
            return [
                'key' => $this->key($channel, [$url]), 'url' => $url,
                'token' => $this->bearer($this->connections->secret($settings, 'bearer_token')),
            ];
        }
        if ($channel === 'sftp' && ($settings['type'] ?? '') === 'sftp' && in_array($settings['auth'] ?? '', ['password', 'key'], true)) {
            $identity = $this->sftp->validate($settings);
            if ($identity[1] !== 22 || strlen(rtrim($identity[2], '/')) < 2 || str_contains($identity[2], '//')) {
                throw new InvalidArgumentException('Use port 22 and an absolute SFTP delivery directory below the server root.');
            }
            $this->fields->enforceDestination($settings);
            $key = $settings['auth'] === 'key';
            return [
                'key' => $this->key($channel, $identity), 'settings' => $settings, 'private_key' => $key,
                'credential' => $this->connections->secret($settings, $key ? 'private_key' : 'password'),
                'passphrase' => $key ? $this->connections->secret($settings, 'key_passphrase', false) : null,
            ];
        }
        throw new InvalidArgumentException('Select a connection alias with the required delivery type and authentication.');
    }

    public function authenticates(int $website, string $supplier, #[\SensitiveParameter] string $authorization): bool
    {
        if (!preg_match('/^Bearer ([A-Za-z0-9._~+\/=-]{32,512})$/D', $authorization, $match)) {
            return false;
        }
        $route = $this->get($website, $supplier);
        return !empty($route['callback']) && hash_equals($this->callbackSecret($route['callback']), $match[1]);
    }

    private function callbackSecret(string $alias): string
    {
        $settings = $this->connections->get($alias);
        $secret = $this->connections->secret($settings, 'bearer_token');
        if (!is_string($secret) || strlen($secret) < 32) {
            throw new InvalidArgumentException('Use a unique random callback bearer token of at least 32 characters.');
        }
        return $this->bearer($secret);
    }

    private function bearer(?string $secret): string
    {
        if ($secret === null || !preg_match('/^[A-Za-z0-9._~+\/=-]{1,512}$/D', $secret)) {
            throw new InvalidArgumentException('Configure a valid fulfillment bearer credential.');
        }
        return $secret;
    }

    private function key(string $channel, array $identity): string
    {
        return hash('sha256', json_encode([$channel, $identity], JSON_THROW_ON_ERROR));
    }
}
