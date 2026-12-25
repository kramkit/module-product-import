<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Fulfillment\Allocator;
use KramKit\ProductImport\Model\Fulfillment\Analytics;
use KramKit\ProductImport\Model\Fulfillment\AutomationCron;
use KramKit\ProductImport\Model\Fulfillment\AutomaticTransport;
use KramKit\ProductImport\Model\Fulfillment\Channels;
use KramKit\ProductImport\Model\Fulfillment\Config;
use KramKit\ProductImport\Model\Fulfillment\Outbox;
use KramKit\ProductImport\Model\Fulfillment\Portal;
use KramKit\ProductImport\Model\Fulfillment\PurchasePdf;
use KramKit\ProductImport\Model\Fulfillment\Responses;
use KramKit\ProductImport\Model\Fulfillment\Settlement;
use KramKit\ProductImport\Model\Fulfillment\Storage;
use KramKit\ProductImport\Model\Mutex;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Runner;
use KramKit\ProductImport\Model\Supplier\EligibleOffers;
use KramKit\ProductImport\Model\Supplier\Hub;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\InventoryReservationsApi\Model\AppendReservationsInterface;
use Magento\InventoryReservationsApi\Model\ReservationBuilderInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\AddressFactory;
use Magento\Sales\Model\Order\ItemFactory;
use Magento\Sales\Model\OrderFactory;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('PRODUCT_IMPORT_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use an idle disposable Magento installation with all consumers and cron workers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$websites = $om->get(StoreManagerInterface::class)->getWebsites();
$website = reset($websites);
$store = $website ? $website->getDefaultStore() : null;
if (!$store || $db->getTransactionLevel() || $db->fetchOne('SELECT COUNT(*) FROM ' . $resource->getTableName('sales_order'))) {
    throw new RuntimeException('Use a fresh disposable Magento installation with no existing orders.');
}
$websiteId = (int)$website->getId();
$storeId = (int)$store->getId();
$currency = $store->getBaseCurrencyCode();
$stockId = (int)$om->get(StockResolverInterface::class)->execute('website', $website->getCode())->getStockId();
$policyTable = $resource->getTableName('kramkit_import_supplier_policy');
if ($stockId !== 1 || $db->fetchOne($db->select()->from($policyTable, 'id')->where('source_code = ?', 'default'))) {
    throw new RuntimeException('Use an idle disposable website on the default MSI stock with no default-source sourcing policy.');
}
$var = $om->get(DirectoryList::class)->getPath(DirectoryList::VAR_DIR);
$inbox = $var . '/import/kramkit_product_import';
$private = $var . '/kramkit_product_import_fulfillment';
$fixture = bin2hex(random_bytes(5));
$sku = 'KK-FUL-' . $fixture;
$localSku = $sku . '-local';
$parentSku = $sku . '-parent';
$supplier = ['aa' => 'aa-' . $fixture, 'bb' => 'bb-' . $fixture, 'cc' => 'cc-' . $fixture];
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$hub = $om->get(Hub::class);
$mutex = $om->get(Mutex::class);
$storage = $om->get(Storage::class);
$allocator = $om->get(Allocator::class);
$outbox = $om->get(Outbox::class);
$responses = $om->get(Responses::class);
$channels = $om->get(Channels::class);
$portal = $om->get(Portal::class);
$settlement = $om->get(Settlement::class);
$transport = new class extends AutomaticTransport {
    public array $attempts = [];
    public bool $uncertain = true;

    public function __construct()
    {
    }

    public function deliver(string $channel, #[\SensitiveParameter] array $destination, string $reference, string $payload): void
    {
        $this->attempts[] = ['channel' => $channel, 'reference' => $reference, 'payload' => $payload];
        if ($this->uncertain) {
            throw new RuntimeException('Synthetic interrupted handoff.');
        }
    }
};
$automatic = $om->create(Outbox::class, ['transport' => $transport]);
$automation = $om->create(AutomationCron::class, ['outbox' => $automatic]);
if ($db->fetchOne('SELECT COUNT(*) FROM ' . $storage->table('channel'))) {
    throw new RuntimeException('Use a fresh disposable installation with no fulfillment channels.');
}
$products = $om->get(ProductRepositoryInterface::class);
$orders = $om->get(OrderRepositoryInterface::class);
$writer = $om->get(WriterInterface::class);
$config = $om->get(ReinitableConfigInterface::class);
$configTable = $resource->getTableName('core_config_data');
$savedConfig = $db->fetchPairs($db->select()->from($configTable, ['path', 'value'])
    ->where('scope = ?', 'websites')->where('scope_id = ?', $websiteId)->where('path IN (?)', [Config::ENABLED, Config::DISPATCH]));
$profileIds = $files = $dirs = $orderIds = $poolKeys = [];
$policyId = 0;
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$reject = static function (callable $action, string $message) use ($check): void {
    try {
        $action();
    } catch (InvalidArgumentException) {
        $check(true, $message);
        return;
    }
    $check(false, $message);
};
$fixtureFeed = static function (array $definition, string $content) use ($profiles, $runner, $inbox, $check, &$files, &$profileIds): void {
    $profile = $profiles->save($definition, true);
    $profileIds[] = $profile['id'];
    $path = $inbox . '/' . $profile['filename'];
    if (file_exists($path) || is_link($path) || file_put_contents($path, $content) !== strlen($content)) {
        throw new RuntimeException('Could not create fixture feed.');
    }
    $files[] = $path;
    $preview = $runner->preview($profile['id'], 'test');
    $check($preview['status'] === 'ready', 'Fixture preview failed. ' . $preview['message'] . implode(' ', array_column($preview['rows'], 'error')));
    $report = $runner->apply($profile['id'], (int)$preview['id'], 'test');
    $check($report['status'] === 'completed', 'Fixture feed failed. ' . $report['message']);
};
$makeOrder = static function (
    int $qty,
    bool $mixed,
    bool $configure
) use (
    $om,
    $orders,
    $products,
    $fixture,
    $sku,
    $localSku,
    $parentSku,
    $storeId,
    $currency,
    &$orderIds
): Order {
    $order = $om->get(OrderFactory::class)->create();
    $order->setData([
        'store_id' => $storeId, 'increment_id' => 'FUL-' . $fixture . '-' . (count($orderIds) + 1),
        'state' => 'processing', 'status' => 'processing', 'created_at' => gmdate('Y-m-d H:i:s'),
        'base_currency_code' => $currency, 'order_currency_code' => $currency, 'global_currency_code' => $currency,
        'store_currency_code' => $currency, 'customer_is_guest' => 1, 'customer_email' => 'fixture@example.invalid',
        'customer_firstname' => 'Synthetic', 'customer_lastname' => 'Fixture',
        'base_subtotal' => $qty * 30, 'subtotal' => $qty * 30, 'grand_total' => $qty * 30,
        'base_grand_total' => $qty * 30, 'total_qty_ordered' => $qty + (int)$mixed,
        'shipping_method' => 'flatrate_flatrate', 'is_virtual' => 0,
    ]);
    foreach (['billing', 'shipping'] as $type) {
        $address = $om->get(AddressFactory::class)->create();
        $address->addData([
            'address_type' => $type, 'firstname' => 'Synthetic', 'lastname' => 'Fixture',
            'street' => '1 Fixture Way', 'city' => 'Test City', 'country_id' => 'US',
            'postcode' => '10001', 'telephone' => '2025550100', 'email' => 'fixture@example.invalid',
        ]);
        $order->addAddress($address);
    }
    $makeItem = static function (string $itemSku, int $itemQty, string $type = 'simple') use ($om, $products, $storeId) {
        $product = $products->get($itemSku, false, $storeId, true);
        $item = $om->get(ItemFactory::class)->create();
        $item->setData([
            'store_id' => $storeId, 'product_id' => $product->getId(), 'product_type' => $type, 'sku' => $itemSku,
            'name' => 'Synthetic fixture', 'qty_ordered' => $itemQty, 'row_total' => $itemQty * 30, 'base_row_total' => $itemQty * 30,
            'price' => 30, 'base_price' => 30, 'is_virtual' => 0,
        ]);
        return $item;
    };
    $child = $makeItem($sku, $qty);
    if ($configure) {
        $parent = $makeItem($parentSku, $qty, 'configurable');
        $parent->setProductOptions(['simple_sku' => $sku, 'simple_name' => 'Synthetic fixture']);
        $child->setParentItem($parent);
        $child->setRowTotal(0)->setBaseRowTotal(0);
        $order->addItem($parent);
    }
    $order->addItem($child);
    if ($mixed) {
        $order->addItem($makeItem($localSku, 1));
    }
    $order->setPayment($om->get(\Magento\Sales\Model\Order\PaymentFactory::class)->create()->setMethod('checkmo'));
    $orders->save($order);
    $orderIds[] = (int)$order->getEntityId();
    return $order;
};
$readMessage = static function (string $supplierCode, array $result) use ($private, $websiteId, $check): array {
    $check(count($result['files']) === 1, 'Expected one scoped outbox file.');
    $path = $private . '/' . $websiteId . '/' . $supplierCode . '/outbox/' . $result['files'][0];
    $check((fileperms($path) & 0777) === 0600, 'Outbox file permission is not private.');
    $json = file_get_contents($path);
    $check(
        !str_contains($json, 'example.invalid') && !str_contains($json, 'Fixture Way') && !str_contains($json, 'FUL-'),
        'Supplier output revealed shopper or internal order data.'
    );
    return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
};
$event = static fn (string $eventId, array $message, string $type, array $data): string =>
    json_encode(['schema' => 1, 'event_id' => $eventId, 'purchase_ref' => $message['purchase_ref'], 'type' => $type] + $data, JSON_THROW_ON_ERROR);
$poolHeld = static fn (string $key): float => (float)$storage->find('pool', ['pool_key' => $key])['held_qty'];
$reservationQty = static fn (): float => (float)$db->fetchOne($db->select()->from($resource->getTableName('inventory_reservation'), 'SUM(quantity)')
    ->where('sku = ?', $sku));
try {
    foreach ([dirname($inbox), $inbox] as $directory) {
        if (!is_dir($directory)) {
            mkdir($directory, 0750);
            $dirs[] = $directory;
        }
    }
    $fixtureFeed(
        ['name' => $sku . ' catalog', 'filename' => $sku . '-catalog.csv', 'mode' => 'upsert', 'website_id' => $websiteId],
        "sku,name,price,weight,qty,status\n$sku,Café Fixture $fixture,30,1,0,1\n$localSku,Local Fixture $fixture,30,1,10,1\n$parentSku,Configurable Order Fixture $fixture,30,1,10,1\n"
    );
    $policy = $mutex->exclusive(fn (): array => $hub->save([
        'name' => $sku, 'website_id' => $websiteId, 'source_code' => 'default', 'quantity_mode' => 'sum_distinct_pools',
        'minimum_margin_percent' => '10',
        'suppliers' => [
            ['code' => $supplier['aa'], 'pool' => 'shared-' . $fixture, 'crosswalk' => [['supplier_sku' => 'DEMO-A', 'sku' => $sku]]],
            ['code' => $supplier['bb'], 'pool' => 'shared-' . $fixture, 'crosswalk' => [['supplier_sku' => 'DEMO-B', 'sku' => $sku]]],
            ['code' => $supplier['cc'], 'pool' => 'separate-' . $fixture, 'crosswalk' => [['supplier_sku' => 'DEMO-C', 'sku' => $sku]]],
        ],
    ]));
    $policyId = $policy['id'];
    foreach (['aa' => ['DEMO-A', '4', 2], 'bb' => ['DEMO-B', '5', 2], 'cc' => ['DEMO-C', '7', 3]] as $key => $offer) {
        $fixtureFeed([
            'name' => $sku . ' ' . $key, 'filename' => $sku . '-' . $key . '.csv', 'mode' => 'supplier',
            'website_id' => $websiteId, 'default_source' => 'default', 'policy_id' => $policyId, 'supplier' => $supplier[$key],
            'mapping' => array_combine(['supplier_sku', 'cost', 'qty', 'lead_days', 'version'], ['supplier_sku', 'cost', 'qty', 'lead_days', 'version']),
        ], "supplier_sku,cost,qty,lead_days,version\n" . implode(',', $offer) . ",1,1\n");
    }
    $offers = $om->get(EligibleOffers::class)->forSkus($websiteId, $currency, [$sku], 'US');
    $poolKeys = array_column($offers[$sku] ?? [], 'pool_key', 'supplier_code');
    $check(count($poolKeys) === 3 && $poolKeys[$supplier['aa']] === $poolKeys[$supplier['bb']], 'Supplier crosswalk did not return shared and distinct pools.');
    $writer->save(Config::ENABLED, '0', 'websites', $websiteId);
    $config->reinit();
    $legacy = $om->get(\KramKit\ProductImport\Model\Integration\RouteLedger::class);
    $previous = $makeOrder(1, false, false);
    $legacy->enqueueOnce((int)$previous->getEntityId(), time(), static fn () => true);
    $writer->save(Config::ENABLED, '1', 'websites', $websiteId);
    $writer->save(Config::DISPATCH, '0', 'websites', $websiteId);
    $config->reinit();
    $check(!$allocator->schedule($previous), 'An order already exported through a legacy route was enrolled again.');
    $expired = $makeOrder(1, false, false);
    $expiredId = (int)$expired->getEntityId();
    $check($poolHeld($poolKeys[$supplier['aa']]) === 1.0, 'Expired order fixture did not hold an offer.');
    $storage->update('order', ['created_at' => gmdate('Y-m-d H:i:s', time() - 31 * 86400)], ['order_id = ?' => $expiredId]);
    $writer->save(Config::DISPATCH, '1', 'websites', $websiteId);
    $config->reinit();
    $check($outbox->dispatch($websiteId, $supplier['aa'])['files'] === [] && !$poolHeld($poolKeys[$supplier['aa']]),
        'An expired order was dispatched or retained a pool hold.');
    $filesService = $om->get(\KramKit\ProductImport\Model\Fulfillment\Files::class);
    $reject(fn () => $filesService->publish($websiteId, $supplier['aa'], $storage->reference(), '{}', true),
        'An uncertain dispatch was published again.');
    $writer->save(Config::DISPATCH, '0', 'websites', $websiteId);
    $config->reinit();
    $first = $makeOrder(4, true, true);
    $firstId = (int)$first->getEntityId();
    $saved = $storage->lines($firstId);
    $check(
        count($saved) === 2 && array_sum(array_column($saved, 'allocated_qty')) === 4.0,
        'Committed mixed order did not produce split configurable-child allocations.'
    );
    $legacy = $om->get(\KramKit\ProductImport\Model\Integration\RouteLedger::class);
    $legacy->enqueueOnce($firstId, time(), static function () {
        throw new RuntimeException('A legacy export could claim an enrolled fulfillment order.');
    });
    $check(!$db->fetchOne($db->select()->from($resource->getTableName('kramkit_import_order_route'), 'order_id')
        ->where('order_id = ?', $firstId)), 'Duplicate legacy route.');
    $check($allocator->allocate($firstId)['created'] === [], 'Order callback replay created duplicate purchase orders.');
    $check($reservationQty() === 0.0, 'Supplier allocation modified the native MSI reservation ledger.');
    $reservation = $om->get(ReservationBuilderInterface::class)->setStockId($stockId)->setSku($sku)
        ->setQuantity(-4.0)->setMetadata('{"event_type":"order_placed","object_type":"order","object_id":"fulfillment-fixture"}')->build();
    $om->get(AppendReservationsInterface::class)->execute([$reservation]);
    $second = $makeOrder(2, false, false);
    $secondId = (int)$second->getEntityId();
    $check($allocator->allocate($secondId)['unallocated_qty'] === 1.0, 'The later order reused an existing shared-pool allocation.');
    $check($poolHeld($poolKeys[$supplier['aa']]) === 2.0 && $poolHeld($poolKeys[$supplier['cc']]) === 3.0, 'Reserved pool quantities are incorrect.');
    $second->setState('canceled')->setStatus('canceled');
    $orders->save($second);
    $check($poolHeld($poolKeys[$supplier['cc']]) === 2.0, 'Cancellation did not release an undispatched quantity.');
    $reject(fn () => $outbox->dispatch($websiteId, $supplier['aa']), 'Dispatch opt-in was bypassed.');
    $writer->save(Config::DISPATCH, '1', 'websites', $websiteId);
    $config->reinit();
    $alpha = $readMessage($supplier['aa'], $outbox->dispatch($websiteId, $supplier['aa']));
    $charlie = $readMessage($supplier['cc'], $outbox->dispatch($websiteId, $supplier['cc']));
    $check(isset($alpha['lines'][0]['ship_by'], $charlie['lines'][0]['ship_by']), 'Frozen supplier deadlines were omitted.');
    $check(count($alpha['lines']) === 1 && $alpha['lines'][0]['supplier_sku'] === 'DEMO-A'
        && count($charlie['lines']) === 1 && $charlie['lines'][0]['supplier_sku'] === 'DEMO-C', 'Suppliers received a local or differently scoped line.');
    $check($outbox->dispatch($websiteId, $supplier['cc'])['files'] === [], 'Dispatch retry republished a completed message.');
    $alphaReject = $event('alpha-reject', $alpha, 'reject', ['lines' => [['line_id' => $alpha['lines'][0]['line_id']]]]);
    $reject(fn () => $responses->apply($websiteId, $supplier['bb'], $alphaReject), 'Another supplier could reject this purchase order.');
    $reject(fn () => $portal->issue($websiteId, $supplier['bb'], $alpha['purchase_ref']), 'Another supplier scope could issue a portal code.');
    $code = $portal->issue($websiteId, $supplier['aa'], $alpha['purchase_ref'])['token'];
    $reject(fn () => $portal->login($websiteId, $charlie['purchase_ref'], $code), 'A portal code opened another purchase.');
    $grant = $portal->login($websiteId, $alpha['purchase_ref'], $code);
    $check($portal->details($websiteId, $grant)['purchase']['purchase_ref'] === $alpha['purchase_ref'], 'The portal did not open the assigned purchase.');
    $pdf = $om->get(PurchasePdf::class)->render($portal->document($websiteId, $grant));
    $check(str_starts_with($pdf, '%PDF-'), 'The authenticated portal PDF could not be rendered.');
    $reject(fn () => $portal->response($websiteId, $grant, $event('wrong-purchase', $charlie, 'ack', [
        'lines' => [['line_id' => $charlie['lines'][0]['line_id']]],
    ])), 'A portal session could respond to another purchase.');
    $check(
        count($portal->response($websiteId, $grant, $alphaReject)['reallocation']['created']) === 1,
        'A supplier rejection did not create a replacement purchase order.'
    );
    $portal->revoke($websiteId, $supplier['aa'], $alpha['purchase_ref']);
    $reject(fn () => $portal->details($websiteId, $grant), 'A revoked portal grant still had access.');
    $channels->save($websiteId, $supplier['bb'], 'email', 'supplier@example.invalid', '', false);
    $writer->save(Config::DISPATCH, '0', 'websites', $websiteId);
    $config->reinit();
    $check($automatic->automatic($websiteId, $supplier['bb']) === ['sent' => [], 'uncertain' => []] && !$transport->attempts,
        'Automatic transmission bypassed the website dispatch switch.');
    $writer->save(Config::DISPATCH, '1', 'websites', $websiteId);
    $config->reinit();
    $uncertain = $automatic->automatic($websiteId, $supplier['bb'])['uncertain'];
    $check(count($uncertain) === 1 && count($transport->attempts) === 1, 'An interrupted external handoff was not recorded.');
    $automatic->automatic($websiteId, $supplier['bb']);
    $check(count($transport->attempts) === 1, 'An uncertain handoff was attempted again without reconciliation.');
    $channels->save($websiteId, $supplier['bb'], 'manual', '', '', false);
    $check($outbox->dispatch($websiteId, $supplier['bb'])['files'] === [], 'An uncertain automatic purchase moved to the manual outbox.');
    $channels->save($websiteId, $supplier['bb'], 'email', 'supplier@example.invalid', '', false);
    $automatic->reconcileDelivery($websiteId, $supplier['bb'], $uncertain[0], 'retry', 'fixture-confirmed-absence');
    $transport->uncertain = false;
    $check($automatic->automatic($websiteId, $supplier['bb'])['sent'] === $uncertain
        && $transport->attempts[0] === $transport->attempts[1], 'A reconciled purchase retry changed immutable bytes or reference.');
    $bravo = json_decode($transport->attempts[1]['payload'], true, 16, JSON_THROW_ON_ERROR);
    $check(
        $responses->apply($websiteId, $supplier['aa'], $alphaReject) === ['status' => 'replayed', 'shipment_id' => null],
        'Replaying a rejection attempted another allocation.'
    );
    $check($bravo['lines'][0]['supplier_sku'] === 'DEMO-B' && $bravo['lines'][0]['quantity'] === 2, 'Replacement supplier line or quantity is wrong.');
    $line = $charlie['lines'][0]['line_id'];
    $ack = $event('charlie-ack', $charlie, 'ack', ['lines' => [['line_id' => $line]]]);
    $path = $private . '/' . $websiteId . '/' . $supplier['cc'] . '/inbox';
    mkdir($path, 0700);
    file_put_contents($path . '/fixture.json', $ack);
    chmod($path . '/fixture.json', 0600);
    $channels->save($websiteId, $supplier['cc'], 'manual', '', '', true);
    $automation->execute();
    $check(!is_file($path . '/fixture.json'), 'The processed acknowledgement remained in the supplier inbox.');
    $shipmentEvent = $event('charlie-parcel', $charlie, 'shipment', [
        'lines' => [['line_id' => $line, 'quantity' => 1]],
        'tracks' => [['number' => 'FIXTURE-0001', 'title' => 'Livraison Démo']],
    ]);
    file_put_contents($path . '/shipment.json', $shipmentEvent);
    chmod($path . '/shipment.json', 0600);
    $automation->execute();
    $receipt = $storage->find('receipt', ['website_id' => $websiteId, 'supplier_code' => $supplier['cc'], 'event_id' => 'charlie-parcel']);
    $shipmentId = (int)($receipt['shipment_id'] ?? 0);
    $track = $db->fetchOne($db->select()->from($resource->getTableName('sales_shipment_track'), 'track_number')->where('parent_id = ?', $shipmentId));
    $check(
        $shipmentId > 0 && $track === 'FIXTURE-0001' && $reservationQty() === -3.0 && !is_file($path . '/shipment.json'),
        'Magento shipment, tracking or native MSI compensation is missing.'
    );
    $replayed = $responses->apply($websiteId, $supplier['cc'], $shipmentEvent);
    $check($replayed === ['status' => 'replayed', 'shipment_id' => $shipmentId], 'Shipment replay created a second shipment.');
    $conflict = $event('charlie-parcel', $charlie, 'shipment', ['lines' => [['line_id' => $line, 'quantity' => 2]]]);
    $reject(fn () => $responses->apply($websiteId, $supplier['cc'], $conflict), 'A conflicting event ID was accepted.');
    $first = $storage->order($firstId);
    $shippedProducts = array_column(array_map(static fn ($item): array => $item->getData(), $first->getAllVisibleItems()), 'qty_shipped', 'sku');
    $check(
        (float)$shippedProducts[$parentSku] === 1.0 && (float)$shippedProducts[$localSku] === 0.0,
        'Partial shipment did not preserve the configurable parent and independently fulfilled local item.'
    );
    $analytics = $om->get(Analytics::class)->report($websiteId, 30, 'US');
    $charlieProfit = array_column($analytics['supplier_profit'], null, 'supplier_code')[$supplier['cc']];
    $check(
        (float)$charlieProfit['estimated_gross_profit'] === 23.0 && $analytics['stockout_projection'][0]['sku'] === $sku,
        'Supplier profit or demand projections are missing or incorrect.'
    );
    $charlieActual = array_column($analytics['supplier_actual_profit'], null, 'supplier_code')[$supplier['cc']];
    $check($charlieActual['actual_profit'] === null && (float)$charlieActual['unsettled_qty'] === 1.0,
        'An estimate was substituted for missing supplier settlement.');
    $amounts = ['revenue' => '29.50', 'cost' => '6.25', 'fees' => '1.50'];
    $record = $settlement->record($websiteId, $supplier['cc'], $charlie['purchase_ref'], $line, $amounts, 'invoice-fixture');
    $check($settlement->record($websiteId, $supplier['cc'], $charlie['purchase_ref'], $line, $amounts, 'invoice-fixture')['settlement_id']
        === $record['settlement_id'], 'Replayed actual settlement created another record.');
    $reject(fn () => $settlement->record($websiteId, $supplier['cc'], $charlie['purchase_ref'], $line,
        array_replace($amounts, ['cost' => '8']), 'invoice-fixture'), 'Conflicting actual settlement evidence was accepted.');
    $storage->update('line', ['due_at' => gmdate('Y-m-d H:i:s', time() - 1)], ['id = ?' => $line]);
    $metrics = $om->get(Analytics::class)->metrics($websiteId);
    $actual = array_column($metrics['actual'], null, 'supplier_code')[$supplier['cc']];
    $performance = array_column($metrics['performance'], null, 'supplier_code')[$supplier['cc']];
    $check((float)$actual['actual_profit'] === 21.75 && (float)$actual['unsettled_qty'] === 0.0, 'Actual supplier profit or coverage is incorrect.');
    $check((float)$performance['rating_percent'] === 50.0 && (float)$performance['overdue_open_qty'] === 1.0,
        'The supplier rating did not include shipped-on-time and overdue open quantities.');
    $first->setState('canceled')->setStatus('canceled');
    $orders->save($first);
    $check(
        $poolHeld($poolKeys[$supplier['aa']]) === 2.0 && $poolHeld($poolKeys[$supplier['cc']]) === 2.0,
        'A previously dispatched purchase was released before supplier confirmation.'
    );
    foreach (['bb' => $bravo, 'cc' => $charlie] as $key => $purchase) {
        if ($key === 'bb') {
            $check(count($automatic->automatic($websiteId, $supplier[$key])['sent']) === 1, 'The selected automatic channel did not send the cancellation.');
            $attempt = end($transport->attempts);
            $message = json_decode($attempt['payload'], true, 16, JSON_THROW_ON_ERROR);
        } else {
            $message = $readMessage($supplier[$key], $outbox->dispatch($websiteId, $supplier[$key]));
        }
        $check($message['type'] === 'cancel' && $message['purchase_ref'] === $purchase['purchase_ref'], 'A cancellation message did not match its purchase.');
        $confirmation = $event('cancel-' . $key, $purchase, 'cancel', ['message_ref' => $message['message_ref']]);
        $check($responses->apply($websiteId, $supplier[$key], $confirmation)['status'] === 'applied', 'Supplier cancellation was not confirmed.');
        $check($responses->apply($websiteId, $supplier[$key], $confirmation)['status'] === 'replayed', 'Cancellation replay was not idempotent.');
    }
    $check(
        $poolHeld($poolKeys[$supplier['aa']]) === 0.0 && $poolHeld($poolKeys[$supplier['cc']]) === 1.0,
        'Supplier cancellation did not release only unshipped units.'
    );
    $reconcile = $responses->reconcile($websiteId, $supplier['cc'], $charlie['purchase_ref'], $line, 1.0, 'fixture-supplier-stock-report');
    $check(
        $reconcile['released_qty'] === 1.0 && $poolHeld($poolKeys[$supplier['cc']]) === 0.0,
        'An explicitly reconciled shipment did not clear its physical pool hold.'
    );
} finally {
    foreach ([Config::ENABLED, Config::DISPATCH] as $path) {
        if (array_key_exists($path, $savedConfig)) {
            $writer->save($path, $savedConfig[$path], 'websites', $websiteId);
        } else {
            $writer->delete($path, 'websites', $websiteId);
        }
    }
    $config->reinit();
    foreach ($orderIds as $id) {
        $shipmentIds = $db->fetchCol($db->select()->from($resource->getTableName('sales_shipment'), 'entity_id')->where('order_id = ?', $id));
        if ($shipmentIds) {
            $db->delete($resource->getTableName('inventory_shipment_source'), ['shipment_id IN (?)' => $shipmentIds]);
        }
        $db->delete($resource->getTableName('kramkit_import_order_route'), ['order_id = ?' => $id]);
        $db->delete($storage->table('order'), ['order_id = ?' => $id]);
        $db->delete($resource->getTableName('sales_order'), ['entity_id = ?' => $id]);
        foreach (['sales_order_grid', 'sales_shipment_grid'] as $table) {
            $db->delete($resource->getTableName($table), [($table === 'sales_order_grid' ? 'entity_id' : 'order_id') . ' = ?' => $id]);
        }
    }
    if ($poolKeys) {
        $db->delete($storage->table('pool'), ['pool_key IN (?)' => array_values(array_unique($poolKeys))]);
    }
    foreach ($profileIds as $id) {
        foreach (['profile', 'run', 'receipt', 'revision'] as $table) {
            $column = $table === 'profile' ? 'id' : 'profile_id';
            $db->delete($resource->getTableName('kramkit_import_' . $table), [$column . ' = ?' => $id]);
        }
    }
    if ($policyId) {
        $db->delete($policyTable, ['id = ?' => $policyId]);
    }
    $om->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    foreach ([$sku, $localSku, $parentSku] as $productSku) {
        try {
            $products->deleteById($productSku);
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            // An earlier fixture failure can leave some products absent.
        }
    }
    $om->get(\Magento\Framework\Registry::class)->unregister('isSecureArea');
    $db->delete($resource->getTableName('inventory_reservation'), ['sku = ?' => $sku]);
    foreach ($files as $file) {
        unlink($file);
    }
    foreach ($supplier as $supplierCode) {
        $db->delete($storage->table('channel'), ['website_id = ?' => $websiteId, 'supplier_code = ?' => $supplierCode]);
        $directory = $private . '/' . $websiteId . '/' . $supplierCode;
        foreach (['inbox', 'outbox', 'processed', 'review'] as $direction) {
            $path = $directory . '/' . $direction;
            if (is_dir($path)) {
                foreach (glob($path . '/*.json') ?: [] as $file) {
                    unlink($file);
                }
                rmdir($path);
            }
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
    if (is_dir($private . '/' . $websiteId) && count(scandir($private . '/' . $websiteId)) === 2) {
        rmdir($private . '/' . $websiteId);
    }
    if (is_dir($private) && count(scandir($private)) === 2) {
        rmdir($private);
    }
    foreach (array_reverse($dirs) as $directory) {
        rmdir($directory);
    }
}
$check(!$db->fetchOne('SELECT COUNT(*) FROM ' . $resource->getTableName('sales_order')), 'Disposable order fixtures remained.');
echo $checks . " Magento supplier fulfillment acceptance checks passed.\n";
