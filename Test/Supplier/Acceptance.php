<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Mutex;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Runner;
use KramKit\ProductImport\Model\Supplier\EligibleOffers;
use KramKit\ProductImport\Model\Supplier\Hub;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\Data\SourceInterfaceFactory;
use Magento\InventoryApi\Api\Data\StockInterfaceFactory;
use Magento\InventoryApi\Api\Data\StockSourceLinkInterfaceFactory;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Magento\InventoryApi\Api\StockRepositoryInterface;
use Magento\InventoryApi\Api\StockSourceLinksSaveInterface;
use Magento\InventoryIndexer\Indexer\Stock\Strategy\Sync;
use Magento\InventoryIndexer\Model\StockIndexTableNameResolverInterface;
use Magento\InventoryReservationsApi\Model\AppendReservationsInterface;
use Magento\InventoryReservationsApi\Model\ReservationBuilderInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterfaceFactory;
use Magento\InventorySalesApi\Api\GetStockBySalesChannelInterface;
use Magento\InventorySalesApi\Model\ReplaceSalesChannelsForStockInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;

if (PHP_SAPI !== 'cli' || getenv('PRODUCT_IMPORT_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use an idle disposable Magento installation with workers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$websites = $om->get(StoreManagerInterface::class)->getWebsites();
$website = reset($websites);
if (!$website || $db->getTransactionLevel()) {
    throw new RuntimeException('Use an idle disposable Magento installation with a storefront website.');
}
$websiteId = (int) $website->getId();
$stockId = (int) $om->get(StockResolverInterface::class)->execute('website', $website->getCode())->getStockId();
if ($stockId !== 1) {
    throw new RuntimeException('Use a disposable storefront website assigned to the default stock.');
}
$policyTable = $resource->getTableName('kramkit_import_supplier_policy');
if ($db->fetchOne($db->select()->from($policyTable, 'id')->where('source_code = ?', 'default'))) {
    throw new RuntimeException('Use a disposable installation whose default source has no sourcing policy.');
}

$hub = $om->get(Hub::class);
$mutex = $om->get(Mutex::class);
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$products = $om->get(ProductRepositoryInterface::class);
$inbox = $om->get(DirectoryList::class)->getPath(DirectoryList::VAR_DIR) . '/import/kramkit_product_import';
$sku = 'SUP-' . bin2hex(random_bytes(6));
$files = $directories = [];
$checks = 0;
$policyId = 0;
$check = static function (bool $result, string $message) use (&$checks): void {
    if (!$result) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$write = static function (array $profile, string $content) use (&$files, $inbox): void {
    $path = $inbox . '/' . $profile['filename'];
    if (!isset($files[$path]) && (file_exists($path) || is_link($path))) {
        throw new RuntimeException('Fixture filename collision.');
    }
    $files[$path] = true;
    if (file_put_contents($path, $content) === false) {
        throw new RuntimeException('Could not write the fixture file.');
    }
};
$preview = static fn (array $profile): array => $runner->preview($profile['id'], 'test');
$apply = static fn (array $profile, array $run): array => $runner->apply($profile['id'], (int) $run['id'], 'test');
$run = static function (array $profile) use ($preview, $apply, $check): array {
    $plan = $preview($profile);
    $check($plan['status'] === 'ready', 'Supplier preview failed. ' . $plan['message'] . implode(' ', array_column($plan['rows'], 'error')));
    $applied = $apply($profile, $plan);
    $check($applied['status'] === 'completed', 'Supplier apply failed. ' . $applied['message']);
    return $applied;
};
$stock = static function () use ($om, $sku): array {
    foreach ($om->get(GetSourceItemsBySkuInterface::class)->execute($sku) as $item) {
        if ($item->getSourceCode() === 'default') {
            return [$item->getQuantity(), $item->getStatus()];
        }
    }
    return [];
};
$price = static fn (): float => (float) $products->get($sku, false, 0, true)->getPrice();
$reserve = static function (float $quantity) use ($om, $stockId, $sku): void {
    $reservation = $om->get(ReservationBuilderInterface::class)->setStockId($stockId)->setSku($sku)
        ->setQuantity($quantity)->setMetadata('{"event_type":"order_placed","object_type":"order","object_id":"supplier-fixture"}')->build();
    $om->get(AppendReservationsInterface::class)->execute([$reservation]);
};

$db->beginTransaction();
try {
    foreach ([dirname($inbox), $inbox] as $directory) {
        if (!is_dir($directory)) {
            mkdir($directory, 0750);
            $directories[] = $directory;
        }
    }
    $catalog = $profiles->save([
        'name' => $sku . ' catalog', 'filename' => $sku . '-catalog.csv', 'mode' => 'upsert', 'website_id' => $websiteId,
    ], true);
    $write($catalog, "sku,name,price,weight,qty,status\n$sku,Café Fixture $sku,20,1,12,1\n");
    $run($catalog);
    $check($stock() === [12.0, 1], 'Wrong fixture source quantity.');
    $reserve(-2.5);
    $policy = [
        'name' => $sku, 'website_id' => $websiteId, 'source_code' => 'default', 'quantity_mode' => 'sum_distinct_pools',
        'minimum_margin_percent' => '20', 'markup_percent' => '15', 'rounding_increment' => '0.05',
        'suppliers' => [
            ['code' => 'alpha', 'pool' => 'shared', 'buffer' => '2', 'crosswalk' => [['supplier_sku' => 'A1', 'sku' => $sku]]],
            ['code' => 'bravo', 'pool' => 'shared', 'buffer' => '1', 'crosswalk' => [['supplier_sku' => 'B1', 'sku' => $sku]]],
            ['code' => 'charlie', 'crosswalk' => [['supplier_sku' => 'C1', 'sku' => $sku]]],
        ],
    ];
    $policy = $mutex->exclusive(fn () => $hub->save($policy));
    $policyId = $policy['id'];
    $feeds = [];
    $details = ['alpha' => ['A1', '8', '12', '3'], 'bravo' => ['B1', '8.5', '10', '2'], 'charlie' => ['C1', '9.02', '3.5', '1']];
    foreach ($details as $code => $offer) {
        $feeds[$code] = $profiles->save([
            'name' => $sku . ' ' . $code, 'filename' => $sku . '-' . $code . '.csv', 'mode' => 'supplier',
            'website_id' => $websiteId, 'default_source' => 'default', 'policy_id' => $policyId, 'supplier' => $code,
            'mapping' => array_combine(
                ['supplier_sku', 'cost', 'qty', 'lead_days', 'version'],
                ['supplier_sku', 'cost', 'qty', 'lead_days', 'version']
            ),
        ], true);
        $write($feeds[$code], "supplier_sku,cost,qty,lead_days,version\n" . implode(',', $offer) . ",1\n");
    }

    $alpha = $preview($feeds['alpha']);
    $check($alpha['status'] === 'ready', 'Supplier dry run was blocked. ' . $alpha['message']);
    $check($stock() === [12.0, 1] && $price() === 20.0, 'Supplier preview wrote catalog values.');
    $statuses = array_column(array_filter($hub->overview(), static fn (array $row): bool => $row['policy_id'] === $policyId), 'status', 'supplier');
    $check($statuses['alpha'] === 'never_received', 'Supplier preview persisted a snapshot.');
    $forecast = $hub->forecast($sku, 'default', 10.0, $websiteId);
    $check($forecast['source_linked'] && $forecast['reserved_qty'] === -2.5, 'Live MSI reservations or linkage are missing.');
    $check($forecast['projected_physical_qty'] === 10.0 && $forecast['projected_salable_qty'] === max(0.0, 7.5 - $forecast['out_of_stock_threshold']), 'Forecast double-counted source quantity or reservations.');
    $first = $apply($feeds['alpha'], $alpha);
    $check($first['status'] === 'completed' && $stock() === [10.0, 1] && $price() === 10.0, 'First supplier was not applied. ' . $first['message']);

    $bravo = $preview($feeds['bravo']);
    $check($bravo['status'] === 'ready', 'Shared-pool preview was blocked. ' . $bravo['message']);
    $reserve(-1.0);
    $stale = $apply($feeds['bravo'], $bravo);
    $check($stale['status'] === 'stale' && $stock() === [10.0, 1], 'A changed reservation did not invalidate preview approval.');
    $run($feeds['bravo']);
    $check($stock() === [9.0, 1] && $price() === 10.0, 'Shared physical stock was counted more than once.');
    $run($feeds['charlie']);
    $check($stock() === [12.5, 1] && $price() === 11.3, 'Independent pool stock or margin did not apply.');
    $statuses = array_column(array_filter($hub->overview(), static fn (array $row): bool => $row['policy_id'] === $policyId), 'status', 'supplier');
    $check($statuses === ['alpha' => 'fresh', 'bravo' => 'fresh', 'charlie' => 'fresh'], 'Committed snapshots did not appear in the freshness view.');

    $policy['suppliers'][0]['outage_until'] = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    $policy['suppliers'][1]['enabled'] = false;
    $policy['suppliers'][2]['enabled'] = false;
    $policy = $mutex->exclusive(fn () => $hub->save($policy));
    $outageReview = $hub->reevaluate($policyId);
    $check($outageReview['changed'] === 1 && $outageReview['event_id'] > 0, 'Independent outage review did not audit its reduction.');
    $check($stock() === [0.0, 0] && $price() === 11.3, 'A policy outage did not withdraw stock and preserve price.');
    $statuses = array_column(array_filter($hub->overview(), static fn (array $row): bool => $row['policy_id'] === $policyId), 'status', 'supplier');
    $check($statuses === ['alpha' => 'outage', 'bravo' => 'disabled', 'charlie' => 'disabled'], 'Outage and disabled metrics are incorrect.');

    $write($feeds['alpha'], "supplier_sku,cost,qty,lead_days,version\nA1,7,12,3,1\n");
    $check($preview($feeds['alpha'])['status'] === 'blocked', 'Changed data reused an accepted snapshot version.');

    $policy['region'] = 'US';
    $policy['suppliers'][0]['outage_until'] = '';
    $policy['suppliers'][0]['max_age_minutes'] = 1;
    $policy['suppliers'][0]['buffer'] = '0';
    $policy['suppliers'][1]['enabled'] = true;
    $policy['suppliers'][1]['regions'] = ['US'];
    $policy['suppliers'][1]['buffer'] = '0';
    $policy = $mutex->exclusive(fn () => $hub->save($policy));
    $write($feeds['alpha'], "supplier_sku,cost,qty,lead_days,version\nA1,8,3,3,2\n");
    $write($feeds['bravo'], "supplier_sku,cost,qty,lead_days,version\nB1,8,7,2,2\n");
    $run($feeds['alpha']);
    $run($feeds['bravo']);
    $check($stock() === [3.0, 1], 'The lower report did not cap the shared physical pool.');

    $offers = $om->get(EligibleOffers::class);
    $currency = (string) $website->getBaseCurrencyCode();
    $routes = $offers->forSkus($websiteId, $currency, [$sku], 'US');
    $check(count($routes[$sku]) === 2 && $routes[$sku][0]['pool_key'] === $routes[$sku][1]['pool_key']
        && array_column($routes[$sku], 'available_qty') === ['3', '3'], 'Order candidates did not share one conservative pool ceiling.');
    $check(array_column($offers->forSkus($websiteId, $currency, [$sku], 'CA')[$sku], 'supplier_code') === ['alpha'], 'Regional restriction was ignored.');
    $check($offers->forSkus($websiteId, $currency, [$sku], 'US', 1) === [], 'Order ETA restriction was ignored.');

    foreach ($om->get(GetSourceItemsBySkuInterface::class)->execute($sku) as $item) {
        if ($item->getSourceCode() === 'default') {
            $item->setQuantity(2.0);
            $om->get(SourceItemsSaveInterface::class)->execute([$item]);
        }
    }
    $snapshots = $resource->getTableName('kramkit_import_supplier_snapshot');
    $db->update($snapshots, ['received_at' => gmdate('Y-m-d H:i:s', time() - 120)], ['policy_id = ?' => $policyId, 'supplier_code = ?' => 'alpha']);
    $expired = $hub->reevaluate($policyId);
    $check($expired['event_id'] > 0 && $stock() === [2.0, 1], 'Expiry of the lower shared-pool report increased stock or restored a shipped unit.');
    $remaining = $offers->forSkus($websiteId, $currency, [$sku], 'US');
    $check(array_column($remaining[$sku], 'supplier_code') === ['bravo'] && $remaining[$sku][0]['available_qty'] === '3', 'Order-time routing exceeded the last accepted shared-pool ceiling.');
    $check($hub->forecast($sku, 'default', 2.0, $websiteId)['reserved_qty'] === -3.5, 'A review modified MSI reservations.');
    $check($hub->reevaluate($policyId)['event_id'] === null, 'Unchanged availability generated another audit event.');

    $db->update($snapshots, ['received_at' => gmdate('Y-m-d H:i:s', time() - 90000)], ['policy_id = ?' => $policyId, 'supplier_code = ?' => 'bravo']);
    $stockout = $hub->reevaluate($policyId);
    $check($stockout['changed'] === 1 && $stock() === [0.0, 0], 'Expiry with no incoming files failed to withdraw remaining stock.');
    $check($offers->managedSkus($websiteId, [$sku, 'LOCAL-ONLY']) === [$sku]
        && $offers->forSkus($websiteId, $currency, [$sku], 'US') === [], 'An expired managed SKU was treated as unrestricted or omitted from ownership.');

    $history = $hub->history($policyId, 'alpha');
    $check(array_column($history, 'version') === [2, 1] && $history[0]['current'] && !$history[1]['current'], 'Accepted snapshot history did not preserve both immutable versions.');
    $check($hub->historicalOffers($policyId, 'alpha', 1)[0]['qty'] === '12', 'Historical offer content was changed.');
    $correction = iterator_to_array($hub->correctionRecords($policyId, 'alpha', 2, 3));
    $row = $correction[0];
    $correctionColumns = ['supplier_sku', 'cost', 'qty', 'lead_days', 'version'];
    $values = array_map(static fn (string $column): string => (string) $row[$column], $correctionColumns);
    $write($feeds['alpha'], implode(',', $correctionColumns) . "\n" . implode(',', $values) . "\n");
    $run($feeds['alpha']);
    $check($stock() === [2.0, 1] && array_column($hub->history($policyId, 'alpha'), 'version') === [3, 2, 1],
        'Correcting prior data at a forward version rewound history or restored shipped units.');

} finally {
    while ($db->getTransactionLevel() > 0) {
        $db->rollBack();
    }
    foreach (array_keys($files) as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    foreach (array_reverse($directories) as $directory) {
        rmdir($directory);
    }
}
$check(!$db->fetchOne($db->select()->from($policyTable, 'id')->where('id = ?', $policyId)), 'Supplier fixture policy remained.');
$check(!$db->fetchOne($db->select()->from($resource->getTableName('inventory_reservation'), 'reservation_id')->where('sku = ?', $sku)), 'Supplier fixture reservation remained.');

$fixtureStock = $deltaPolicyId = 0;
$sourceTable = $resource->getTableName('inventory_source');
$sourceItems = $resource->getTableName('inventory_source_item');
$sourceA = strtolower($sku) . '-east';
$sourceB = strtolower($sku) . '-west';
$skuA = $sku . '-E';
$skuB = $sku . '-W';
$createdSources = $directories = $files = [];
$inventoryIndex = null;
$stocks = $om->get(StockRepositoryInterface::class);
$channelCache = $om->get(GetStockBySalesChannelInterface::class);
$readSource = static fn (string $productSku, string $sourceCode): ?array => $db->fetchRow(
    $db->select()->from($sourceItems, ['quantity', 'status'])->where('sku = ?', $productSku)->where('source_code = ?', $sourceCode)
) ?: null;
try {
    foreach ([$sourceA, $sourceB] as $sourceCode) {
        if ($db->fetchOne($db->select()->from($sourceTable, 'source_code')->where('source_code = ?', $sourceCode))) {
            throw new RuntimeException('Fixture source already exists.');
        }
        $source = $om->get(SourceInterfaceFactory::class)->create();
        $source->setSourceCode($sourceCode);
        $source->setName($sourceCode);
        $source->setCountryId('US');
        $source->setPostcode('10001');
        $source->setEnabled(true);
        $om->get(SourceRepositoryInterface::class)->save($source);
        $createdSources[] = $sourceCode;
    }
    $stockModel = $om->get(StockInterfaceFactory::class)->create();
    $stockModel->setName($sku . ' multi-source stock');
    $fixtureStock = $stocks->save($stockModel);
    $links = [];
    foreach ([$sourceA, $sourceB] as $index => $sourceCode) {
        $link = $om->get(StockSourceLinkInterfaceFactory::class)->create();
        $link->setStockId($fixtureStock);
        $link->setSourceCode($sourceCode);
        $link->setPriority($index + 1);
        $links[] = $link;
    }
    $om->get(StockSourceLinksSaveInterface::class)->execute($links);
    $inventoryIndex = $om->get(StockIndexTableNameResolverInterface::class)->execute($fixtureStock);
    $om->get(Sync::class)->executeRow($fixtureStock);

    $db->beginTransaction();
    $channel = $om->get(SalesChannelInterfaceFactory::class)->create();
    $channel->setType('website');
    $channel->setCode((string) $website->getCode());
    $om->get(ReplaceSalesChannelsForStockInterface::class)->execute([$channel], $fixtureStock);
    $channelCache->_resetState();
    $check((int) $om->get(StockResolverInterface::class)->execute('website', $website->getCode())->getStockId() === $fixtureStock,
        'The website did not resolve the two-source fixture stock.');

    foreach ([dirname($inbox), $inbox] as $directory) {
        if (!is_dir($directory)) {
            mkdir($directory, 0750);
            $directories[] = $directory;
        }
    }
    $fixtures = $profiles->save([
        'name' => $sku . ' source fixtures', 'filename' => $sku . '-sources.csv', 'mode' => 'upsert', 'website_id' => $websiteId,
    ], true);
    $write($fixtures, "sku,name,price,weight,qty,status\n$skuA,East fixture,30,1,0,1\n$skuB,West fixture,30,1,0,1\n");
    $run($fixtures);
    $deltaPolicy = $mutex->exclusive(fn () => $hub->save([
        'name' => $sku . ' incremental', 'website_id' => $websiteId, 'source_code' => $sourceA,
        'source_routes' => [['sku' => $skuB, 'source_code' => $sourceB]],
        'suppliers' => [['code' => 'north', 'snapshot_mode' => 'incremental', 'max_age_minutes' => 10, 'crosswalk' => [
            ['supplier_sku' => 'EAST', 'sku' => $skuA], ['supplier_sku' => 'WEST', 'sku' => $skuB],
        ]]],
    ]));
    $deltaPolicyId = $deltaPolicy['id'];
    $columns = ['supplier_sku', 'cost', 'qty', 'lead_days', 'version', 'base_version', 'operation'];
    $delta = $profiles->save([
        'name' => $sku . ' delta', 'filename' => $sku . '-delta.csv', 'mode' => 'supplier', 'website_id' => $websiteId,
        'default_source' => $sourceA, 'policy_id' => $deltaPolicyId, 'supplier' => 'north', 'max_shrink' => 100,
        'mapping' => array_combine($columns, $columns),
    ], true);
    $header = implode(',', $columns) . "\n";
    $write($delta, $header . "EAST,8,5,1,10,0,upsert\nWEST,8,7,1,10,0,upsert\n");
    $run($delta);
    $check((float) $readSource($skuA, $sourceA)['quantity'] === 5.0 && (float) $readSource($skuB, $sourceB)['quantity'] === 7.0
        && $readSource($skuA, $sourceB) === null && $readSource($skuB, $sourceA) === null, 'An initial supplier update duplicated or misrouted MSI inventory.');
    $reservation = $om->get(ReservationBuilderInterface::class)->setStockId($fixtureStock)->setSku($skuA)
        ->setQuantity(-2.5)->setMetadata('{"event_type":"order_placed","object_type":"order","object_id":"incremental-fixture"}')->build();
    $om->get(AppendReservationsInterface::class)->execute([$reservation]);
    $db->update($sourceItems, ['quantity' => 4], ['sku = ?' => $skuA, 'source_code = ?' => $sourceA]);

    $write($delta, $header . "WEST,8,9,1,11,10,upsert\n");
    $run($delta);
    $check((float) $readSource($skuA, $sourceA)['quantity'] === 4.0 && (float) $readSource($skuB, $sourceB)['quantity'] === 9.0,
        'The second-source update lost or replenished omitted stock.');
    $historical = array_column($hub->historicalOffers($deltaPolicyId, 'north', 11), null, 'sku');
    $check($historical[$skuA]['observed_version'] === 10 && $historical[$skuB]['observed_version'] === 11,
        'The offer archive did not retain independent observation versions.');
    $scopeForecast = $hub->forecast($skuA, $sourceA, 4.0, $websiteId);
    $check($scopeForecast['reserved_qty'] === -2.5 && $scopeForecast['projected_physical_qty'] === 4.0,
        'The routed forecast double counted stock or changed Magento reservations.');
    $eligible = $offers->forSkus($websiteId, $currency, [$skuA, $skuB]);
    $check($eligible[$skuA][0]['source_code'] === $sourceA && $eligible[$skuB][0]['source_code'] === $sourceB,
        'Fulfillment offers lost the assigned MSI sources.');
    try {
        $mutex->exclusive(fn () => $hub->save(['source_routes' => []] + $deltaPolicy));
        throw new RuntimeException('A stocked product moved sources without an inventory migration.');
    } catch (InvalidArgumentException $error) {
        $check(str_contains($error->getMessage(), 'fixed'), 'A source change failed for an unrelated reason.');
    }

    $write($delta, $header . "WEST,8,12,1,12,10,upsert\n");
    $check($preview($delta)['status'] === 'blocked', 'A delivery skipped an accepted predecessor.');
    $write($delta, $header . "WEST,8,12,1,11,10,upsert\n");
    $check($preview($delta)['status'] === 'blocked', 'Different content reused the latest delta version.');
    $write($delta, $header . "WEST,8,9,1,11,10,upsert\n");
    $run($delta);
    $check(array_column($hub->history($deltaPolicyId, 'north'), 'version') === [11, 10], 'Replay duplicated the accepted revision.');

    $hub->reevaluate($deltaPolicyId);
    $db->update($resource->getTableName('kramkit_import_supplier_offer'), ['observed_at' => gmdate('Y-m-d H:i:s', time() - 660)], [
        'policy_id = ?' => $deltaPolicyId, 'supplier_code = ?' => 'north', 'version = ?' => 11, 'sku = ?' => $skuA,
    ]);
    $check($hub->reevaluate($deltaPolicyId)['changed'] === 1 && (float) $readSource($skuA, $sourceA)['quantity'] === 0.0
        && (float) $readSource($skuB, $sourceB)['quantity'] === 9.0, 'The independent review missed a carried offer expiring inside a fresh delta.');
    $check(array_keys($offers->forSkus($websiteId, $currency, [$skuA, $skuB])) === [$skuB],
        'Fulfillment continued using a carried offer after expiry.');

    $write($delta, $header . "WEST,,,,12,11,withdraw\n");
    $run($delta);
    $check((float) $readSource($skuB, $sourceB)['quantity'] === 0.0 && $offers->forSkus($websiteId, $currency, [$skuA, $skuB]) === [],
        'An explicit withdrawal left source stock or a fulfillment route.');
    $check(array_column($hub->historicalOffers($deltaPolicyId, 'north', 12), 'sku') === [$skuA]
        && count($hub->historicalOffers($deltaPolicyId, 'north', 11)) === 2, 'Withdrawal damaged immutable history or removed an omitted offer.');
} finally {
    while ($db->getTransactionLevel() > 0) {
        $db->rollBack();
    }
    $channelCache->_resetState();
    if ($fixtureStock) {
        $stocks->deleteById($fixtureStock);
    }
    if ($inventoryIndex) {
        foreach ([$inventoryIndex, $inventoryIndex . '_replica', $inventoryIndex . '_outdated'] as $table) {
            $db->dropTable($table);
        }
    }
    foreach ($createdSources as $sourceCode) {
        $db->delete($sourceTable, ['source_code = ?' => $sourceCode]);
    }
    foreach (array_keys($files) as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    foreach (array_reverse($directories) as $directory) {
        rmdir($directory);
    }
}
$check((int) $om->get(StockResolverInterface::class)->execute('website', $website->getCode())->getStockId() === $stockId
    && !$db->fetchOne($db->select()->from($sourceTable, 'source_code')->where('source_code IN (?)', [$sourceA, $sourceB]))
    && !$db->fetchOne($db->select()->from($policyTable, 'id')->where('id = ?', $deltaPolicyId)), 'Multi-source fixture state remained.');
echo $checks . " Magento supplier acceptance checks passed.\n";
