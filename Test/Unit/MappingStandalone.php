<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Definition;
use KramKit\ProductImport\Model\Mapper;

require_once __DIR__ . '/../../Model/Transform.php';
require_once __DIR__ . '/../../Model/Definition.php';
require_once __DIR__ . '/../../Model/Mapper.php';
require_once __DIR__ . '/../../Model/Workflow/Filters.php';
require_once __DIR__ . '/../../Model/Feed/Reader.php';

$definition = new Definition();
$mapper = new Mapper(new \KramKit\ProductImport\Model\Transform());
$checks = 0;
$verify = static function (bool $pass) use (&$checks): void {
    if (!$pass) {
        throw new RuntimeException('Unexpected result at check ' . ($checks + 1));
    }
    $checks++;
};
$reject = static function (callable $call) use ($verify): void {
    try {
        $call();
    } catch (InvalidArgumentException) {
        $verify(true);
        return;
    }
    $verify(false);
};
$base = ['name' => 'Café 茶', 'filename' => 'demo.csv'];
$profile = $definition->normalize($base);
$verify($profile['schedule'] === 0 && $profile['mode'] === 'update');
foreach (['../feed.csv', '/feed.xml', 'a.php.csv', 'ftp://host/feed.csv', "name.json\0", '.hidden.csv', 'a.pdf'] as $filename) {
    $reject(fn () => $definition->normalize(['filename' => $filename] + $base));
}
foreach (
    [
    ['mode' => 'delete'], ['schedule' => 10], ['mode' => 'stock', 'store_id' => 3], ['delimiter' => 'space'],
    ['website_id' => 0], ['max_changes' => 0], ['max_zero_stock' => -1], ['max_price_change' => '10.5'],
    ['mapping' => ['sku' => 'x']], ['mapping' => ['sku' => 'a', 'price' => 'a']],
    ['mapping' => ['sku' => 'a', 'entity_id' => 'b']], ['mode' => 'stock', 'mapping' => ['sku' => 'a', 'price' => 'b']],
    ] as $bad
) {
    $reject(fn () => $definition->normalize($bad + $base));
}
foreach (
    [
    ['sku' => ''], ['sku' => 'sku'], ['sku' => str_repeat('A', 65)], ['name' => '<img src=x>'],
    ['description' => '{{widget type="block"}}'], ['status' => '3'], ['price' => '0'], ['price' => '1e3'],
    ['price' => '2,49'], ['qty' => '-1'], ['qty' => '1.11111'], ['qty' => '999999999'], ['qty' => 'NaN'],
    ['source_code' => 'east'], ['is_in_stock' => '2', 'qty' => '1'], ['weight' => '1 kg'],
    ] as $bad
) {
    $reject(fn () => $mapper->fields($bad + ['sku' => 'a'], $profile));
}
$stock = $definition->normalize([
    'mode' => 'stock', 'mapping' => ['sku' => 'Id', 'qty' => 'Left', 'price' => 'Cost'], 'default_source' => 'east',
] + $base);
$verify($mapper->fields(['Id' => ' 0007 ', 'Left' => '0', 'Cost' => '3.50'], $stock)
    === ['sku' => '0007', 'qty' => '0', 'source_code' => 'east']);
$store = $definition->normalize(['store_id' => 2] + $base);
$verify($mapper->fields(['sku' => '雪', 'name' => 'Café', 'price' => '8', 'qty' => '0'], $store)
    === ['sku' => '雪', 'name' => 'Café']);
$verify($mapper->fields(['sku' => '0A', 'weight' => '', 'description' => "Crème\n茶"], $profile)
    === ['sku' => '0A', 'description' => "Crème\n茶"]);
$verify($mapper->fields(['sku' => 'x', 'price' => '0'], ['allow_zero_price' => 1] + $profile)['price'] === '0');
$unicodeSku = str_repeat('茶', 64);
$verify($mapper->fields(['sku' => $unicodeSku, 'price' => '8'], $profile)['sku'] === $unicodeSku);
$reject(fn () => $mapper->fields(['sku' => $unicodeSku . '茶', 'price' => '8'], $profile));
$verify($mapper->fields(['sku' => $unicodeSku . '茶', 'price' => '8'], ['identifier' => 'ean'] + $profile)['sku']
    === $unicodeSku . '茶');
foreach (['sku', 'name', 'source_code'] as $target) {
    $reject(fn () => $mapper->fields([$target => "east\twest"] + ['sku' => 'x', 'qty' => '1'], $profile));
}
$source = $definition->normalize([
    'mode' => 'stock', 'mapping' => ['sku' => 'Id', 'qty' => 'Left', 'source_code' => 'Warehouse'],
    'transforms' => ['source_code' => [['op' => 'default', 'value' => 'east']]],
] + $base);
$sourceRow = ['Id' => 'x', 'Left' => '10'];
$expected = ['sku' => 'x', 'qty' => '10', 'source_code' => 'east'];
$verify($mapper->fields($sourceRow, $source) === $expected);
$trace = $mapper->trace($sourceRow, $source);
$verify($trace['proposed'] === $expected && $trace['errors'] === [] && $trace['fields'][2]['steps'][0]['output'] === 'east');
$reject(fn () => $mapper->fields($sourceRow + ['Warehouse' => "\x00"], $source));
$reject(fn () => $mapper->fields($sourceRow, ['transforms' => []] + $source));
foreach ([
    'decimal_comma' => ['1.234,50', '1 234,50', "1\u{00a0}234,50", "1\u{202f}234,50", '1234,50'],
    'decimal_point' => ['1,234.50', '1 234.50', "1\u{00a0}234.50", "1\u{202f}234.50", '1234.50'],
] as $operation => $prices) {
    $transformed = $definition->normalize([
        'mode' => 'prices', 'transforms' => ['price' => [['op' => $operation]]],
    ] + $base);
    foreach ($prices as $price) {
        $verify($mapper->fields(['sku' => 'x', 'price' => $price], $transformed)['price'] === '1234.50');
    }
    $reject(fn () => $mapper->fields(['sku' => 'x', 'price' => '12 34'], $transformed));
}
$mapper->checkPrice(['price' => ['from' => '12.30', 'to' => '13.53']], 10);
$reject(fn () => $mapper->checkPrice(['price' => ['from' => '12.30', 'to' => '13.54']], 10));
$reject(fn () => $mapper->checkPrice(['price' => ['from' => '10', 'to' => '8.99']], 10));
$reject(fn () => $mapper->checkPrice(['price' => ['from' => '0', 'to' => '1']], 200));
$codes = ['sku', ...array_map(static fn ($n) => 'attribute_' . $n, range(1, 511))];
$wide = ['name' => 'Wide catalog', 'filename' => 'wide.csv', 'mode' => 'catalog', 'mapping' => array_combine($codes, $codes)];
$verify(count($mapper->translate(array_fill_keys($codes, 'value'), $definition->normalize($wide))) === 512);
$wide['mapping']['extra'] = 'extra';
$reject(fn () => $definition->normalize($wide));
$adjust = ['mode' => 'stock', 'name' => 'Delta', 'filename' => 'change.csv',
    'mapping' => ['sku' => 'item', 'qty' => 'units'], 'stock_operation' => 'adjust'];
$reject(fn () => $definition->normalize($adjust));
$adjust = $definition->normalize($adjust + ['version_column' => 'event']);
foreach (['0','+0.00','3','-1.00001','+100000000','1e5'] as $invalid) {
    $reject(fn () => $mapper->fields(['item' => 'X', 'units' => $invalid], $adjust));
}
$verify($mapper->fields(['item' => 'X', 'units' => '-0.0001'], $adjust)['qty'] === '-0.0001');
$reject(fn () => $definition->normalize(['skip_invalid' => 1] + $adjust));
$reject(fn () => $definition->normalize(['filters' => ['match' => 'any', 'rules' => []]] + $adjust));
$reject(fn () => $definition->normalize(['identifier' => 'entity_id', 'identity_create' => 1] + $adjust));
$reject(fn () => $definition->normalize(['manifest_column' => 'count'] + $adjust));
echo $checks . " mapping and limit checks passed.\n";
