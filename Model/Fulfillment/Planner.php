<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

class Planner
{
    public function open(array $line): float
    {
        return round((float)$line['allocated_qty'] - (float)$line['shipped_qty'] - (float)$line['released_qty'], 4);
    }

    public function plan(float $needed, bool $decimal, array $offers, array &$held, array $excluded): array
    {
        $offers = array_values($offers);
        usort($offers, static fn (array $a, array $b): int => [
            (float)$a['landed_cost'], (int)($a['lead_days'] ?? 0), -(float)($a['reliability'] ?? 0),
            $a['supplier_code'], $a['source_code'], $a['supplier_sku'],
        ] <=> [
            (float)$b['landed_cost'], (int)($b['lead_days'] ?? 0), -(float)($b['reliability'] ?? 0),
            $b['supplier_code'], $b['source_code'], $b['supplier_sku'],
        ]);
        $result = [];
        foreach ($offers as $offer) {
            if (isset($excluded[$offer['supplier_code']]) || $needed <= 0.0) {
                continue;
            }
            $key = $offer['pool_key'];
            $available = max(0.0, round((float)$offer['available_qty'] - $held[$key], 4));
            $quantity = min($needed, $available);
            $quantity = $decimal ? round($quantity, 4) : floor($quantity);
            if ($quantity <= 0.0 || $quantity < (float)($offer['minimum_qty'] ?? 0)) {
                continue;
            }
            $result[] = $offer + ['quantity' => $quantity];
            $held[$key] = round($held[$key] + $quantity, 4);
            $needed = round($needed - $quantity, 4);
        }
        return $result;
    }
}
