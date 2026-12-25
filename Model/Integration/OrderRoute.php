<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Integration;

use KramKit\ProductImport\Model\Profiles;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;

class OrderRoute implements ObserverInterface
{
    public function __construct(
        private readonly Companions $companions,
        private readonly Profiles $profiles,
        private readonly RouteLedger $ledger,
        private readonly ResourceConnection $resources,
        private readonly StoreManagerInterface $stores,
        private readonly \KramKit\ProductImport\Model\Fulfillment\Config $fulfillment
    ) {
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        $id = is_object($order) ? (int)$order->getEntityId() : 0;
        if ($id > 0) {
            $this->companions->safely('OrderExport', 'order', $id, fn () => $this->route($order, $id));
        }
    }

    private function route(object $order, int $id): void
    {
        $now = time();
        $createdAt = $order->getCreatedAt();
        $created = $createdAt ? strtotime($createdAt . ' UTC') : false;
        $storeId = (int)$order->getStoreId();
        if (
            $storeId < 1 || $created === false || $created > $now || $created <= $now - RouteLedger::ORDER_MAX_AGE
            || !in_array($order->getState(), ['new', 'processing'], true)
        ) {
            return;
        }
        $store = $this->stores->getStore($storeId);
        if (!$store->isActive() || (int)$store->getWebsiteId() < 1) {
            return;
        }
        $skus = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $sku = $item->getSku();
            if (!is_string($sku) || $sku === '' || !in_array($item->getProductType(), ['simple', 'virtual', 'downloadable'], true)) {
                return;
            }
            $skus[] = $sku;
        }
        if (!$skus) {
            return;
        }
        $website = (int)$store->getWebsiteId();
        if ($this->fulfillment->isEnabled($website)) {
            return;
        }
        $this->ledger->enqueueOnce($id, $now, function () use ($id, $storeId, $website, $skus, $now): bool {
            $route = $this->ledger->route($website, $skus, $now);
            if (!$route) {
                return false;
            }
            $profile = $this->profile($website, $route);
            if (!$profile) {
                return false;
            }
            $this->enqueue((int)$profile['export_id'], $id, $storeId);
            return true;
        });
    }

    private function profile(int $website, array $route): ?array
    {
        $profiles = array_values(array_filter(
            $this->profiles->all(),
            static fn (array $p): bool => $p['mode'] === 'supplier' && empty($p['shadow']) && (int)$p['store_id'] === 0
                && (int)$p['website_id'] === $website && (int)$p['policy_id'] === $route['policy_id']
                && $p['supplier'] === $route['supplier'] && (int)$p['export_id'] > 0
        ));
        if (count($profiles) > 1) {
            throw new \InvalidArgumentException('More than one import profile opted in for the routed supplier.');
        }
        if (!$profiles) {
            return null;
        }
        $profile = $profiles[0];
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('kramkit_import_profile');
        $revision = $db->fetchOne($db->select()->from($table, 'revision')
            ->where('id = ?', (int)$profile['id'])->forUpdate(true));
        return (int)$revision === (int)$profile['revision'] ? $profile : null;
    }

    private function enqueue(int $profile, int $order, int $store): void
    {
        $storage = $this->companions->service('KramKit\OrderExport\Model\Storage');
        if ($storage->db() !== $this->resources->getConnection()) {
            throw new \RuntimeException('Supplier routing and Order Export must share the database connection.');
        }
        $head = $storage->head($profile, true);
        $revision = (int)$head['revision'];
        $definition = $storage->profile($profile, $revision);
        if (
            !$head['enabled'] || ($definition['entity'] ?? '') !== 'order'
            || !in_array($store, array_map('intval', $definition['store_ids'] ?? []), true)
        ) {
            throw new \InvalidArgumentException('The enabled Order Export profile must explicitly include this store and export orders.');
        }
        $queue = $this->companions->service('KramKit\OrderExport\Model\Queue');
        $queue->enqueue($profile, 'supplier/import', [$order], $revision);
    }
}
