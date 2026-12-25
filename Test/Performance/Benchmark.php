<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Runner;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli' || getenv('PRODUCT_IMPORT_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento database. This script creates persistent synthetic data.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$r = $om->get(ResourceConnection::class);
$db = $r->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== getenv('IMPORT_BENCH_DATABASE')) {
    throw new RuntimeException('Specify the exact disposable database with IMPORT_BENCH_DATABASE.');
}
$mode = $argv[1] ?? 'prices';
$count = (int)($argv[2] ?? 100000);
$sources = (int)($argv[3] ?? 1);
$workers = (int)($argv[4] ?? 1);
$action = $argv[5] ?? 'preview';
$apply = $action === 'apply';
$batch = (int)($argv[6] ?? 1000);
if (
    !in_array($mode, ['prices','stock'], true) || $count < 1 || $sources < 1 || $sources > 20
    || !in_array($action, ['preview', 'apply'], true) || $batch < 1 || $batch > 2000 || $workers < 1 || $workers > 8
    || $sources * $count > 1000000 || ($mode === 'prices' && $sources !== 1)
) {
    throw new RuntimeException('Expected mode, SKU count, source count, workers, preview or apply, and optional batch size.');
}
$prefix = 'bench' . bin2hex(random_bytes(4));
$product = $om->get(Product::class);
$entity = $product->getEntityTable();
$link = $product->getLinkField();
$price = $product->getAttribute('price');
$skuTable = $r->getTableName('inventory_source_item');
$profile = $om->get(Profiles::class)->save(['name' => $prefix, 'filename' => $prefix . '.csv',
    'mode' => $mode, 'max_changes' => 1000000, 'batch_size' => $batch, 'workers' => $workers], true);
$dir = BP . '/var/import/kramkit_product_import';
if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
    throw new RuntimeException('Create a local inbox.');
}
$file = fopen($dir . '/' . $profile['filename'], 'xb');
fwrite($file, $mode === 'prices' ? "sku,price\n" : "sku,source_code,qty\n");
for ($i = 1; $mode === 'stock' && $i <= $sources; ++$i) {
    $db->insert($r->getTableName('inventory_source'), ['source_code' => $prefix . '-' . $i,
        'name' => $prefix . '-' . $i, 'country_id' => 'US', 'postcode' => '10001', 'enabled' => 1]);
}
for ($start = 0; $start < $count; $start += 1000) {
    $products = $records = [];
    for ($i = $start; $i < min($start + 1000, $count); ++$i) {
        $products[] = ['sku' => $prefix . '-' . $i, 'attribute_set_id' => (int)$price->getEntityType()->getDefaultAttributeSetId(),
            'type_id' => 'simple'];
    }
    $db->insertMultiple($entity, $products);
    $ids = $db->fetchPairs($db->select()->from($entity, ['sku',$link])->where('sku IN (?)', array_column($products, 'sku')));
    foreach ($ids as $sku => $id) {
        if ($mode === 'prices') {
            $records[] = [$link => $id, 'attribute_id' => (int)$price->getId(), 'store_id' => 0, 'value' => 10];
            fwrite($file, "$sku,15\n");
        } else {
            for ($i = 1; $i <= $sources; ++$i) {
                $source = $prefix . '-' . $i;
                $records[] = ['sku' => $sku, 'source_code' => $source, 'quantity' => 10, 'status' => 1];
                fwrite($file, "$sku,$source,15\n");
            }
        }
    }
    $db->insertMultiple($mode === 'prices' ? $price->getBackendTable() : $skuTable, $records);
}
fclose($file);
$runner = $om->get(Runner::class);
$log = static function ($run, $start) use ($mode, $prefix, $count, $workers, $sources): void {
    printf(
        "%s %s %s %s %d workers %d changed %d applied %d %.3f s %.2f MiB\n",
        $prefix,
        $mode,
        $run['kind'],
        $run['status'],
        $sources * $count,
        $workers,
        $run['updated'],
        $run['applied'],
        microtime(true) - $start,
        memory_get_peak_usage(true) / 1048576
    );
    if (!in_array($run['status'], ['completed','ready'], true) || (int)$run['updated'] !== $sources * $count) {
        throw new RuntimeException($run['message']);
    }
};
$start = microtime(true);
$preview = $runner->preview($profile['id'], 'benchmark');
$log($preview, $start);
if ($apply) {
    $start = microtime(true);
    $result = $runner->apply($profile['id'], (int)$preview['id'], 'benchmark');
    $log($result, $start);
    $query = $mode === 'prices' ? $db->select()->from(['p' => $entity], 'COUNT(*)')
        ->join(['v' => $price->getBackendTable()], "p.$link = v.$link", [])
        ->where('v.attribute_id = ?', $price->getId())->where('store_id = 0 AND value = 15')
        : $db->select()->from($skuTable, 'COUNT(*)')->where('quantity = 15 AND status = 1');
    if (
        (int)$db->fetchOne($query->where('sku LIKE ?', $prefix . '-%')) !== $count * $sources
        || (int)$result['applied'] !== $count * $sources
    ) {
        throw new RuntimeException('Committed values did not match.');
    }
    echo "Committed values verified.\n";
}
