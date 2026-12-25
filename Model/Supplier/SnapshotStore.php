<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;

class SnapshotStore
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function current(int $id, bool $withOffers, ?array $skus = null): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->table('snapshot'), [
            'supplier_code', 'version', 'content_hash', 'received_at', 'offer_count',
        ])->where('policy_id = ?', $id)->order('supplier_code ASC'));
        $snapshots = [];
        $wanted = $skus === null ? null : array_fill_keys($skus, true);
        foreach ($rows as $row) {
            $code = $row['supplier_code'];
            $snapshot = $this->metadata($row);
            if ($withOffers) {
                if (!$this->archived($id, $code, $snapshot['version'])) {
                    $offers = $this->legacyOffers($id, $code);
                    $snapshot['offers'] = $wanted === null ? $offers : array_values(array_filter(
                        $offers,
                        static fn (array $offer): bool => isset($wanted[$offer['sku']])
                    ));
                } else {
                    $snapshot['offers'] = $this->readOffers($id, $code, $snapshot['version'], $skus);
                }
            }
            $snapshots[$code] = $snapshot;
        }
        return $snapshots;
    }

    /** The caller publishes the catalog and accepted snapshot in one transaction under the policy mutex. */
    public function publish(int $id, string $code, array $incoming, ?array $previous): void
    {
        $db = $this->resource->getConnection();
        if ($previous !== null && !$this->archived($id, $code, $previous['version'])) {
            $previous['offers'] = $this->legacyOffers($id, $code);
            $this->archive($id, $code, $previous);
        }
        $this->archive($id, $code, $incoming);
        $values = $this->snapshotValues($incoming) + ['offers' => '[]'];
        if ($previous === null) {
            $db->insert($this->table('snapshot'), ['policy_id' => $id, 'supplier_code' => $code] + $values);
        } elseif ($db->update($this->table('snapshot'), $values, [
            'policy_id = ?' => $id, 'supplier_code = ?' => $code, 'version = ?' => $previous['version'],
            'content_hash = ?' => $previous['hash'],
        ]) !== 1) {
            throw new InvalidArgumentException('The accepted supplier snapshot changed before this snapshot could be saved.');
        }
    }

    public function history(int $id, string $code, int $limit, ?int $before): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->table('snapshot_version'))
            ->where('policy_id = ?', $id)->where('supplier_code = ?', $code)
            ->order('version DESC')->limit($limit);
        if ($before !== null) {
            $query->where('version < ?', $before);
        }
        $versions = array_map($this->metadata(...), $db->fetchAll($query));
        $current = $this->current($id, false)[$code] ?? null;
        if ($current !== null && ($before === null || $current['version'] < $before)
            && !in_array($current['version'], array_column($versions, 'version'), true)
            && !$this->archived($id, $code, $current['version'])) {
            array_unshift($versions, $current);
        }
        return array_map(static fn (array $version): array => $version + [
            'supplier' => $code,
            'received_at' => gmdate('Y-m-d\TH:i:s\Z', $version['received']),
            'offer_count' => $version['count'],
            'current' => $version['version'] === ($current['version'] ?? null),
        ], array_slice($versions, 0, $limit));
    }

    public function page(int $id, string $code, int $version, int $after, int $limit): array
    {
        if ($this->archived($id, $code, $version)) {
            $db = $this->resource->getConnection();
            $rows = $db->fetchAll($this->offerQuery($id, $code, $version)
                ->where('position > ?', $after)->limit($limit));
            return array_map($this->offerRow(...), $rows);
        }
        if (($this->current($id, false)[$code]['version'] ?? null) !== $version) {
            throw new InvalidArgumentException('Supplier snapshot version not found.');
        }
        $offers = array_slice($this->legacyOffers($id, $code), $after, $limit);
        foreach ($offers as $index => &$offer) {
            $offer['position'] = $after + $index + 1;
        }
        unset($offer);
        return $offers;
    }

    public function iterate(int $id, string $code, ?array $snapshot): \Generator
    {
        if ($snapshot === null) {
            return;
        }
        $cursor = 0;
        while ($page = $this->page($id, $code, $snapshot['version'], $cursor, 500)) {
            foreach ($page as $offer) {
                $cursor = $offer['position'];
                unset($offer['position']);
                yield $offer;
            }
        }
        if ($cursor !== $snapshot['count']) {
            throw new InvalidArgumentException('The accepted supplier snapshot is incomplete.');
        }
    }

    public function skuSet(int $id, string $code, int $version): array
    {
        if (!$this->archived($id, $code, $version)) {
            return array_fill_keys(array_column($this->legacyOffers($id, $code), 'sku'), true);
        }
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->table('offer'), 'sku')
            ->where('policy_id = ?', $id)->where('supplier_code = ?', $code)->where('version = ?', $version);
        return array_fill_keys($db->fetchCol($query), true);
    }

    public function averageCosts(int $id, array $skus, string $since): array
    {
        $db = $this->resource->getConnection();
        $results = [];
        foreach (array_chunk($skus, 500) as $batch) {
            $rows = $db->fetchAll($db->select()->from(['offer' => $this->table('offer')], [
                'sku', 'supplier_code', 'supplier_sku', 'ean', 'mean_cost' => new \Zend_Db_Expr('AVG(offer.cost)'),
            ])->joinInner(['revision' => $this->table('snapshot_version')],
                'offer.policy_id = revision.policy_id AND offer.supplier_code = revision.supplier_code AND offer.version = revision.version', [])
                ->where('offer.policy_id = ?', $id)->where('offer.sku_key IN (?)', array_map(self::key(...), $batch))
                ->where('revision.received_at >= ?', $since)
                ->where('(offer.observed_version IS NULL OR offer.observed_version = offer.version)')
                ->group(['offer.sku', 'offer.supplier_code', 'offer.supplier_sku', 'offer.ean']));
            foreach ($rows as $row) {
                $results[$row['sku']][$row['supplier_code']][$row['supplier_sku']][$row['ean']] = (int) ceil((float) $row['mean_cost']);
            }
        }
        return $results;
    }

    public function expiredOffers(int $id, array $supplier, array $snapshot, int $now): int
    {
        $cutoff = $now - 60 * $supplier['max_age_minutes'];
        $unix = $supplier['version_clock'] === 'unix_seconds';
        if (($unix ? $snapshot['version'] : $snapshot['received']) <= $cutoff) {
            return $snapshot['count'];
        }
        $db = $this->resource->getConnection();
        return (int) $db->fetchOne($db->select()->from($this->table('offer'), [new \Zend_Db_Expr('COUNT(*)')])
            ->where('policy_id = ?', $id)->where('supplier_code = ?', $supplier['code'])->where('version = ?', $snapshot['version'])
            ->where($unix ? 'observed_version <= ?' : 'observed_at <= ?', $unix ? $cutoff : gmdate('Y-m-d H:i:s', $cutoff)));
    }

    public static function key(string $sku): string
    {
        return hash('sha256', $sku);
    }

    private function metadata(array $row): array
    {
        return [
            'version' => (int) $row['version'],
            'hash' => $row['content_hash'],
            'received' => strtotime($row['received_at'] . ' UTC'),
            'count' => (int) $row['offer_count'],
        ];
    }

    private function archive(int $id, string $code, array $snapshot): void
    {
        $db = $this->resource->getConnection();
        $identity = ['policy_id' => $id, 'supplier_code' => $code];
        $db->insert($this->table('snapshot_version'), $identity + $this->snapshotValues($snapshot));
        $batch = [];
        foreach ($snapshot['offers'] as $index => $offer) {
            $batch[] = $identity + ['version' => $snapshot['version'], 'position' => $index + 1,
                'sku_key' => self::key($offer['sku']), 'observed_version' => $offer['observed_version'] ?? null,
                'observed_at' => isset($offer['observed_at']) ? gmdate('Y-m-d H:i:s', $offer['observed_at']) : null,
            ] + $offer;
            if (count($batch) === 500) {
                $db->insertMultiple($this->table('offer'), $batch);
                $batch = [];
            }
        }
        if ($batch) {
            $db->insertMultiple($this->table('offer'), $batch);
        }
    }

    private function snapshotValues(array $snapshot): array
    {
        return [
            'version' => $snapshot['version'],
            'content_hash' => $snapshot['hash'],
            'received_at' => gmdate('Y-m-d H:i:s', $snapshot['received']),
            'offer_count' => count($snapshot['offers']),
        ];
    }

    private function readOffers(int $id, string $code, int $version, ?array $skus): array
    {
        $db = $this->resource->getConnection();
        $query = $this->offerQuery($id, $code, $version);
        if ($skus === null) {
            $statement = $db->query($query);
            $rows = [];
            while ($row = $statement->fetch()) {
                $offer = $this->offerRow($row);
                unset($offer['position']);
                $rows[] = $offer;
            }
            return $rows;
        }
        $rows = [];
        foreach (array_chunk(array_unique($skus), 500) as $batch) {
            $part = clone $query;
            $part->where('sku_key IN (?)', array_map(self::key(...), $batch));
            foreach ($db->fetchAll($part) as $row) {
                $rows[] = $this->offerRow($row);
            }
        }
        usort($rows, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);
        foreach ($rows as &$row) {
            unset($row['position']);
        }
        unset($row);
        return $rows;
    }

    private function offerQuery(int $id, string $code, int $version): \Magento\Framework\DB\Select
    {
        $db = $this->resource->getConnection();
        return $db->select()->from($this->table('offer'), [
            'position', 'supplier_sku', 'ean', 'sku', 'cost', 'qty', 'lead_days', 'observed_version', 'observed_at',
        ])
            ->where('policy_id = ?', $id)->where('supplier_code = ?', $code)->where('version = ?', $version)->order('position ASC');
    }

    private function offerRow(array $row): array
    {
        return [
            'supplier_sku' => $row['supplier_sku'], 'ean' => $row['ean'], 'sku' => $row['sku'],
            'cost' => (int) $row['cost'], 'qty' => (int) $row['qty'], 'lead_days' => (int) $row['lead_days'],
            'position' => (int) $row['position'],
        ] + ($row['observed_version'] === null ? [] : [
            'observed_version' => (int) $row['observed_version'], 'observed_at' => strtotime($row['observed_at'] . ' UTC'),
        ]);
    }

    private function archived(int $id, string $code, int $version): bool
    {
        $db = $this->resource->getConnection();
        return (bool) $db->fetchOne($db->select()->from($this->table('snapshot_version'), 'version')
            ->where('policy_id = ?', $id)->where('supplier_code = ?', $code)->where('version = ?', $version));
    }

    private function legacyOffers(int $id, string $code): array
    {
        $db = $this->resource->getConnection();
        $blob = $db->fetchOne($db->select()->from($this->table('snapshot'), 'offers')
            ->where('policy_id = ?', $id)->where('supplier_code = ?', $code));
        return $blob === false ? [] : json_decode($blob, true, 16, JSON_THROW_ON_ERROR);
    }

    private function table(string $suffix): string
    {
        return $this->resource->getTableName('kramkit_import_supplier_' . $suffix);
    }
}
