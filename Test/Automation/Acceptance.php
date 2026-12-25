<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Automation\Engine;
use KramKit\ProductImport\Model\Automation\Health;
use KramKit\ProductImport\Model\Automation\Storage;
use KramKit\ProductImport\Model\Automation\Workflows;
use KramKit\ProductImport\Model\Runner;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Workflow\Snapshots;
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
$resources = $om->get(ResourceConnection::class);
$db = $resources->getConnection();
$profiles = $om->get(Profiles::class);
$runner = $om->get(Runner::class);
$history = $om->get(History::class);
$workflows = $om->get(Workflows::class);
$engine = $om->get(Engine::class);
$storage = $om->get(Storage::class);
$snapshots = $om->get(Snapshots::class);
$website = (int)array_key_first($om->get(StoreManagerInterface::class)->getWebsites());
$var = $om->get(DirectoryList::class)->getPath(DirectoryList::VAR_DIR);
$token = 'Flow' . bin2hex(random_bytes(6));
$now = time();
$checks = 0;
$check = static function (bool $ok, string $reason) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
    ++$checks;
};
$paths = [];
$directories = [];
$imports = [];
$write = static function (string $path, string $data, int $stamp) use (&$paths, &$directories): void {
    $pending = [];
    for ($directory = dirname($path); !is_dir($directory); $directory = dirname($directory)) {
        $pending[] = $directory;
    }
    foreach (array_reverse($pending) as $directory) {
        mkdir($directory, 0700);
        $directories[] = $directory;
    }
    if (file_put_contents($path, $data) === false || !touch($path, $stamp)) {
        throw new RuntimeException('Could not write test workflow data.');
    }
    $paths[] = $path;
};
$db->beginTransaction();
try {
    $inbox = $var . '/import/kramkit_product_import';
    $first = $profiles->save(['name' => $token . ' seed', 'website_id' => $website,
        'filename' => $token . 'Seed.csv', 'mode' => 'upsert'], true);
    $write($inbox . '/' . $first['filename'], "sku,name,description,price,weight,status,qty\n$token,Éclair,Sample,10,1,1,4\n", $now - 90);
    $preview = $runner->preview($first['id'], 'test');
    $imports[] = (int)$preview['id'];
    $check($preview['status'] === 'ready', 'Seed preview did not reach ready status. ' . $preview['message']);
    $seed = $runner->apply($first['id'], (int)$preview['id'], 'test');
    $imports[] = (int)$seed['id'];
    $check($seed['status'] === 'completed', 'Seed product was not created.');
    $step = $profiles->save(['name' => $token . ' prices', 'website_id' => $website,
        'filename' => $token . 'Prices.csv', 'mode' => 'prices'], true);
    $shadow = $profiles->save(['name' => $token . ' shadow', 'website_id' => $website,
        'filename' => $token . 'Shadow.csv', 'mode' => 'prices', 'shadow' => 1], true);
    $input = [
        'name' => $token,
        'expression' => '*/5 * * * *',
        'enabled' => 1,
        'retries' => 1,
        'notify' => 0,
        'steps' => [
            ['profile_id' => $step['id'], 'source' => 'all', 'mask' => 'prices-*.csv', 'archive' => 1],
            ['profile_id' => $shadow['id'], 'source' => 'latest', 'mask' => 'shadow-*.csv'],
        ],
    ];
    $workflow = $workflows->save(0, 0, $input);
    $check($profiles->referenced($step['id']), 'Workflow input was not protected from unmanaged profile edits.');
    $check($storage->workflow($workflow)['credentials'] === null, 'Notifications were enabled by default.');
    $base = $inbox . '/automation/' . $workflow;
    $write($base . '/1/inbox/prices-a.csv', "sku,price\n$token,11\n", $now - 60);
    $write($base . '/1/inbox/prices-b.csv', "sku,price\n$token,12\n", $now - 30);
    $now = (int)strtotime($storage->workflow($workflow)['next_run'] . ' UTC');
    $check(!in_array($workflow, array_map('intval', $storage->due($now - 1)), true)
        && in_array($workflow, array_map('intval', $storage->due($now)), true), 'The workflow was not due at its calculated cron minute.');
    $run = $engine->enqueue($workflow, 'cron', $now, true);
    $check($run > 0 && $engine->enqueue($workflow, 'cron', $now, true) === 0
        && $storage->workflow($workflow)['next_run'] === Storage::date($now + 300), 'The cron occurrence was not advanced exactly once.');
    $engine->tick($run, $workflow, $now);
    $id = $storage->run($run)['state']['import_id'];
    $imports[] = $id;
    $check($id > 0 && $history->summary($id)['kind'] === 'automation', 'Workflow did not submit a normal queued import.');
    $manifest = $storage->run($run)['state']['files'][0];
    $check($runner->automate($step['id'], $step['revision'], 0, 'automation:' . $run . ':0:0:0', $manifest) === $id,
        'A reissued step created another import instead of reusing its receipt.');
    $check($runner->work($id)['status'] === 'completed', 'First matching file was not imported.');
    $engine->tick($run, $workflow, $now + 40);
    $paths[] = $base . '/1/processed/' . $run . '-1-prices-a.csv';
    $directories[] = $base . '/1/processed';
    $check(file_exists(end($paths)) && !file_exists($base . '/1/inbox/prices-a.csv'), 'Processed delivery was not archived.');
    $engine->tick($run, $workflow, $now + 40);
    $id = $storage->run($run)['state']['import_id'];
    $imports[] = $id;
    $check($id > 0 && $runner->work($id)['status'] === 'completed', 'Second matching file was not imported.');
    $engine->tick($run, $workflow, $now + 80);
    $paths[] = $base . '/1/processed/' . $run . '-2-prices-b.csv';
    $check(file_exists(end($paths)), 'Second file was not archived.');
    $engine->tick($run, $workflow, $now + 80);
    $state = $storage->run($run);
    $check($state['status'] === 'backoff' && $state['state']['step'] === 1
        && $state['next_check'] === Storage::date($now + 140), 'A missing dependent delivery did not back off.');
    $engine->tick($run, $workflow, $now + 140);
    $check($storage->run($run)['status'] === 'waiting_file' && $storage->workflow($workflow)['next_run'] === null,
        'The missing dependent delivery did not hold the schedule after its retry allowance.');
    $write($base . '/2/inbox/shadow-a.csv', "sku,price\n$token,14\n", time() - 20);
    $write($base . '/2/inbox/shadow-b.csv', "sku,price\n$token,15\n", time() - 10);
    $resumed = $engine->resume($workflow, $run, 'test', $now + 150);
    $engine->tick($resumed, $workflow, $now + 150);
    $state = $storage->run($resumed)['state'];
    $id = $state['import_id'];
    $imports[] = $id;
    $check($state['step'] === 1 && count($state['files']) === 1 && $state['files'][0]['name'] === 'shadow-b.csv',
        'Resume did not keep the previous checkpoint or choose the newest delivery.');
    $check($runner->work($id)['status'] === 'compared', 'Workflow shadow profile did not stay in comparison mode.');
    $engine->tick($resumed, $workflow, $now + 200);
    $engine->tick($resumed, $workflow, $now + 200);
    $check($storage->run($resumed)['status'] === 'completed' && count($storage->run($resumed)['state']['links']) === 3,
        'Continuation did not finish without replaying prior files.');
    $nextInput = $input;
    $nextInput['channels'] = ['telegram' => ['token' => '1234567:WorkflowVerificationTokenABCDEF', 'chat' => '123456789']];
    $workflows->save($workflow, 1, $nextInput);
    $saved = $storage->workflow($workflow);
    $check(strpos($saved['credentials'], 'WorkflowVerificationToken') === false
        && $saved['definition']['channels'] === ['telegram'], 'Workflow destinations were not encrypted.');
    try {
        $workflows->save($workflow, 2, ['expression' => '78 * * * *'] + $nextInput);
        throw new RuntimeException('Invalid workflow cron was saved.');
    } catch (InvalidArgumentException) {
        $check((int)$storage->workflow($workflow)['revision'] === 2 && $storage->workflow($workflow)['credentials'] === $saved['credentials'],
            'Invalid validation changed the working workflow.');
    }
    $health = $om->get(Health::class)->inspect();
    $check(count($health['profiles']) >= 3 && array_key_exists('suppliers', $health), 'Integration health omitted profile or supplier checks.');
} finally {
    foreach (array_unique(array_filter($imports)) as $id) {
        $snapshots->remove($id);
    }
    foreach (array_unique($paths) as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    usort($directories, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    foreach (array_unique($directories) as $directory) {
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
    $db->rollBack();
}
echo 'Workflow acceptance checks passed: ' . $checks . PHP_EOL;
