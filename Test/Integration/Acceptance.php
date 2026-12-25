<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Runner;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\InventoryApi\Api\Data\SourceInterfaceFactory;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('PRODUCT_IMPORT_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento installation with workers stopped.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resources = $om->get(ResourceConnection::class);
$db = $resources->getConnection();
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$history = $om->get(History::class);
$products = $om->get(ProductRepositoryInterface::class);
$website = (int)array_key_first($om->get(StoreManagerInterface::class)->getWebsites());
$token = 'TEST-' . bin2hex(random_bytes(6));
$inbox = $om->get(DirectoryList::class)->getPath(DirectoryList::VAR_DIR) . '/import/kramkit_product_import';
$files = $directories = [];
$count = 0;
$check = static function (bool $ok, string $reason) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
    ++$count;
};
$rejected = static function (callable $call) use ($check): void {
    try {
        $call();
    } catch (InvalidArgumentException) {
        $check(true, 'Rejected unsafe action');
        return;
    }
    $check(false, 'Expected the operation to be rejected.');
};
$save = static function (string $format, string $mode, array $options = []) use ($profiles, $website, $token): array {
    return $profiles->save($options + [
        'filename' => $token . '-' . $mode . '.' . $format,
        'name' => $token . ' ' . $mode,
        'mode' => $mode,
        'website_id' => $website,
    ], true);
};
$write = static function (array $profile, string $contents) use ($inbox, &$files): void {
    $file = $inbox . '/' . $profile['filename'];
    if (!isset($files[$file]) && (file_exists($file) || is_link($file))) {
        throw new RuntimeException('Fixture filename collision.');
    }
    $files[$file] = true;
    file_put_contents($file, $contents);
};
$preview = static fn (array $p) => $runner->preview($p['id'], 'test');
$apply = static fn (array $p, array $run) => $runner->apply($p['id'], (int)$run['id'], 'test');
$stock = static function (string $sku) use ($om): array {
    $items = [];
    foreach ($om->get(GetSourceItemsBySkuInterface::class)->execute($sku) as $item) {
        $items[$item->getSourceCode()] = [(float)$item->getQuantity(), (int)$item->getStatus()];
    }
    return $items;
};
$profileTable = $resources->getTableName('kramkit_import_profile');
$runTable = $resources->getTableName('kramkit_import_run');
if (
    !$website || $db->getTransactionLevel() || $db->fetchOne(
        $db->select()->from($runTable, 'id')->where('status = ?', 'running')
    )
) {
    throw new RuntimeException('Use an idle disposable store with a website.');
}
$db->beginTransaction();
try {
    foreach ([dirname($inbox), $inbox] as $dir) {
        if (!is_dir($dir)) {
            mkdir($dir, 0750);
            $directories[] = $dir;
        }
    }
    $catalog = $save('csv', 'upsert');
    $rejected(fn () => $save('csv', 'upsert'));
    $rejected(fn () => $profiles->save(['schedule' => 15] + $catalog, false));
    $write($catalog, "sku,name,price,weight,qty\n$token,Café $token,10.00,0.4,12\n");
    $first = $preview($catalog);
    $check($first['status'] === 'ready' && (int)$first['created'] === 1, 'Expected a create plan.');
    $check(!$db->fetchOne($db->select()->from($resources->getTableName('catalog_product_entity'), 'entity_id')
        ->where('sku = ?', $token)), 'A dry run wrote product data.');
    $check((int)$apply($catalog, $first)['applied'] === 1, 'Could not create a product.');
    $rejected(fn () => $apply($catalog, $first));
    $check((int)$preview($catalog)['unchanged'] === 1, 'The creation was not idempotent.');
    $product = $products->get($token, false, 0, true);
    $check((int)$product->getStatus() === 2 && (float)$product->getPrice() === 10.0, 'Product defaults changed.');
    $check($stock($token)['default'] === [12.0, 1], 'Default source mismatch.');
    $prices = $save('json', 'prices', ['max_price_change' => 20, 'mapping' => ['sku' => 'ref', 'price' => 'cost']]);
    $write($prices, '[{"ref":"' . $token . '","cost":11},{"ref":"=1+2","cost":-1}]');
    $invalid = $preview($prices);
    $check($invalid['status'] === 'blocked' && (int)$invalid['errors'] === 1, 'An invalid batch was approved.');
    $rejected(fn () => $apply($prices, $invalid));
    $check(str_contains($history->csv((int)$invalid['id']), "'=1+2"), 'Spreadsheet formula was not escaped.');
    $write($prices, '[{"ref":"' . $token . '","cost":20}]');
    $check($preview($prices)['status'] === 'blocked', 'Missed price change limit.');
    $write($prices, '[{"ref":"' . $token . '","cost":11}]');
    $review = $preview($prices);
    $write($prices, '[{"ref":"' . $token . '","cost":12,"name":"Ignore"}]');
    $check($apply($prices, $review)['status'] === 'stale', 'A changed file was accepted.');
    $review = $preview($prices);
    $modified = $profiles->save($prices, true);
    $rejected(fn () => $profiles->save($prices, true));
    $check($apply($modified, $review)['status'] === 'stale', 'A stale revision was accepted.');
    $review = $preview($modified);
    $history->set((int)$review['id'], ['created_at' => gmdate('Y-m-d H:i:s', time() - 2000)]);
    $check($apply($modified, $review)['status'] === 'stale', 'An expired approval was accepted.');
    $old = $preview($catalog);
    $check($apply($modified, $preview($modified))['status'] === 'completed', 'Price write failed.');
    $check($apply($catalog, $old)['status'] === 'stale', 'A stale catalog plan was accepted.');
    $product = $products->get($token, false, 0, true);
    $check((float)$product->getPrice() === 12.0 && $product->getName() === 'Café ' . $token, 'Price scope failed.');
    $source = $om->get(SourceInterfaceFactory::class)->create();
    $source->setSourceCode($token);
    $source->setCountryId('GB');
    $source->setName('Test depot ' . $token);
    $source->setPostcode('W1A 1AA');
    $source->setEnabled(true);
    $om->get(SourceRepositoryInterface::class)->save($source);
    $p = $save('xml', 'stock', ['schedule' => 15, 'max_zero_stock' => 0]);
    $row = "<product><sku>$token</sku><qty>2.75</qty><source_code>$token</source_code></product>";
    $write($p, "<products>$row$row</products>");
    $check($preview($p)['status'] === 'blocked', 'Missed duplicate inventory row.');
    $write($p, "<products><product><sku>$token</sku><qty>0</qty></product></products>");
    $check($preview($p)['status'] === 'blocked', 'Missed zero-stock limit.');
    $write($p, "<products>$row<product><sku>$token</sku><qty>4</qty></product></products>");
    $rejected(fn () => $profiles->save(['schedule' => 0] + $p, false));
    $check($runner->scheduled($p['id']) === null, 'A scheduled task ran early.');
    foreach (['completed', 'skipped'] as $status) {
        $db->update($profileTable, ['next_run' => '2000-01-01 00:00:00'], ['id = ?' => $p['id']]);
        $check($runner->scheduled($p['id'])['status'] === $status, 'Unexpected scheduled status.');
    }
    $items = $stock($token);
    $check($items['default'] === [4.0, 1] && $items[$token] === [2.75, 1], 'Source separation failed.');
    $check((int)$preview($p)['unchanged'] === 2, 'Repeated inventory snapshot changed values.');
} finally {
    while ($db->getTransactionLevel() > 0) {
        $db->rollBack();
    }
    foreach (array_keys($files) as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    foreach (array_reverse($directories) as $dir) {
        rmdir($dir);
    }
}
$check(!$db->fetchOne($db->select()->from($profileTable, 'id')->where('filename LIKE ?', $token . '%')), 'Fixture remained.');
echo $count . " Magento acceptance checks passed.\n";
