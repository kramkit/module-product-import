<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Advanced\Assignments;
use KramKit\ProductImport\Model\Advanced\Values;
use KramKit\ProductImport\Model\Advanced\Variants;
use KramKit\ProductImport\Model\Definition;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Mapper;
use KramKit\ProductImport\Model\Supplier\Economics;
use KramKit\ProductImport\Model\Supplier\Engine;
use KramKit\ProductImport\Model\Supplier\Policy;
use KramKit\ProductImport\Model\Transform;
use KramKit\ProductImport\Model\Transport\HttpClient;
use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use KramKit\ProductImport\Model\Transport\Provider;
use KramKit\ProductImport\Model\Workflow\Filters;

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'KramKit\\ProductImport\\')) {
        require_once __DIR__ . '/../../' . str_replace('\\', '/', substr($class, 22)) . '.php';
    }
});
$checks = 0;
$check = static function (bool $value, string $label) use (&$checks): void {
    if (!$value) {
        throw new RuntimeException($label);
    }
    ++$checks;
};
$client = new class (new NetworkPolicy()) extends HttpClient {
    public array $pages = [];
    public array $requests = [];
    public function request(string $url, array $headers, $destination, ?string $body = null, int $limit = Reader::MAX_INPUT_BYTES, bool $retry = true): void
    {
        $this->requests[] = [$url,$headers,$body];
        fwrite($destination, json_encode(array_shift($this->pages), JSON_THROW_ON_ERROR));
    }
};
$provider = new Provider($client);
$base = ['url' => 'https://supplier.example.com/data','type' => 'rest', 'since_param' => 'since'];
$client->pages = [['items' => [['sku' => 'A','offers' => [['cost' => '1.50']]]]],['items' => [['sku' => 'B']]],['items' => []]];
$file = tmpfile();
$provider->pages($base, 'feed.json', [], $file, 120);
$rows = iterator_to_array((new Reader())->stream(stream_get_meta_data($file)['uri'], ['filename' => 'feed.json']), false);
$check($rows === [['sku' => 'A', 'offers.0.cost' => '1.50'], ['sku' => 'B']], 'REST and nested array expansion');
$check(str_contains($client->requests[0][0], 'since=1970') && str_contains($client->requests[1][0], 'page=2'), 'Watermark and page');
fclose($file);
$graph = ['type' => 'graphql','query' => 'query Items { items { sku } }',
    'items_path' => 'data.items','next_path' => 'data.cursor','more_path' => 'data.hasMore'] + $base;
$client->pages = [['data' => ['items' => [['sku' => 'A']], 'cursor' => 'b','hasMore' => true]],
    ['data' => ['items' => [['sku' => 'B']], 'cursor' => 'c','hasMore' => false]]];
$file = tmpfile();
$provider->pages($graph, 'feed.json', [], $file, 0);
$check(json_decode(end($client->requests)[2], true)['variables']['after'] === 'b', 'GraphQL cursor');
foreach (
    [
    [['error' => 'forbidden']],
    [['items' => [['sku' => 'A']]], ['items' => [['sku' => 'A']]]],
    [['no_key' => 1]]
    ] as $pages
) {
    $client->pages = $pages;
    try {
        $provider->pages($base, 'feed.json', [], $file, 0);
        throw new RuntimeException('Expected an invalid response.');
    } catch (InvalidArgumentException) {
        ++$checks;
    }
}
$client->pages = [['@microsoft.graph.downloadUrl' => 'https://media.example.com/test'],['ok' => true]];
$provider->cloud(['type' => 'onedrive','file_id' => 'id','download_hosts' => ['media.example.com']], ['Authorization: Bearer test'], $file);
$check(end($client->requests)[1] === [], 'Do not forward Graph authorization');
$provider->cloud(['type' => 'dropbox','path' => '/stock.csv'], ['Authorization: Bearer test'], $file);
$check(str_contains(end($client->requests)[1][1], 'Dropbox-API-Arg'), 'Dropbox API argument');
$provider->cloud(['type' => 'google_drive','file_id' => 'file'], ['Authorization: Bearer test'], $file);
$check(str_ends_with(end($client->requests)[0], '/file?alt=media'), 'Drive media endpoint');
fclose($file);
$templates = json_decode(file_get_contents(__DIR__ . '/../../docs/examples/templates.json'), true, 32, JSON_THROW_ON_ERROR);
$check(count($templates) === 150, 'The library has exactly 150 template codes.');
$check(count(array_unique(array_column(array_column($templates, 'profile'), 'name'))) === 150, 'Template names are unique.');
$check(count(array_unique(array_column(array_column($templates, 'profile'), 'filename'))) === 150, 'Template filenames are unique.');
$samples = array_map(static function (array $entry): string {
    $row = $entry['example'];
    ksort($row, SORT_STRING);
    return json_encode($row, JSON_THROW_ON_ERROR);
}, $templates);
$check(count(array_unique($samples)) === 150, 'Template sample rows are unique.');
$mapper = new Mapper(new Transform());
$definition = new Definition();
$validation = new Policy();
$engine = new Engine($validation, new Economics($validation));
$modes = [];
foreach ($templates as $key => $example) {
    $profile = $definition->normalize($example['profile']);
    $check(preg_match('/^[a-z0-9][a-z0-9-]+$/D', $key) === 1, $key . ' uses a stable template code.');
    $check($profile['mapping'] == $example['profile']['mapping'], $key . ' keeps every mapped target field in its mode.');
    $check(!array_diff($profile['mapping'], array_keys($example['example'])), $key . ' provides each source column.');
    $check(count(array_filter($example['example'], 'is_string')) === count($example['example']), $key . ' preserves source text.');
    if ($profile['filters']) {
        $check(Filters::accepts($profile['filters'], $example['example']), $key . ' sample satisfies its filter.');
    }
    $mode = $profile['mode'];
    $modes[$mode] = true;
    $trace = $mapper->trace($example['example'], $profile);
    $check(!$trace['errors'], $key . ' ' . implode(' ', $trace['errors']));
    $proposed = $trace['proposed'];

    if ($mode === 'supplier') {
        $incremental = isset($profile['mapping']['base_version']);
        $supplier = [
            'snapshot_mode' => $incremental ? 'incremental' : 'full',
            'version_clock' => strlen($proposed['version'] ?? '') === 10 ? 'unix_seconds' : 'sequence',
            'crosswalk' => [[
                'sku' => $proposed['sku'] ?? 'SAMPLE-CATALOG-SKU',
                'supplier_sku' => $proposed['supplier_sku'] ?? '',
                'ean' => $proposed['ean'] ?? '',
            ]],
        ];
        $snapshot = $engine->snapshot([$proposed], $supplier, 0, time());
        $check(count($snapshot['offers']) === 1, $key . ' produces a supplier snapshot.');
        $check(isset($snapshot['base_version']) === $incremental, $key . ' records the appropriate predecessor.');
        continue;
    }
    $check(!empty($proposed['sku']), $key . ' maps an identifier.');
    if ($mode === 'catalog') {
        $record = Values::record($proposed);
        foreach (['category_action' => 'categories', 'website_action' => 'product_websites',
            'configurable_children_action' => 'configurable_children'] as $action => $target) {
            if (isset($record[$action])) {
                Assignments::action($record, $action);
                Assignments::targets($record, $action, Values::list($record[$target] ?? ''));
            }
        }
        if (isset($record[Variants::FIELD])) {
            $check(count((new Variants())->expand([$record])) > 1, $key . ' generates valid child records.');
        }
    }
}
$check(count($modes) === 6, 'Examples cover every import mode.');
echo "$checks provider and template checks passed.\n";
