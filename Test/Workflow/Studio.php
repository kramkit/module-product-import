<?php

declare(strict_types=1);

use KramKit\ProductImport\Api\TriggerInterface;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Runner;
use KramKit\ProductImport\Model\Studio\Evidence;
use KramKit\ProductImport\Model\Studio\Library;
use KramKit\ProductImport\Model\Workflow\Snapshots;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;

if (PHP_SAPI !== 'cli' || getenv('PRODUCT_IMPORT_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable store without active workers.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$profiles = $om->get(Profiles::class);
$history = $om->get(History::class);
$runner = $om->get(Runner::class);
$api = $om->get(TriggerInterface::class);
$library = $om->get(Library::class);
$evidence = $om->get(Evidence::class);
$snapshots = $om->get(Snapshots::class);
$checks = 0;
$check = static function (bool $pass, string $why) use (&$checks): void {
    if (!$pass) {
        throw new RuntimeException($why);
    }
    ++$checks;
};
$reject = static function (callable $action) use ($check): void {
    try {
        $action();
    } catch (InvalidArgumentException) {
        $check(true, 'Rejected');
        return;
    }
    throw new RuntimeException('Expected refusal.');
};
$token = 'demo' . bin2hex(random_bytes(6));
$inbox = BP . '/var/import/kramkit_product_import';
if (!is_dir($inbox)) {
    mkdir($inbox, 0750, true);
}
$one = $token . 'a';
$two = $token . 'b';
$create = static fn (string $name, array $more = []) => $profiles->save($more + ['name' => $name,
    'filename' => $token . $name . '.csv', 'mode' => 'prices', 'batch_size' => 1], true);
$put = static function (array $p, string $file) use ($inbox): void {
    file_put_contents($inbox . '/' . $p['filename'], $file);
};
$preview = static fn ($p) => $runner->preview($p['id'], 'test');
$apply = static function ($p, $run) use ($check, $runner): array {
    $check($run['status'] === 'ready', $run['message'] . implode(' ', array_column($run['rows'], 'error')));
    $result = $runner->apply($p['id'], (int)$run['id'], 'test');
    $check($result['status'] === 'completed', $result['message']);
    return $result;
};
$db->beginTransaction();
try {
    $products = $create('products', ['mode' => 'upsert']);
    $put($products, "sku,name,price,weight,qty\n$one,First $token,10,1,6\n$two,Second $token,12,1,5\n");
    $apply($products, $preview($products));
    $profile = $create('prices', ['skip_invalid' => 1, 'workers' => 2, 'trigger_enabled' => true]);
    $put($profile, "sku,price\n$one,17\n$two,invalid\n");
    $run = $apply($profile, $preview($profile));
    $id = (int)$run['id'];
    $check((int)$run['quarantined'] === 1 && (int)$run['applied'] === 1, 'Partial quarantine');
    $check(json_decode($run['impact'], true)['price_anomalies'] === 1, 'Missing impact warning.');
    $check($evidence->rejected($id)['records'][0]['rejected']['price'] === 'invalid', 'Missing rejected input.');
    $check($evidence->explain($id, 1)['trace']['proposed']['price'] === '17', 'Missing trace.');
    $check($history->trace($one)[0]['report']['changes']['price']['from'] === '10', 'Missing SKU history.');
    $put($profile, "sku,price\n$one,99\n$two,12\n");
    $check($runner->repair($id, 'test')['status'] === 'blocked', 'Repair would change accepted SKU.');
    $put($profile, "sku,price\n$one,17\n$two,13\n");
    $fixed = $apply($profile, $runner->repair($id, 'test'));
    $check((int)$fixed['applied'] === 1 && $fixed['rows'][1]['applied'], 'Wrong repaired rows.');
    $check(str_contains(file_get_contents($snapshots->path($id)), 'invalid'), 'Snapshot changed with inbox.');
    $event = $api->trigger($profile['id'], 'shipment-001');
    $check($api->trigger($profile['id'], 'shipment-001') === $event, 'Duplicate trigger.');
    $check($runner->work($event)['status'] === 'ready', 'Manual profile trigger wrote changes.');
    $reject(fn () => $api->trigger($products['id'], 'disabled'));
    $reject(fn () => $api->trigger($profile['id'], 'invalid/event'));
    $profile = $profiles->save(['name' => 'New'] + $profile, true);
    $check(count($profiles->versions($profile['id'])) === 2, 'Missing version history.');
    $restored = $library->restore($profile['id'], 1, 2);
    $check($restored['name'] === 'prices' && $restored['revision'] === 3 && !$restored['trigger_enabled'], 'Unsafe restoration.');
    $clone = $library->copy($profile['id'], $token . 'clone.csv', 'Cloned');
    $check(!$clone['schedule'] && $clone['id'] !== $profile['id'], 'Clone not isolated.');
    $secondary = $create('costs');
    $put($secondary, "sku,cost\n$one,19\n$two,20\n");
    $joined = $create('joined', ['mapping' => ['sku' => 'sku','price' => 'aux_cost'],
        'join' => ['profile_id' => $secondary['id'], 'left' => 'sku','right' => 'sku']]);
    $put($joined, "sku,name\n$one,First\n$two,Second\n");
    $reject(fn () => $profiles->save($secondary, false));
    $approval = $preview($joined);
    $check($approval['status'] === 'ready', 'Joined feed blocked. ' . $approval['message']);
    $put($secondary, "sku,cost\n$one,19\n$two,23\n");
    $check($runner->apply($joined['id'], (int)$approval['id'], 'test')['status'] === 'stale', 'Replaced secondary feed accepted.');
    $result = $apply($joined, $preview($joined));
    $check($evidence->explain((int)$result['id'], 2)['trace']['proposed']['price'] === '23', 'Joined trace.');
    $put($secondary, "sku,cost\n$one,10\n$one,11\n");
    $check($preview($joined)['status'] === 'blocked', 'Duplicate join key.');
    $input = ['name' => 'Partner', 'filename' => $token . 'shadow.csv', 'mode' => 'prices', 'schedule' => 60,
        'columns' => [['source' => 'Item','target' => 'sku'], ['source' => 'RRP','target' => 'price']]];
    $check(!$library->inspect(['delete' => 1] + $input)['compatible'], 'Unsupported setting was silently ignored.');
    $shadow = $library->migrate($input);
    $check($shadow['shadow'] && !$shadow['schedule'], 'Migrated schedule enabled.');
    $put($shadow, "Item,RRP\n$one,33\n");
    $comparison = $preview($shadow);
    $check($comparison['status'] === 'compared' && !(int)$comparison['applied'], 'Shadow wrote data.');
    $reject(fn () => $runner->apply($shadow['id'], (int)$comparison['id'], 'test'));
    $reject(fn () => $library->cutover($shadow['id'], (int)$comparison['id']));
    for ($day = 6; $day >= 1; --$day) {
        $comparison = $preview($shadow);
        $history->set((int)$comparison['id'], ['finished_at' => gmdate('Y-m-d H:i:s', time() - $day * 86400)]);
    }
    $last = $preview($shadow);
    $check(count($evidence->compare($shadow['id'])['daily']) === 7, 'Comparison history.');
    $check(!$library->cutover($shadow['id'], (int)$last['id'])['shadow'], 'Reviewed cutover failed.');
    $child = $create('child', ['schedule' => 60]);
    $put($child, "sku,price\n$one,21\n");
    $parent = $create('parent', ['after_profile_id' => $child['id'], 'schedule' => 60]);
    $reject(fn () => $profiles->save(['after_profile_id' => $parent['id']] + $child, true));
    $put($parent, "sku,price\n$two,24\n");
    $apply($parent, $preview($parent));
    $next = $history->recent($child['id'])[0];
    $check($next['kind'] === 'chain' && $runner->work((int)$next['id'])['status'] === 'completed', 'Chain did not complete.');
    $catalog = $create('catalog', ['mode' => 'catalog', 'html' => 1, 'filename' => $token . 'products.json']);
    $products = $om->get(\Magento\Catalog\Api\ProductRepositoryInterface::class);
    $put($catalog, json_encode([
        ['sku' => $one, 'description' => '<p>Travel<script>ignore()</script></p>', 'related_skus' => $two,
            'custom_options' => '[{"title":"Signature","type":"field","price":3}]'],
        ['sku' => $two, 'description' => '<p>Camping</p>'],
    ], JSON_THROW_ON_ERROR));
    $written = $apply($catalog, $preview($catalog));
    $check(
        (int)$written['applied'] === 2 && $products->get($one, true, 0, true)->getDescription() === '<p>Travel</p>',
        'Catalog batches or HTML sanitization failed.'
    );
    $undo = $runner->undo((int)$written['id'], [1], 'test');
    $check(isset($undo['rows'][0]['changes']['description']), 'Missing reversal data. ' . $undo['message']);
    $apply($catalog, $undo);
    $restored = $products->get($one, true, 0, true);
    $check(!$restored->getDescription() && !$restored->getOptions() && !$restored->getRelatedProductIds()
        && $products->get($two, true, 0, true)->getDescription() === '<p>Camping</p>', 'Catalog reversal scope.');
    $attribute = 'id_' . $token;
    $barcode = '0001' . $token;
    $put($catalog, json_encode([
        ['sku' => $one, 'attribute_definitions' => json_encode([['code' => $attribute, 'label' => 'Identifier ' . $token,
            'type' => 'text','scope' => 'global']], JSON_THROW_ON_ERROR), $attribute => $barcode],
    ], JSON_THROW_ON_ERROR));
    $other = $create('identifier', ['mode' => 'catalog', 'filename' => $token . 'newid.json']);
    $put($other, file_get_contents($inbox . '/' . $catalog['filename']));
    $apply($other, $preview($other));
    $identified = $create('lookup', ['identifier' => $attribute]);
    $put($identified, "sku,price\n$barcode,27\n");
    $match = $apply($identified, $preview($identified));
    $check(
        $match['rows'][0]['sku'] === $one && $match['rows'][0]['matched_by'][$attribute] === $barcode,
        'Exact EAV identifier lookup failed.'
    );
    $put($identified, "sku,price\n$token,29\n");
    $check($preview($identified)['status'] === 'blocked', 'Unknown identifier allowed.');
    $invalid = $create('badattribute', ['identifier' => 'description']);
    $put($invalid, "sku,price\n$one,14\n");
    $check($preview($invalid)['status'] === 'blocked', 'Non-global attribute lookup.');
} finally {
    $ids = $db->fetchCol($db->select()->from(['r' => $resource->getTableName('kramkit_import_run')], 'id')
        ->join(['p' => $resource->getTableName('kramkit_import_profile')], 'p.id=r.profile_id', [])
        ->where('p.filename LIKE ?', $token . '%'));
    while ($db->getTransactionLevel()) {
        $db->rollBack();
    }
    foreach ($ids as $id) {
        $snapshots->remove((int)$id);
    }
    foreach (glob($inbox . '/' . $token . '*') as $file) {
        unlink($file);
    }
}
echo $checks . " Magento studio acceptance checks passed.\n";
