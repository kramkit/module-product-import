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
    $check($run['status'] === 'ready', 'Preview blocked. ' . $run['message']);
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
    $p = $create('Catalog', ['mode' => 'upsert']);
    $long = str_repeat('Café ', 100);
    $put($p, "sku,name,description,price,weight,qty\n$one,First,Text,10,1,4\n$two,First,Text,10,1,5\n");
    $check($review($p)['status'] === 'blocked', 'Two new SKUs claimed the same URL.');
    $put($p, "sku,name,description,price,weight,qty\n$one,First,{$long}old,10,1,4\n$two,Second,Text,10,1,5\n");
    $new = $commit($p);
    $put($p, "sku,name,description,price,weight,qty\n$one,First,Text,10,1,4\n{$two}X,Second,Text,10,1,5\n");
    $check($review($p)['status'] === 'blocked', 'An existing URL was not detected.');
    $check($undo($new, [1])['status'] === 'blocked', 'Create reversal must require manual review.');
    $put($p, "sku,name,description,price,weight,qty\n$one,First,Updated,10,1,4\n$two,Second,Text,10,1,5\n");
    $update = $commit($p);
    $check($history->get($update)['rows'][0]['changes']['description']['from'] === $long . 'old', 'Before value was truncated.');
    $reverse = $undo($update, [1]);
    $check($reverse['status'] === 'ready' && $reverse['rows'][0]['changes']['description']['to'] === $long . 'old', 'Description reversal was incomplete.');
    $check($runner->apply($p['id'], (int)$reverse['id'], 'test')['status'] === 'completed', 'Reversal failed.');
    $p = $create('Stock', ['mode' => 'stock','max_unavailable' => 0,'max_qty_change' => 20,'max_age_minutes' => 10]);
    $header = "sku,qty,is_in_stock\n";
    $first = $header . "$one,7,1\n$two,8,1\n";
    $put($p, $first);
    $changed = $commit($p);
    $check($history->get($changed, 2, 1)['rows'][0]['sku'] === $two, 'Wrong page.');
    $check($review($p)['unchanged'] == 2, 'Repeat not idempotent.');
    foreach (
        [
        $header . "$one,7,0\n$two,8,1\n" => 'Positive stock was made unavailable.',
        $header . "$one,7,1\n$one,6,1\n" => 'Duplicate across batches.',
        $header . "$one,7,1\n" => 'Incomplete snapshot.',
        $header . "$one,78,1\n$two,8,1\n" => 'Excessive quantity change.',
        "sku,qty,renamed\n$one,7,1\n$two,8,1\n" => 'Missing header.',
        ] as $bad => $reason
    ) {
        $put($p, $bad);
        $check($review($p)['status'] === 'blocked', $reason);
    }
    $path = $put($p, $header . "$one,9,1\n$two,8,1\n");
    touch($path, time() - 3600);
    $check($review($p)['status'] === 'blocked', 'Old inbox file.');
    touch($path);
    $commit($p);
    $check($undo($changed, [1])['status'] === 'blocked', 'A later edit was reversible.');
    $check($undo($changed, [2])['status'] === 'ready', 'Unrelated SKU prevented selective reversal.');
    $put($p, $first);
    $check($review($p)['status'] === 'blocked', 'Replayed snapshot.');
    $p = $create('Prices', ['mode' => 'prices','version_column' => 'version','mapping' => ['sku' => 'id','price' => 'cost'],
        'transforms' => ['price' => [['op' => 'currency','value' => 2],['op' => 'markup','value' => 20],['op' => 'round','value' => 2]]]]);
    $put($p, "id,cost,version\n$one,7,4\n$two,6,4\n");
    $price = $commit($p);
    $check($history->get($price)['rows'][0]['changes']['price']['to'] === '16.8', 'Wrong formula.');
    foreach ([[3,3],[4,4],[5,6]] as [$v1,$v2]) {
        $put($p, "id,cost,version\n$one,9,$v1\n$two,8,$v2\n");
        $check($review($p)['status'] === 'blocked', 'Invalid supplier version was accepted.');
    }
    $p = $create('MultiPrice', ['mode' => 'prices', 'batch_size' => 25]);
    $put($p, "sku,price\n$one,18.1234\n$two,11.67\n");
    $preview = $review($p);
    $check($preview['status'] === 'ready' && (int)$preview['updated'] === 2, 'Multi-price preview failed.');
    $check($history->slice((int)$preview['id'], 0, 1, true)[0]['payload'] === null, 'Preview retained a work payload.');
    $prices = $runner->apply($p['id'], (int)$preview['id'], 'test');
    $check($prices['status'] === 'completed' && (int)$prices['applied'] === 2, 'Multi-price save failed.');
    $check($review($p)['unchanged'] == 2, 'Different decimal prices were not stored exactly.');
    $restore = $undo((int)$prices['id'], [2, 1]);
    $check($restore['status'] === 'ready' && array_column($restore['rows'], 'original') === [1, 2], 'Selected rows lost their order.');
    $check($runner->apply($p['id'], (int)$restore['id'], 'test')['status'] === 'completed', 'Multi-price rollback failed.');
    $check($undo((int)$prices['id'], [999999])['status'] === 'blocked', 'Missing selection accepted.');
    $p = $create('MultiStock', ['mode' => 'stock', 'batch_size' => 25]);
    $put($p, $header . "$one,11,0\n$two,21,1\n");
    $stock = $commit($p);
    $check($review($p)['unchanged'] == 2, 'Per-SKU quantities and flags were not saved.');
    $check(count($history->workPage($stock, 0, 2)) === 2, 'Write page lost a row.');
    $partial = $undo($stock, [2]);
    $check($partial['status'] === 'ready' && (int)$partial['total'] === 1 && $partial['rows'][0]['sku'] === $two, 'Sparse reversal included an extra row.');
    $check($runner->apply($p['id'], (int)$partial['id'], 'test')['status'] === 'completed', 'Sparse reversal failed.');
    $partialCheck = $review($p);
    $check($partialCheck['unchanged'] == 1 && $partialCheck['updated'] == 1, 'Sparse reversal touched the wrong product.');
    $p = $create('Warehouses', ['mode' => 'stock', 'batch_size' => 3]);
    $sources = [$token . '-A', $token . '-B', $token . '-C', $token . '-D'];
    foreach ($sources as $code) {
        $db->insert($r->getTableName('inventory_source'), ['source_code' => $code,
            'name' => $code, 'country_id' => 'US', 'postcode' => '10001', 'enabled' => 1]);
    }
    [$a, $b, $c, $d] = $sources;
    $input = "sku,source_code,qty\n$one,$a,12\n$one,$b,13\n$one,$c,14\n";
    $put($p, $input . "$one,$b,88\n");
    $check($review($p)['status'] === 'blocked', 'A duplicate warehouse escaped the previous report group.');
    $put($p, $input . "$one,$d,15\n$two,$a,16\n");
    $preview = $review($p);
    $id = (int)$preview['id'];
    $check($preview['status'] === 'ready' && count($preview['rows']) === 5, 'Grouped preview lost source rows.');
    $check(array_column($history->get($id, 2, 2)['rows'], 'source_code') === [$c, $d], 'Wrong page across a group boundary.');
    $check(array_column($history->slice($id, 1, 2), 'row') === [2, 3], 'A partial group was skipped.');
    $check(array_column($history->trace($one, 0, 3), 'report') === array_map(static function ($row) {
        unset($row['applied']);
        return $row;
    }, array_slice($preview['rows'], 0, 3)), 'Trace did not expand the selected SKU.');
    $check(substr_count($history->csv($id), "\n") === 6, 'The exported report omitted source items.');
    $firstStock = $runner->apply($p['id'], $id, 'test');
    $check($firstStock['status'] === 'completed' && $firstStock['applied'] == 5, 'Adding new sources failed.');
    $put($p, "sku,source_code,qty\n$one,$a,22\n$one,$b,23\n$one,$c,24\n$one,$d,25\n$two,$a,26\n");
    $changedStock = $commit($p);
    $check($review($p)['unchanged'] == 5, 'Existing sources were written to the wrong SKU or warehouse.');
    $revert = $undo($changedStock, [5, 2]);
    $check(array_column($revert['rows'], 'original') === [2, 5], 'Wrong sparse source positions.');
    $check($runner->apply($p['id'], (int)$revert['id'], 'test')['applied'] == 2, 'Could not restore the selected sources.');
    $check($review($p)['unchanged'] == 3, 'The source reversal changed unrelated warehouses.');
    $queued = $history->start($p, 'preview', 'test');
    $check($runner->control($queued, 'pause')['status'] === 'paused', 'Pause failed.');
    $check($runner->control($queued, 'cancel')['status'] === 'cancelled', 'Cancel failed.');
    $check($runner->work($queued)['status'] === 'cancelled', 'Cancelled job executed.');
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
echo $checks . " workflow acceptance checks passed.\n";
