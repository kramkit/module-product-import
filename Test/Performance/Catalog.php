<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Runner;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli' || getenv('PRODUCT_IMPORT_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable store with no active workers.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$db = $om->get(ResourceConnection::class)->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('IMPORT_BENCH_DATABASE')) {
    throw new RuntimeException('Specify the exact disposable database.');
}
$count = (int)($argv[1] ?? 100000);
if ($count < 4 || $count > 100000 || $count % 4) {
    throw new RuntimeException('Choose a multiple of four up to 100,000.');
}
$token = 'catalog' . bin2hex(random_bytes(4));
$profile = $om->get(Profiles::class)->save(['name' => $token, 'filename' => $token . '.json', 'mode' => 'catalog',
    'max_changes' => $count, 'max_disabled' => $count, 'batch_size' => 100, 'html' => 1], true);
$dir = BP . '/var/import/kramkit_product_import';
if (!is_dir($dir)) {
    mkdir($dir, 0750, true);
}
$file = fopen($dir . '/' . $profile['filename'], 'xb');
fwrite($file, '[');
for ($i = 0; $i < $count; $i += 4) {
    $a = $token . '-' . $i;
    $b = $a . '-print';
    foreach ([
        ['sku' => $a, 'product_type' => 'simple','price' => '25.90','weight' => '0.25',
            'description' => '<p>Travel <strong>collection</strong></p>', 'meta_title' => 'Travel collection',
            'custom_options' => '[{"title":"Initials","type":"field","max_characters":3,"price":2}]',
            'related_skus' => $b],
        ['sku' => $b, 'product_type' => 'virtual','price' => '5.20'],
        ['sku' => $a . '-pair', 'product_type' => 'grouped','associated_skus' => $a . '=2,' . $b . '=1'],
        ['sku' => $a . '-kit', 'product_type' => 'bundle',
            'bundle_values' => "name=Kit,type=dropdown,required=1,sku=$a,default_qty=1,default=1"],
    ] as $entry) {
        $entry['name'] = $entry['sku'];
        $entry['url_key'] = $entry['sku'];
        fwrite($file, ($i === 0 && $entry['sku'] === $a ? '' : ',') . json_encode($entry, JSON_THROW_ON_ERROR));
    }
}
fwrite($file, ']');
fclose($file);
$start = microtime(true);
$run = $om->get(Runner::class)->preview($profile['id'], 'benchmark');
printf("Preview %s, %d created, %d errors, %.3f s, %.2f MiB\n", $run['status'], $run['created'], $run['errors'],
    microtime(true) - $start, memory_get_peak_usage(true) / 1048576);
if ($run['status'] !== 'ready' || (int)$run['created'] !== $count) {
    throw new RuntimeException($run['message'] . implode(' ', array_slice(array_column($run['rows'], 'error'), 0, 4)));
}
