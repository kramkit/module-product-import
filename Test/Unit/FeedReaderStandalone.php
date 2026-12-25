<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Feed\TextInput;

spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\ProductImport\\';
    if (str_starts_with($class, $prefix)) {
        require_once __DIR__ . '/../../' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

$reader = new Reader();
$checks = 0;
$equal = static function (mixed $actual, mixed $expected, string $case) use (&$checks): void {
    $checks++;
    if ($actual !== $expected) {
        throw new RuntimeException('Failed: ' . $case . '\n' . var_export($actual, true));
    }
};
$invalid = static function (string $contents, string $format, string $delimiter = ',') use ($reader, &$checks): void {
    $checks++;
    try {
        $reader->read($contents, $format, $delimiter);
    } catch (InvalidArgumentException $exception) {
        if (str_contains($exception->getMessage(), 'PRIVATE_INPUT')) {
            throw new RuntimeException('Error disclosed source contents.');
        }
        return;
    }
    throw new RuntimeException('Expected an invalid ' . $format . ' feed.');
};

$examples = __DIR__ . '/../../docs/examples/products.';
$expected = [
    ['sku' => 'DEMO-001', 'name' => 'Canvas Tote', 'price' => '19.95', 'weight' => '0.35', 'qty' => '24', 'source_code' => 'default'],
    ['sku' => 'DEMO-002', 'name' => 'Travel Mug', 'price' => '12.50', 'weight' => '0.42', 'qty' => '18', 'source_code' => 'default'],
];
foreach (['csv', 'json', 'xml'] as $format) {
    $equal($reader->read(file_get_contents($examples . $format), $format), $expected, $format . ' example');
    $invalid("\xFF", $format);
}
foreach ([',', ';', "\t", '|'] as $delimiter) {
    $csv = "\xEF\xBB\xBFsku" . $delimiter . "name\r\n001" . $delimiter
        . '"A' . $delimiter . "B\r\nC" . '""D"' . "\r\n\r\n";
    $equal($reader->read($csv, 'csv', $delimiter), [['sku' => '001', 'name' => "A" . $delimiter . "B\r\nC\"D"]], 'quoted CSV');
}
$prefix = "sku,name\n" . str_repeat('0,' . str_repeat('x', 8192) . "\n", 7);
$padding = str_repeat('x', TextInput::CHUNK_BYTES - strlen($prefix) - strlen("1,\r"));
$equal(
    array_slice($reader->read($prefix . "1,$padding\r\n\r2,\"Café\nΩ\"\r3,last\n4,tail", 'csv'), 7),
    [
        ['sku' => '1', 'name' => $padding],
        ['sku' => '2', 'name' => "Café\nΩ"],
        ['sku' => '3', 'name' => 'last'],
        ['sku' => '4', 'name' => 'tail'],
    ],
    'CSV CRLF split across input chunks with blank, quoted and unterminated rows'
);
$namesAtLimit = array_map(static fn (int $number): string => 'field' . $number, range(1, Reader::MAX_FIELDS));
$valuesAtLimit = array_fill(0, Reader::MAX_FIELDS, '');
$valuesAtLimit[0] = str_repeat('x', Reader::MAX_FIELD_BYTES);
$equal(
    $reader->read(implode(',', $namesAtLimit) . "\n" . implode(',', $valuesAtLimit) . "\n", 'csv'),
    [array_combine($namesAtLimit, $valuesAtLimit)],
    'CSV row at field count and field size limits'
);
$invalid("sku,name\n1,null\0byte\n", 'csv');
$equal(
    $reader->read('[{"sku":"000123","price":12.50,"active":true,"empty":null,"name":"Caf\\u00e9"}]', 'json'),
    [['sku' => '000123', 'price' => '12.50', 'active' => 'true', 'empty' => '', 'name' => 'Café']],
    'JSON scalar spelling'
);
$equal(
    $reader->read('<products><product><sku>001</sku><name><![CDATA[A & B]]></name></product></products>', 'xml'),
    [['sku' => '001', 'name' => 'A & B']],
    'XML text'
);
$equal($reader->read('[]', 'json'), [], 'empty JSON');
$equal($reader->read('<products/>', 'xml'), [], 'empty XML');

foreach (
    [
    '', "sku,sku\n1,2", "sku,\n1,2", "sku,name\n1", "sku\n1,2",
    "sku\nPRIVAT E\"INPUT", "sku\n\"PRIVATE_INPUT", "sku\n\"a\"x", "sku\n\"\"a",
    ] as $contents
) {
    $invalid($contents, 'csv');
}
$invalid("sku\n1", 'csv', ':');
foreach (
    [
    '{}', '[1]', '[{}]', '[{"sku":"a","sku":"b"}]', '[{"sku":"a","s\\u006bu":"b"}]',
    '[{"sku":[]}]', '[{"sku":{}}]', '[{"sku":1,}]', '[{"sku":01}]', '[{"sku":truefalse}]',
    '[{"sku":"PRIVATE_INPUT}]', '[{"sku":"\\uD800"}]', '[] trailing', '[{"":1}]',
    ] as $contents
) {
    $invalid($contents, 'json');
}
foreach (
    [
    '<!DOCTYPE products [<!ENTITY x SYSTEM "file:///etc/passwd">]><products><product><sku>&x;</sku></product></products>',
    '<products><product><sku><nested/></sku></product></products>',
    '<products><product><sku>a</sku><sku>b</sku></product></products>',
    '<products><product/></products>', '<products><other/></products>',
    '<products><product><sku x="1">a</sku></product></products>',
    '<products xmlns="urn:example"/>', '<products><product><sku>PRIVATE_INPUT',
    '<?xml version="1.0" encoding="ISO-8859-1"?><products/>',
    ] as $contents
) {
    $invalid($contents, 'xml');
}
$invalid('anything', 'unsupported');
$invalid(str_repeat('x', Reader::MAX_BYTES + 1), 'csv');
$invalid("sku\n" . str_repeat('x', Reader::MAX_FIELD_BYTES + 1), 'csv');
$invalid('[{"sku":"' . str_repeat('x', Reader::MAX_FIELD_BYTES + 1) . '"}]', 'json');
$invalid('<products><product><sku>' . str_repeat('x', Reader::MAX_FIELD_BYTES + 1) . '</sku></product></products>', 'xml');
$names = array_map(static fn (int $number): string => 'field' . $number, range(1, Reader::MAX_FIELDS + 1));
$invalid(implode(',', $names), 'csv');
$invalid(json_encode([array_fill_keys($names, 'x')], JSON_THROW_ON_ERROR), 'json');
$xmlFields = implode('', array_map(static fn (string $name): string => "<$name>x</$name>", $names));
$invalid("<products><product>$xmlFields</product></products>", 'xml');
$equal(count($reader->read("sku\n" . str_repeat("x\n", Reader::MAX_RECORDS), 'csv')), Reader::MAX_RECORDS, 'CSV record limit');
$invalid("sku\n" . str_repeat("x\n", Reader::MAX_RECORDS + 1), 'csv');
$invalid('[' . implode(',', array_fill(0, Reader::MAX_RECORDS + 1, '{"sku":"x"}')) . ']', 'json');
$invalid('<products>' . str_repeat('<product><sku>x</sku></product>', Reader::MAX_RECORDS + 1) . '</products>', 'xml');
echo "Feed reader checks passed: $checks\n";
