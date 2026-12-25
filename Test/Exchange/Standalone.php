<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Exchange\Connector;
use KramKit\ProductImport\Model\Exchange\ConnectorPull;
use KramKit\ProductImport\Model\Exchange\Migration;
use KramKit\ProductImport\Model\Exchange\Normalizer;
use KramKit\ProductImport\Model\Exchange\XmlProjection;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Transport\ConnectionConfig;
use KramKit\ProductImport\Model\Transport\HttpClient;
use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use KramKit\ProductImport\Model\Transport\Refresh;

spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\ProductImport\\';
    if (str_starts_with($class, $prefix)) {
        require_once __DIR__ . '/../../' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

$checks = 0;
$check = static function (bool $condition, string $reason) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($reason);
    }
    ++$checks;
};
$reject = static function (callable $action, string $expected) use ($check): void {
    try {
        $action();
    } catch (InvalidArgumentException $error) {
        $check(str_contains($error->getMessage(), $expected), 'Unexpected validation response: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected a rejected exchange delivery.');
};
$normalizer = new Normalizer(new Migration(), new XmlProjection(), new Connector());
$convert = static function (string $format, string $input, array $options = []) use ($normalizer): array {
    $source = LocalFile::temporary();
    $out = LocalFile::temporary();
    try {
        LocalFile::write($source, $input);
        fflush($source);
        rewind($source);
        $count = $normalizer->convert($format, $source, $options, $out);
        rewind($out);
        $rows = json_decode(stream_get_contents($out), true, 32, JSON_THROW_ON_ERROR);
        if (count($rows) !== $count) {
            throw new RuntimeException('Canonical delivery record count mismatch.');
        }
        return $rows;
    } finally {
        fclose($source);
        fclose($out);
    }
};

$shopify = "Handle,Title,Variant SKU,Variant Price,Variant Grams,Option1 Name,Option1 Value\nlamp,Éclairage,LAMP-B,20,500,Color,Blue\nlamp,,LAMP-R,21,750,,Red\nlamp,,,,,,\n";
$rows = $convert('shopify', $shopify, ['attribute_map' => ['Color' => 'color']]);
$check(count($rows) === 3 && $rows[0]['product_type'] === 'configurable' && $rows[0]['name'] === 'Éclairage'
    && $rows[1]['parent_sku'] === 'shopify-lamp' && $rows[1]['color'] === 'Blue' && $rows[2]['weight'] === '0.75', 'Shopify variants');
$reject(fn () => $convert('shopify', $shopify), 'Map each variation axis');
$woocommerce = "ID,Type,SKU,Name,Parent,Regular price,Weight (kg),Attribute 1 name,Attribute 1 value(s)\n90,variable,HAT,Hat,,,,Color,\"Blue,Red\"\n91,variation,HAT-B,,id:90,12,1,Color,Blue\n92,variation,HAT-R,,HAT,13,2,Color,Red";
$rows = $convert('woocommerce', $woocommerce, ['attribute_map' => ['Color' => 'color']]);
$check(count($rows) === 3 && $rows[0]['configurable_attributes'] === 'color' && $rows[1]['parent_sku'] === 'HAT'
    && $rows[2]['name'] === 'Hat Red', 'WooCommerce ID and SKU parent references');
$magento = "sku,_type,_attribute_set,name,price,weight,color,_super_products_sku,_super_attribute_code\nCHILD,simple,Default,Child,5,1,Blue,,\nPARENT,configurable,Default,Parent,,,,,\n,,,,,,,CHILD,color";
$rows = $convert('magento1', $magento);
$check($rows[1]['configurable_children'] === 'CHILD' && $rows[1]['configurable_attributes'] === 'color', 'Magento 1 continuation');
$rows = $convert('magmi', "sku,type,name,price,weight,simples_skus,configurable_attributes,color\nC,simple,Child,10,1,,,Blue\nP,configurable,Parent,,,C,color,", ['attribute_map' => ['color' => 'color']]);
$check($rows[0]['color'] === 'Blue' && $rows[1]['configurable_children'] === 'C', 'Magmi field mappings');
$xml = '<x:catalog xmlns:x="urn:sample"><x:item id="A"><x:name>Café</x:name><x:prices><x:price currency="EUR">5</x:price><x:price currency="USD">6</x:price></x:prices><x:tag>one</x:tag><x:tag>two</x:tag></x:item></x:catalog>';
$selectors = ['record_path' => 'x:catalog.x:item', 'fields' => [
    'sku' => '@id', 'name' => 'x:name', 'price' => 'x:prices.x:price[@currency=USD]',
    'tags' => ['path' => 'x:tag', 'join' => '|'],
]];
$check($convert('xml', $xml, $selectors) === [['sku' => 'A', 'name' => 'Café', 'price' => '6', 'tags' => 'one|two']], 'Nested XML selectors');
$badSelectors = $selectors;
$badSelectors['fields']['tags'] = 'x:tag';
$reject(fn () => $convert('xml', $xml, $badSelectors), 'matched several values');
$reject(fn () => $convert('xml', '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///unavailable">]>' . $xml, $selectors), 'prohibited');
$reject(fn () => $convert('xml', $xml . 'trailing', $selectors), 'Invalid supplier XML');

$cases = [
    'odoo' => [[['default_code' => 'ERP', 'name' => 'Café', 'list_price' => 3, 'qty_available' => 12]], []],
    'dynamics' => [['value' => [['number' => 'ERP', 'displayName' => 'Café', 'unitPrice' => 3, 'inventory' => 12]]], []],
    'pimcore' => [['data' => ['getProductListing' => ['edges' => [['node' => ['sku' => 'ERP', 'name' => 'Café', 'price' => 3, 'qty' => 12]]]]]], []],
    'akeneo' => [['_embedded' => ['items' => [['identifier' => 'ERP', 'values' => [
        'name' => [['locale' => 'fr_FR', 'scope' => null, 'data' => 'Café'], ['locale' => 'en_US', 'scope' => null, 'data' => 'Coffee']],
        'price' => [['locale' => null, 'scope' => 'ecommerce', 'data' => [['amount' => '3', 'currency' => 'EUR']]]],
        'qty' => [['locale' => null, 'scope' => null, 'data' => 12]],
    ]]]]], ['locale' => 'fr_FR', 'scope' => 'ecommerce', 'currency' => 'EUR']],
];
foreach ($cases as $format => [$input, $options]) {
    $json = json_encode($input, JSON_THROW_ON_ERROR);
    $check($convert($format, $json, $options) === [['sku' => 'ERP', 'name' => 'Café', 'price' => '3']], $format . ' safe connector fields');
    $rows = $convert($format, $json, ['inventory' => true] + $options);
    $check($rows[0]['qty'] === '12', $format . ' explicit inventory');
}
$reject(fn () => $convert('pimcore', '{"data":{},"errors":[{"message":"sensitive provider error"}]}'), 'partial response');
$reject(fn () => $convert('odoo', '[{"default_code":"SKU"},{"default_code":"sku"}]'), 'unique SKU');

$pullConfig = new class extends ConnectionConfig {
    public array $settings;
    public function __construct() {}
    public function get(string $alias): array { return $this->settings; }
    public function secret(array $settings, string $name, bool $required = true): ?string { return 'fixture-token'; }
};
$http = new class extends HttpClient {
    public array $requests = [];
    public array $responses = [];
    public function __construct() {}
    public function request(string $url, array $headers, $destination, ?string $body = null, int $limit = 536870912, bool $retry = true): void
    {
        $data = null;
        if ($body !== null && in_array('Content-Type: application/x-www-form-urlencoded', $headers, true)) {
            parse_str($body, $data);
        } elseif ($body !== null) {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        }
        $this->requests[] = [$url, $headers, $data];
        if (!$this->responses) {
            throw new RuntimeException('An unexpected remote request was attempted.');
        }
        LocalFile::write($destination, json_encode(array_shift($this->responses), JSON_THROW_ON_ERROR));
    }
};
$refresh = new class extends Refresh { public function __construct() {} };
$pull = new ConnectorPull($pullConfig, $http, new NetworkPolicy(), $refresh, new Connector());
$base = ['type' => 'exchange', 'read_only' => true, 'profile_id' => 5, 'page_size' => 1, 'max_pages' => 3];
$pullConfig->settings = $base + ['connector' => 'odoo', 'url' => 'https://merchant.example.com/json/2/product.product/search_read', 'database' => 'catalog'];
$http->responses = [[['default_code' => 'A']], [['default_code' => 'B']], []];
$check(array_column(iterator_to_array($pull->rows('sample', 5, [])), 'sku') === ['A', 'B'], 'Odoo completes offset pagination');
$check($http->requests[1][2]['offset'] === 1 && in_array('X-Odoo-Database: catalog', $http->requests[0][1], true), 'Odoo stable pagination request');
$reject(fn () => iterator_to_array($pull->rows('sample', 9, [])), 'for this import profile');

$pullConfig->settings = $base + ['connector' => 'dynamics', 'url' => 'https://merchant.example.com/items'];
$http->responses = [
    ['value' => [['number' => 'A']], '@odata.nextLink' => 'https://merchant.example.com/items?cursor=secret'],
    ['value' => [['number' => 'B']]],
];
$check(array_column(iterator_to_array($pull->rows('sample', 5, [])), 'sku') === ['A', 'B'], 'Dynamics same-endpoint continuation');
$http->responses = [['value' => [['number' => 'A']], '@odata.nextLink' => 'https://foreign.example.com/items?cursor=secret']];
$reject(fn () => iterator_to_array($pull->rows('sample', 5, [])), 'invalid or repeated continuation');
$pullConfig->settings = $base + ['connector' => 'akeneo', 'url' => 'https://merchant.example.com/api/rest/v1/products'];
$http->responses = [['_embedded' => ['items' => [['identifier' => 'A']]], '_links' => ['next' => ['href' => 'https://merchant.example.com/api/rest/v1/products?search_after=A']]],
    ['_embedded' => ['items' => [['identifier' => 'B']]]]];
$check(array_column(iterator_to_array($pull->rows('sample', 5, [])), 'sku') === ['A', 'B'], 'Akeneo same-endpoint continuation');
$pullConfig->settings = $base + ['connector' => 'pimcore', 'url' => 'https://merchant.example.com/graphql/catalog',
    'query' => 'query Page($first: Int, $after: Int) { getProductListing(first: $first, after: $after) { totalCount edges { node { sku } } } }'];
$http->responses = [
    ['data' => ['getProductListing' => ['totalCount' => 2, 'edges' => [['node' => ['sku' => 'A']]]]]],
    ['data' => ['getProductListing' => ['totalCount' => 2, 'edges' => [['node' => ['sku' => 'B']]]]]],
];
$check(array_column(iterator_to_array($pull->rows('sample', 5, [])), 'sku') === ['A', 'B'], 'Pimcore total-count pagination');
$check(str_ends_with(end($http->requests)[0], '?apikey=fixture-token') && count(end($http->requests)[1]) === 2,
    'Pimcore sends the native API key without a bearer header');
$pullConfig->settings = $base + ['connector' => 'dynamics', 'url' => 'https://merchant.example.com/items',
    'token_grant' => 'client_credentials', 'token_url' => 'https://auth.example.com/token', 'client_id' => 'test-app'];
$http->responses = [['access_token' => 'fixture-access'], ['value' => [['number' => 'A']]]];
$check(array_column(iterator_to_array($pull->rows('sample', 5, [])), 'sku') === ['A'], 'Business Central app authentication');
$check($http->requests[count($http->requests) - 2][2]['scope'] === 'https://api.businesscentral.dynamics.com/.default'
    && in_array('Authorization: Bearer fixture-access', end($http->requests)[1], true), 'OAuth application scope and access token');

$routes = simplexml_load_file(__DIR__ . '/../../etc/webapi.xml');
$exchange = $routes->xpath('/routes/route[starts-with(@url,"/V1/kramkit/exchange/")]');
$check(count($exchange) === 13, 'Exchange REST route count');
foreach ($exchange as $route) {
    $check((string) $route['secure'] === 'true' && str_starts_with((string) $route->resources->resource['ref'], 'KramKit_ProductImport::exchange_'),
        'Every exchange route requires HTTPS and an explicit ACL resource');
}
echo 'Passed ' . $checks . " exchange checks.\n";
