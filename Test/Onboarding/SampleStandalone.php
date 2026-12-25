<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Definition;
use KramKit\ProductImport\Model\Mapper;
use KramKit\ProductImport\Model\Onboarding\Columns;
use KramKit\ProductImport\Model\Onboarding\Sample;
use KramKit\ProductImport\Model\Transform;

spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\ProductImport\\';
    if (str_starts_with($class, $prefix)) {
        require_once __DIR__ . '/../../' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

$sample = new Sample(new Reader(), new Columns());
$checks = 0;
$check = static function (mixed $actual, mixed $expected, string $case) use (&$checks): void {
    ++$checks;
    if ($actual !== $expected) {
        throw new RuntimeException('Failed: ' . $case . "\n" . var_export($actual, true));
    }
};
$read = static function (string $contents, string $filename, string $delimiter = 'auto', string $path = '') use ($sample): array {
    $file = LocalFile::temporary();
    try {
        LocalFile::write($file, $contents);
        return $sample->read(LocalFile::path($file), $filename, $delimiter, 'auto', $path);
    } finally {
        fclose($file);
    }
};

$csv = "Item Number;Unit Price;On Hand;Warehouse Code;Product Name\n";
for ($row = 1; $row <= 20; ++$row) {
    $csv .= sprintf("%04d;10,90;4;central;Caf\xE9\n", $row);
}
$preview = $read($csv . '"malformed after preview', 'supplier.csv');
$check(count($preview['rows']), 20, 'stop at precisely 20 records');
$check($preview['rows'][0], [
    'Item Number' => '0001', 'Unit Price' => '10,90', 'On Hand' => '4', 'Warehouse Code' => 'central',
    'Product Name' => 'Café',
], 'parsing by profile filename with auto-detected Windows-1252 and semicolon');
$check($preview['suggestions']['prices'], ['sku' => 'Item Number', 'price' => 'Unit Price'], 'price suggestions');
$check($preview['suggestions']['stock'], [
    'sku' => 'Item Number', 'qty' => 'On Hand', 'source_code' => 'Warehouse Code',
], 'stock suggestions');
$check($preview['suggestions']['store'], ['sku' => 'Item Number', 'name' => 'Product Name'], 'localized text suggestions');
$check($preview['layout']['delimiter'], 'semicolon', 'detect and report the CSV delimiter');

$supplier = $read("sku,vendor_sku,GTIN,Unit Cost,Stock Qty,Delivery Days,Snapshot Version\n"
    . "FILTER-01,V-003,0000000000001,1.05,3,0,41\n", 'offers.csv');
$check($supplier['suggestions']['supplier'], [
    'sku' => 'sku', 'supplier_sku' => 'vendor_sku', 'ean' => 'GTIN', 'cost' => 'Unit Cost',
    'qty' => 'Stock Qty', 'lead_days' => 'Delivery Days', 'version' => 'Snapshot Version',
], 'supplier identity, pricing and delivery suggestions');
$check($supplier['rows'][0]['GTIN'], '0000000000001', 'preserve identifier zeroes');
$check($read("sku,cost,qty,version\nV-003,1.05,3,41\n", 'offers.csv')['suggestions']['supplier'], [
    'supplier_sku' => 'sku', 'cost' => 'cost', 'qty' => 'qty', 'version' => 'version',
], 'plain SKU for supplier identity');

$warehouse = $read((string)file_get_contents(__DIR__ . '/../../docs/examples/warehouse.csv'), 'warehouse.csv');
$check($warehouse['suggestions']['stock'], [
    'sku' => 'Item', 'qty' => 'OnHand', 'source_code' => 'Depot',
], 'warehouse starter profile');

$json = json_encode(['feed' => ['items' => [
    ['Product SKU' => 'J-015', 'name' => str_repeat('é', 255), 'product_type' => 'configurable'],
    ['Product SKU' => 'J-016', 'generate_variations' => '{}', 'merchant_colour' => 'Blue'],
]]], JSON_THROW_ON_ERROR);
$catalog = $read($json, 'nested.json', 'auto', 'feed.items');
$check($catalog['columns'], ['Product SKU', 'name', 'product_type', 'generate_variations', 'merchant_colour'], 'combine sparse JSON fields');
$check($catalog['suggestions']['catalog'], [
    'name' => 'name', 'product_type' => 'product_type', 'generate_variations' => 'generate_variations',
    'merchant_colour' => 'merchant_colour', 'sku' => 'Product SKU',
], 'catalog aliases and merchant attributes');
$check($catalog['rows'][0]['name'], str_repeat('é', 240) . '…', 'Unicode cell display clipping');
$check($catalog['source_rows'][0]['name'], str_repeat('é', 255), 'preserve complete values for the rule evaluator');
$check($read($json, 'nested.json')['layout']['record_path'], 'feed.items', 'discover a unique nested JSON layout');
$check($read('<inventory><items><offer sku="A"/><offer sku="B"/></items></inventory>', 'offers.xml')['layout']['record_path'],
    'inventory.items.offer', 'discover attribute-only XML records');
$check($read('<inventory><data><row><SKU>XYZ</SKU><name>Café</name></row></data></inventory>', 'supplier.xml')['layout']['record_path'],
    'inventory.data.row', 'discover a single known XML record');
$check($read(gzencode($json), 'nested.gz')['layout']['record_path'], 'feed.items', 'discover a gzip member layout');
$check($read("sku\tqty\nITEM-01\t3\n", 'supplier.tsv', 'comma')['rows'], [
    ['sku' => 'ITEM-01', 'qty' => '3'],
], 'TSV overrides the delimiter');

foreach (
    [
    ["sku,price\n", 'empty.csv', 'CSV header only'],
    ["sku;qty\nX;1\n", 'folder/input.csv', 'directory rejected'],
    ["sku,price\nX,1\n", 'input.pdf', 'unsupported format rejected'],
    ["sku,price\nX\n", 'input.csv', 'malformed sample rejected'],
        ["SKU,Title;Stock\nX,Widget;2\n", 'input.csv', 'equally plausible delimiters require a choice'],
        ['{"items":[{"sku":"A"}],"offers":[{"sku":"B"}]}', 'input.json', 'ambiguous JSON record path'],
        ['<feed><products><product sku="A"/></products><offers><offer sku="A"/></offers></feed>', 'input.xml',
            'ambiguous XML record path'],
    ] as [$input, $filename, $case]
) {
    try {
        $read($input, $filename);
        throw new RuntimeException('Failed: ' . $case);
    } catch (InvalidArgumentException) {
        ++$checks;
    }
}

$ambiguous = $read("SKU,RRP,Sale Price\nX1,20.00,15.00\n", 'prices.csv');
$check($ambiguous['suggestions']['prices'], ['sku' => 'SKU'], 'do not infer a base price from promotional pricing');
$check($ambiguous['ambiguities']['prices']['price'], ['RRP', 'Sale Price'], 'show both price candidates for review');
$check($ambiguous['suggestions']['catalog']['special_price'], 'Sale Price', 'separate promotional price in catalog');
$check($read("SKU,Sale Price\nX1,15.00\n", 'prices.csv')['suggestions']['prices'], ['sku' => 'SKU'],
    'a single sale column does not imply base price');
$columns = (new Columns())->inspect(['SKU', 'Category Breadcrumb', 'Farbe', 'Unrecognized'], ['merchant_colour' => 'Farbe']);
$check($columns['suggestions']['catalog'], ['sku' => 'SKU', 'categories' => 'Category Breadcrumb', 'merchant_colour' => 'Farbe'],
    'suggest catalog categories and known attributes by label without guessing unknown attributes');
$check($columns['recommended_mode'], 'catalog', 'recommend catalog mode for categories and attributes');
$profile = ['mode' => 'prices', 'schedule' => 15, 'mapping' => ['sku' => 'SKU', 'price' => 'price']];
try {
    Columns::assertUnambiguous($ambiguous['source_rows'][0], $profile);
    throw new RuntimeException('Expected unresolved unattended price mapping to fail.');
} catch (InvalidArgumentException) {
    ++$checks;
}
$profile['mapping']['price'] = 'RRP';
Columns::assertUnambiguous($ambiguous['source_rows'][0], $profile);
+$checks;

$record = ['Code' => 'Cafe/B7', 'Base' => '10,25', 'Reserve' => '2', 'Market' => 'DE', 'Brand' => 'Ångström',
    'Department' => 'Kitchen', 'Current' => '5'];
$rules = [
    'sku' => [['op' => 'split', 'separator' => '/', 'index' => 1]],
    'name' => [['op' => 'split', 'separator' => '/', 'index' => 0],
        ['op' => 'combine', 'separator' => ' · ', 'sources' => ['Brand']]],
    'price' => [['op' => 'decimal_comma'], ['op' => 'if', 'condition' => ['source' => 'Market', 'operator' => 'equals', 'value' => 'DE'],
        'then' => [['op' => 'calculate', 'operator' => 'multiply', 'source' => 'Reserve']],
        'else' => [['op' => 'add', 'value' => 1]]], ['op' => 'round', 'value' => 2]],
    'qty' => [['op' => 'calculate', 'operator' => 'subtract', 'source' => 'Reserve']],
];
$mapping = ['sku' => 'Code', 'name' => 'Code', 'price' => 'Base', 'qty' => 'Current'];
$profile = (new Definition())->normalize(['mode' => 'update', 'name' => 'Guided Test', 'filename' => 'sample.csv',
    'mapping' => $mapping, 'transforms' => $rules]);
$result = $sample->evaluate(['record' => $record, 'mode' => 'update', 'mapping' => $mapping, 'transforms' => $rules]);
$check($result['proposed'], (new Mapper(new Transform()))->fields($record, $profile), 'preview and runtime proposals agree');
$check($result['proposed'], ['sku' => 'B7', 'price' => '20.5', 'name' => 'Cafe · Ångström', 'qty' => '3',
    'source_code' => 'default'], 'split, combine, decimals, conditional multiplication and cross-field stock');
$price = array_column($result['fields'], null, 'target')['price'];
$check(array_column($price['steps'], 'output'), ['10.25', '20.5', '20.5', '20.5'], 'step values contain intermediate results');
$check($price['steps'][1]['selected'], 'then', 'show the selected branch');
$check($price['steps'][2]['branch'], 'then', 'show the child step branch');

$record['Market'] = 'FR';
$result = $sample->evaluate(['record' => $record, 'mode' => 'update', 'mapping' => $mapping, 'transforms' => $rules]);
$check($result['proposed']['price'], '11.25', 'execute the else branch');
$catalogMapping = ['sku' => 'Code', 'categories' => 'Department'];
$categoryRules = ['categories' => [['op' => 'lookup', 'value' => ['Kitchen' => 'Home/Kitchen'], 'missing' => 'error']]];
$result = $sample->evaluate(['record' => $record, 'mode' => 'catalog', 'mapping' => $catalogMapping, 'transforms' => $categoryRules]);
$check($result['proposed']['categories'], 'Home/Kitchen', 'look up a Magento category path');
$record['Department'] = 'Unknown';
$result = $sample->evaluate(['record' => $record, 'mode' => 'catalog', 'mapping' => $catalogMapping, 'transforms' => $categoryRules]);
$check($result['errors'], ['Unmapped supplier value.'], 'preview validation flags an uncovered lookup value');
$check(array_column($result['fields'], null, 'target')['categories']['steps'][0]['error'], 'Unmapped supplier value.',
    'trace locates a failing step');
$rules['qty'][0] = ['op' => 'calculate', 'operator' => 'divide', 'source' => 'Reserve'];
$record['Reserve'] = '0';
$result = $sample->evaluate(['record' => $record, 'mode' => 'update', 'mapping' => $mapping, 'transforms' => $rules]);
$check($result['errors'], ['Cannot divide by zero.'], 'report invalid cross-field arithmetic');

foreach ([
    ['op' => 'execute', 'value' => 'anything'],
    ['op' => 'lookup', 'value' => ['a' => ['nested' => true]]],
    ['op' => 'combine', 'sources' => ['Brand', 'Brand'], 'separator' => ' '],
    ['op' => 'split', 'index' => 1, 'separator' => ''],
    ['op' => 'if', 'condition' => ['operator' => 'greater_than', 'value' => 'not a decimal'],
        'then' => [], 'else' => []],
    ['op' => 'if', 'condition' => ['operator' => 'blank'], 'then' => array_fill(0, 16, ['op' => 'trim'])],
] as $invalid) {
    try {
        (new Transform())->validate(['price' => [$invalid]]);
        throw new RuntimeException('Expected invalid transformation to fail.');
    } catch (InvalidArgumentException) {
        ++$checks;
    }
}

fwrite(STDOUT, "Passed $checks onboarding checks.\n");
