<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Integration;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Completed implements ObserverInterface
{
    public const TOPIC = 'product_import.completed';

    public function __construct(
        private readonly Companions $companions,
        private readonly StoreManagerInterface $stores,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        $run = $observer->getEvent()->getData('run');
        $profile = $observer->getEvent()->getData('profile');
        if (!empty($profile['shadow'])) {
            return;
        }
        if (
            !is_array($run) || !is_array($profile) || (int)($run['id'] ?? 0) < 1
            || !in_array($run['kind'] ?? '', ['apply', 'cron', 'restore', 'trigger', 'chain', 'automation'], true)
        ) {
            return;
        }

        $id = (int)$run['id'];
        if (!empty($profile['webhook_id']) && in_array($run['status'], ['completed', 'skipped', 'failed', 'partial', 'blocked', 'stale'], true)) {
            $this->companions->safely('Webhooks', 'run', $id, fn () => $this->webhook($run, $profile));
        }
        if ($run['status'] !== 'completed' || empty($run['applied'])) {
            return;
        }
        if (!empty($profile['feed_id'])) {
            $this->companions->safely('ProductFeed', 'run', $id, fn () => $this->feed($profile));
        }
        if ((int)($profile['seo_check'] ?? 0) === 1) {
            $this->companions->safely('SeoSuite', 'run', $id, fn () => $this->audit($id, $profile));
        }
    }

    private function feed(array $profile): void
    {
        $profiles = $this->companions->service('KramKit\ProductFeed\Model\Profiles');
        $id = (int)$profile['feed_id'];
        $feed = $profiles->get($id);
        $this->assertStore((int)$feed['definition']['store_id'], $profile);
        if (($feed['queued'] ?? null) !== 'generate') {
            $profiles->task($id, (int)$feed['revision'], 'generate');
        }
    }

    private function webhook(array $run, array $profile): void
    {
        $storeId = (int)$profile['store_id'];
        if ($storeId > 0) {
            $this->assertStore($storeId, $profile);
        } else {
            $this->stores->getWebsite((int)$profile['website_id']);
        }
        $data = [
            'entity_id' => (string)(int)$run['id'],
            'profile_id' => (string)(int)$profile['id'],
            'website_id' => (string)(int)$profile['website_id'],
            'kind' => $run['kind'],
            'status' => $run['status'],
            'total' => (string)(int)$run['total'],
            'applied' => (string)(int)$run['applied'],
            'errors' => (string)(int)$run['errors'],
        ];
        $id = (int)$profile['webhook_id'];
        $storage = $this->companions->service('KramKit\Webhooks\Model\Storage');
        $publisher = $this->companions->service('KramKit\Webhooks\Model\Publisher');
        $catalog = $this->companions->service('KramKit\Webhooks\Model\Event\Catalog');
        $catalog->validateCustomData(self::TOPIC, $data);
        $storage->atomic(function () use ($storage, $publisher, $storeId, $id, $data): void {
            $endpoint = $storage->endpoint($id, true);
            if (
                empty($endpoint['enabled']) || !in_array(self::TOPIC, explode(',', $endpoint['topics']), true)
                || ((int)$endpoint['store_id'] !== 0 && (int)$endpoint['store_id'] !== $storeId)
            ) {
                throw new \InvalidArgumentException('The webhook endpoint is inactive, out of scope or not subscribed.');
            }
            $settingsClass = 'KramKit\Webhooks\Model\Settings';
            $settings = $settingsClass::read($endpoint);
            if ($settings['website_id'] && (int)$settings['website_id'] !== (int)$data['website_id']) {
                throw new \InvalidArgumentException('The webhook endpoint belongs to another website.');
            }
            if ($publisher->write(self::TOPIC, $storeId, [$data], $id) !== 1) {
                throw new \RuntimeException('The webhook result did not enter the selected endpoint queue.');
            }
        });
    }

    private function audit(int $run, array $profile): void
    {
        $audit = $this->companions->service('KramKit\SeoSuite\Model\Audit\Snapshot');
        $storeId = (int)$profile['store_id'];
        $stores = $storeId > 0 ? [$this->assertStore($storeId, $profile)] : array_filter(
            $this->stores->getStores(),
            static fn ($store): bool => $store->isActive() && (int)$store->getWebsiteId() === (int)$profile['website_id']
        );
        if (!$stores) {
            throw new \InvalidArgumentException('No active store view is available for the import website.');
        }
        foreach ($stores as $store) {
            $summary = $audit->forStore($store);
            $this->logger->info('Product Import SEO audit for run {run}, store {store}: {affected} of {checked} pages have findings.', [
                'run' => $run,
                'store' => (int)$store->getId(),
                'checked' => (int)$summary['count'],
                'affected' => (int)$summary['affected'],
            ]);
        }
    }

    private function assertStore(int $storeId, array $profile): object
    {
        $store = $this->stores->getStore($storeId);
        if (
            $storeId < 1 || !$store->isActive() || (int)$store->getWebsiteId() !== (int)$profile['website_id']
            || ((int)$profile['store_id'] > 0 && (int)$profile['store_id'] !== $storeId)
        ) {
            throw new \InvalidArgumentException('The companion target does not match the import store or website.');
        }
        return $store;
    }
}
