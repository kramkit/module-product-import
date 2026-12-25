<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Integration;

use KramKit\ProductImport\Model\Supplier\Hub;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;
use Throwable;

class RouteLedger
{
    private const ROUTES = 'kramkit_import_supplier_route';
    private const RECEIPTS = 'kramkit_import_order_route';
    public const ORDER_MAX_AGE = 86400;

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Magento and the supplier snapshot still share the enclosing write transaction. */
    public function afterCommit(Hub $subject, mixed $result, array $proposal): void
    {
        $id = (int)$proposal['state']['policy_id'];
        try {
            $db = $this->resources->getConnection();
            if (!$db->getTransactionLevel()) {
                throw new \LogicException('A supplier route must be recorded in the import transaction.');
            }
            $policy = $subject->get($id);
            $revision = (int)$proposal['state']['revision'];
            if ($revision !== (int)$policy['revision']) {
                return;
            }
            $snapshots = $this->snapshots($id);
            $snapshotKey = $this->snapshotKey($snapshots);
            $validUntil = $this->validUntil($policy, $snapshots, (int)$proposal['state']['incoming']['received']);
            $table = $this->resources->getTableName(self::ROUTES);
            $db->delete($table, ['policy_id = ?' => $id]);
            if ($validUntil <= time()) {
                return;
            }

            $routes = [];
            foreach ($proposal['decisions'] as $decision) {
                $supplier = self::winner($decision);
                $decisionExpiry = $validUntil;
                foreach ($decision['offers'] ?? [] as $offer) {
                    if (in_array($offer['reason'], ['pool_representative', 'shared_pool_duplicate'], true)) {
                        $decisionExpiry = min($decisionExpiry, (int) strtotime($offer['valid_until'] . ' UTC'));
                    }
                }
                if ($supplier !== null && $decisionExpiry > time()) {
                    $routes[] = [
                        'policy_id' => $id,
                        'policy_revision' => $revision,
                        'snapshot_key' => $snapshotKey,
                        'sku_key' => hash('sha256', $decision['sku']),
                        'website_id' => (int)$policy['website_id'],
                        'supplier_code' => $supplier,
                        'valid_until' => gmdate('Y-m-d H:i:s', $decisionExpiry),
                    ];
                }
                if (count($routes) >= 500) {
                    $db->insertMultiple($table, $routes);
                    $routes = [];
                }
            }
            if ($routes) {
                $db->insertMultiple($table, $routes);
            }
        } catch (Throwable $error) {
            $this->logger->warning('Could not record supplier order routes for policy #{id} ({type}).', [
                'id' => $id,
                'type' => $error::class,
            ]);
        }
    }

    private static function winner(array $decision): ?string
    {
        $winner = $decision['selected_supplier'];
        if ($winner === null || $winner === '' || (float)$decision['qty'] <= 0) {
            return null;
        }
        $suppliers = array_unique(array_column(array_filter(
            $decision['pools'],
            static fn (array $pool): bool => $pool['selected'] === true
        ), 'supplier'));
        return array_values($suppliers) === [$winner] ? $winner : null;
    }

    /** Freeze the committed decision before any time-based eligibility could change. */
    private function validUntil(array $policy, array $snapshots, int $observedAt): int
    {
        $until = PHP_INT_MAX;
        foreach ($policy['suppliers'] as $supplier) {
            $snapshot = $snapshots[$supplier['code']] ?? null;
            if (!$supplier['enabled'] || !$snapshot) {
                continue;
            }
            $observed = $supplier['version_clock'] === 'unix_seconds' ? (int)$snapshot['version']
                : strtotime($snapshot['received_at'] . ' UTC');
            if ($observed === false || $observed > $observedAt) {
                return 0;
            }
            $expiry = $observed + 60 * (int)$supplier['max_age_minutes'];
            if ($expiry <= $observedAt) {
                continue;
            }
            $outage = $supplier['outage_until'] === '' ? 0 : strtotime($supplier['outage_until']);
            if ($outage > $observedAt && $outage >= $expiry) {
                continue;
            }
            $until = min($until, $outage > $observedAt ? $outage : $expiry);
        }
        return $until === PHP_INT_MAX ? 0 : $until;
    }

    /** @param list<string> $skus */
    public function route(int $website, array $skus, int $now): ?array
    {
        if (!$skus || $website < 1) {
            return null;
        }
        $keys = array_unique(array_map(static fn (string $sku): string => hash('sha256', $sku), $skus));
        $db = $this->resources->getConnection();
        $policies = $this->resources->getTableName('kramkit_import_supplier_policy');
        $routes = $this->resources->getTableName(self::ROUTES);
        $query = $db->select()->from(['route' => $routes], ['policy_id', 'supplier_code', 'sku_key', 'snapshot_key'])
            ->joinInner(['policy' => $policies], 'policy.id = route.policy_id AND policy.revision = route.policy_revision', [])
            ->where('route.website_id = ?', $website)->where('route.sku_key IN (?)', $keys)
            ->where('route.valid_until > ?', gmdate('Y-m-d H:i:s', $now))
            ->forUpdate(true);
        $rows = $db->fetchAll($query);
        if (count($rows) !== count($keys) || count(array_unique(array_column($rows, 'sku_key'))) !== count($keys)) {
            return null;
        }
        $first = reset($rows);
        foreach ($rows as $row) {
            if (
                $row['policy_id'] !== $first['policy_id'] || $row['supplier_code'] !== $first['supplier_code']
                || $row['snapshot_key'] !== $first['snapshot_key']
            ) {
                return null;
            }
        }
        $policy = (int)$first['policy_id'];
        if (!hash_equals($first['snapshot_key'], $this->snapshotKey($this->snapshots($policy)))) {
            return null;
        }
        return ['policy_id' => $policy, 'supplier' => $first['supplier_code']];
    }

    private function snapshots(int $policy): array
    {
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName('kramkit_import_supplier_snapshot');
        $rows = $db->fetchAll($db->select()->from($table, ['supplier_code', 'version', 'content_hash', 'received_at'])
            ->where('policy_id = ?', $policy)->order('supplier_code ASC'));
        return array_column($rows, null, 'supplier_code');
    }

    private function snapshotKey(array $snapshots): string
    {
        return hash('sha256', json_encode($snapshots, JSON_THROW_ON_ERROR));
    }

    /** The native export job and receipt must commit together on the same connection. */
    public function enqueueOnce(int $orderId, int $now, callable $enqueue): void
    {
        $db = $this->resources->getConnection();
        if ($db->getTransactionLevel()) {
            throw new \LogicException('Supplier export expects a committed order.');
        }
        $table = $this->resources->getTableName(self::RECEIPTS);
        $db->beginTransaction();
        try {
            $db->fetchOne($db->select()->from($this->resources->getTableName('sales_order'), 'entity_id')
                ->where('entity_id = ?', $orderId)->forUpdate(true));
            if ($db->fetchOne($db->select()->from($this->resources->getTableName('kramkit_import_fulfillment_order'), 'order_id')
                ->where('order_id = ?', $orderId)->forUpdate(true))) {
                $db->rollBack();
                return;
            }
            // The primary key makes concurrent save callbacks idempotent.
            try {
                $db->insert($table, ['order_id' => $orderId, 'expires_at' => gmdate('Y-m-d H:i:s', $now + 7 * 86400)]);
            } catch (\Magento\Framework\DB\Adapter\DuplicateException) {
                $db->rollBack();
                return;
            }
            if (!$enqueue()) {
                $db->rollBack();
                return;
            }
            $db->commit();
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function prune(): void
    {
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName(self::RECEIPTS);
        $expiry = gmdate('Y-m-d H:i:s');
        for ($batch = 0; $batch < 20; ++$batch) {
            $ids = $db->fetchCol($db->select()->from($table, 'order_id')
                ->where('expires_at <= ?', $expiry)->order('expires_at ASC')->limit(1000));
            if (!$ids) {
                break;
            }
            $db->delete($table, ['order_id IN (?)' => $ids, 'expires_at <= ?' => $expiry]);
            if (count($ids) < 1000) {
                break;
            }
        }
    }
}
