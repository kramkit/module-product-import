<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

class EligibleOffers
{
    public function __construct(
        private readonly Hub $hub,
        private readonly SnapshotStore $snapshots,
        private readonly StockState $stock,
        private readonly Forecast $forecast,
        private readonly Engine $engine,
        private readonly PlanningData $data,
        private readonly Policy $validation
    ) {
    }

    /** @return array<string, list<array>> Fresh alternatives in policy rank order. Pool quantities are shared. */
    public function forSkus(
        int $websiteId,
        string $baseCurrency,
        array $skus,
        string $region = '',
        ?int $maximumLeadDays = null
    ): array {
        $wanted = $this->wanted($skus);
        $region = $this->validation->region($region);
        $baseCurrency = $this->validation->currency($baseCurrency);
        if (!$wanted || $baseCurrency === '') {
            return [];
        }
        $scope = $this->forecast->scope($websiteId);
        if ($baseCurrency !== $scope['base_currency']) {
            return [];
        }
        $now = time();
        $results = [];
        foreach ($this->hub->all() as $policy) {
            if ($policy['website_id'] !== $websiteId) {
                continue;
            }
            $matched = $this->matched($policy, $wanted);
            if (!$matched) {
                continue;
            }
            $policy['base_currency'] = $baseCurrency;
            $id = $policy['id'];
            $snapshots = $this->snapshots->current($id, true, $matched);
            $state = $this->stock->read($id, $matched);
            $decisions = $this->engine->decide($policy, $snapshots, $matched, $now, [
                'caps' => $state['caps'], 'guard' => true, 'region' => $region, 'max_lead_days' => $maximumLeadDays ?? 365,
                'history' => (float) ($policy['history_weight_percent'] ?? 0) > 0 ? $this->data->costHistory($policy, $matched, $now) : [],
            ]);
            foreach ($decisions as $decision) {
                $sku = $decision['sku'];
                if (!($scope['sources'][$decision['source_code']] ?? false)) {
                    continue;
                }
                foreach ($decision['offers'] as $offer) {
                    if (!in_array($offer['reason'], ['pool_representative', 'shared_pool_duplicate'], true)) {
                        continue;
                    }
                    $results[$sku][] = [
                        'supplier_code' => $offer['supplier'],
                        'supplier_sku' => $offer['supplier_sku'] !== '' ? $offer['supplier_sku'] : $offer['ean'],
                        'source_code' => $decision['source_code'],
                        'pool_key' => hash('sha256', json_encode([$sku, $offer['pool']], JSON_THROW_ON_ERROR)),
                        'available_qty' => $offer['pool_available'],
                        'landed_cost' => $offer['cost'],
                        'snapshot_token' => $snapshots[$offer['supplier']]['hash'],
                        'valid_until' => $offer['valid_until'],
                        'lead_days' => $offer['lead_days'],
                        'minimum_qty' => $offer['minimum_qty'],
                        'supplier_version' => $offer['version'],
                        'reliability' => $offer['reliability'],
                        'minimum_margin_percent' => $policy['minimum_margin_percent'],
                    ];
                }
            }
        }
        return $results;
    }

    /** @return list<string> Managed lines include policies with no currently eligible supplier. */
    public function managedSkus(int $websiteId, array $skus): array
    {
        $wanted = $this->wanted($skus);
        $result = [];
        foreach ($this->hub->all() as $policy) {
            if ($policy['website_id'] === $websiteId) {
                array_push($result, ...$this->matched($policy, $wanted),
                    ...$this->stock->owns($policy['id'], array_map('strval', array_keys($wanted))));
            }
        }
        return array_values(array_unique($result, SORT_STRING));
    }

    private function wanted(array $skus): array
    {
        return array_fill_keys(array_map($this->validation->sku(...), $skus), true);
    }

    private function matched(array $policy, array $wanted): array
    {
        $matched = [];
        foreach ($policy['suppliers'] as $supplier) {
            foreach ($supplier['crosswalk'] as $alias) {
                if (isset($wanted[$alias['sku']])) {
                    $matched[$alias['sku']] = true;
                }
            }
        }
        return array_map('strval', array_keys($matched));
    }
}
