<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Transport\ConnectionConfig;
use KramKit\ProductImport\Model\Transport\HttpClient;
use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use KramKit\ProductImport\Model\Transport\RemoteFeed;
use KramKit\ProductImport\Model\Transport\S3Request;
use KramKit\ProductImport\Model\Transport\SftpClient;

if (isset($argv[1])) {
    require $argv[1];
}
spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\ProductImport\\';
    if (str_starts_with($class, $prefix)) {
        require_once __DIR__ . '/../../' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
}, true, true);

$directory = sys_get_temp_dir() . '/supplier-tests-' . bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Could not create test fixtures.');
}

$checks = 0;
$equal = static function ($actual, $expected, string $label) use (&$checks): void {
    $checks++;
    if ($actual !== $expected) {
        throw new RuntimeException('Failed: ' . $label . "\n" . var_export($actual, true));
    }
};
$reject = static function (callable $action, string $label, string $expected = '') use (&$checks): void {
    $checks++;
    try {
        $action();
    } catch (InvalidArgumentException $exception) {
        if (!str_contains($exception->getMessage(), $expected) || str_contains($exception->getMessage(), 'PRIVATE_INPUT')) {
            throw new RuntimeException('Wrong validation result: ' . $label . ' / ' . $exception->getMessage());
        }
        return;
    }
    throw new RuntimeException('Expected validation to reject: ' . $label);
};
$reader = new Reader();
$fixture = static function (string $name, string $body) use ($directory): string {
    $path = $directory . '/' . $name;
    if (file_put_contents($path, $body) !== strlen($body)) {
        throw new RuntimeException('Could not write a feed fixture.');
    }
    return $path;
};
$parse = static function (string $name, string $body, array $options = []) use ($fixture, $reader): array {
    return iterator_to_array($reader->stream($fixture($name, $body), $options), false);
};
$zip = static function (string $name, array $entries, ?string $link = null) use ($directory): string {
    $path = $directory . '/' . $name;
    $file = new ZipArchive();
    if ($file->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create a ZIP fixture.');
    }
    foreach ($entries as $entry => $body) {
        $file->addFromString($entry, $body);
    }
    if ($link !== null) {
        $file->setExternalAttributesName($link, ZipArchive::OPSYS_UNIX, 0120777 << 16);
    }
    if (!$file->close()) {
        throw new RuntimeException('Could not close the ZIP fixture.');
    }
    return $path;
};

try {
    $equal(
        $parse('download', "sku;name\r001;\"Café\r\nTea\"\"Cup\"\r", ['filename' => 'supplier.csv']),
        [['sku' => '001', 'name' => "Café\r\nTea\"Cup"]],
        'stream quoted records, profile extension and old Mac line endings'
    );
    $equal($parse('text.tsv', "sku\tname\n007\t茶"), [['sku' => '007', 'name' => '茶']], 'TSV');
    $equal($parse('cp1252.csv', "sku|name\n002|Caf\xE9 \x80"), [['sku' => '002', 'name' => 'Café €']], 'Windows-1252');
    $equal(
        $parse('latin1.csv', "sku;name\n002;Caf\xE9", ['encoding' => 'ISO-8859-1']),
        [['sku' => '002', 'name' => 'Café']],
        'explicit Latin-1'
    );
    foreach (['UTF-16LE' => "\xFF\xFE", 'UTF-16BE' => "\xFE\xFF"] as $encoding => $bom) {
        $equal(
            $parse('wide.csv', $bom . mb_convert_encoding("sku,name\n003,茶😀", $encoding, 'UTF-8')),
            [['sku' => '003', 'name' => '茶😀']],
            $encoding
        );
    }
    $equal(
        $parse('wide.csv', mb_convert_encoding("sku,name\n003,茶😀", 'UTF-16LE', 'UTF-8')),
        [['sku' => '003', 'name' => '茶😀']],
        'UTF-16 auto detection without BOM'
    );
    $reject(fn () => $parse('bad.csv', "sku,name\n001,\"PRIVATE_INPUT\" bad"), 'malformed CSV', 'record 2');
    $reject(fn () => $parse('bad.csv', "sku,name\n001,\xFF", ['encoding' => 'UTF-8']), 'invalid explicit UTF-8', 'record 2');

    $json = '{"other":[true],"data":{"products":[{"sku":"0001","amount":12.340,"info":{"name":"Café"},"empty":null}],"meta":"ok"}}';
    $equal(
        $parse('items.json', $json, ['record_path' => 'data.products']),
        [['sku' => '0001', 'amount' => '12.340', 'info.name' => 'Café', 'empty' => '']],
        'nested JSON and numeric spelling'
    );
    $reject(fn () => $parse('bad.json', $json, ['record_path' => 'data.missing']), 'missing JSON path');
    $reject(fn () => $parse('bad.json', '[{"a":{"b":"1"},"a.b":"PRIVATE_INPUT"}]'), 'colliding JSON fields', 'record 1');
    $reject(fn () => $parse('bad.json', '[{"sku":"a","s\u006bu":"PRIVATE_INPUT"}]'), 'duplicate escaped JSON keys');
    $reject(fn () => $parse('bad.json', '[{"sku":"a"}] PRIVATE_INPUT'), 'invalid bytes after the JSON array');

    $xml = '<catalog><meta>info</meta><items><row sku="002"><label>Café &amp; mug</label><details><price>12.50</price></details></row></items></catalog>';
    $equal(
        $parse('items.xml', $xml, ['record_path' => 'catalog.items.row']),
        [['@sku' => '002', 'label' => 'Café & mug', 'details.price' => '12.50']],
        'nested XML path and fields'
    );
    $reject(
        fn () => $parse('bad.xml', '<!DOCTYPE products [<!ENTITY x SYSTEM "file:///etc/passwd">]><products><product><sku>&x;</sku></product></products>'),
        'XML entity rejection'
    );
    $reject(fn () => $parse('bad.xml', '<products><product><sku>PRIVATE_INPUT</sku></product>'), 'truncated XML');
    $reject(fn () => $parse('bad.xml', '<catalog/>'), 'wrong XML path');

    $csv = "sku,name\n1,Tea\n";
    $expected = [['sku' => '1', 'name' => 'Tea']];
    $equal($parse('supplier.gz', gzencode($csv)), $expected, 'gzip');
    $reject(fn () => $parse('bad.gz', substr(gzencode($csv), 0, -4)), 'truncated gzip');
    $reject(fn () => $parse('bad.gz', gzencode($csv) . gzencode($csv)), 'concatenated gzip');
    $equal(
        iterator_to_array($reader->stream($zip('items.zip', ['feeds/items.csv' => $csv, 'meta.txt' => 'description']), []), false),
        $expected,
        'ZIP with nested safe member path'
    );
    foreach (['../outside.csv', 'a//two.csv', 'C:\\unsafe.csv', 'file:unsafe.csv'] as $path) {
        $reject(fn () => iterator_to_array($reader->stream($zip('bad.zip', [$path => $csv]), [])), 'unsafe ZIP member');
    }
    $reject(fn () => iterator_to_array($reader->stream($zip('bad.zip', ['one.csv' => $csv, 'two.csv' => $csv]), [])), 'ambiguous ZIP');
    $reject(fn () => iterator_to_array($reader->stream($zip('bad.zip', ['link.csv' => $csv], 'link.csv'), [])), 'ZIP symbolic link');

    $xlsx = $zip('items.xlsx', [
        'xl/workbook.xml' => '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet r:id="chosen"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<Relationships><Relationship Id="chosen" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/other.xml"/></Relationships>',
        'xl/sharedStrings.xml' => '<sst><si><t>sku</t></si><si><r><t>Café</t></r><r><t xml:space="preserve"> 茶</t></r></si></sst>',
        'xl/worksheets/other.xml' => '<worksheet><sheetData>'
            . '<row r="2"><c r="A2" t="s"><v>0</v></c><c r="B2" t="inlineStr"><is><t>name</t></is></c><c r="C2" t="inlineStr"><is><t>qty</t></is></c></row>'
            . '<row r="3"><c r="A3" t="inlineStr"><is><t>0005</t></is></c><c r="B3" t="s"><v>1</v></c><c r="C3"><f>3+4</f><v>7</v></c></row>'
            . '<row r="4"><c r="A4" t="inlineStr"><is><t>0006</t></is></c><c r="B4"/><c r="C4"><v>0</v></c></row>'
            . '</sheetData></worksheet>',
    ]);
    $spreadsheet = [['sku' => '0005', 'name' => 'Café 茶', 'qty' => '7'], ['sku' => '0006', 'name' => '', 'qty' => '0']];
    $equal(iterator_to_array($reader->stream($xlsx, []), false), $spreadsheet, 'XLSX first sheet, sparse cells and shared strings');
    $equal($parse('sheet.gz', gzencode(file_get_contents($xlsx))), $spreadsheet, 'gzip-wrapped XLSX');
    $reject(fn () => iterator_to_array($reader->stream($zip('external.xlsx', [
        'xl/workbook.xml' => '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheet r:id="external"/></workbook>',
        'xl/_rels/workbook.xml.rels' => '<Relationships><Relationship Id="external" TargetMode="External" Target="https://127.0.0.1/a"/></Relationships>',
    ]), [])), 'external workbook relationship');

    $ods = '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
        . ' xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0">'
        . '<office:body><office:spreadsheet><table:table><table:table-row>'
        . '<table:table-cell><text:p>sku</text:p></table:table-cell><table:table-cell table:number-columns-repeated="1"><text:p>name</text:p></table:table-cell>'
        . '</table:table-row><table:table-row table:number-rows-repeated="2"><table:table-cell office:value-type="string" office:string-value="0007"/>'
        . '<table:table-cell><text:p>Tea<text:s text:c="2"/>Cup</text:p><text:p>Red</text:p></table:table-cell>'
        . '<table:table-cell table:number-columns-repeated="1024"/></table:table-row></table:table>'
        . '<table:table/><!----></office:spreadsheet></office:body></office:document-content>';
    $equal(iterator_to_array($reader->stream($zip('items.ods', [
        'mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
        'content.xml' => $ods,
    ]), []), false), array_fill(0, 2, ['sku' => '0007', 'name' => "Tea  Cup\nRed"]), 'ODS repeats and whitespace');

    $input = $fixture('safe.csv', $csv);
    symlink($input, $directory . '/symbolic.csv');
    $reject(fn () => iterator_to_array($reader->stream($directory . '/symbolic.csv', [])), 'local symbolic link');
    link($input, $directory . '/hard.csv');
    $reject(fn () => iterator_to_array($reader->stream($input, [])), 'local hard link');
    $reject(fn () => iterator_to_array($reader->stream('data://text/plain,PRIVATE_INPUT', ['filename' => 'items.csv'])), 'nonlocal stream wrapper');

    $network = new class extends NetworkPolicy {
        public array $answers = ['93.184.216.34', '2606:4700::1111'];
        protected function resolve(string $host): array
        {
            return $this->answers;
        }
    };
    $equal($network->httpsHost('https://supplier.kramkit.com:443/feed?format=csv'), 'supplier.kramkit.com', 'HTTPS endpoint');
    $equal($network->pin('supplier.kramkit.com'), '93.184.216.34', 'DNS address selection');
    foreach (
        ['http://supplier.kramkit.com', 'https://127.0.0.1', 'https://[::1]', 'https://one/', 'https://supplier.kramkit.com:81',
        'https://supplier.kramkit.com#fragment', 'https://' . 'user:password@supplier.kramkit.com', 'https://supplier.kramkit.com\\@127.0.0.1'] as $url
    ) {
        $reject(fn () => $network->httpsHost($url), 'invalid URL');
    }
    foreach (
        ['127.0.0.1', '10.0.0.1', '169.254.169.254', '100.64.0.1', '224.0.0.1',
        '::1', '::ffff:127.0.0.1', 'fe80::1', '2002:7f00:1::', '3fff::1'] as $address
    ) {
        $network->answers = ['93.184.216.34', $address];
        $reject(fn () => $network->pin('supplier.kramkit.com'), 'nonpublic DNS address');
    }

    $config = new class extends ConnectionConfig {
        public function __construct()
        {
        }

        public function get(string $alias): array
        {
            return match ($alias) {
                'rest' => ['type' => 'https', 'url' => 'https://supplier.kramkit.com/items', 'bearer_token_env' => 'KRAMKIT_TEST_BEARER'],
                'sheet' => ['type' => 'google_sheets', 'spreadsheet_id' => str_repeat('a', 30), 'bearer_token_env' => 'KRAMKIT_TEST_BEARER'],
                'sftp' => ['type' => 'sftp', 'host' => 'supplier.kramkit.com', 'password_env' => 'KRAMKIT_TEST_BEARER'],
                's3' => ['type' => 's3', 'region' => 'eu-west-1', 'bucket' => 'supplier-feed', 'key' => 'daily exports/items.csv',
                    'access_key_id_env' => 'KRAMKIT_TEST_BEARER', 'secret_access_key_env' => 'KRAMKIT_TEST_BEARER'],
                default => ['type' => 'unsupported'],
            };
        }
    };
    $http = new class ($network) extends HttpClient {
        public array $request;
        public function download(string $url, array $headers, $destination): void
        {
            $this->request = [$url, $headers];
            fwrite($destination, "sku\nHTTP");
        }
    };
    $sftp = new class ($network) extends SftpClient {
        public bool $called = false;
        public function download(array $settings, string $credential, ?string $passphrase, bool $key, $destination): void
        {
            if ($key || $passphrase !== null || $credential !== 'TEST_SECRET') {
                throw new RuntimeException('Invalid SFTP credential routing.');
            }
            $this->called = true;
            fwrite($destination, "sku\nSFTP");
        }
    };
    $remote = new RemoteFeed($config, $http, $sftp, new S3Request());
    putenv('KRAMKIT_TEST_BEARER=TEST_SECRET');
    $sink = tmpfile();
    try {
        $remote->download('rest', 'items.json', $sink);
        $equal($http->request, ['https://supplier.kramkit.com/items', ['Authorization: Bearer TEST_SECRET']], 'REST request with env alias');
        $remote->download('sheet', 'items.csv', $sink);
        $equal($http->request, ['https://www.googleapis.com/drive/v3/files/' . str_repeat('a', 30) . '/export?mimeType=text%2Fcsv',
            ['Authorization: Bearer TEST_SECRET']], 'Google Sheets first-sheet CSV export');
        $reject(fn () => $remote->download('sheet', 'items.json', $sink), 'Google Sheets format guard');
        $reject(fn () => $config->secret(['password' => 'PRIVATE_INPUT'], 'password'), 'plaintext credentials');
        $reject(fn () => $config->secret(['password_encrypted' => 'PRIVATE_INPUT'], 'password'), 'invalid encrypted credentials');
        $remote->download('sftp', 'items.csv', $sink);
        $equal($sftp->called, true, 'SFTP request routed with environment credential');
        if (class_exists(Magento\Framework\App\DeploymentConfig::class)) {
            $deploymentReader = new class extends Magento\Framework\App\DeploymentConfig\Reader {
                public function __construct()
                {
                }
                public function load($fileKey = null): array
                {
                    return ['kramkit_product_import' => ['connections' => ['fixture' => [
                        'type' => 'https',
                        'bearer_token_encrypted' => '0:3:' . base64_encode('synthetic-ciphertext'),
                    ]]]];
                }
            };
            $encryptor = new class extends Magento\Framework\Encryption\Encryptor {
                public function __construct()
                {
                }
                public function decrypt($data)
                {
                    return 'TEST_DECRYPTED';
                }
            };
            $configured = new ConnectionConfig(new Magento\Framework\App\DeploymentConfig($deploymentReader), $encryptor);
            $connection = $configured->get('fixture');
            $equal($connection['type'], 'https', 'nested Magento deployment alias');
            $equal($configured->secret($connection, 'bearer_token'), 'TEST_DECRYPTED', 'encrypted credential routing');
            $reject(fn () => $configured->get('missing'), 'unconfigured connection alias');
        }
        if (class_exists(Aws\Signature\S3SignatureV4::class)) {
            $remote->download('s3', 'items.csv', $sink);
            $equal($http->request[0], 'https://s3.eu-west-1.amazonaws.com/supplier-feed/daily%20exports/items.csv', 'fixed S3 endpoint');
            $equal(
                (bool) array_filter($http->request[1], static fn (string $header): bool => str_starts_with($header, 'Authorization: AWS4-HMAC-SHA256 ')),
                true,
                'S3 signed request'
            );
        }
    } finally {
        fclose($sink);
        putenv('KRAMKIT_TEST_BEARER');
    }

    $path = $directory . '/million.csv';
    $file = fopen($path, 'wb');
    fwrite($file, "sku,name\n");
    $batch = str_repeat("0000007,\"Café, tea\"\n", 1000);
    for ($i = 0; $i < 1000; $i++) {
        fwrite($file, $batch);
    }
    fclose($file);
    $initialMemory = memory_get_usage();
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $count = 0;
    foreach ($reader->stream($path, []) as $record) {
        $count++;
    }
    $equal($count, 1000000, 'one million CSV records');
    $equal($record, ['sku' => '0000007', 'name' => 'Café, tea'], 'last record remains intact');
    $growth = memory_get_peak_usage() - $initialMemory;
    if ($growth >= 8 * 1024 * 1024) {
        throw new RuntimeException('Streaming memory exceeded 8 MiB: ' . $growth);
    }
    echo "Supplier ingestion checks passed: $checks. Million-row peak memory growth: $growth bytes.\n";
} finally {
    foreach (new FilesystemIterator($directory) as $file) {
        unlink($file->getPathname());
    }
    rmdir($directory);
}
