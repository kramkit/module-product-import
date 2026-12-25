<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

use InvalidArgumentException;

class Economics
{
    public function __construct(private readonly Policy $validation)
    {
    }

    public function offer(array $offer, array $supplier, array $policy, ?int $historical): array
    {
        $baseCurrency = $policy['base_currency'] ?? '';
        $currency = $supplier['currency'] ?? '';
        $rate = $this->validation->decimal($supplier['exchange_rate'] ?? '1', 'exchange rate', 6, 4);
        if ($baseCurrency !== '' && ($currency === '' || $currency === $baseCurrency) && $rate !== 1000000) {
            throw new InvalidArgumentException('Use an exchange rate of 1 for a supplier using the catalog base currency.');
        }
        $minimum = $this->validation->decimal($supplier['minimum_qty'] ?? '0', 'minimum order quantity', 4, 8);
        $unitFreight = $this->validation->decimal($supplier['unit_freight'] ?? '0', 'per-unit freight', 4, 8);
        $unitHandling = $this->validation->decimal($supplier['unit_handling'] ?? '0', 'per-unit handling', 4, 8);
        $orderFreight = $this->validation->decimal($supplier['order_freight'] ?? '0', 'per-order freight', 4, 8);
        if ($orderFreight > 0 && $minimum === 0) {
            $minimum = 10000;
        }
        $freightPerUnit = $this->divideUp($orderFreight * 10000, max(1, $minimum ?: 10000));
        $surcharges = $unitFreight + $unitHandling + $freightPerUnit;
        $cost = $this->convert($offer['cost'] + $surcharges, $rate);
        $historicalCost = $historical === null ? null : $this->convert($historical + $surcharges, $rate);
        $weight = $this->validation->decimal($policy['history_weight_percent'] ?? '0', 'historical cost weight', 2, 3);
        $reliability = $this->validation->decimal($supplier['reliability_percent'] ?? '100', 'supplier reliability', 2, 3);
        $rankCost = $historicalCost === null ? $cost : $this->divideUp($cost * (10000 - $weight) + $historicalCost * $weight, 10000);
        return [
            'cost' => $cost,
            'unit_cost' => $offer['cost'],
            'minimum_qty' => $minimum,
            'unit_freight' => $unitFreight,
            'unit_handling' => $unitHandling,
            'order_freight' => $orderFreight,
            'currency' => $currency ?: $baseCurrency,
            'exchange_rate' => Policy::format($rate, 6),
            'historical_cost' => $historicalCost,
            'rank_cost' => $rankCost,
            'reliability' => $reliability,
            'risk_cost' => $this->divideUp($rankCost * 10000, max(1, $reliability)),
        ];
    }

    public function price(int $cost, array $policy): int
    {
        $markup = $this->validation->decimal($policy['markup_percent'], 'markup percent', 2, 4);
        $margin = $this->validation->decimal($policy['minimum_margin_percent'], 'minimum margin percent', 2, 2);
        $increment = $this->validation->decimal($policy['rounding_increment'], 'rounding increment', 4, 8);
        $markedUp = $this->divideUp($cost * (10000 + $markup), 10000);
        $withMargin = $this->divideUp($cost * 10000, 10000 - $margin);
        $price = $this->divideUp(max($markedUp, $withMargin), $increment) * $increment;
        if ($price > Policy::MAX_UNITS) {
            throw new InvalidArgumentException('The rounded supplier price exceeds supported price precision.');
        }
        return $price;
    }

    private function convert(int $amount, int $rate): int
    {
        $whole = intdiv($amount, 1000000);
        if ($whole > intdiv(Policy::MAX_UNITS, $rate)) {
            throw new InvalidArgumentException('The landed supplier cost exceeds supported price precision.');
        }
        $cost = $whole * $rate + $this->divideUp(($amount % 1000000) * $rate, 1000000);
        if ($cost > Policy::MAX_UNITS) {
            throw new InvalidArgumentException('The landed supplier cost exceeds supported price precision.');
        }
        return $cost;
    }

    private function divideUp(int $numerator, int $denominator): int
    {
        return intdiv($numerator + $denominator - 1, $denominator);
    }
}
