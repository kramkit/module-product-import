<?php
declare(strict_types=1);

use KramKit\ProductImport\Api\ExchangeInterface;
use KramKit\ProductImport\Model\Runner;
use KramKit\ProductImport\Model\Workflow\Snapshots;
use KramKit\ProductFeed\Model\Artifacts as FeedArtifacts;
use KramKit\ProductFeed\Model\Profiles as FeedProfiles;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\Module\Manager;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || getenv('PRODUCT_IMPORT_TEST_STORE') !== 'disposable') {
    throw new RuntimeException('Use a disposable Magento store without active queue consumers.');
}

require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$state = $om->get(State::class);
$state->emulateAreaCode('adminhtml', static function () use ($om): void {
    $store = $om->get(StoreManagerInterface::class)->getDefaultStoreView();
    $website = (int) $store->getWebsiteId();
    $api = $om->get(ExchangeInterface::class);
    $output = $om->get(ServiceOutputProcessor::class);
    $runner = $om->get(Runner::class);
    $resource = $om->get(ResourceConnection::class);
    $db = $resource->getConnection();
    $snapshots = $om->get(Snapshots::class);
    $directory = $om->get(DirectoryList::class)->getPath(DirectoryList::VAR_DIR) . '/import/kramkit_product_import';
    $suffix = bin2hex(random_bytes(5));
    $filename = 'exchange-' . $suffix . '.json';
    $path = $directory . '/' . $filename;
    $one = 'EX-' . $suffix . '-A';
    $two = 'EX-' . $suffix . '-B';
    $runs = [];
    $feedRun = null;
    $files = null;
    $checks = 0;
    $check = static function (bool $ok, string $message) use (&$checks): void {
        if (!$ok) {
            throw new RuntimeException($message);
        }
        ++$checks;
    };
    $expect = static function (callable $work, int $code) use ($check): void {
        try {
            $work();
        } catch (WebapiException $error) {
            $check($error->getHttpCode() === $code, 'Unexpected exchange HTTP error: ' . $error->getMessage());
            return;
        }
        throw new RuntimeException('Expected exchange validation error.');
    };
    $db->beginTransaction();
    try {
        $apiTestsFeed = $om->get(Manager::class)->isEnabled('KramKit_ProductFeed');
        $feedId = $outboundId = 0;
        if ($apiTestsFeed) {
            $feeds = $om->get(FeedProfiles::class);
            $files = $om->get(FeedArtifacts::class);
            $feedDefinition = ['store_id' => (int) $store->getId(), 'channel' => 'google', 'format' => 'json'];
            $feedId = $feeds->save(['name' => 'Exchange inbound ' . $suffix] + $feedDefinition);
            $outboundId = $feeds->save(['name' => 'Exchange outbound ' . $suffix] + $feedDefinition);
        }
        $profile = $api->save(json_encode([
            'name' => 'Exchange ' . $suffix, 'filename' => $filename, 'website_id' => $website,
            'mode' => 'catalog', 'feed_id' => $outboundId,
        ], JSON_THROW_ON_ERROR));
        $id = $profile->getId();
        $revision = $profile->getRevision();
        $check($id > 0 && $revision === 1 && $api->profile($id)->getFormat() === 'json', 'Profile create and read');
        $check(in_array($id, array_map(static fn ($profile): int => $profile->getId(), $api->profiles($website)), true), 'Website profile listing');
        $expect(fn () => $api->save(json_encode(['id' => $id, 'name' => 'Missing revision'], JSON_THROW_ON_ERROR)), 400);
        $catalog = [
            ['sku' => $one, 'name' => 'Exchange Café ' . $suffix, 'price' => '12.50', 'weight' => '0.5'],
            ['sku' => $two, 'name' => 'Exchange Mug ' . $suffix, 'price' => '18', 'weight' => '0.7'],
        ];
        $contents = json_encode($catalog, JSON_THROW_ON_ERROR);
        if ($apiTestsFeed) {
            $feedRun = $feeds->locked($feedId, static function (array $feed) use ($feeds, $files, $feedId, $contents): int {
                [$run] = $feeds->begin($feed, 'generate');
                $file = $files->create($run, 'feed.json');
                fwrite($file, $contents);
                fclose($file);
                $feeds->finish($feedId, $run, 'published', ['format' => 'json', 'feed_hash' => hash('sha256', $contents)]);
                return $run;
            });
            $delivery = $api->stageFeed($id, $revision, $feedId, $feedRun);
            $check($delivery->getSha256() === hash('sha256', $contents), 'Published Product Feed imports exact verified bytes');
        }
        $delivery = $api->stage($id, $revision, 'native', $contents);
        $check($delivery->getRecords() === 2 && $delivery->getSha256() === hash('sha256', $contents), 'Delivery receipt');
        $expect(fn () => $api->stage($id, $revision, 'native', '{"malformed":}'), 400);
        $check(hash_file('sha256', $path) === $delivery->getSha256(), 'Malformed delivery leaves the previously staged source intact');

        $preview = $api->preview($id, $revision);
        $runs[] = $preview->getId();
        $check($preview->getStatus() === 'queued', 'Preview enqueued');
        $expect(fn () => $api->stage($id, $revision, 'native', $contents), 400);
        $check($api->control($preview->getId(), 'pause')->getStatus() === 'paused', 'Queued preview pauses');
        $check($api->control($preview->getId(), 'resume')->getStatus() === 'queued', 'Paused preview resumes');
        $ready = $runner->work($preview->getId());
        $check($ready['status'] === 'ready', 'Preview ready: ' . $ready['message']);
        $report = $api->report($preview->getId(), 0, 1);
        $serialized = $output->process($report, ExchangeInterface::class, 'report');
        $check(($serialized['run']['status'] ?? '') === 'ready' && ($serialized['rows'][0]['sku'] ?? '') === $one
            && ($serialized['next_cursor'] ?? 0) === 1, 'Native Magento REST output serializer');
        $remaining = $api->report($preview->getId(), $report->getNextCursor(), 1);
        $check($remaining->getRows()[0]->getSku() === $two && $remaining->getNextCursor() === 0, 'Report cursor pagination');
        $check(!array_key_exists('context', $serialized['run']) && !array_key_exists('payload', $serialized['rows'][0]), 'Private state absent from API output');
        $apply = $api->apply($id, $preview->getId());
        $runs[] = $apply->getId();
        $outcome = $runner->work($apply->getId());
        $check($api->run($apply->getId())->getApplied() === 2 && $outcome['status'] === 'completed', 'Reviewed apply: ' . $outcome['message']);
        $check($om->get(ProductRepositoryInterface::class)->get($one, false, 0, true)->getSku() === $one
            && count($api->runs($id)) === 2, 'Catalog write and run history');
        $evidence = $om->get(\KramKit\ProductImport\Model\Integration\SharedCatalog::class);
        $evidence->assertApplied($apply->getId(), [$one, $two]);
        try {
            $evidence->assertApplied($apply->getId(), [strtolower($one)]);
            throw new RuntimeException('A folded SKU was accepted for a case-sensitive assignment.');
        } catch (InvalidArgumentException $error) {
            $check(str_contains($error->getMessage(), 'applied row'), 'Incorrect SKU evidence check.');
        }
        if ($apiTestsFeed) {
            $check($feeds->get($outboundId)['queued'] === 'generate', 'Completed import queues outbound Product Feed generation');
        }
        echo 'Passed ' . $checks . " Magento exchange checks.\n";
    } finally {
        $db->rollBack();
        foreach ($runs as $runId) {
            $snapshots->remove($runId);
        }
        if ($feedRun !== null) {
            $files->remove($feedRun);
        }
        if (is_file($path)) {
            unlink($path);
        }
    }
});
