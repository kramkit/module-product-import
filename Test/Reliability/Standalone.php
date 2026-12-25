<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Definition;
use KramKit\ProductImport\Model\Insight\Advice;
use KramKit\ProductImport\Model\Mapper;
use KramKit\ProductImport\Model\Supplier\Economics;
use KramKit\ProductImport\Model\Supplier\Engine;
use KramKit\ProductImport\Model\Supplier\OfferStream;
use KramKit\ProductImport\Model\Supplier\Policy;
use KramKit\ProductImport\Model\Transform;
use KramKit\ProductImport\Model\Workflow\ValidationPool;

spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\ProductImport\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
$checks = 0;
$check = static function (bool $ok, string $why) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($why);
    }
    ++$checks;
};

$observed = Advice::columns([
    ['a' => 'HO-039', 'b' => '1.2 kg', 'c' => '€10', 'd' => '4006381333931', 'e' => 'Blue', 'f' => 'Gift Boxes'],
    ['a' => 'HO-013', 'b' => '400 g', 'c' => '10.50 EUR', 'd' => '4006381333931', 'e' => 'Red', 'f' => 'Tea'],
], ['Red' => ['color'], 'Blue' => ['color'], 'Gift Boxes' => ['categories'], 'Tea' => ['categories']]);
$hints = array_column($observed, null, 'source');
foreach (['a' => 'sku','b' => 'weight','c' => 'price','d' => 'ean','e' => 'color','f' => 'categories'] as $source => $field) {
    $check(($hints[$source]['matches'][$field] ?? 0) === 2, 'Incorrect content match for ' . $field);
}
$check($hints['c']['currencies'] === ['EUR'] && $hints['b']['units'] === ['kg','g'], 'Unit or currency identification failed.');
$check(!Advice::columns([['random' => '43'], ['random' => '50']]), 'A plain number was treated as a price.');
$check(Advice::unusual([10,11,10,9,200], 23, 0.25) === 10.0, 'Extreme historical observation distorted median.');
$check(Advice::unusual([10,11,12], 12, 0.25) === null, 'Normal price flagged.');
$check(Advice::unusual([1,1], 400, 0.75) === null, 'Insufficient history.');
$profile = (new Definition())->normalize(['mode' => 'prices','name' => 'Review','filename' => 'prices.csv']);
$check(Advice::corrections(['sku' => '7,2', 'price' => '7,29'], $profile) === ['price' => '7.29'], 'Incorrect decimal fix.');
$check(!Advice::corrections(['price' => '1,000'], $profile), 'Ambiguous decimal auto-corrected.');

$pool = new ValidationPool(3, $profile);
$mapper = new Mapper(new Transform());
$expected = $received = [];
$consume = static function (array $chunk) use (&$received): void {
    array_push($received, ...$chunk);
};
try {
    for ($batch = 0; $batch < 9; ++$batch) {
        $page = [];
        for ($i = 0; $i < 400; ++$i) {
            $record = ['sku' => 'Démo-' . $batch . '-' . $i, 'price' => $i === 10 ? 'invalid' : '10.05'];
            $expected[] = ValidationPool::map($mapper, $profile, $record);
            $page[] = $record;
        }
        $pool->submit($page, $consume);
    }
    $pool->drain($consume);
} finally {
    $pool->close();
}
$check($expected === $received && count($received) === 3600, 'Parallel validation changed order, output or errors.');
$settings = new Policy();
$engine = new Engine($settings, new Economics($settings));
$supplier = ['version_clock' => 'sequence','crosswalk' => []];
$records = [];
for ($i = 1099; $i >= 0; --$i) {
    $supplier['crosswalk'][] = ['sku' => 'Tea-' . $i, 'supplier_sku' => 'S-' . $i, 'ean' => ''];
    $records[] = ['supplier_sku' => 'S-' . $i, 'cost' => '1.25', 'qty' => '86', 'lead_days' => '2'];
}
$stream = new OfferStream();
$direct = $engine->snapshot($records, $supplier, 8, 1700000000);
$spooled = $engine->snapshot($records, $supplier, 8, 1700000000, $stream);
$check($spooled['hash'] === $direct['hash'], 'Spooling changed the canonical offer hash.');
$check(iterator_to_array($stream) === $direct['offers'], 'Spooling reordered or altered offers.');
$check(count($stream) === 1100 && array_column($stream->select(['Tea-99','Tea-100']), 'sku') === ['Tea-100','Tea-99'],
    'Paged SKU selection failed.');
$supplier['snapshot_mode'] = 'incremental';
$delta = $engine->snapshot([
    ['supplier_sku' => 'S-1', 'operation' => 'withdraw', 'base_version' => 8],
    ['supplier_sku' => 'S-2', 'cost' => '1.75', 'qty' => '22', 'lead_days' => '3', 'base_version' => 8]
], $supplier, 9, 1700000001);
$overlay = $engine->mergeStream($delta, $direct, $supplier, $stream);
$reference = $engine->merge($delta, $direct, $supplier);
$check(iterator_to_array($overlay['offers']) === $reference['offers'], 'Streaming changed delta merge behavior.');
echo $checks . " local assistance and reliability checks passed.\n";
