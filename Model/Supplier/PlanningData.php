<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

use Magento\Framework\App\ResourceConnection;

class PlanningData
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SnapshotStore $snapshots
    ) {
    }

    public function options(array $policy, array $skus, int $now): array
    {
        $lookback = $policy['demand_lookback_days'] ?? 30;
        $safetyDays = $policy['safety_stock_days'] ?? 0;
        $demand = $this->averageDemand($policy['website_id'], $skus, $lookback, $now);
        $safety = array_map(static fn (float $daily): int => (int) ceil($daily * $safetyDays) * 10000, $demand);
        return [
            'daily_demand' => $demand,
            'safety' => $safety,
            'history' => $this->costHistory($policy, $skus, $now),
        ];
    }

    public function costHistory(array $policy, array $skus, int $now): array
    {
        return $this->snapshots->averageCosts($policy['id'], $skus, gmdate('Y-m-d H:i:s',
            $now - 86400 * ($policy['cost_lookback_days'] ?? 30)));
    }

    public function addProjection(array $forecast, float $daily, ?int $lead): array
    {
        $salable = $forecast['projected_salable_qty'] ?? null;
        $days = $daily > 0 && $salable !== null ? round($salable / $daily, 2) : null;
        return $forecast + [
            'average_daily_demand' => $daily,
            'days_until_stockout' => $days,
            'stockout_before_next_delivery' => $days === null || $lead === null ? null : $days <= $lead,
            'selected_lead_days' => $lead,
        ];
    }

    private function averageDemand(int $website, array $skus, int $days, int $now): array
    {
        $db = $this->resource->getConnection();
        $orderItems = $this->resource->getTableName('sales_order_item');
        $stores = $this->resource->getTableName('store');
        $results = [];
        foreach (array_chunk($skus, 500) as $batch) {
            $rows = $db->fetchPairs($db->select()->from(['line' => $orderItems], [
                'sku', 'demand' => new \Zend_Db_Expr('SUM(GREATEST(0, line.qty_ordered - COALESCE(line.qty_canceled, 0) - COALESCE(line.qty_refunded, 0)))'),
            ])->joinInner(['store' => $stores], 'line.store_id = store.store_id', [])
                ->where('store.website_id = ?', $website)->where('line.created_at > ?', gmdate('Y-m-d H:i:s', $now - 86400 * $days))
                ->where('line.sku IN (?)', $batch)->where('line.product_type IN (?)', ['simple', 'virtual', 'downloadable'])
                ->group('line.sku'));
            foreach ($rows as $sku => $quantity) {
                $results[$sku] = round((float) $quantity / $days, 6);
            }
        }
        return $results;
    }
}
