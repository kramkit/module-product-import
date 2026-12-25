<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use Magento\Store\Model\StoreManagerInterface;

class Desk
{
    public function __construct(
        private readonly \KramKit\ProductImport\Model\Supplier\Hub $hub,
        private readonly \KramKit\ProductImport\Model\Profiles $profiles,
        private readonly Storage $storage,
        private readonly Analytics $analytics,
        private readonly StoreManagerInterface $stores,
        private readonly Channels $channels
    ) {
    }

    public function overview(int $website, string $supplier, bool $showImports = false): array
    {
        $websites = $this->stores->getWebsites(false);
        if ($website <= 0 && $websites) {
            $website = (int)reset($websites)->getId();
        }
        if (!isset($websites[$website])) {
            throw new \InvalidArgumentException('Choose a storefront website.');
        }
        if ($supplier !== '') {
            Files::validateScope($website, $supplier);
        }
        $db = $this->storage->db();
        $purchases = $db->select()->from($this->storage->table('purchase'), ['reference', 'status', 'supplier_code', 'dispatched_at'])
            ->where('website_id = ?', $website)->order('id DESC')->limit(50);
        $deliveries = $db->select()->from(['d' => $this->storage->table('delivery')], ['channel', 'state', 'attempts', 'attempted_at', 'evidence'])
            ->join(['m' => $this->storage->table('message')], 'm.id = d.message_id', ['reference', 'supplier_code', 'kind'])
            ->where('m.website_id = ?', $website)->where('d.state IN (?)', ['uncertain', 'ready'])->order('d.attempted_at DESC')->limit(50);
        if ($supplier !== '') {
            $purchases->where('supplier_code = ?', $supplier);
            $deliveries->where('m.supplier_code = ?', $supplier);
        }
        $sources = [];
        if ($showImports) {
            $bySupplier = [];
            foreach ($this->profiles->all() as $profile) {
                if ($profile['mode'] === 'supplier' && $profile['website_id'] === $website) {
                    $bySupplier[$profile['policy_id']][$profile['supplier']][] = [
                        'id' => $profile['id'], 'name' => $profile['name'],
                    ];
                }
            }
            foreach ($this->hub->overview() as $source) {
                if ($source['website_id'] === $website && ($supplier === '' || $source['supplier'] === $supplier)) {
                    $sources[] = $source + ['profiles' => $bySupplier[$source['policy_id']][$source['supplier']] ?? []];
                }
            }
        }
        $metrics = $this->analytics->metrics($website);
        if ($supplier !== '') {
            $metrics = array_map(static fn (array $rows): array =>
                array_values(array_filter($rows, static fn (array $row): bool => $row['supplier_code'] === $supplier)), $metrics);
        }
        return [
            'website' => $website, 'websites' => $websites, 'supplier' => $supplier, 'sources' => $sources,
            'channel' => $supplier !== '' ? $this->channels->get($website, $supplier) : [],
            'purchases' => $db->fetchAll($purchases), 'deliveries' => $db->fetchAll($deliveries),
            'deadlines' => $this->analytics->deadlines($website, 50, $supplier),
            'metrics' => $metrics,
        ];
    }
}
