<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

use InvalidArgumentException;

class Engine
{
    public function __construct(
        private readonly Policy $validation,
        private readonly Economics $economics
    ) {
    }

    public function snapshot(iterable $records, array $supplier, int $fixedVersion, int $now, ?OfferStream $stream = null): array
    {
        $index = $this->aliases($supplier['crosswalk']);
        $offers = $seen = [];
        $version = $fixedVersion;
        $baseVersion = null;
        $incremental = ($supplier['snapshot_mode'] ?? 'full') === 'incremental';
        $position = 0;
        foreach ($records as $row) {
            ++$position;
            try {
                $rowVersion = $row['version'] ?? '';
                if ($rowVersion === '') {
                    $rowVersion = $fixedVersion;
                }
                $rowVersion = $this->validation->integer($rowVersion, 'snapshot version', 1, PHP_INT_MAX);
                $version = $version ?: $rowVersion;
                if ($version !== $rowVersion) {
                    throw new InvalidArgumentException('Every supplied version must match the snapshot version.');
                }
                if ($incremental) {
                    $rowBase = $this->validation->integer($row['base_version'] ?? '', 'base version', 0, PHP_INT_MAX);
                    $baseVersion ??= $rowBase;
                    if ($rowBase !== $baseVersion || $baseVersion >= $version) {
                        throw new InvalidArgumentException('Every base version must match and be lower than the new version.');
                    }
                }
                $supplierSku = $this->validation->identifier($row['supplier_sku'] ?? '', 'supplier SKU', 128, true);
                $ean = $this->validation->ean($row['ean'] ?? '');
                $alias = $this->matchAlias($supplierSku, $ean, $supplier['crosswalk'], $index);
                if ($alias === null) {
                    throw new InvalidArgumentException('Supplier identifiers are missing, unmapped or disagree with the crosswalk.');
                }
                if (isset($seen[$alias])) {
                    throw new InvalidArgumentException('This supplier offer appears more than once.');
                }
                $entry = $supplier['crosswalk'][$alias];
                $sku = $entry['sku'];
                $declaredSku = $row['sku'] ?? '';
                if ($declaredSku !== '' && $declaredSku !== $sku) {
                    throw new InvalidArgumentException('The supplied Magento SKU disagrees with the crosswalk.');
                }
                $operation = $row['operation'] ?? '';
                if (!in_array($operation, ['', 'upsert'], true) && (!$incremental || $operation !== 'withdraw')) {
                    throw new InvalidArgumentException('Use upsert for an offer or withdraw to remove an offer in an incremental delivery.');
                }
                $offer = [
                    'supplier_sku' => $incremental ? $entry['supplier_sku'] : $supplierSku,
                    'ean' => $incremental ? $entry['ean'] : $ean,
                    'sku' => $sku,
                ];
                if ($operation === 'withdraw') {
                    $qty = $row['qty'] ?? '';
                    if ($qty !== '' && $this->validation->decimal($qty, 'withdrawn quantity', 4, 8) !== 0) {
                        throw new InvalidArgumentException('A withdrawn offer may only supply a zero or blank quantity.');
                    }
                    $offer['operation'] = 'withdraw';
                } else {
                    $cost = $this->validation->decimal($row['cost'] ?? '', 'supplier unit cost', 4, 8);
                    if ($cost === 0) {
                        throw new InvalidArgumentException('Supplier unit cost must be greater than zero.');
                    }
                    $offer += [
                        'cost' => $cost,
                        'qty' => $this->validation->decimal($row['qty'] ?? '', 'supplier quantity', 4, 8),
                        'lead_days' => $this->validation->integer($row['lead_days'] ?? '', 'lead days', 0, 365),
                    ];
                }
                if ($stream) {
                    $stream->append($offer);
                } else {
                    $offers[] = $offer;
                }
                $seen[$alias] = true;
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException(sprintf('Supplier record %d. %s', $position, $e->getMessage()), 0, $e);
            }
        }
        if ($version <= 0 || ($supplier['version_clock'] === 'unix_seconds' && $version > $now)) {
            throw new InvalidArgumentException('Supply a valid positive snapshot version. A UTC snapshot timestamp must not be in the future.');
        }
        if ($incremental && $baseVersion === null) {
            throw new InvalidArgumentException('An incremental delivery needs at least one offer update or withdrawal.');
        }
        $offers = $stream ?? $this->sortOffers($offers);
        $digest = hash_init('sha256');
        if ($incremental) {
            hash_update($digest, 'incremental:' . $baseVersion . ':');
        }
        hash_update($digest, '[');
        foreach ($offers as $key => $offer) {
            hash_update($digest, ($key ? ',' : '') . json_encode($offer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
        hash_update($digest, ']');
        return ['version' => $version, 'hash' => hash_final($digest), 'received' => $now, 'offers' => $offers]
            + ($incremental ? ['base_version' => $baseVersion] : []);
    }

    public function merge(array $incoming, ?array $previous, array $supplier): array
    {
        if (!isset($incoming['base_version'])) {
            return $incoming;
        }
        if ($incoming['base_version'] !== ($previous['version'] ?? 0)) {
            throw new InvalidArgumentException('The incremental base version does not match the latest accepted version. Submit the missing delivery or a full snapshot.');
        }
        $crosswalk = $supplier['crosswalk'];
        $index = $this->aliases($crosswalk);
        $offers = $seen = [];
        foreach ($previous['offers'] ?? [] as $offer) {
            $alias = $this->matchAlias($offer['supplier_sku'], $offer['ean'], $crosswalk, $index);
            if ($alias === null || $crosswalk[$alias]['sku'] !== $offer['sku']) {
                continue;
            }
            if (isset($seen[$alias])) {
                unset($offers[$alias]);
                continue;
            }
            $seen[$alias] = true;
            $offers[$alias] = $offer + ['observed_version' => $previous['version'], 'observed_at' => $previous['received']];
        }
        foreach ($incoming['offers'] as $offer) {
            $alias = $this->matchAlias($offer['supplier_sku'], $offer['ean'], $crosswalk, $index);
            if (($offer['operation'] ?? '') === 'withdraw') {
                unset($offers[$alias]);
                continue;
            }
            $offers[$alias] = $offer + ['observed_version' => $incoming['version'], 'observed_at' => $incoming['received']];
        }
        $incoming['offers'] = $this->sortOffers($offers);
        return $incoming;
    }

    public function mergeStream(array $incoming, ?array $previous, array $supplier, iterable $accepted): array
    {
        if ($incoming['base_version'] !== ($previous['version'] ?? 0)) {
            throw new InvalidArgumentException('The incremental base version does not match the latest accepted version. Submit the missing delivery or a full snapshot.');
        }
        $stream = new OfferStream();
        $crosswalk = $supplier['crosswalk'];
        $index = $this->aliases($crosswalk);
        $changed = $prior = [];
        foreach ($incoming['offers'] as $offer) {
            $alias = $this->matchAlias($offer['supplier_sku'], $offer['ean'], $crosswalk, $index);
            $changed[$alias] = true;
            if (($offer['operation'] ?? '') !== 'withdraw') {
                $stream->append($offer + ['observed_version' => $incoming['version'], 'observed_at' => $incoming['received']]);
            }
        }
        foreach ($accepted as $offer) {
            $alias = $this->matchAlias($offer['supplier_sku'], $offer['ean'], $crosswalk, $index);
            if ($alias === null || $crosswalk[$alias]['sku'] !== $offer['sku'] || isset($changed[$alias])) {
                continue;
            }
            if (isset($prior[$alias])) {
                $stream->discard($offer['sku'], $prior[$alias]);
                continue;
            }
            $prior[$alias] = $offer['supplier_sku'] . "\0" . $offer['ean'];
            $stream->append($offer + ['observed_version' => $previous['version'], 'observed_at' => $previous['received']]);
        }
        $incoming['offers'] = $stream;
        return $incoming;
    }

    public function correctionChanges(iterable $historical, array $current, array $supplier): \Generator
    {
        $crosswalk = $supplier['crosswalk'];
        $index = $this->aliases($crosswalk);
        $included = [];
        foreach ($historical as $offer) {
            $alias = $this->matchAlias($offer['supplier_sku'], $offer['ean'], $crosswalk, $index);
            if ($alias !== null) {
                $included[$alias] = true;
            }
            yield $offer + ['operation' => 'upsert'];
        }
        foreach ($current as $offer) {
            $alias = $this->matchAlias($offer['supplier_sku'], $offer['ean'], $crosswalk, $index);
            if ($alias !== null && !isset($included[$alias]) && $offer['sku'] === $crosswalk[$alias]['sku']) {
                $included[$alias] = true;
                yield array_intersect_key($offer, ['sku' => true, 'supplier_sku' => true, 'ean' => true]) + ['operation' => 'withdraw'];
            }
        }
    }

    public function freshness(array $supplier, ?array $snapshot, int $now): array
    {
        $received = $snapshot['received'] ?? null;
        $observed = $received === null ? null : ($supplier['version_clock'] === 'unix_seconds' ? $snapshot['version'] : $received);
        $age = $observed === null ? null : (int) floor(($now - $observed) / 60);
        $freshness = match (true) {
            $age === null => 'never_received',
            $age < 0 => 'invalid_timestamp',
            $age >= $supplier['max_age_minutes'] => 'stale',
            default => 'fresh',
        };
        $outage = $supplier['outage_until'] !== '' && strtotime($supplier['outage_until']) > $now;
        return [
            'status' => !$supplier['enabled'] ? 'disabled' : ($outage ? 'outage' : $freshness),
            'freshness' => $freshness,
            'age_minutes' => $age,
            'max_age_minutes' => $supplier['max_age_minutes'],
            'outage_until' => $supplier['outage_until'] ?: null,
            'outage_active' => $outage,
            'enabled' => $supplier['enabled'],
            'last_version' => $snapshot['version'] ?? null,
            'last_received_at' => $received === null ? null : gmdate('Y-m-d\TH:i:s\Z', $received),
            'observed_at' => $observed === null ? null : gmdate('Y-m-d\TH:i:s\Z', $observed),
            'offer_count' => $snapshot['count'] ?? count($snapshot['offers'] ?? []),
        ];
    }

    public function decide(array $policy, array $snapshots, array $targets, int $now, array $options = []): array
    {
        $offersBySku = array_fill_keys($targets, []);
        $sourceRoutes = Policy::sourceRoutes($policy);
        foreach ($policy['suppliers'] as $supplier) {
            $code = $supplier['code'];
            $snapshot = $snapshots[$code] ?? null;
            if ($snapshot === null) {
                continue;
            }
            $status = $this->freshness($supplier, $snapshot, $now)['status'];
            $index = $this->aliases($supplier['crosswalk']);
            $buffer = $this->validation->decimal($supplier['buffer'], 'stock buffer', 4, 8);
            $minReliability = $this->validation->decimal($policy['minimum_reliability_percent'] ?? '0', 'minimum supplier reliability', 2, 3);
            $region = $options['region'] ?? $policy['region'] ?? '';
            $regions = $supplier['regions'] ?? [];
            foreach ($snapshot['offers'] as $offer) {
                $sku = $offer['sku'];
                if (!isset($offersBySku[$sku])) {
                    continue;
                }
                $offerVersion = $offer['observed_version'] ?? $snapshot['version'];
                $observedAt = $supplier['version_clock'] === 'unix_seconds' ? $offerVersion : ($offer['observed_at'] ?? $snapshot['received']);
                $validUntil = $observedAt + $supplier['max_age_minutes'] * 60;
                $offerStatus = match (true) {
                    $status !== 'fresh' => $status,
                    $observedAt > $now => 'invalid_timestamp',
                    $validUntil <= $now => 'stale',
                    default => 'fresh',
                };
                $crosswalk = $supplier['crosswalk'][$this->matchAlias($offer['supplier_sku'], $offer['ean'], $supplier['crosswalk'], $index)] ?? null;
                $validAlias = ($crosswalk['sku'] ?? null) === $sku;
                $available = max(0, $offer['qty'] - $buffer);
                $historical = $options['history'][$sku][$code][$offer['supplier_sku']][$offer['ean']] ?? null;
                $economics = $this->economics->offer($offer, $supplier, $policy, $historical);
                $reason = match (true) {
                    !$validAlias => 'crosswalk_changed',
                    $offerStatus !== 'fresh' => $offerStatus,
                    $regions && !in_array($region, $regions, true) => 'outside_region',
                    $offer['lead_days'] > min($supplier['max_lead_days'], $options['max_lead_days'] ?? 365) => 'lead_time_exceeded',
                    $economics['reliability'] < $minReliability => 'reliability_below_minimum',
                    isset($options['max_landed'][$sku]) && $economics['cost'] > $options['max_landed'][$sku] => 'insufficient_margin',
                    $offer['qty'] === 0 => 'reported_out_of_stock',
                    $available === 0 => 'covered_by_buffer',
                    $available < $economics['minimum_qty'] => 'below_minimum_quantity',
                    default => 'eligible',
                };
                $offersBySku[$sku][] = [
                    'supplier' => $code,
                    'supplier_sku' => $offer['supplier_sku'],
                    'ean' => $offer['ean'],
                    'qty' => $offer['qty'],
                    'buffer' => $buffer,
                    'available' => $available,
                    'lead_days' => $offer['lead_days'],
                    'pool' => $crosswalk['pool'] ?? $supplier['pool'],
                    'priority' => $crosswalk['priority'] ?? $supplier['priority'],
                    'version' => $offerVersion,
                    'valid_until' => gmdate('Y-m-d H:i:s', $validUntil),
                    'fresh' => $offerStatus === 'fresh',
                    'incoming' => $code === ($options['incoming'] ?? null) && $offerVersion === $snapshot['version'],
                    'valid_alias' => $validAlias,
                    'reason' => $reason,
                ] + $economics;
            }
        }
        ksort($offersBySku, SORT_STRING);
        $decisions = [];
        foreach ($offersBySku as $sku => $offers) {
            $decisions[] = $this->decision((string) $sku, $sourceRoutes[$sku] ?? $policy['source_code'], $policy, $offers, $options);
        }
        return $decisions;
    }

    private function decision(string $sku, string $source, array $policy, array $offers, array $options): array
    {
        $order = match ($policy['strategy']) {
            'priority' => ['priority', 'rank_cost', 'lead_days'],
            'fastest' => ['lead_days', 'rank_cost', 'priority'],
            'best_value' => ['risk_cost', 'lead_days', 'priority'],
            'lowest_cost' => ['rank_cost', 'lead_days', 'priority'],
        };
        usort($offers, static function (array $a, array $b) use ($order): int {
            foreach ($order as $field) {
                if ($a[$field] !== $b[$field]) {
                    return $a[$field] <=> $b[$field];
                }
            }
            return strcmp($a['supplier'], $b['supplier'])
                ?: strcmp($a['supplier_sku'], $b['supplier_sku'])
                ?: strcmp($a['ean'], $b['ean']);
        });
        $caps = $this->poolCaps($offers, $options['caps'][$sku] ?? [], $options['guard'] ?? false);
        $pools = $messages = [];
        $minimums = [];
        foreach ($offers as &$offer) {
            $pool = $offer['pool'];
            $offer['pool_available'] = min($offer['available'], $caps[$pool] ?? 0);
            if ($offer['reason'] !== 'eligible') {
                $messages[$offer['reason']] = $this->offerReason($offer['reason']);
                continue;
            }
            if ($offer['pool_available'] === 0 || $offer['pool_available'] < $offer['minimum_qty']) {
                $offer['reason'] = 'pool_below_minimum';
                $messages[$offer['reason']] = $this->offerReason($offer['reason']);
                continue;
            }
            if (isset($pools[$pool])) {
                $offer['reason'] = 'shared_pool_duplicate';
                $messages[$offer['reason']] = 'Shared physical pool quantities were counted once at the lowest applicable quantity.';
                continue;
            }
            $pools[$pool] = ['pool' => $pool, 'supplier' => $offer['supplier'], 'qty' => $offer['pool_available'], 'cost' => $offer['cost']];
            $minimums[$pool] = $offer['minimum_qty'];
            $offer['reason'] = 'pool_representative';
        }
        unset($offer);
        $selected = array_values($pools);
        if ($policy['quantity_mode'] === 'winner_pool') {
            $selected = array_slice($selected, 0, 1);
        }
        $safety = $options['safety'][$sku] ?? 0;
        $remaining = $safety;
        foreach (array_reverse(array_keys($selected)) as $index) {
            $pool = &$selected[$index];
            $withheld = min($pool['qty'], $remaining);
            $remaining -= $withheld;
            $pool['qty'] -= $withheld;
            if ($pool['qty'] < $minimums[$pool['pool']]) {
                $pool['qty'] = 0;
            }
            unset($pool);
        }
        $selected = array_values(array_filter($selected, static fn (array $pool): bool => $pool['qty'] > 0));
        $winner = $selected[0] ?? null;
        $qty = array_sum(array_column($selected, 'qty'));
        if ($qty > Policy::MAX_UNITS) {
            throw new InvalidArgumentException(sprintf('The combined supplier quantity for %s exceeds Magento source precision.', $sku));
        }
        $cost = $winner === null ? null : max(array_column($selected, 'cost'));
        $price = $cost === null ? null : $this->economics->price($cost, $policy);
        $reason = $winner === null
            ? 'No eligible supplier stock after pool and safety limits. Keep the catalog price.'
            : sprintf('Selected %s using %s. The proposal includes %d physical pool(s).', $winner['supplier'], str_replace('_', ' ', $policy['strategy']), count($selected));
        if ($winner && count($selected) > 1) {
            $messages['multi_pool_price'] = 'Price covers the highest landed unit cost among the contributing pools.';
        }
        $selectedQuantities = array_column($selected, 'qty', 'pool');
        foreach ($pools as &$pool) {
            $pool['selected'] = isset($selectedQuantities[$pool['pool']]);
            $pool['qty'] = Policy::format($selectedQuantities[$pool['pool']] ?? $pool['qty']);
            $pool['cost'] = Policy::format($pool['cost']);
        }
        unset($pool);
        foreach ($offers as &$offer) {
            foreach (['cost', 'qty', 'buffer', 'available', 'pool_available', 'unit_cost', 'historical_cost', 'rank_cost',
                'risk_cost', 'minimum_qty', 'unit_freight', 'unit_handling', 'order_freight'] as $field) {
                $offer[$field] = $offer[$field] === null ? null : Policy::format($offer[$field]);
            }
            $offer['reliability'] = Policy::format($offer['reliability'], 2);
            unset($offer['valid_alias'], $offer['fresh']);
        }
        unset($offer);
        return [
            'sku' => $sku,
            'source_code' => $source,
            'selected_supplier' => $winner['supplier'] ?? null,
            'selected_pool' => $winner['pool'] ?? null,
            'qty' => Policy::format($qty),
            'price' => $price === null ? null : Policy::format($price),
            'pricing_cost' => $cost === null ? null : Policy::format($cost),
            'profit' => $price === null ? null : [
                'currency' => $policy['base_currency'] ?? null,
                'gross_profit_per_unit' => Policy::format($price - $cost),
                'gross_margin_percent' => round(100 * ($price - $cost) / $price, 2),
            ],
            'safety_stock' => Policy::format($safety),
            'reason' => $reason,
            'reasons' => array_values($messages),
            'pools' => array_values($pools),
            'offers' => $offers,
            'pool_caps' => $caps,
        ];
    }

    private function poolCaps(array $offers, array $previous, bool $guard): array
    {
        $caps = $fresh = $refresh = [];
        foreach ($offers as $offer) {
            if (!$offer['valid_alias']) {
                continue;
            }
            $pool = $offer['pool'];
            if ($offer['fresh']) {
                $fresh[$pool] = true;
                if ($offer['incoming']) {
                    $refresh[$pool] = true;
                }
            }
            if ($offer['fresh'] || $guard) {
                $caps[$pool] = min($caps[$pool] ?? $offer['available'], $offer['available']);
            }
        }
        foreach ($previous + $caps as $pool => $unused) {
            if (!isset($fresh[$pool])) {
                $caps[$pool] = 0;
            } elseif (isset($previous[$pool]) && !isset($refresh[$pool])) {
                $caps[$pool] = min($caps[$pool], $previous[$pool]);
            }
        }
        ksort($caps, SORT_STRING);
        return $caps;
    }

    private function aliases(array $crosswalk): array
    {
        $index = ['supplier_sku' => [], 'ean' => []];
        foreach ($crosswalk as $key => $entry) {
            foreach (['supplier_sku', 'ean'] as $field) {
                if ($entry[$field] !== '') {
                    $index[$field][$entry[$field]] = $key;
                }
            }
        }
        return $index;
    }

    private function sortOffers(array $offers): array
    {
        usort($offers, static fn (array $a, array $b): int =>
            strcmp($a['supplier_sku'], $b['supplier_sku']) ?: strcmp($a['ean'], $b['ean']));
        return $offers;
    }

    private function matchAlias(string $supplierSku, string $ean, array $crosswalk, array $index): ?int
    {
        $bySku = $index['supplier_sku'][$supplierSku] ?? null;
        $byEan = $index['ean'][$ean] ?? null;
        $key = $bySku ?? $byEan;
        if ($key === null) {
            return null;
        }
        $entry = $crosswalk[$key];
        if (
            ($supplierSku !== '' && $entry['supplier_sku'] !== '' && $supplierSku !== $entry['supplier_sku'])
            || ($ean !== '' && $entry['ean'] !== '' && $ean !== $entry['ean'])
        ) {
            return null;
        }
        return $key;
    }

    private function offerReason(string $reason): string
    {
        return match ($reason) {
            'disabled' => 'A supplier was disabled.',
            'outage' => 'A supplier has an active outage.',
            'stale' => 'A supplier snapshot is stale.',
            'invalid_timestamp' => 'A supplier snapshot has an invalid observation timestamp.',
            'crosswalk_changed' => 'A stored offer no longer resolves to its original Magento SKU.',
            'lead_time_exceeded' => 'An offer exceeds the supplier lead-time limit.',
            'reported_out_of_stock' => 'A supplier reported zero units.',
            'covered_by_buffer' => 'The supplier buffer consumed all reported units.',
            'outside_region' => 'The supplier does not serve the destination country.',
            'reliability_below_minimum' => 'Supplier reliability was below the policy threshold.',
            'insufficient_margin' => 'The current catalog price cannot cover the minimum margin on an available route.',
            'below_minimum_quantity' => 'Available units cannot meet the minimum order quantity.',
            'pool_below_minimum' => 'The physical pool ceiling cannot supply the minimum order quantity.',
            default => 'An offer was unavailable.',
        };
    }
}
