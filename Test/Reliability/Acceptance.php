<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Governance\Access;
use KramKit\ProductImport\Model\Governance\AdminTrail;
use KramKit\ProductImport\Model\Governance\Approval;
use KramKit\ProductImport\Model\Governance\Storefront;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Insight\Review;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Runner;
use KramKit\ProductImport\Model\Workflow\Snapshots;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\User;

if (PHP_SAPI !== 'cli' || getenv('PRODUCT_IMPORT_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento installation without active consumers.');
}
require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$om->configure($om->get(Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('adminhtml'));
$r = $om->get(ResourceConnection::class);
$db = $r->getConnection();
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$history = $om->get(History::class);
$snapshots = $om->get(Snapshots::class);
$review = $om->get(Review::class);
$approval = $om->get(Approval::class);
$access = $om->get(Access::class);
$latency = $om->get(Storefront::class);
$session = $om->get(Session::class);
$sessionAs = static fn (int $id) => $session->setUser($om->create(User::class)->setId($id));
$web = (int)array_key_first($om->get(StoreManagerInterface::class)->getWebsites());
$dir = BP . '/var/import/kramkit_product_import';
$token = 'REL' . bin2hex(random_bytes(5));
$checks = 0;
$check = static function (bool $ok, string $reason) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
    ++$checks;
};
$reject = static function (callable $action, string $message) use ($check): void {
    try {
        $action();
    } catch (InvalidArgumentException $error) {
        $check(str_contains($error->getMessage(), $message), $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection for ' . $message);
};
$old = getenv('MAGENTO_DC__OVERRIDE');
$configure = static function (array $controls) use ($old, $om): void {
    $settings = ['kramkit_import_controls' => $controls] + json_decode($old ?: '{}', true, 64, JSON_THROW_ON_ERROR);
    putenv('MAGENTO_DC__OVERRIDE=' . json_encode($settings, JSON_THROW_ON_ERROR));
    $om->get(DeploymentConfig::class)->resetData();
};
$create = static fn (string $name, array $data) => $profiles->save($data + [
    'name' => $name, 'website_id' => $web, 'filename' => $token . $name . '.csv', 'batch_size' => 1,
], true);
$files = [];
$publish = static function (array $profile, string $content) use ($dir, &$files): void {
    $path = $dir . '/' . $profile['filename'];
    $files[$path] = true;
    file_put_contents($path, $content);
    clearstatcache(true, $path);
};
$db->beginTransaction();
try {
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $seed = $create('Seed', ['mode' => 'upsert']);
    $publish($seed, "sku,name,price,weight,status,qty\n$token,Item $token,10,1,1,5\n");
    $preview = $runner->preview($seed['id'], 'test');
    $seedRun = $runner->apply($seed['id'], (int)$preview['id'], 'test');
    $check($seedRun['status'] === 'completed', $seedRun['message']);
    $p = $create('Prices', ['mode' => 'prices', 'workers' => 2, 'max_price_change' => 100]);
    $id = $p['id'];
    $fixed = $create('Fixed', ['mode' => 'stock', 'mapping' => ['sku' => 'sku', 'qty' => 'qty']]);
    $dynamic = $create('Dynamic', ['mode' => 'stock']);
    $accounts = ['admin:701' => ['profiles' => [$id, $fixed['id'], $dynamic['id']], 'websites' => [$web], 'sources' => ['default']]];
    $configure(['accounts' => $accounts, 'dual_approval' => [$id]]);
    $sessionAs(701);
    $check($access->actor() === 'admin:701', 'Wrong administrative identity.');
    $check(array_column($profiles->all(), 'id') === [$fixed['id'], $id], 'Profile or source visibility is incorrect.');
    $reject(fn () => $access->website($web + 1), 'outside');
    $reject(fn () => $profiles->get($seed['id']), 'outside');
    $reject(fn () => $profiles->get($dynamic['id']), 'outside');
    $reject(fn () => $profiles->save($p, true), 'all import profiles');
    $reject(fn () => $history->summary((int)$seedRun['id']), 'not found');
    $check(!$history->trace($token), 'A scoped account could read a hidden SKU trace.');
    $reject(fn () => $runner->preview($id, 'admin:701', true, 2), 'revision');
    $reject(fn () => $runner->automate($id, 1, 0, 'automation:1:1:1:1', null), 'critical');
    foreach ([11,12,13] as $next) {
        $sessionAs(701);
        $publish($p, "sku,price\n$token,$next\n");
        $run = $runner->preview($id, 'admin:701');
        $check($run['status'] === 'ready', $run['message']);
        $ref = (int)$run['id'];
        $reject(fn () => $runner->apply($id, $ref, 'admin:701'), 'critical');
        $approval->approve($ref);
        $check($approval->reviewer($run) === 'admin:701', 'Missing review.');
        $reject(fn () => $runner->apply($id, $ref, 'admin:701'), 'critical');
        $reject(fn () => $runner->apply($id, $ref, 'admin:702'), 'critical');
        $sessionAs(702);
        $task = $runner->apply($id, $ref, 'admin:702', true);
        $session->unsUser();
        $done = $runner->work((int)$task['id']);
        $check($done['status'] === 'completed', 'Queued approval failed. ' . $done['message']);
    }
    $publish($p, "sku,price\n$token,20\n");
    $run = $runner->preview($id, 'test');
    $rows = $review->annotate($run, $run['rows']);
    $check(($rows[0]['history_flags']['price']['median'] ?? 0) === 12.0, 'Missing historical price alert.');
    $hints = $review->sample([['item' => $token], ['item' => $token]], []);
    $check(($hints[0]['matches']['sku'] ?? 0) === 2, 'SKU sample recognition failed.');
    $candidate = $review->drift(['columns' => ['sku','rate'], 'suggestions' => ['prices' => ['price' => 'rate']],
        'insights' => []], $p);
    $check($candidate === [['field' => 'price','missing' => 'price','candidates' => ['rate']]], 'Wrong mapping repair.');
    $sessionAs(701);
    $trail = $om->get(AdminTrail::class);
    $request = $om->get(Magento\Framework\App\RequestInterface::class);
    $request->setControllerName('manage')->setActionName('policies')->setParam('token', 'private');
    $result = $trail->aroundDispatch($om->get(KramKit\ProductImport\Controller\Adminhtml\Manage\Policies::class),
        static fn () => throw new RuntimeException('Restricted admin controller executed.'), $request);
    $sessionAs(702);
    $entry = $trail->page()[0];
    $check($entry['outcome'] === 'denied' && !str_contains($entry['targets'], 'private'), 'Missing or unsafe admin audit.');
    $om->get(\KramKit\ProductImport\Api\ExchangeInterface::class)->profile($id);
    $entry = $trail->page()[0];
    $check($entry['action'] === 'exchange/profile' && $entry['outcome'] === 'returned'
        && $entry['actor'] === 'admin:702', 'Exchange activity was not recorded.');
    $configure(['latency' => ['budget_ms' => 100, 'minimum_samples' => 2]]);
    $latency->record(200);
    $latency->record(300);
    $check($latency->status()['paused'] && (int)$latency->status()['average_ms'] === 250, 'Latency budget is incorrect.');
    $pressure = $om->create(Storefront::class);
    $controlled = $om->create(Runner::class, ['storefront' => $pressure]);
    $paused = $controlled->preview($id, 'admin:702');
    $check($paused['status'] === 'paused' && str_contains($paused['message'], 'response time'), 'No automatic pause.');
    $configure([]);
    $controlled->control((int)$paused['id'], 'resume');
    $check($controlled->work((int)$paused['id'])['status'] === 'ready', 'Cannot resume after latency recovers.');
} finally {
    $session->unsUser();
    putenv($old === false ? 'MAGENTO_DC__OVERRIDE' : 'MAGENTO_DC__OVERRIDE=' . $old);
    $om->get(DeploymentConfig::class)->resetData();
    foreach ($db->fetchCol($db->select()->from(['r' => $r->getTableName('kramkit_import_run')], 'id')
        ->join(['p' => $r->getTableName('kramkit_import_profile')], 'r.profile_id = p.id', [])
        ->where('p.filename LIKE ?', $token . '%')) as $runId) {
        $snapshots->remove((int)$runId);
    }
    $db->rollBack();
    foreach (array_keys($files) as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
echo $checks . " reliability checks passed.\n";
