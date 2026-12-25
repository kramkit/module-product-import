<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use KramKit\ProductImport\Model\Supplier\EligibleOffers;
use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Model\StoreManagerInterface;

class Analytics
{
    public function __construct(
        private readonly Storage $storage,
        private readonly EligibleOffers $offers,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function report(int $websiteId, int $days = 30, string $country = ''): array
    {
        if ($websiteId < 1 || $days < 1 || $days > 365 || ($country !== '' && !preg_match('/^[A-Z]{2}$/D', $country))) {
            throw new \InvalidArgumentException('Choose a storefront website, a lookback of 1 to 365 days, and an optional ISO country code.');
        }
        $store = $this->stores->getWebsite($websiteId)->getDefaultStore();
        if (!$store) {
            throw new \InvalidArgumentException('The selected Magento website has no default store.');
        }
        $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $db = $this->storage->db();
        $profit = $db->fetchAll($db->select()->from(['l' => $this->storage->table('line')], [
            'allocated_qty' => new Expression('SUM(l.allocated_qty - l.released_qty)'),
            'shipped_qty' => new Expression('SUM(l.shipped_qty)'),
            'rejected_qty' => new Expression('SUM(l.rejected_qty)'),
            'cancellation_pending_qty' => new Expression('SUM(l.cancel_qty)'),
            'estimated_net_revenue' => new Expression('ROUND(SUM(l.shipped_qty * l.unit_revenue), 4)'),
            'estimated_landed_cost' => new Expression('ROUND(SUM(l.shipped_qty * l.unit_cost), 4)'),
            'estimated_gross_profit' => new Expression('ROUND(SUM(l.shipped_qty * (l.unit_revenue - l.unit_cost)), 4)'),
        ])->join(['p' => $this->storage->table('purchase')], 'p.id = l.purchase_id', ['supplier_code'])
            ->join(['o' => $this->storage->table('order')], 'o.order_id = p.order_id', ['currency'])
            ->where('o.website_id = ?', $websiteId)->where('o.created_at >= ?', $since)
            ->group(['p.supplier_code', 'o.currency'])->order(['p.supplier_code', 'o.currency']));
        $demand = $db->fetchAll($db->select()->from(['d' => $this->storage->table('demand')], [
            'sku', 'net_demand' => new Expression('SUM(d.net_demand)'),
            'unallocated_qty' => new Expression('SUM(d.unallocated_qty)'),
        ])->join(['o' => $this->storage->table('order')], 'd.order_id = o.order_id', [])
            ->where('o.website_id = ?', $websiteId)->where('o.created_at >= ?', $since)
            ->group('d.sku')->order('d.sku'));
        $projection = [];
        foreach (array_chunk($demand, 250) as $batch) {
            $projection = array_merge($projection, $this->projection($websiteId, (string)$store->getBaseCurrencyCode(), $country, $days, $batch));
        }
        return [
            'website_id' => $websiteId, 'lookback_days' => $days, 'destination_country' => $country,
            'supplier_profit' => $profit, 'stockout_projection' => $projection,
            'supplier_actual_profit' => $this->actual($websiteId, $since),
            'supplier_performance' => $this->performance($websiteId, $since),
        ];
    }

    private function actual(int $websiteId, string $since): array
    {
        $db = $this->storage->db();
        $latest = $db->select()->from($this->storage->table('settlement'), [
            'line_id', 'latest' => new Expression('MAX(id)'),
        ])->group('line_id');
        return $db->fetchAll($db->select()->from(['l' => $this->storage->table('line')], [
            'shipped_qty' => new Expression('SUM(l.shipped_qty)'),
            'settled_qty' => new Expression('SUM(COALESCE(s.shipped_qty, 0))'),
            'unsettled_qty' => new Expression('SUM(l.shipped_qty - COALESCE(s.shipped_qty, 0))'),
            'actual_net_revenue' => new Expression('SUM(s.revenue)'),
            'actual_supplier_cost' => new Expression('SUM(s.cost)'),
            'actual_additional_cost' => new Expression('SUM(s.fees)'),
            'actual_profit' => new Expression('SUM(s.revenue - s.cost - s.fees)'),
        ])->join(['p' => $this->storage->table('purchase')], 'p.id = l.purchase_id', ['supplier_code'])
            ->join(['o' => $this->storage->table('order')], 'o.order_id = p.order_id', ['currency'])
            ->joinLeft(['a' => $latest], 'a.line_id = l.id', [])
            ->joinLeft(['s' => $this->storage->table('settlement')], 's.id = a.latest', [])
            ->where('o.website_id = ?', $websiteId)->where('o.created_at >= ?', $since)->where('l.shipped_qty > 0')
            ->group(['p.supplier_code', 'o.currency'])->order(['p.supplier_code', 'o.currency']));
    }

    public function metrics(int $websiteId, int $days = 30): array
    {
        if ($websiteId < 1 || $days < 1 || $days > 365) {
            throw new \InvalidArgumentException('Choose a storefront website and a lookback of 1 to 365 days.');
        }
        $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        return [
            'performance' => $this->performance($websiteId, $since),
            'actual' => $this->actual($websiteId, $since),
        ];
    }

    public function performance(int $websiteId, string $since): array
    {
        $db = $this->storage->db();
        $now = $db->quote($this->storage->now());
        $open = 'GREATEST(0, l.allocated_qty - l.released_qty - l.shipped_qty - l.cancel_qty)';
        $overdue = 'CASE WHEN l.due_at < ' . $now . ' THEN ' . $open . ' ELSE 0 END';
        $measured = 'CASE WHEN l.due_at IS NOT NULL THEN l.shipped_qty + l.rejected_qty + (' . $overdue . ') ELSE 0 END';
        return $db->fetchAll($db->select()->from(['l' => $this->storage->table('line')], [
            'shipped_qty' => new Expression('SUM(l.shipped_qty)'),
            'rejected_qty' => new Expression('SUM(l.rejected_qty)'),
            'on_time_shipped_qty' => new Expression('SUM(l.on_time_shipped_qty)'),
            'overdue_open_qty' => new Expression('SUM(' . $overdue . ')'),
            'rated_qty' => new Expression('SUM(' . $measured . ')'),
            'rating_percent' => new Expression('ROUND(100 * SUM(l.on_time_shipped_qty) / NULLIF(SUM(' . $measured . '), 0), 2)'),
        ])->join(['p' => $this->storage->table('purchase')], 'p.id = l.purchase_id', ['supplier_code'])
            ->where('p.website_id = ?', $websiteId)->where('p.dispatched_at >= ?', $since)
            ->where('p.status = ?', 'sent')->group('p.supplier_code')->order('p.supplier_code'));
    }

    public function deadlines(int $websiteId, int $limit = 50, string $supplier = ''): array
    {
        $db = $this->storage->db();
        $open = 'l.allocated_qty - l.released_qty - l.shipped_qty - l.cancel_qty';
        $selection = $db->select()->from(['l' => $this->storage->table('line')], [
            'line_id' => 'id', 'supplier_sku', 'due_at', 'open_qty' => new Expression($open),
        ])->join(['p' => $this->storage->table('purchase')], 'p.id = l.purchase_id', ['reference', 'supplier_code'])
            ->where('p.website_id = ?', $websiteId)->where('p.status = ?', 'sent')
            ->where('l.due_at IS NOT NULL')->where($open . ' > 0')
            ->order(['l.due_at ASC', 'l.id ASC'])->limit(max(1, min($limit, 200)));
        if ($supplier !== '') {
            $selection->where('p.supplier_code = ?', $supplier);
        }
        return $db->fetchAll($selection);
    }

    private function projection(int $websiteId, string $currency, string $country, int $days, array $demand): array
    {
        $offers = $this->offers->forSkus($websiteId, $currency, array_column($demand, 'sku'), $country);
        $keys = array_values(array_unique(array_column(array_merge([], ...array_values($offers)), 'pool_key')));
        $db = $this->storage->db();
        $held = $keys ? $db->fetchPairs($db->select()->from($this->storage->table('pool'), ['pool_key', 'held_qty'])
            ->where('pool_key IN (?)', $keys)) : [];
        $result = [];
        foreach ($demand as $row) {
            $capacity = $lead = [];
            $sku = $row['sku'];
            $daily = round((float)$row['net_demand'] / $days, 6);
            foreach ($offers[$sku] ?? [] as $offer) {
                $key = $offer['pool_key'];
                $available = max(0.0, round((float)$offer['available_qty'] - (float)($held[$key] ?? 0), 4));
                $capacity[$key] = max($capacity[$key] ?? 0.0, $available);
                $lead[] = (int)$offer['lead_days'];
            }
            $free = round(array_sum($capacity), 4);
            $unallocated = (float)$row['unallocated_qty'];
            $stockout = $daily > 0 && $lead ? round(max(0.0, $free - $unallocated) / $daily, 2) : null;
            $soonest = $lead ? min($lead) : null;
            $result[] = [
                'sku' => $sku, 'net_demand' => (float)$row['net_demand'], 'daily_demand' => $daily,
                'open_unallocated_qty' => $unallocated, 'unreserved_supplier_qty' => $lead ? $free : null,
                'days_until_stockout' => $stockout, 'shortest_supplier_lead_days' => $soonest,
                'stockout_within_shortest_lead_time' => $stockout === null ? null : $stockout <= $soonest,
            ];
        }
        return $result;
    }
}
