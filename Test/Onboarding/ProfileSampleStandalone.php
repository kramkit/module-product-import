<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Definition;
use KramKit\ProductImport\Model\Mapper;
use KramKit\ProductImport\Model\Onboarding\ProfileSample;
use KramKit\ProductImport\Model\Transform;

spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\ProductImport\\';
    if (str_starts_with($class, $prefix)) {
        require_once __DIR__ . '/../../' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

$checks = 0;
$check = static function (mixed $actual, mixed $expected, string $label) use (&$checks): void {
    if ($actual !== $expected) {
        throw new RuntimeException('Failed: ' . $label . "\n" . var_export($actual, true));
    }
    ++$checks;
};
$definition = new Definition();
$generator = new ProfileSample();
$mapper = new Mapper(new Transform());
$profile = static fn (array $values): array => $definition->normalize($values + ['name' => 'Sample profile', 'filename' => 'sample.csv']);

$prices = $profile(['mode' => 'prices', 'mapping' => ['sku' => 'Référence', 'price' => 'Tarif brut'],
    'transforms' => ['price' => [['op' => 'decimal_comma'], ['op' => 'calculate', 'source' => 'Rate', 'operator' => 'multiply']]],
    'filters' => ['match' => 'all', 'rules' => [['field' => 'Line state', 'op' => 'eq', 'value' => 'stored-literal']]],
    'version_column' => 'Delivery ID', 'encoding' => 'Windows-1252', 'delimiter' => 'semicolon']);
$sample = $generator->generate($prices);
$check($sample['columns'], ['Référence', 'Tarif brut', 'Rate', 'Line state', 'Delivery ID'], 'exact mapped and supporting source headers');
$check($sample['rows'][0]['Tarif brut'], '19,95', 'decimal comma is represented in the raw CSV');
$check($mapper->fields($sample['rows'][0], $prices), ['sku' => 'SAMPLE-SKU-001', 'price' => '19.95'], 'example runs through the configured price transformations');
$notes = implode(' ', $sample['notes']);
$check(str_contains($notes, 'filtered out') && str_contains($notes, 'encoding'), true, 'notes explain filter selection and format mismatch');
$check(str_contains(json_encode($sample, JSON_THROW_ON_ERROR), 'stored-literal'), false, 'sample protects saved filter values');
$check($sample['rows'][0]['Delivery ID'], '1', 'version guard source column is seeded');

$split = $profile(['mode' => 'prices', 'mapping' => ['sku' => 'Supplier record', 'price' => 'Supplier record'],
    'transforms' => ['sku' => [['op' => 'split', 'separator' => '|', 'index' => 0]],
        'price' => [['op' => 'split', 'separator' => '|', 'index' => 2]]]]);
$sample = $generator->generate($split);
$check($sample['columns'], ['Supplier record'], 'shared split field appears once');
$check($sample['rows'][0]['Supplier record'], 'SAMPLE-SKU-001|example|19.95', 'split segments are seeded at the selected positions');
$check($mapper->fields($sample['rows'][0], $split), ['sku' => 'SAMPLE-SKU-001', 'price' => '19.95'], 'shared split row maps to both native fields');

$joined = $profile(['mode' => 'prices', 'mapping' => ['sku' => 'Product', 'price' => 'extra_Price'],
    'join' => ['profile_id' => 2, 'left' => 'Product', 'right' => 'External ID', 'prefix' => 'extra_']]);
$sample = $generator->generate($joined);
$check($sample['columns'], ['Product'], 'joined columns belong to the secondary file');
$check(str_contains(implode(' ', $sample['notes']), 'External ID, Price'), true, 'secondary note lists raw unprefixed columns');

$stock = $profile(['mode' => 'stock', 'version_column' => 'Delivery', 'stock_operation' => 'adjust',
    'mapping' => ['sku' => 'Part', 'qty' => 'Movement', 'source_code' => 'Warehouse', 'expected_qty' => 'Prior',
        'snapshot_at' => 'Recorded', 'backorders' => 'Backorders'], 'default_source' => 'actual-private-warehouse']);
$sample = $generator->generate($stock);
$fields = $mapper->fields($sample['rows'][0], $stock);
$check([$fields['qty'], $fields['source_code'], $fields['expected_qty'], $fields['snapshot_at'], $fields['backorders']],
    ['+2', 'SAMPLE-SOURCE', '24', '1700000000', 'default'], 'stock sample includes adjustment and configuration fields');
$check(str_contains(json_encode($sample, JSON_THROW_ON_ERROR), 'actual-private-warehouse'), false, 'stock sample uses a synthetic source');

$supplier = $profile(['mode' => 'supplier', 'policy_id' => 9, 'supplier' => 'private-configured-vendor',
    'mapping' => ['supplier_sku' => 'Vendor part', 'ean' => 'Barcode', 'version' => 'Revision', 'base_version' => 'Base',
        'operation' => 'Op', 'cost' => 'Net', 'qty' => 'Balance', 'lead_days' => 'Lead']]);
$sample = $generator->generate($supplier);
$fields = $mapper->translate($sample['rows'][0], $supplier);
$check([$fields['version'], $fields['base_version'], $fields['operation'], $fields['ean']], ['1', '0', 'upsert', '2000000000015'],
    'supplier sample contains version and incremental fields');
$check(str_contains(json_encode($sample, JSON_THROW_ON_ERROR), 'private-configured-vendor'), false, 'supplier alias remains private');

$catalog = $profile(['mode' => 'catalog', 'identifier' => 'item_code+brand_key']);
$sample = $generator->generate($catalog);
$check(array_intersect(['sku', 'item_code', 'brand_key'], $sample['columns']), ['sku', 'item_code', 'brand_key'], 'unmapped Catalog includes composite identity columns');
$catalog = $profile(['mode' => 'catalog', 'store_id' => 3]);
$check($generator->generate($catalog)['columns'], ['sku', 'name', 'description'], 'localized Catalog uses store-scoped fields');

$manifest = $profile(['mode' => 'update', 'mapping' => ['sku' => 'Item', 'price' => 'Price'], 'version_column' => 'Delivery',
    'manifest_column' => 'Record count', 'min_rows' => 50]);
$sample = $generator->generate($manifest);
$check($sample['rows'][0]['Record count'], '1', 'manifest matches actual example record count');
$check(str_contains(implode(' ', $sample['notes']), 'minimum row count'), true, 'minimum count requirement is explicit');

foreach (json_decode(file_get_contents(__DIR__ . '/../../docs/examples/templates.json'), true, 64, JSON_THROW_ON_ERROR) as $key => $entry) {
    $actual = $generator->generate((new Definition())->normalize($entry['profile']));
    $check(array_keys($actual['rows'][0]), $actual['columns'], $key . ' has one value for each primary header');
}
fwrite(STDOUT, "Profile sample standalone passed {$checks} checks.\n");
