<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Shipment as ShipmentResource;

class Storage
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly OrderFactory $orders,
        private readonly OrderResource $orderResource,
        private readonly ShipmentResource $shipmentResource
    ) {
    }

    public function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    public function table(string $name): string
    {
        return $this->resource->getTableName('kramkit_import_fulfillment_' . $name);
    }

    public function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public function reference(): string
    {
        return 'kk-' . bin2hex(random_bytes(16));
    }

    public function transaction(callable $operation): mixed
    {
        $db = $this->db();
        if (
            $db->getTransactionLevel() !== 0
            || $db !== $this->resource->getConnection('sales')
            || $db !== $this->orderResource->getConnection()
            || $db !== $this->shipmentResource->getConnection()
        ) {
            throw new \RuntimeException('Supplier fulfillment requires an independent transaction on the shared Sales database.');
        }
        $db->beginTransaction();
        try {
            $result = $operation();
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            while ($db->getTransactionLevel() > 0) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public function order(int $id, bool $lock = false): Order
    {
        if ($lock) {
            $table = $this->orderResource->getMainTable();
            $this->db()->fetchOne($this->db()->select()->from($table, 'entity_id')->where('entity_id = ?', $id)->forUpdate(true));
        }
        $order = $this->orders->create();
        $this->orderResource->load($order, $id);
        if (!(int)$order->getEntityId()) {
            throw new \InvalidArgumentException('Choose an existing Magento order.');
        }
        return $order;
    }

    public function enroll(int $id, int $websiteId, string $currency, string $createdAt): bool
    {
        return $this->transaction(function () use ($id, $websiteId, $currency, $createdAt): bool {
            $db = $this->db();
            // Both routing paths take the Sales row first, including during a website configuration change.
            $this->order($id, true);
            if (
                $db->fetchOne($db->select()->from($this->resource->getTableName('kramkit_import_order_route'), 'order_id')
                ->where('order_id = ?', $id)->forUpdate(true))
            ) {
                return false;
            }
            $db->insertOnDuplicate($this->table('order'), [
                'order_id' => $id, 'website_id' => $websiteId, 'currency' => $currency, 'created_at' => $createdAt,
                'next_check' => $this->now(),
            ], ['order_id']);
            return true;
        });
    }

    public function find(string $table, array $criteria, bool $lock = false): array
    {
        $select = $this->db()->select()->from($this->table($table));
        foreach ($criteria as $field => $value) {
            $select->where($field . ' = ?', $value);
        }
        return $this->db()->fetchRow($select->forUpdate($lock)) ?: [];
    }

    public function lines(int $orderId): array
    {
        $select = $this->db()->select()->from(['l' => $this->table('line')])
            ->join(['p' => $this->table('purchase')], 'l.purchase_id = p.id', [
                'purchase_status' => 'status', 'supplier_code', 'source_code', 'purchase_country' => 'country',
            ])->where('p.order_id = ?', $orderId)->order('l.id DESC');
        return $this->db()->fetchAll($select);
    }

    public function lockPools(array $keys): array
    {
        $keys = array_unique($keys);
        sort($keys, SORT_STRING);
        $held = [];
        foreach ($keys as $key) {
            $this->db()->insertOnDuplicate($this->table('pool'), ['pool_key' => $key], ['pool_key']);
            $held[$key] = (float)$this->find('pool', ['pool_key' => $key], true)['held_qty'];
        }
        return $held;
    }

    public function adjustPool(string $key, float $delta): void
    {
        $delta = round($delta, 4);
        if ($delta === 0.0) {
            return;
        }
        $db = $this->db();
        $where = [$db->quoteInto('pool_key = ?', $key)];
        if ($delta < 0) {
            $where[] = $db->quoteInto('held_qty >= ?', abs($delta));
        }
        $sqlDelta = $db->quote($delta);
        if ($db->update($this->table('pool'), ['held_qty' => new Expression('held_qty + ' . $sqlDelta)], $where) !== 1) {
            throw new \RuntimeException('Supplier pool balance changed unexpectedly. Review the fulfillment ledger.');
        }
    }

    public function insert(string $table, array $row): int
    {
        $this->db()->insert($this->table($table), $row);
        return (int)$this->db()->lastInsertId($this->table($table));
    }

    public function update(string $table, array $row, array $where): void
    {
        $this->db()->update($this->table($table), $row, $where);
    }

    public function queue(array $purchase, string $kind, array $lines = []): void
    {
        $this->insert('message', [
            'purchase_id' => $purchase['id'],
            'reference' => $kind === 'purchase' ? $purchase['reference'] : $this->reference(),
            'website_id' => $purchase['website_id'],
            'supplier_code' => $purchase['supplier_code'],
            'kind' => $kind,
            'status' => 'queued',
            'payload' => json_encode($lines, JSON_THROW_ON_ERROR),
        ]);
    }
}
