<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Mutex;
use KramKit\ProductImport\Model\Transport\ConnectionConfig;
use KramKit\ProductImport\Model\Transport\HttpClient;
use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use KramKit\ProductImport\Model\Transport\Refresh;
use KramKit\ProductImport\Model\Transport\RemoteFeed;
use KramKit\ProductImport\Model\Transport\S3Request;
use KramKit\ProductImport\Model\Transport\SftpClient;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Encryption\EncryptorInterface;

if (PHP_SAPI !== 'cli' || getenv('PRODUCT_IMPORT_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use an isolated Magento database.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$client = new class (new NetworkPolicy()) extends HttpClient {
    public int $refreshes = 0;
    public int $reads = 0;

    public function request(string $url, array $headers, $destination, ?string $body = null, int $limit = Reader::MAX_INPUT_BYTES, bool $retry = true): void
    {
        if ($url === 'https://provider.example.com/token') {
            parse_str((string)$body, $form);
            $expected = $this->refreshes ? 'replacement' : 'initial';
            if ($retry || $form['refresh_token'] !== $expected || $form['grant_type'] !== 'refresh_token') {
                throw new RuntimeException('The rotated credential was lost.');
            }
            ++$this->refreshes;
            fwrite($destination, json_encode(['access_token' => 'temporary-' . $this->refreshes,
                'refresh_token' => 'replacement'], JSON_THROW_ON_ERROR));
            return;
        }
        if ($url !== 'https://provider.example.com/soap' || $body !== '<Envelope/>' || $retry
            || !in_array('Authorization: Bearer temporary-' . $this->refreshes, $headers, true)
            || !in_array('SOAPAction: "Inventory"', $headers, true)) {
            throw new RuntimeException('Unexpected provider request.');
        }
        ++$this->reads;
        fwrite($destination, '<products><product><sku>001</sku></product></products>');
    }
};
$config = new class extends ConnectionConfig {
    public function __construct()
    {
    }

    public function get(string $alias): array
    {
        return ['type' => 'soap', 'url' => 'https://provider.example.com/soap', 'request' => '<Envelope/>',
            'action' => 'Inventory', 'read_only' => true, 'token_url' => 'https://provider.example.com/token',
            'client_id' => $alias, 'client_secret_env' => 'IMPORT_TEST_CLIENT', 'refresh_token_env' => 'IMPORT_TEST_REFRESH'];
    }
};
$table = $resource->getTableName('kramkit_import_token');
$alias = 'test' . bin2hex(random_bytes(5));
$renew = new Refresh($config, $client, $om->get(EncryptorInterface::class), $resource, $om->get(Mutex::class));
$remote = new RemoteFeed($config, $client, $om->get(SftpClient::class), $om->get(S3Request::class), $renew);
putenv('IMPORT_TEST_CLIENT=fixture');
putenv('IMPORT_TEST_REFRESH=initial');
$db->beginTransaction();
$file = tmpfile();
try {
    $before = (int)$db->fetchOne($db->select()->from($table, 'COUNT(*)'));
    $remote->download($alias, 'delivery.xml', $file);
    $remote->download($alias, 'delivery.xml', $file);
    if ($client->reads !== 2 || $client->refreshes !== 2
        || (int)$db->fetchOne($db->select()->from($table, 'COUNT(*)')) !== $before + 1
        || $db->fetchOne($db->select()->from($table, 'connection_id')->where('token = ?', 'replacement'))) {
        throw new RuntimeException('Refresh grant storage or SOAP read failed.');
    }
} finally {
    $db->rollBack();
    fclose($file);
    putenv('IMPORT_TEST_CLIENT');
    putenv('IMPORT_TEST_REFRESH');
}
echo "SOAP authorization and encrypted token rotation passed.\n";
