<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Transport\ConnectionConfig;
use KramKit\ProductImport\Model\Transport\ConnectionFields;
use KramKit\ProductImport\Model\Transport\HttpClient;
use KramKit\ProductImport\Model\Transport\ManagedConnections;
use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use KramKit\ProductImport\Model\Transport\RemoteFeed;
use KramKit\ProductImport\Model\Transport\S3Request;
use KramKit\ProductImport\Model\Transport\SftpClient;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Encryption\KeyValidator;
use Magento\Framework\Math\Random;

if (!isset($argv[1])) {
    throw new RuntimeException('Pass the Magento vendor/autoload.php path.');
}
require $argv[1];
spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\ProductImport\\';
    if (str_starts_with($class, $prefix)) {
        require_once __DIR__ . '/../../' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
}, true, true);

$checks = 0;
$expect = static function (bool $pass, string $label) use (&$checks): void {
    ++$checks;
    if (!$pass) {
        throw new RuntimeException('Failed: ' . $label);
    }
};
$reject = static function (callable $operation, string $message) use ($expect): void {
    try {
        $operation();
    } catch (InvalidArgumentException $error) {
        $expect(str_contains($error->getMessage(), $message) && !str_contains($error->getMessage(), 'PRIVATE_FIXTURE'), $message);
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $message);
};

$reader = new class extends DeploymentConfig\Reader {
    public array $settings = [
        'admin_connection_hosts' => ['feed.supplier.com', 'sftp.supplier.com'],
        'connections' => [
            'Old_Alias' => ['type' => 'https', 'url' => 'https://legacy.supplier.com/feed.csv', 'bearer_token_env' => 'TEST_LEGACY'],
        ],
    ];

    public function __construct()
    {
    }

    public function load($fileKey = null): array
    {
        return ['crypt' => ['key' => str_repeat('k', 32)], 'kramkit_product_import' => $this->settings];
    }
};
$deployment = new DeploymentConfig($reader);
$encryptor = new Encryptor(new Random(), $deployment, new KeyValidator());
$store = new class extends ResourceConnection {
    public array $rows = [];

    public function __construct()
    {
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION)
    {
        return $this;
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
    {
        return $modelEntity;
    }

    public function select(): object
    {
        return new class {
            public string $alias = '';

            public function from(string $table, array $columns = []): self
            {
                return $this;
            }

            public function order(string $order): self
            {
                return $this;
            }

            public function where(string $condition, string $value): self
            {
                $this->alias = $value;
                return $this;
            }
        };
    }

    public function fetchRow(object $select): array|false
    {
        return $this->rows[$select->alias] ?? false;
    }

    public function fetchAll(object $select): array
    {
        return array_values($this->rows);
    }

    public function update(string $table, array $update, array $conditions): int
    {
        $alias = $conditions['alias = ?'];
        if ($this->rows[$alias]['revision'] !== $conditions['revision = ?']) {
            return 0;
        }
        $this->rows[$alias] = array_replace($this->rows[$alias], $update);
        return 1;
    }

    public function insert(string $table, array $row): int
    {
        $this->rows[$row['alias']] = $row;
        return 1;
    }
};

$network = new class extends NetworkPolicy {
    protected function resolve(string $host): array
    {
        return ['8.8.4.4', '127.0.0.1'];
    }
};
$s3 = new S3Request();
$sftp = new SftpClient($network);
$fields = new ConnectionFields($network, $deployment, $encryptor, $s3, $sftp);
$connections = new ManagedConnections($store, $encryptor, $fields);
$config = new ConnectionConfig($deployment, $encryptor, $connections);
$credentials = ['type' => 'https', 'auth' => 'bearer', 'url' => 'https://feed.supplier.com/feed.csv'];
$withToken = $credentials + ['bearer_token' => 'PRIVATE_FIXTURE'];
$expect($connections->save('fruit', 0, $withToken) === 'fruit', 'Create a connection');
$stored = $store->rows['fruit']['configuration'];
$expect(
    !str_contains($stored, 'feed.supplier.com') && !str_contains($stored, 'PRIVATE_FIXTURE')
    && str_starts_with($stored, '0:3:'),
    'Configuration stored as authenticated Magento ciphertext'
);
$decrypted = $encryptor->decrypt($stored);
$expect(str_contains($decrypted, 'bearer_token_encrypted') && !str_contains($decrypted, 'PRIVATE_FIXTURE'), 'Encrypted credential inside configuration');
$expect($config->secret($config->get('fruit'), 'bearer_token') === 'PRIVATE_FIXTURE', 'Runtime resolves and decrypts a managed alias');
$edit = $connections->edit('fruit');
$expect(($edit['configured']['bearer_token'] ?? false) && !isset($edit['bearer_token_encrypted'], $edit['bearer_token']), 'Edit projection reveals presence only');
$expect(!str_contains(json_encode($connections->listing(), JSON_THROW_ON_ERROR), 'supplier.com'), 'List hides endpoints');
$expect($config->get('Old_Alias')['bearer_token_env'] === 'TEST_LEGACY', 'Legacy alias resolution');
$reject(fn () => $connections->save('old_alias', 0, $withToken), 'outside deployment');
$reject(fn () => $connections->testSettings('Old_Alias', 0), 'lowercase');
$reject(fn () => $connections->save('fruit', 0, $withToken), 'changed');
$reject(fn () => $connections->save('fruit', 1, array_replace($credentials, ['url' => 'https://feed.supplier.com/different.csv'])), 'required credentials');
$reject(fn () => $connections->save('blocked', 0, array_replace($withToken, ['url' => 'https://outside.supplier.com/feed.csv'])), 'outside the deployment allowlist');
$reject(fn () => $connections->save('blocked', 0, array_replace($withToken, ['url' => 'https://feed.supplier.com/feed.csv?token=PRIVATE_FIXTURE'])), 'without a query');
$reject(fn () => $connections->save('blocked', 0, array_replace($withToken, ['url' => 'https://' . 'user:password@feed.supplier.com/feed.csv'])), 'valid destination');
$reject(fn () => $connections->save('blocked', 0, array_replace($withToken, ['bearer_token' => "PRIVATE_FIXTURE\r\nInjected"])), 'valid credential');
$expect($connections->save('fruit', 1, $credentials) === 'fruit', 'Blank field keeps saved credential at same destination');
$expect($config->secret($connections->testSettings('fruit', 2), 'bearer_token') === 'PRIVATE_FIXTURE', 'Retained credential used for current revision');
$reject(fn () => $connections->testSettings('fruit', 1), 'changed');

$ssh = [
    'type' => 'sftp', 'auth' => 'key', 'host' => 'sftp.supplier.com', 'path' => '/supplier/stock.csv',
    'username' => 'reader', 'host_key' => 'SHA256:' . str_repeat('a', 43),
];
$reject(fn () => $connections->save('sftp', 0, $ssh + ['port' => '2222']), 'port 22');
$reject(fn () => $connections->save('sftp', 0, array_replace($ssh, ['path' => '/supplier/../stock.csv'])), 'valid destination');
$connections->save('sftp', 0, $ssh + ['private_key' => "TEST\nPRIVATE_FIXTURE", 'key_passphrase' => 'fixture passphrase']);
$connections->save('sftp', 1, $ssh + ['clear_key_passphrase' => '1']);
$expect($config->secret($config->get('sftp'), 'key_passphrase', false) === null, 'An optional secret can be cleared');

$probe = new class ($network) extends HttpClient {
    public bool $called = false;

    public function probe(string $url, array $headers, ?string $body = null): void
    {
        $this->called = $url === 'https://feed.supplier.com/feed.csv'
            && $headers === ['Authorization: Bearer PRIVATE_FIXTURE']
            && $body === null;
    }
};
(new RemoteFeed($config, $probe, $sftp, $s3))->probe($connections->testSettings('fruit', 2));
$expect($probe->called, 'Saved test sends authentication to the selected destination without a download');
$reject(fn () => (new HttpClient($network))->probe('https://feed.supplier.com/feed.csv', []), 'public network addresses');
$reader->settings['admin_connection_hosts'] = [];
$deployment->resetData();
$reject(fn () => $config->get('fruit'), 'outside the deployment allowlist');
$expect($config->get('Old_Alias')['type'] === 'https', 'Admin allowlist leaves deployment aliases available');

echo "Managed supplier connection checks passed: {$checks}.\n";
