<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

use Magento\Framework\App\ResourceConnection;

class StockState
{
    /** Protect the observation used to calculate depletion, including an absent source item. */
    public static function assertObserved(array $forecast, array $before): void
    {
        if (($forecast['status'] ?? '') === 'outside_website') {
            return;
        }
        $status = $forecast['current_source_in_stock'] ?? null;
        $actualStatus = $before['is_in_stock'] ?? null;
        if (
            !array_key_exists('current_source_in_stock', $forecast)
            || ($status === null ? null : (string)(int)$status) !== $actualStatus
            || ($status === null) !== (($before['qty'] ?? null) === null)
            || ($status !== null && self::units((float)$forecast['current_source_qty']) !== self::units((float)$before['qty']))
        ) {
            throw new \InvalidArgumentException('Physical inventory changed during sourcing. Preview current availability again.');
        }
    }

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function read(int $id, ?array $skus = null): array
    {
        $state = ['caps' => [], 'stock' => []];
        $db = $this->resource->getConnection();
        foreach ($skus === null ? [null] : array_chunk($skus, 500) as $batch) {
            $stock = $db->select()->from($this->table('stock_state'))->where('policy_id = ?', $id);
            $pool = $db->select()->from(['pool' => $this->table('pool_state')], ['pool_code', 'cap_units'])
                ->joinInner(['stock' => $this->table('stock_state')], 'stock.policy_id = pool.policy_id AND stock.sku_key = pool.sku_key', ['sku'])
                ->where('pool.policy_id = ?', $id);
            if ($batch !== null) {
                $keys = array_map(SnapshotStore::key(...), $batch);
                $stock->where('sku_key IN (?)', $keys);
                $pool->where('pool.sku_key IN (?)', $keys);
            }
            foreach ($db->fetchAll($stock) as $row) {
                $state['stock'][$row['sku']] = [
                    'physical_units' => (int) $row['physical_units'],
                    'entitled_units' => (int) $row['entitled_units'],
                    'depleted_units' => (int) $row['depleted_units'],
                    'supplier_code' => $row['supplier_code'],
                ];
            }
            foreach ($db->fetchAll($pool) as $row) {
                $state['caps'][$row['sku']][$row['pool_code']] = (int) $row['cap_units'];
            }
        }
        return $state;
    }

    public function owns(int $id, array $skus): array
    {
        $db = $this->resource->getConnection();
        $result = [];
        foreach (array_chunk($skus, 500) as $batch) {
            array_push($result, ...$db->fetchCol($db->select()->from($this->table('stock_state'), 'sku')
                ->where('policy_id = ?', $id)->where('sku_key IN (?)', array_map(SnapshotStore::key(...), $batch))));
        }
        return $result;
    }

    public function findConflicts(int $policyId, array $foldedSkus): array
    {
        $db = $this->resource->getConnection();
        $conflicts = [];
        foreach (array_chunk($foldedSkus, 500) as $batch) {
            array_push($conflicts, ...$db->fetchAll($db->select()->from($this->table('stock_state'), ['sku'])
                ->where('policy_id = ?', $policyId)->where('LOWER(sku) IN (?)', $batch)));
        }
        return $conflicts;
    }

    public function persist(int $id, array $stock, array $caps): void
    {
        $db = $this->resource->getConnection();
        foreach (array_chunk($stock, 500, true) as $batch) {
            $items = $pools = [];
            foreach ($batch as $sku => $row) {
                $identity = ['policy_id' => $id, 'sku_key' => SnapshotStore::key((string) $sku)];
                $items[] = $identity + ['sku' => (string) $sku] + $row;
                foreach ($caps[$sku] ?? [] as $pool => $qty) {
                    $pools[] = $identity + ['pool_code' => $pool, 'cap_units' => $qty];
                }
            }
            $db->insertOnDuplicate($this->table('stock_state'), $items, ['physical_units', 'entitled_units', 'depleted_units', 'supplier_code']);
            foreach (array_chunk($pools, 500) as $poolBatch) {
                $db->insertOnDuplicate($this->table('pool_state'), $poolBatch, ['cap_units']);
            }
        }
    }

    public static function reconcile(?array $last, int $physical, int $entitled, bool $mayIncrease): array
    {
        $depleted = $last === null ? 0 : $last['depleted_units'] + max(0, $last['physical_units'] - $physical);
        $increase = $mayIncrease ? max(0, $entitled - ($last['entitled_units'] ?? 0)) : 0;
        return [
            'physical_units' => min(max(0, $entitled - $depleted), $physical + $increase),
            'entitled_units' => $entitled,
            'depleted_units' => $depleted,
        ];
    }

    public static function units(float $qty): int
    {
        return max(0, (int) round($qty * 10000));
    }

    private function table(string $suffix): string
    {
        return $this->resource->getTableName('kramkit_import_supplier_' . $suffix);
    }
}
