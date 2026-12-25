<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Transport;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Throwable;

class ManagedConnections
{
    private const TABLE = 'kramkit_import_connection';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EncryptorInterface $encryptor,
        private readonly ConnectionFields $fields
    ) {
    }

    public function listing(): array
    {
        $deployment = $this->fields->deploymentAliases();
        $reserved = array_fill_keys(array_map('strtolower', $deployment), true);
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->table(), ['alias', 'revision'])->order('alias ASC'));
        $result = [];
        foreach ($rows as $row) {
            if (!isset($reserved[$row['alias']])) {
                $result[] = ['alias' => $row['alias'], 'revision' => (int)$row['revision'], 'managed' => true];
            }
        }
        foreach ($deployment as $alias) {
            $result[] = ['alias' => $alias, 'revision' => 0, 'managed' => false];
        }
        return $result;
    }

    public function get(string $alias): ?array
    {
        $this->fields->alias($alias);
        if ($this->fields->reserved($alias)) {
            return null;
        }
        $row = $this->row($alias);
        if (!$row) {
            return null;
        }
        $settings = $this->decode($row['configuration']);
        $this->fields->enforceDestination($settings);
        return $settings;
    }

    public function edit(mixed $alias): array
    {
        $alias = $this->requireManagedAlias($alias);
        $row = $this->requireRow($alias);
        $settings = $this->decode($row['configuration']);
        $type = $settings['type'];
        $auth = $settings['auth'];
        $visible = array_intersect_key(
            $settings,
            array_fill_keys([...ConnectionFields::TYPES[$type]['fields'], 'type', 'auth', 'username'], true)
        );
        foreach (ConnectionFields::TYPES[$type]['auth'][$auth] as $secret) {
            $visible['configured'][$secret] = isset($settings[$secret . '_encrypted']);
        }
        return ['alias' => $alias, 'revision' => (int)$row['revision']] + $visible;
    }

    public function testSettings(mixed $alias, mixed $revision): array
    {
        $alias = $this->requireManagedAlias($alias);
        $row = $this->requireRow($alias);
        if ($this->fields->revision($revision) !== (int)$row['revision']) {
            throw new ConnectionInputException('The supplier connection changed. Reload it before testing.');
        }
        $settings = $this->decode($row['configuration']);
        $this->fields->enforceDestination($settings);
        return $settings;
    }

    public function save(mixed $alias, mixed $revision, #[\SensitiveParameter] mixed $input): string
    {
        $alias = $this->requireManagedAlias($alias);
        $revision = $this->fields->revision($revision);
        if (!is_array($input)) {
            throw new ConnectionInputException('Enter the supplier connection settings.');
        }
        $old = $this->row($alias);
        if ($revision !== (int)($old['revision'] ?? 0)) {
            throw new ConnectionInputException('The supplier connection changed. Reload it before saving.');
        }
        $settings = $this->fields->normalize($input, $old ? $this->decode($old['configuration']) : []);
        try {
            $payload = $this->encryptor->encrypt(json_encode($settings, JSON_THROW_ON_ERROR));
            if (!is_string($payload) || $payload === '') {
                throw new \RuntimeException();
            }
            $db = $this->resource->getConnection();
            if ($old) {
                $saved = $db->update(
                    $this->table(),
                    ['configuration' => $payload, 'revision' => $revision + 1],
                    ['alias = ?' => $alias, 'revision = ?' => $revision]
                );
            } else {
                $saved = $db->insert($this->table(), ['alias' => $alias, 'revision' => 1, 'configuration' => $payload]);
            }
        } catch (\Magento\Framework\DB\Adapter\DuplicateException) {
            throw new ConnectionInputException('The supplier connection alias already exists. Reload the list before editing it.');
        } catch (Throwable) {
            throw new ConnectionInputException('The supplier connection could not be stored.');
        }
        if ($saved !== 1) {
            throw new ConnectionInputException('The supplier connection changed. Reload it before saving.');
        }
        return $alias;
    }

    private function decode(#[\SensitiveParameter] string $payload): array
    {
        try {
            $settings = json_decode($this->encryptor->decrypt($payload), true, 16, JSON_THROW_ON_ERROR);
            if (
                is_array($settings) && is_string($settings['type'] ?? null) && is_string($settings['auth'] ?? null)
                && isset(ConnectionFields::TYPES[$settings['type']]['auth'][$settings['auth']])
            ) {
                return $settings;
            }
        } catch (Throwable) {
            // Avoid exposing storage or decryption details.
        }
        throw new ConnectionInputException('The stored supplier connection could not be opened.');
    }

    private function requireManagedAlias(mixed $alias): string
    {
        $alias = $this->fields->alias($alias);
        if ($this->fields->reserved($alias)) {
            throw new ConnectionInputException('Choose an alias that is outside deployment configuration.');
        }
        return $alias;
    }

    private function requireRow(string $alias): array
    {
        $row = $this->row($alias);
        if (!$row) {
            throw new ConnectionInputException('The supplier connection could not be found.');
        }
        return $row;
    }

    private function row(string $alias): ?array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->table())->where('alias = ?', $alias));
        return $row ?: null;
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
