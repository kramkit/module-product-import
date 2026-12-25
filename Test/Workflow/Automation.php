<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Runner;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('PRODUCT_IMPORT_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento store without active consumers.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$r = $om->get(ResourceConnection::class);
$db = $r->getConnection();
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$history = $om->get(History::class);
$web = (int)array_key_first($om->get(StoreManagerInterface::class)->getWebsites());
$dir = $om->get(DirectoryList::class)->getPath(DirectoryList::VAR_DIR) . '/import/kramkit_product_import';
$token = 'QA' . bin2hex(random_bytes(6));
$checks = 0;
$check = static function (bool $ok, string $reason) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
    ++$checks;
};
$create = static fn (string $name, array $data) => $profiles->save($data + [
    'name' => $name, 'website_id' => $web, 'filename' => $token . $name . '.csv','batch_size' => 1,
], true);
$put = static function (array $p, string $text) use ($dir): string {
    $path = $dir . '/' . $p['filename'];
    file_put_contents($path, $text);
    clearstatcache(true, $path);
    return $path;
};
$review = static fn (array $p) => $runner->preview($p['id'], 'test');
$commit = static function (array $p) use ($runner, $review, $check) {
    $run = $review($p);
    $check($run['status'] === 'ready', 'Preview blocked. ' . $run['message'] . implode(' ', array_column($run['rows'], 'error')));
    $result = $runner->apply($p['id'], (int)$run['id'], 'test');
    $check($result['status'] === 'completed', $result['message']);
    return (int)$result['id'];
};
$undo = static fn (int $id, array $rows) => $runner->undo($id, $rows, 'test');
$directories = [];
$db->beginTransaction();
try {
    foreach ([dirname($dir),$dir] as $folder) {
        if (!is_dir($folder)) {
            mkdir($folder, 0750);
            $directories[] = $folder;
        }
    }
    $one = $token . 'A';
    $two = $token . 'B';
    $manager = $om->get(\KramKit\ProductImport\Model\Transport\ManagedConnections::class);
    $alias = strtolower($token);
    $manager->save($alias, 0, ['type' => 'google_drive', 'auth' => 'bearer', 'file_id' => 'sample_document',
        'bearer_token' => 'test-private-token']);
    $encoded = $db->fetchOne($db->select()->from($r->getTableName('kramkit_import_connection'), 'configuration')
        ->where('alias = ?', $alias));
    $check(!str_contains($encoded, 'test-private-token') && !str_contains($encoded, 'sample_document'),
        'Connection fields were stored in clear text.');
    $connection = $om->get(\KramKit\ProductImport\Model\Transport\ConnectionConfig::class);
    $check($connection->secret($connection->get($alias), 'bearer_token') === 'test-private-token',
        'The encrypted connection could not be read through the runtime resolver.');
    $check(!str_contains(json_encode($manager->edit($alias)), 'test-private-token'), 'Secret exposed in the editor.');
    $p = $create('Initial', ['mode' => 'upsert']);
    $put($p, "sku,name,description,price,weight,status,qty\n$one,$one,First,10,1,1,4\n$two,$two,Second,12,1,1,5\n");
    $commit($p);
    $settings = ['mode' => 'stock', 'mapping' => ['sku' => 'sku', 'qty' => 'units', 'expected_qty' => 'was',
        'snapshot_at' => 'time'], 'stock_operation' => 'adjust', 'version_column' => 'operation', 'forecast' => 1];
    $p = $create('Delta', $settings);
    $header = "sku,units,was,time,operation\n";
    $now = time() - 60;
    $put($p, $header . "$one,+5.0001,4,$now,1\n");
    $run = $review($p);
    $check(($run['rows'][0]['changes']['qty']['to'] ?? '') === '9.0001', 'Invalid decimal adjustment.');
    $check(isset($run['rows'][0]['forecast']['status']), 'Missing salability forecast.');
    $id = $commit($p);
    $check($review($p)['status'] === 'blocked', 'Replay accepted.');
    $put($p, $header . "$one,-3,9.0001,$now,1\n");
    $check($review($p)['status'] === 'blocked', 'Reused operation ID.');
    $put($p, $header . "$one,-10,9.0001,$now,2\n");
    $check($review($p)['status'] === 'blocked', 'Underflow accepted.');
    $put($p, $header . "$one,-3,4,$now,2\n");
    $check($review($p)['status'] === 'blocked', 'Stale baseline accepted.');
    $put($p, $header . "$one,-3,9.0001,$now,2\n");
    $second = $commit($p);
    $undoRun = $undo($second, [1]);
    $check(($undoRun['rows'][0]['changes']['qty']['to'] ?? '') === '9.0001', 'Reversal reinterpreted an absolute value.');
    $check($runner->apply($p['id'], (int)$undoRun['id'], 'test')['status'] === 'completed', 'Reversal failed.');
    $put($p, $header . "$one,-3,9.0001,$now,2\n");
    $check($review($p)['status'] === 'blocked', 'Reversal reopened a consumed receipt.');

    $keys = ['sku','backorders','min_qty','qty_increments','enable_qty_increments','min_sale_qty','max_sale_qty'];
    $p = $create('Settings', ['mode' => 'stock', 'mapping' => array_combine($keys, $keys)]);
    $put($p, implode(',', $keys) . "\n$one,2,-5,2,1,2,20\n");
    $settingsRun = $commit($p);
    $check((int)$review($p)['unchanged'] === 1, 'Inventory configuration not persisted.');
    $undoRun = $undo($settingsRun, [1]);
    $check($undoRun['status'] === 'ready', 'Cannot preview stock configuration undo.');
    $check($runner->apply($p['id'], (int)$undoRun['id'], 'test')['status'] === 'completed', 'Cannot undo stock configuration.');
    $check((int)$review($p)['updated'] === 1, 'Product overrides were not removed.');
    $product = $om->get(\Magento\Catalog\Model\ResourceModel\Product::class);
    $firstId = (int)$product->getIdBySku($one);
    $secondId = (int)$product->getIdBySku($two);
    $timed = $create('Timed', ['mode' => 'stock', 'mapping' => ['sku' => 'sku', 'qty' => 'qty', 'snapshot_at' => 'time']]);
    $put($timed, "sku,qty,time\n$one,22,$now\n");
    $safe = $review($timed);
    $check($safe['status'] === 'ready', 'A clean stock snapshot was refused.');
    $db->insert($r->getTableName('sales_order'), ['created_at' => gmdate('Y-m-d H:i:s'), 'increment_id' => $token]);
    $order = (int)$db->lastInsertId();
    $db->insert($r->getTableName('sales_order_item'), ['order_id' => $order, 'product_id' => $firstId, 'sku' => $one]);
    $check($runner->apply($timed['id'], (int)$safe['id'], 'test')['status'] === 'blocked', 'A later order was missed.');
    $db->insert($r->getTableName('sales_shipment'), ['order_id' => $order, 'created_at' => gmdate('Y-m-d H:i:s')]);
    $shipment = (int)$db->lastInsertId();
    $db->insert($r->getTableName('sales_shipment_item'), ['parent_id' => $shipment, 'product_id' => $secondId, 'sku' => $two]);
    $put($timed, "sku,qty,time\n$two,26,$now\n");
    $check($review($timed)['status'] === 'blocked', 'A shipment after snapshot generation was missed.');
    $configOnly = $create('Threshold', ['mode' => 'stock', 'mapping' => ['sku' => 'sku', 'min_qty' => 'minimum']]);
    $sourceQuery = $db->select()->from($r->getTableName('inventory_source_item'), ['quantity','status'])
        ->where('source_code = ?', 'default')->where('sku = ?', $one);
    $beforeSource = $db->fetchRow($sourceQuery);
    $put($configOnly, "sku,minimum\n$one,10\n");
    $commit($configOnly);
    $check($db->fetchRow($sourceQuery) === $beforeSource, 'Threshold change altered MSI quantity or status.');
    $limits = $create('MaxSale', ['mode' => 'stock', 'mapping' => ['sku' => 'sku', 'min_sale_qty' => 'minimum']]);
    $put($limits, "sku,minimum\n$one,99999999\n");
    $check($review($limits)['status'] === 'blocked', 'A cart minimum above the inherited maximum was accepted.');
    $p = $create('ById', ['mode' => 'prices', 'identifier' => 'entity_id',
        'filters' => ['match' => 'all', 'rules' => [['field' => 'ready', 'op' => 'eq', 'value' => 'Y'],
            ['match' => 'any', 'rules' => [['field' => 'price', 'op' => 'lt', 'value' => '20'],
                ['field' => 'price', 'op' => 'gt', 'value' => '50']]]]]]);
    $put($p, "sku,price,ready\n$secondId,30,Y\n$firstId,11,Y\n$secondId,15,N\n");
    $run = $review($p);
    $check((int)$run['total'] === 1 && $run['rows'][0]['sku'] === $one && $run['rows'][0]['input_position'] === 2,
        'Incorrect nested filters or product ID match.');
    $commit($p);
    $managed = $create('Lifecycle', ['mode' => 'update', 'mapping' => ['sku' => 'sku', 'description' => 'copy'],
        'preserve_edits' => 1, 'manifest_column' => 'total', 'version_column' => 'version', 'max_shrink' => 60]);
    $header = "sku,copy,total,version\n";
    $put($managed, $header . "$one,First,2,1\n$two,Second,2,1\n");
    $commit($managed);
    $manual = $create('Manual', ['mode' => 'update', 'mapping' => ['sku' => 'sku', 'description' => 'description']]);
    $put($manual, "sku,description\n$one,Editor\n");
    $commit($manual);
    $put($managed, $header . "$one,Changed,2,2\n");
    $check($review($managed)['status'] === 'blocked', 'Truncated snapshot accepted.');
    $put($managed, $header . "$one,Changed,1,2\n");
    $run = $review($managed);
    $check(($run['rows'][0]['preserved'] ?? []) === ['description'], 'Manual copy not protected.');
    $check(($run['rows'][1]['changes']['status']['to'] ?? '') === '2', 'Missing product was not proposed for withdrawal.');
    $duplicate = $create('Repeated', ['mode' => 'update', 'mapping' => ['sku' => 'sku', 'qty' => 'qty', 'source_code' => 'warehouse'],
        'manifest_column' => 'total', 'version_column' => 'version']);
    $put($duplicate, "sku,qty,warehouse,total,version\n$one,1,default,2,1\n$one,2,secondary,2,1\n");
    $check(str_contains($review($duplicate)['rows'][1]['error'], 'Duplicate SKU'), 'Repeated SKU in lifecycle delivery.');
    $withdrawn = $commit($managed);
    $check((int)$product->getAttributeRawValue($secondId, 'status', 0) === 2, 'Product still enabled.');
    $reverse = $undo($withdrawn, [2]);
    $check($reverse['status'] === 'ready' && $runner->apply($managed['id'], (int)$reverse['id'], 'test')['status'] === 'completed',
        'Withdrawal reversal failed.');
    $put($managed, $header . "$one,Changed,1,3\n");
    $check(($review($managed)['rows'][1]['changes']['status']['to'] ?? '') === '2', 'Reversal broke lifecycle tracking.');
    $commit($managed);
    $put($managed, $header . "$one,Changed,2,4\n$two,Returned,2,4\n");
    $commit($managed);
    $check((int)$product->getAttributeRawValue($secondId, 'status', 0) === 1, 'Returning product still disabled.');
    $check($product->getAttributeRawValue($firstId, 'description', 0) === 'Editor', 'Manual copy was replaced.');

    $websiteCode = strtolower($token);
    $db->insert($r->getTableName('store_website'), ['code' => $websiteCode, 'name' => $websiteCode]);
    $otherWebsite = (int)$db->lastInsertId();
    $db->insert($r->getTableName('store_group'), ['website_id' => $otherWebsite, 'name' => $websiteCode,
        'root_category_id' => 2, 'code' => $websiteCode]);
    $groupId = (int)$db->lastInsertId();
    $db->insert($r->getTableName('store'), ['code' => $websiteCode, 'name' => $websiteCode, 'website_id' => $otherWebsite,
        'group_id' => $groupId, 'is_active' => 1]);
    $otherStore = (int)$db->lastInsertId();
    $db->update($r->getTableName('store_group'), ['default_store_id' => $otherStore], ['group_id = ?' => $groupId]);
    $db->update($r->getTableName('store_website'), ['default_group_id' => $groupId], ['website_id = ?' => $otherWebsite]);
    $db->insert($r->getTableName('inventory_stock_sales_channel'), [
        'type' => 'website', 'code' => $websiteCode,
        'stock_id' => $om->get(\Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface::class)->getId(),
    ]);
    $om->get(StoreManagerInterface::class)->reinitStores();
    $site = $create('Websites', ['mode' => 'catalog']);
    $siteHeader = "sku,product_websites,website_action\n";
    $put($site, $siteHeader . "$one,$websiteCode,append\n");
    $siteRun = $commit($site);
    $undoSite = $undo($siteRun, [1]);
    $check($undoSite['status'] === 'ready', 'Website reversal missing. ' . $undoSite['message']);
    $restoredSite = $runner->apply($site['id'], (int)$undoSite['id'], 'test');
    $check($restoredSite['status'] === 'completed' && (int)$review($site)['updated'] === 1, 'Website reversal failed.');
    $siteRun = $commit($site);
    $check((int)$review($site)['unchanged'] === 1, 'Website append was not idempotent.');
    $put($site, $siteHeader . "$one,$websiteCode,unassign\n");
    $commit($site);
    $check((int)$review($site)['unchanged'] === 1, 'Website unassignment was not idempotent.');
    $check($undo($siteRun, [1])['status'] === 'blocked', 'Conflicting website rollback was permitted.');
    $baseCode = $om->get(StoreManagerInterface::class)->getWebsite($web)->getCode();
    $put($site, $siteHeader . "$one,$baseCode,unassign\n");
    $check($review($site)['status'] === 'blocked', 'Unassignment of the last website was permitted.');
    $a = 'a_' . strtolower($token);
    $b = 'b_' . strtolower($token);
    $definitions = json_encode([['code' => $a, 'label' => 'Brand Ref'], ['code' => $b, 'label' => 'Factory Ref']], JSON_THROW_ON_ERROR);
    $p = $create('Keys', ['mode' => 'catalog']);
    $put($p, "sku,attribute_definitions,$a,$b\n$one,\"" . str_replace('"', '""', $definitions) . "\",Alpha,100\n");
    $commit($p);
    $keyed = $create('Keyed', ['mode' => 'catalog', 'identifier' => $a . '+' . $b, 'identity_create' => true]);
    $third = $token . 'C';
    $header = "sku,name,price,weight,$a,$b\n";
    $put($keyed, $header . "alternate,Existing $token,15,1,Alpha,100\n$third,New $token,18,1,Beta,100\n");
    $result = $review($keyed);
    $check(array_column($result['rows'], 'sku') === [$one, $third], 'Incorrect composite match. ' . $result['message']);
    $commit($keyed);
    $check((int)$review($keyed)['unchanged'] === 2, 'A second delivery attempted to recreate a matched product.');
    $put($keyed, $header . "$one,,15,1,Beta,100\n");
    $check($review($keyed)['status'] === 'blocked', 'Conflicting known SKU was accepted.');
    $matchOnly = $create('MatchOnly', ['mode' => 'catalog', 'identifier' => $a . '+' . $b]);
    $put($matchOnly, $header . "$one,,15,1,Beta,100\n");
    $check($review($matchOnly)['status'] === 'blocked', 'Ambiguous update-only identity was accepted.');
    $put($keyed, $header . strtolower($one) . ",,15,1,Beta,100\n");
    $check($review($keyed)['status'] === 'blocked', 'A SKU case variant bypassed the identity conflict check.');
    $put($keyed, $header . "new-a,One,15,1,Missing,123\nnew-b,Two,18,1,Missing,123\n");
    $check($review($keyed)['status'] === 'blocked', 'Two new SKUs claimed one identity.');
    $patchProfile = $create('Repairs', ['mode' => 'prices', 'skip_invalid' => 1, 'version_column' => 'operation']);
    $input = "sku,price,operation\n$one,11,1\n$two,invalid,1\n";
    $path = $put($patchProfile, $input);
    $failed = $commit($patchProfile);
    foreach ([['_row' => '1', 'price' => '22'], ['_row' => '2', 'sku' => $one], ['_row' => '2', 'operation' => '2']] as $bad) {
        try {
            $runner->repair($failed, 'test', [$bad]);
            throw new RuntimeException('Unsafe correction accepted.');
        } catch (InvalidArgumentException) {
            $check(true, 'Unsafe correction rejected.');
        }
    }
    $corrections = (new \KramKit\ProductImport\Model\Feed\Reader())->read("_row,price\n2,13\n", 'csv');
    $repaired = $runner->repair($failed, 'test', $corrections);
    $check($repaired['status'] === 'ready', 'Patch refused. ' . $repaired['message']);
    $applied = $runner->apply($patchProfile['id'], (int)$repaired['id'], 'test');
    $check($applied['status'] === 'completed' && (int)$applied['applied'] === 1 && $applied['rows'][1]['applied'],
        'The repair touched the wrong rows.');
    $check(file_get_contents($path) === $input, 'The stored supplier file changed.');
    $trace = $om->get(\KramKit\ProductImport\Model\Studio\Evidence::class)->explain((int)$applied['id'], 2);
    $check($trace['corrected'] && $trace['trace']['proposed']['price'] === '13', 'The repair was missing from the evidence.');

    $p = $create('Groups', ['mode' => 'catalog','group_related' => 1]);
    $store = $om->get(StoreManagerInterface::class)->getDefaultStoreView()->getCode();
    $put($p, "sku,store_view_code,description\n$one,admin,One\n$two,admin,Two\n$one,$store,Localized\n");
    $run = $review($p);
    $check(array_column($run['rows'], 'input_position') === [1,3,2], 'Catalog family split or lost original record numbers.');
    $commit($p);
    $put($p, "sku,store_view_code,clear_fields\n$one,$store,description\n");
    $p = $profiles->save(['max_shrink' => 100] + $p, true);
    $clear = $commit($p);
    $check($undo($clear, [1])['status'] === 'ready', 'Store attribute clear lacks reversal.');
} finally {
    while ($db->getTransactionLevel()) {
        $db->rollBack();
    }
    foreach (glob($dir . '/' . $token . '*.csv') as $path) {
        unlink($path);
    }
    foreach (array_reverse($directories) as $folder) {
        rmdir($folder);
    }
}
echo $checks . " automation acceptance checks passed.\n";
