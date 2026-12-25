<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Batch\Bulk;
use KramKit\ProductImport\Model\Mutex;
use Magento\Framework\App\ResourceConnection;

class Hub
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Policy $validation,
        private readonly Engine $engine,
        private readonly Forecast $forecasting,
        private readonly SnapshotStore $storage,
        private readonly StockState $stockState,
        private readonly PlanningData $data,
        private readonly Bulk $bulk,
        private readonly Mutex $mutex
    ) {
    }

    /** Calls which write supplier data share the import mutex with the caller. */
    public function save(array $data): array
    {
        $id = $this->validation->integer($data['id'] ?? 0, 'policy ID', 0, 4294967295);
        $revision = $this->validation->integer($data['revision'] ?? 0, 'policy revision', 0, 4294967294);
        $old = $id ? $this->get($id) : null;
        if ($revision !== ($old['revision'] ?? 0)) {
            throw new InvalidArgumentException('The sourcing policy was changed by another operator. Reload it before saving.');
        }
        $policy = $this->validation->normalize($data);
        $this->requireSource($policy);
        if ($old !== null) {
            $this->checkScopeChange($old, $policy);
        }
        $this->checkOwnership($id, $policy);
        $db = $this->resource->getConnection();
        $values = [
            'source_code' => $policy['source_code'],
            'revision' => $revision + 1,
            'definition' => $this->encode($policy),
        ];
        if ($id) {
            if ($db->update($this->policyTable(), $values, ['id = ?' => $id, 'revision = ?' => $revision]) !== 1) {
                throw new InvalidArgumentException('The sourcing policy changed during this save. Reload it before saving.');
            }
        } else {
            $db->insert($this->policyTable(), $values);
            $id = (int) $db->lastInsertId($this->policyTable());
        }
        return $this->get($id);
    }

    public function all(): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->policyTable())->order('id ASC'));
        return array_map($this->policyRow(...), $rows);
    }

    public function get(int $id): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->policyTable())->where('id = ?', $id));
        if (!$row) {
            throw new InvalidArgumentException('Sourcing policy not found.');
        }
        return $this->policyRow($row);
    }

    public function overview(): array
    {
        $now = time();
        $rows = [];
        foreach ($this->all() as $policy) {
            $snapshots = $this->storage->current($policy['id'], false);
            foreach ($policy['suppliers'] as $supplier) {
                $snapshot = $snapshots[$supplier['code']] ?? null;
                $rows[] = [
                    'policy_id' => $policy['id'],
                    'policy_name' => $policy['name'],
                    'supplier' => $supplier['code'],
                    'website_id' => $policy['website_id'],
                    'source_code' => $policy['source_code'],
                    'source_codes' => Policy::sourceCodes($policy),
                    'pool' => $supplier['pool'],
                    'priority' => $supplier['priority'],
                    'buffer' => $supplier['buffer'],
                    'max_lead_days' => $supplier['max_lead_days'],
                    'version_clock' => $supplier['version_clock'],
                    'snapshot_mode' => $supplier['snapshot_mode'] ?? 'full',
                    'stale_offer_count' => $snapshot === null ? 0 : $this->storage->expiredOffers($policy['id'], $supplier, $snapshot, $now),
                    'crosswalk_count' => count($supplier['crosswalk']),
                ] + $this->engine->freshness($supplier, $snapshot, $now);
            }
        }
        return $rows;
    }

    public function propose(iterable $records, array $profile, ?callable $consume = null): array
    {
        $id = $this->validation->integer($profile['policy_id'] ?? 0, 'policy ID', 1, 4294967295);
        $policy = $this->get($id);
        $code = $this->supplierCode($policy, $profile['supplier'] ?? '');
        $suppliers = array_column($policy['suppliers'], null, 'code');
        if (
            $policy['website_id'] !== (int) ($profile['website_id'] ?? 0)
            || $policy['source_code'] !== ($profile['default_source'] ?? '')
            || (int) ($profile['store_id'] ?? 0) !== 0
        ) {
            throw new InvalidArgumentException('Use the sourcing policy website and source, with the base catalog price scope.');
        }
        $scope = $this->requireSource($policy);
        $policy['base_currency'] = $scope['base_currency'];
        $version = $this->validation->integer($profile['snapshot_version'] ?? 0, 'snapshot version', 0, PHP_INT_MAX);
        $now = time();
        $stream = $consume ? new OfferStream() : null;
        $incoming = $this->engine->snapshot($records, $suppliers[$code], $version, $now, $stream);
        $now = time();
        $metadata = $this->storage->current($id, false);
        $previous = $metadata[$code] ?? null;
        $replace = $this->isNewSnapshot($incoming, $previous);
        if ($stream) {
            $withdrawn = [];
            if (isset($incoming['base_version'])) {
                foreach ($stream as $offer) {
                    if (($offer['operation'] ?? '') === 'withdraw') {
                        $withdrawn[$offer['sku']] = true;
                    }
                }
                if ($replace) {
                    $incoming = $this->engine->mergeStream(
                        $incoming, $previous, $suppliers[$code], $this->storage->iterate($id, $code, $previous)
                    );
                    $stream = $incoming['offers'];
                }
            }
            return $this->streamProposal($stream, $incoming, $metadata, $replace, $policy, $code, $scope, $now, $consume, $withdrawn);
        }
        $committed = $this->storage->current($id, true);
        $explicit = array_column(array_filter($incoming['offers'], static fn (array $offer): bool =>
            ($offer['operation'] ?? '') === 'withdraw'), 'sku');
        $incoming = $replace ? $this->engine->merge($incoming, $committed[$code] ?? null, $suppliers[$code]) : $committed[$code];
        $effective = $committed;
        $effective[$code] = $incoming;
        $currentState = $this->stockState->read($id);
        $targets = array_map('strval', array_keys($currentState['stock']));
        $previousSkus = array_column($committed[$code]['offers'] ?? [], 'sku');
        $withdrawn = array_fill_keys($explicit, true)
            + array_diff_key(array_fill_keys($previousSkus, true), array_fill_keys(array_column($incoming['offers'], 'sku'), true));
        $targets = array_unique(array_merge($targets, $previousSkus, $explicit, $this->snapshotSkus($effective)), SORT_STRING);
        $options = $this->data->options($policy, $targets, $now) + [
            'caps' => $currentState['caps'], 'incoming' => $replace ? $code : null, 'guard' => true,
        ];
        $output = $inspected = $notes = $stock = $caps = [];
        $digest = hash_init('sha256');
        hash_update($digest, $this->encode([$policy, $code, $incoming['version'], $incoming['hash'], $metadata]));
        $decisions = $this->engine->decide($policy, $effective, $targets, $now, $options);
        foreach (array_chunk($decisions, 500) as $chunk) {
            $this->inspectDecisions(
                $chunk,
                $scope,
                $policy,
                $currentState,
                $options,
                $withdrawn,
                $code,
                $output,
                $inspected,
                $notes,
                $stock,
                $caps,
                $digest
            );
        }
        return [
            'records' => $output,
            'decisions' => $inspected,
            'digest' => hash_final($digest),
            'notes' => $notes,
            'state' => [
                'policy_id' => $id,
                'revision' => $policy['revision'],
                'supplier' => $code,
                'previous' => $previous === null ? null : [$previous['version'], $previous['hash']],
                'incoming' => $incoming,
                'stock' => $stock,
                'caps' => $caps,
            ],
        ];
    }

    private function streamProposal(
        OfferStream $offers,
        array $incoming,
        array $metadata,
        bool $replace,
        array $policy,
        string $code,
        array $scope,
        int $now,
        callable $consume,
        array $withdrawn
    ): array {
        $id = $policy['id'];
        $previous = $metadata[$code] ?? null;
        $current = $this->stockState->read($id);
        $skus = $offers->skus();
        $targets = $withdrawn + array_fill_keys($skus, true) + array_fill_keys(array_keys($current['stock']), true);
        foreach ($metadata as $other => $meta) {
            $seen = $this->storage->skuSet($id, (string)$other, $meta['version']);
            $targets += $seen;
            if ($replace && (string)$other === $code) {
                $withdrawn += array_diff_key($seen, array_fill_keys($skus, true));
            }
        }
        ksort($targets, SORT_STRING);
        $notes = $stock = $caps = [];
        $expires = PHP_INT_MAX;
        $digest = hash_init('sha256');
        hash_update($digest, $this->encode([$policy, $code, $incoming['version'], $incoming['hash'], $metadata]));
        foreach (array_chunk(array_map('strval', array_keys($targets)), 500) as $page) {
            $effective = $this->storage->current($id, true, $page);
            if ($replace) {
                $effective[$code] = ['offers' => $offers->select($page)] + $incoming;
            }
            $options = $this->data->options($policy, $page, $now) + [
                'caps' => $current['caps'], 'incoming' => $replace ? $code : null, 'guard' => true,
            ];
            $output = $inspected = [];
            $decisions = $this->engine->decide($policy, $effective, $page, $now, $options);
            $this->inspectDecisions(
                $decisions, $scope, $policy, $current, $options, $withdrawn, $code,
                $output, $inspected, $notes, $stock, $caps, $digest
            );
            foreach ($inspected as $decision) {
                foreach ($decision['offers'] as $offer) {
                    if ($offer['reason'] === 'pool_representative') {
                        $expires = min($expires, (int)strtotime($offer['valid_until'] . ' UTC'));
                    }
                }
            }
            $consume($output, $inspected);
        }
        if ($this->storage->current($id, false) !== $metadata) {
            throw new InvalidArgumentException('A supplier changed during planning. Start a new preview.');
        }
        return [
            'records' => [], 'decisions' => [], 'digest' => hash_final($digest), 'notes' => $notes,
            'expires' => $expires, 'state' => [
                'policy_id' => $id, 'revision' => $policy['revision'], 'supplier' => $code,
                'previous' => $previous === null ? null : [$previous['version'], $previous['hash']],
                'incoming' => $incoming, 'stock' => $stock, 'caps' => $caps,
            ],
        ];
    }

    /** Persist the accepted supplier snapshot following a successful Magento application. */
    public function commit(array $proposal): void
    {
        $state = $proposal['state'];
        $id = $state['policy_id'];
        if ($this->get($id)['revision'] !== $state['revision']) {
            throw new InvalidArgumentException('The sourcing policy changed before the snapshot could be saved.');
        }
        $code = $state['supplier'];
        $incoming = $state['incoming'];
        $previous = $this->storage->current($id, false)[$code] ?? null;
        $expected = $previous === null ? null : [$previous['version'], $previous['hash']];
        if ($expected !== $state['previous']) {
            throw new InvalidArgumentException('The accepted supplier snapshot changed before this snapshot could be saved.');
        }
        if ($this->isNewSnapshot($incoming, $previous)) {
            $this->storage->publish($id, $code, $incoming, $previous);
        }
        $this->stockState->persist($id, $state['stock'], $state['caps']);
    }

    public function history(int $policyId, string $supplier, int $limit = 50, ?int $beforeVersion = null): array
    {
        $code = $this->supplierCode($this->get($policyId), $supplier);
        return $this->storage->history($policyId, $code, $this->validation->integer($limit, 'history page size', 1, 500), $beforeVersion);
    }

    public function historicalOffers(int $policyId, string $supplier, int $version, int $after = 0, int $limit = 500): array
    {
        $code = $this->supplierCode($this->get($policyId), $supplier);
        $records = $this->storage->page(
            $policyId,
            $code,
            $version,
            $this->validation->integer($after, 'offer cursor', 0, 4294967295),
            $this->validation->integer($limit, 'offer page size', 1, 1000)
        );
        foreach ($records as &$offer) {
            $offer['cost'] = Policy::format($offer['cost']);
            $offer['qty'] = Policy::format($offer['qty']);
            if (isset($offer['observed_at'])) {
                $offer['observed_at'] = gmdate('Y-m-d\TH:i:s\Z', $offer['observed_at']);
            }
        }
        unset($offer);
        return $records;
    }

    /** Export an older accepted snapshot as a proposal input with a new version. */
    public function correctionRecords(int $policyId, string $supplier, int $fromVersion, int $newVersion, int $after = 0): \Generator
    {
        $policy = $this->get($policyId);
        $code = $this->supplierCode($policy, $supplier);
        $settings = array_column($policy['suppliers'], null, 'code')[$code];
        $latest = $this->storage->current($policyId, false)[$code]['version'] ?? 0;
        if (
            $newVersion <= $latest || $newVersion > 999999999999999999
            || ($settings['version_clock'] === 'unix_seconds' && $newVersion > time())
        ) {
            throw new InvalidArgumentException('Choose a valid new snapshot version above the current supplier version.');
        }
        $version = ['version' => (string) $newVersion];
        if (($settings['snapshot_mode'] ?? 'full') === 'incremental') {
            $current = $this->storage->current($policyId, true)[$code]['offers'] ?? [];
            $historical = $this->correctionOffers($policyId, $code, $fromVersion, 0);
            $position = 0;
            foreach ($this->engine->correctionChanges($historical, $current, $settings) as $offer) {
                if (++$position > $after) {
                    yield $offer + $version + ['base_version' => (string) $latest];
                }
            }
            if ($position === 0) {
                throw new InvalidArgumentException('The historical and current snapshots have no offers to correct.');
            }
            return;
        }
        $found = false;
        foreach ($this->correctionOffers($policyId, $code, $fromVersion, max(0, $after)) as $offer) {
            $found = true;
            yield $offer + $version;
        }
        if (!$found && $after <= 0) {
            throw new InvalidArgumentException('The historical snapshot has no offers. Submit a complete snapshot with explicit zero quantities.');
        }
    }

    private function correctionOffers(int $policyId, string $code, int $version, int $cursor): \Generator
    {
        while ($page = $this->historicalOffers($policyId, $code, $version, $cursor)) {
            foreach ($page as $offer) {
                $cursor = $offer['position'];
                unset($offer['position'], $offer['observed_version'], $offer['observed_at']);
                yield $offer;
            }
        }
    }

    public function reevaluate(int $policyId): array
    {
        return $this->mutex->exclusive(fn (): array => $this->reviewPolicy($policyId), 'policy_' . $policyId);
    }

    private function reviewPolicy(int $id): array
    {
        $db = $this->resource->getConnection();
        $policy = $this->get($id);
        $result = ['policy_id' => $id, 'scanned' => 0, 'changed' => 0, 'event_id' => null];
        $metadata = $this->storage->current($id, false);
        if (!$metadata) {
            return $result;
        }
        $now = time();
        $statuses = [];
        $expired = [];
        foreach ($policy['suppliers'] as $supplier) {
            $code = $supplier['code'];
            $statuses[$code] = $this->engine->freshness($supplier, $metadata[$code] ?? null, $now)['status'];
            if (isset($metadata[$code])) {
                $expired[$code] = $this->storage->expiredOffers($id, $supplier, $metadata[$code], $now);
            }
        }
        $scope = $this->forecasting->scope($policy['website_id']);
        $policy['base_currency'] = $scope['base_currency'];
        $date = ($policy['safety_stock_days'] ?? 0) ? gmdate('Y-m-d', $now) : null;
        $signature = hash('sha256', $this->encode([$policy['revision'], $metadata, $statuses, $expired, $scope, $date]));
        $reviewTable = $this->resource->getTableName('kramkit_import_supplier_review');
        $last = $db->fetchOne($db->select()->from($reviewTable, 'signature')->where('policy_id = ?', $id)
            ->order('id DESC')->limit(1));
        if ($last === $signature) {
            return $result;
        }
        $db->beginTransaction();
        try {
            $snapshots = $this->storage->current($id, true);
            $state = $this->stockState->read($id);
            $targets = array_unique(array_merge(array_map('strval', array_keys($state['stock'])), $this->snapshotSkus($snapshots)));
            $options = $this->data->options($policy, $targets, $now) + ['caps' => $state['caps'], 'guard' => true,
                'max_landed' => $this->loadReviewCostLimits($targets, $policy),
            ];
            $decisions = $this->engine->decide($policy, $snapshots, $targets, $now, $options);
            foreach (array_chunk($decisions, 500) as $batch) {
                $result['scanned'] += count($batch);
                $result['changed'] += $this->reduceBatch($policy, $state['stock'], $batch, $scope);
            }
            $db->insert($reviewTable, [
                'policy_id' => $id, 'signature' => $signature, 'reviewed_at' => gmdate('Y-m-d H:i:s', $now),
                'scanned' => $result['scanned'], 'changed' => $result['changed'], 'summary' => $this->encode($statuses),
            ]);
            $result['event_id'] = (int) $db->lastInsertId($reviewTable);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        return $result;
    }

    private function loadReviewCostLimits(array $skus, array $policy): array
    {
        $margin = $this->validation->decimal($policy['minimum_margin_percent'], 'minimum margin percent', 2, 2);
        $limits = [];
        foreach (array_chunk($skus, 500) as $chunk) {
            $prices = $this->bulk->load(array_map(static fn (string $sku): array => ['sku' => $sku, 'price' => '1'], $chunk), true);
            foreach ($chunk as $sku) {
                $price = $prices['prices'][$prices['products'][$sku]['linked'] ?? 0] ?? '0';
                $units = max(0, (int) floor((float) $price * 10000 + 0.00001));
                $limits[$sku] = intdiv($units * (10000 - $margin), 10000);
            }
        }
        return $limits;
    }

    private function reduceBatch(array $policy, array $previous, array $decisions, array $scope): int
    {
        $current = $this->bulk->load(array_map(static fn (array $decision): array => [
            'sku' => $decision['sku'], 'source_code' => $decision['source_code'],
        ], $decisions), true);
        $plans = $stock = $caps = [];
        foreach ($decisions as $decision) {
            $sku = $decision['sku'];
            $source = $decision['source_code'];
            $item = $current['items'][$sku][$source] ?? [];
            $physical = StockState::units((float) ($item['quantity'] ?? 0));
            $entitled = ($scope['sources'][$source] ?? false) ? $this->validation->decimal($decision['qty'], 'source quantity', 4, 8) : 0;
            $state = StockState::reconcile($previous[$sku] ?? null, $physical, $entitled, false);
            $stock[$sku] = $state + ['supplier_code' => $decision['selected_supplier']];
            $caps[$sku] = $decision['pool_caps'];
            if (!$item) {
                continue;
            }
            $qty = $state['physical_units'];
            $status = $qty > 0 && (int) $item['status'] === 1 ? '1' : '0';
            if ($qty === $physical && (string) $item['status'] === $status) {
                continue;
            }
            $planData = $current;
            // An unlinked or disabled source can still carry stored inventory that must be withdrawn.
            $planData['sources'][$source] = true;
            $plans[] = $this->bulk->plan(['sku' => $sku, 'source_code' => $source, 'qty' => Policy::format($qty), 'is_in_stock' => $status], $planData);
        }
        $this->bulk->write($plans);
        $this->stockState->persist($policy['id'], $stock, $caps);
        return count($plans);
    }

    private function inspectDecisions(
        array $decisions,
        array $scope,
        array $policy,
        array $current,
        array $options,
        array $withdrawn,
        string $code,
        array &$output,
        array &$inspected,
        array &$notes,
        array &$stock,
        array &$caps,
        \HashContext $digest
    ): void {
        $prices = $this->bulk->load(array_map(static fn (array $decision): array => ['sku' => $decision['sku'], 'price' => '1'], $decisions));
        foreach ($decisions as $decision) {
            $sku = $decision['sku'];
            $source = $decision['source_code'];
            $entitlement = $this->validation->decimal($decision['qty'], 'source quantity', 4, 8);
            $forecast = $this->forecasting->estimate($sku, $source, (float) $decision['qty'], $scope);
            $status = $forecast['status'];
            if (in_array($status, ['pending_product', 'outside_website'], true)) {
                if ((isset($withdrawn[$sku]) && $entitlement === 0) || (isset($current['stock'][$sku]) && !$decision['offers'])) {
                    $note = sprintf('The withdrawn Magento SKU %s is missing or outside the policy website.', $sku);
                    $notes[] = $note;
                    hash_update($digest, $this->encode($note));
                    if ($status === 'pending_product') {
                        continue;
                    }
                } else {
                    throw new InvalidArgumentException(sprintf('Supplier SKU target %s must be an existing product on the policy website.', $sku));
                }
            } elseif ($status !== 'estimated') {
                throw new InvalidArgumentException(sprintf('Magento inventory for supplier SKU %s could not be forecast.', $sku));
            }
            $mayIncrease = false;
            $lead = null;
            foreach ($decision['offers'] as $offer) {
                if (
                    $offer['reason'] === 'pool_representative' && $offer['supplier'] === $decision['selected_supplier']
                    && $offer['pool'] === $decision['selected_pool']
                ) {
                    $lead = $offer['lead_days'];
                }
                if ($offer['incoming'] && in_array($offer['reason'], ['pool_representative', 'shared_pool_duplicate'], true)) {
                    $mayIncrease = true;
                }
            }
            $last = $current['stock'][$sku] ?? null;
            $physical = StockState::units((float) ($forecast['current_source_qty'] ?? 0));
            $previousInStock = $forecast['current_source_in_stock'] ?? null;
            $state = StockState::reconcile($last, $physical, $entitlement, $mayIncrease);
            $qty = $state['physical_units'];
            $stocked = $qty > 0 && ($previousInStock !== false || ($mayIncrease && $qty > $physical));
            $decision['eligible_qty'] = $decision['qty'];
            $decision['qty'] = Policy::format($qty);
            $decision['depleted_qty'] = Policy::format($state['depleted_units']);
            $decision['supplier_changed'] = ($last['supplier_code'] ?? null) !== null && $last['supplier_code'] !== $decision['selected_supplier'];
            $price = $prices['prices'][$prices['products'][$sku]['linked'] ?? 0] ?? null;
            $margin = $price === null || (float) $price <= 0 || $decision['pricing_cost'] === null ? null
                : round(100 * ((float) $price - (float) $decision['pricing_cost']) / (float) $price, 4);
            $decision['margin_at_risk'] = $margin !== null && $margin < (float) $policy['minimum_margin_percent'];
            if ($decision['profit'] !== null) {
                $decision['profit']['current_price'] = $price;
                $decision['profit']['current_margin_percent'] = $margin;
            }
            $decision['forecast'] = $this->data->addProjection(
                $this->forecasting->replaceProposal($forecast, (float) $decision['qty'], $stocked),
                $options['daily_demand'][$sku] ?? 0.0,
                $lead
            );
            if (isset($withdrawn[$sku])) {
                $decision['reasons'][] = sprintf('%s withdrew an offer in this delivery.', $code);
            }
            $output[] = array_filter([
                'sku' => $sku, 'source_code' => $source, 'qty' => $decision['qty'],
                'is_in_stock' => $stocked ? '1' : '0', 'price' => $qty > 0 ? $decision['price'] : null,
            ], static fn (?string $value): bool => $value !== null);
            $stock[$sku] = $state + ['supplier_code' => $decision['selected_supplier']];
            $caps[$sku] = $decision['pool_caps'];
            $inspected[] = $decision;
            foreach ($decision['offers'] as &$offer) {
                unset($offer['valid_until']);
            }
            unset($offer);
            hash_update($digest, $this->encode([$decision, $state]));
        }
    }

    private function snapshotSkus(array $snapshots): array
    {
        $skus = [];
        foreach ($snapshots as $snapshot) {
            foreach ($snapshot['offers'] as $offer) {
                $skus[$offer['sku']] = true;
            }
        }
        return array_map('strval', array_keys($skus));
    }

    private function supplierCode(array $policy, mixed $supplier): string
    {
        $code = $this->validation->code($supplier, 'supplier code');
        if (!in_array($code, array_column($policy['suppliers'], 'code'), true)) {
            throw new InvalidArgumentException('The profile supplier is missing from the sourcing policy.');
        }
        return $code;
    }

    public function forecast(string $sku, string $sourceCode, float $quantity, int $websiteId, ?bool $inStock = null): array
    {
        return $this->forecasting->forWebsite($sku, $sourceCode, $quantity, $websiteId, $inStock);
    }

    private function requireSource(array $policy): array
    {
        $scope = $this->forecasting->scope($policy['website_id']);
        foreach (Policy::sourceCodes($policy) as $source) {
            if (($scope['sources'][$source] ?? false) !== true) {
                throw new InvalidArgumentException(sprintf('Magento source %s must be enabled and assigned to the policy website stock.', $source));
            }
        }
        return $scope;
    }

    private function checkScopeChange(array $old, array $policy): void
    {
        $accepted = $this->storage->current($old['id'], false);
        if ($accepted === []) {
            return;
        }
        if ($policy['source_code'] !== $old['source_code'] || $policy['website_id'] !== $old['website_id']) {
            throw new InvalidArgumentException('The website and managed source are fixed once a supplier snapshot has been applied.');
        }
        $priorRoutes = Policy::sourceRoutes($old);
        $nextRoutes = Policy::sourceRoutes($policy);
        $changed = [];
        foreach (array_keys($priorRoutes + $nextRoutes) as $sku) {
            if (($priorRoutes[$sku] ?? $old['source_code']) !== ($nextRoutes[$sku] ?? $policy['source_code'])) {
                $changed[] = (string) $sku;
            }
        }
        if ($changed && $this->stockState->owns($old['id'], $changed)) {
            throw new InvalidArgumentException('The managed source for a SKU is fixed once its inventory has been applied.');
        }
        if ($changed) {
            foreach ($this->storage->current($old['id'], true, $changed) as $snapshot) {
                if ($snapshot['offers']) {
                    throw new InvalidArgumentException('The managed source for a SKU is fixed once a supplier offer has been applied.');
                }
            }
        }
        $oldSuppliers = array_column($old['suppliers'], null, 'code');
        $suppliers = array_column($policy['suppliers'], null, 'code');
        foreach ($accepted as $code => $snapshot) {
            if (!isset($suppliers[$code])) {
                throw new InvalidArgumentException(sprintf('Keep supplier %s in the policy and disable it to retire it.', $code));
            }
            if ($oldSuppliers[$code]['pool'] !== $suppliers[$code]['pool']) {
                throw new InvalidArgumentException(sprintf('Keep the accepted physical pool code for supplier %s.', $code));
            }
            $oldAliases = [];
            foreach ($oldSuppliers[$code]['crosswalk'] as $alias) {
                foreach (['supplier_sku', 'ean'] as $identifier) {
                    if ($alias[$identifier] !== '') {
                        $oldAliases[$identifier][$alias[$identifier]] = $alias['pool'] ?? $oldSuppliers[$code]['pool'];
                    }
                }
            }
            foreach ($suppliers[$code]['crosswalk'] as $alias) {
                $pool = $alias['pool'] ?? $suppliers[$code]['pool'];
                foreach (['supplier_sku', 'ean'] as $identifier) {
                    if (isset($oldAliases[$identifier][$alias[$identifier]]) && $oldAliases[$identifier][$alias[$identifier]] !== $pool) {
                        throw new InvalidArgumentException(sprintf('Keep accepted alias pool codes for supplier %s.', $code));
                    }
                }
            }
            if ($oldSuppliers[$code]['version_clock'] !== $suppliers[$code]['version_clock']) {
                throw new InvalidArgumentException(sprintf('The version clock for %s is fixed once its snapshot has been applied.', $code));
            }
        }
    }

    private function checkOwnership(int $id, array $policy): void
    {
        $targets = array_fill_keys(array_map('mb_strtolower', array_column($policy['source_routes'] ?? [], 'sku')), true);
        $sources = array_map('strtolower', Policy::sourceCodes($policy));
        foreach ($policy['suppliers'] as $supplier) {
            foreach ($supplier['crosswalk'] as $entry) {
                $targets[mb_strtolower($entry['sku'])] = true;
            }
        }
        foreach ($this->all() as $other) {
            if ($other['id'] === $id) {
                continue;
            }
            if (array_intersect($sources, array_map('strtolower', Policy::sourceCodes($other)))) {
                throw new InvalidArgumentException('The managed source already belongs to another sourcing policy.');
            }
            $this->checkSkuConflicts($other['source_routes'] ?? [], $targets);
            foreach ($other['suppliers'] as $supplier) {
                $this->checkSkuConflicts($supplier['crosswalk'], $targets);
            }
            $this->checkSkuConflicts($this->stockState->findConflicts($other['id'], array_keys($targets)), $targets);
            foreach ($this->storage->current($other['id'], true) as $snapshot) {
                $this->checkSkuConflicts($snapshot['offers'], $targets);
            }
        }
    }

    private function checkSkuConflicts(array $rows, array $targets): void
    {
        foreach ($rows as $row) {
            if (isset($targets[mb_strtolower($row['sku'])])) {
                throw new InvalidArgumentException(sprintf('Magento SKU %s already belongs to another sourcing policy.', $row['sku']));
            }
        }
    }

    private function isNewSnapshot(array $incoming, ?array $previous): bool
    {
        if ($previous === null || $incoming['version'] > $previous['version']) {
            return true;
        }
        if ($incoming['version'] < $previous['version']) {
            throw new InvalidArgumentException('The supplier snapshot is older than the accepted version.');
        }
        if (!hash_equals($previous['hash'], $incoming['hash'])) {
            throw new InvalidArgumentException('This supplier version already has different accepted content. Supply a new version.');
        }
        return false;
    }

    private function policyRow(array $row): array
    {
        return ['id' => (int) $row['id'], 'revision' => (int) $row['revision']]
            + json_decode($row['definition'], true, 16, JSON_THROW_ON_ERROR);
    }

    private function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function policyTable(): string
    {
        return $this->resource->getTableName('kramkit_import_supplier_policy');
    }
}
