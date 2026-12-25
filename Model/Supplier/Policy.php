<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

use DateTimeImmutable;
use InvalidArgumentException;

class Policy
{
    public const MAX_SUPPLIERS = 25;
    public const MAX_UNITS = 999999999999;

    public function normalize(array $data): array
    {
        $suppliers = [];
        $skuSpellings = [];
        foreach ($this->list($data['suppliers'] ?? null, 'suppliers', self::MAX_SUPPLIERS) as $supplier) {
            $code = $this->code($supplier['code'] ?? '', 'supplier code');
            if (isset($suppliers[$code])) {
                throw new InvalidArgumentException('Supplier codes must be unique in each policy.');
            }
            $pool = $this->code($supplier['pool'] ?? $code, 'physical pool code');
            $outage = $supplier['outage_until'] ?? '';
            if ($outage !== '' && !is_string($outage)) {
                throw new InvalidArgumentException('Outage end must be a UTC date such as 2027-01-01T00:00:00Z.');
            }
            if ($outage !== '') {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $outage, new \DateTimeZone('UTC'));
                if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $outage) {
                    throw new InvalidArgumentException('Outage end must be a UTC date such as 2027-01-01T00:00:00Z.');
                }
            }
            $priority = $this->integer($supplier['priority'] ?? 100, 'supplier priority', 0, 10000);
            $crosswalk = [];
            $supplierSkus = $eans = [];
            foreach ($this->list($supplier['crosswalk'] ?? null, 'crosswalk') as $row) {
                $sku = $this->sku($row['sku'] ?? '');
                $folded = mb_strtolower($sku);
                if (($skuSpellings[$folded] ?? $sku) !== $sku) {
                    throw new InvalidArgumentException('Use one exact Magento SKU spelling throughout the policy.');
                }
                $skuSpellings[$folded] = $sku;
                $supplierSku = $this->identifier($row['supplier_sku'] ?? '', 'supplier SKU', 128, true);
                $ean = $this->ean($row['ean'] ?? '');
                if ($supplierSku === '' && $ean === '') {
                    throw new InvalidArgumentException('Each crosswalk entry needs a supplier SKU or EAN.');
                }
                if (($supplierSku !== '' && isset($supplierSkus[$supplierSku])) || ($ean !== '' && isset($eans[$ean]))) {
                    throw new InvalidArgumentException('Supplier SKU and EAN aliases must be unique within each supplier.');
                }
                $supplierSkus[$supplierSku] = $eans[$ean] = true;
                $crosswalk[] = [
                    'supplier_sku' => $supplierSku,
                    'ean' => $ean,
                    'sku' => $sku,
                    'pool' => isset($row['pool']) ? $this->code($row['pool'], 'physical pool code') : null,
                    'priority' => isset($row['priority']) ? $this->integer($row['priority'], 'offer priority', 0, 10000) : null,
                ];
            }
            usort($crosswalk, static fn (array $a, array $b): int =>
                strcmp($a['supplier_sku'], $b['supplier_sku']) ?: strcmp($a['ean'], $b['ean']));
            $suppliers[$code] = [
                'code' => $code,
                'enabled' => $this->boolean($supplier['enabled'] ?? true, 'supplier enabled'),
                'priority' => $priority,
                'pool' => $pool,
                'buffer' => self::format($this->decimal($supplier['buffer'] ?? 0, 'stock buffer', 4, 8)),
                'max_age_minutes' => $this->integer($supplier['max_age_minutes'] ?? 1440, 'maximum age in minutes', 1, 525600),
                'max_lead_days' => $this->integer($supplier['max_lead_days'] ?? 365, 'maximum lead days', 0, 365),
                'version_clock' => $this->choice($supplier['version_clock'] ?? 'sequence', 'version clock', ['sequence', 'unix_seconds']),
                'snapshot_mode' => $this->choice($supplier['snapshot_mode'] ?? 'full', 'snapshot mode', ['full', 'incremental']),
                'outage_until' => $outage,
                'regions' => $this->regions($supplier['regions'] ?? []),
                'currency' => $this->currency($supplier['currency'] ?? ''),
                'exchange_rate' => $this->exchangeRate($supplier['exchange_rate'] ?? '1'),
                'unit_freight' => self::format($this->decimal($supplier['unit_freight'] ?? '0', 'per-unit freight', 4, 8)),
                'unit_handling' => self::format($this->decimal($supplier['unit_handling'] ?? '0', 'per-unit handling', 4, 8)),
                'order_freight' => self::format($this->decimal($supplier['order_freight'] ?? '0', 'per-order freight', 4, 8)),
                'minimum_qty' => self::format($this->decimal($supplier['minimum_qty'] ?? '0', 'minimum order quantity', 4, 8)),
                'reliability_percent' => $this->percent($supplier['reliability_percent'] ?? '100', 'supplier reliability'),
                'crosswalk' => $crosswalk,
            ];
        }
        ksort($suppliers, SORT_STRING);
        $sourceCode = $this->sourceCode($data['source_code'] ?? '');
        $routes = [];
        $entries = $data['source_routes'] ?? [];
        foreach ($entries === [] ? [] : $this->list($entries, 'source routes') as $route) {
            $sku = $this->sku($route['sku'] ?? '');
            $folded = mb_strtolower($sku);
            if (isset($routes[$folded]) || ($skuSpellings[$folded] ?? $sku) !== $sku) {
                throw new InvalidArgumentException('Map each exact Magento SKU to only one managed source.');
            }
            $routes[$folded] = ['sku' => $sku, 'source_code' => $this->sourceCode($route['source_code'] ?? '')];
        }
        ksort($routes, SORT_STRING);
        $rounding = $this->decimal($data['rounding_increment'] ?? '0.01', 'rounding increment', 4, 8);
        if ($rounding === 0) {
            throw new InvalidArgumentException('Price rounding increment must be greater than zero.');
        }
        $margin = $this->decimal($data['minimum_margin_percent'] ?? 0, 'minimum margin percent', 2, 2);
        $markup = $this->decimal($data['markup_percent'] ?? 0, 'markup percent', 2, 4);
        if ($markup > 100000) {
            throw new InvalidArgumentException('Markup percent cannot exceed 1,000.');
        }

        return [
            'name' => $this->identifier($data['name'] ?? '', 'policy name', 120),
            'website_id' => $this->integer($data['website_id'] ?? 0, 'website ID', 1, 65535),
            'source_code' => $sourceCode,
            'source_routes' => array_values($routes),
            'strategy' => $this->choice($data['strategy'] ?? 'lowest_cost', 'strategy', ['lowest_cost', 'priority', 'fastest', 'best_value']),
            'quantity_mode' => $this->choice($data['quantity_mode'] ?? 'winner_pool', 'quantity mode', ['winner_pool', 'sum_distinct_pools']),
            'markup_percent' => self::format($markup, 2),
            'minimum_margin_percent' => self::format($margin, 2),
            'rounding_increment' => self::format($rounding),
            'region' => $this->region($data['region'] ?? ''),
            'auto_reevaluate' => $this->boolean($data['auto_reevaluate'] ?? true, 'automatic availability review'),
            'safety_stock_days' => $this->integer($data['safety_stock_days'] ?? 0, 'safety stock days', 0, 365),
            'demand_lookback_days' => $this->integer($data['demand_lookback_days'] ?? 30, 'demand lookback days', 1, 365),
            'cost_lookback_days' => $this->integer($data['cost_lookback_days'] ?? 30, 'historical cost lookback days', 1, 365),
            'history_weight_percent' => $this->percent($data['history_weight_percent'] ?? '0', 'historical cost weight'),
            'minimum_reliability_percent' => $this->percent($data['minimum_reliability_percent'] ?? '0', 'minimum supplier reliability'),
            'suppliers' => array_values($suppliers),
        ];
    }

    public function integer(mixed $value, string $field, int $min, int $max): int
    {
        if (!is_int($value) && (!is_string($value) || !preg_match('/^[0-9]{1,19}$/D', $value))) {
            throw new InvalidArgumentException(sprintf('Use a whole number for %s.', $field));
        }
        $number = (int) $value;
        if ($number < $min || $number > $max || (is_string($value) && (ltrim($value, '0') ?: '0') !== (string) $number)) {
            throw new InvalidArgumentException(sprintf('Use a value from %d to %d for %s.', $min, $max, $field));
        }
        return $number;
    }

    /** Convert nonnegative decimal input to exact fixed-point units. */
    public function decimal(mixed $value, string $field, int $scale, int $digits): int
    {
        if (is_float($value) && is_finite($value)) {
            $value = json_encode($value, JSON_THROW_ON_ERROR);
        }
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || !preg_match('/^([0-9]{1,' . $digits . '})(?:\.([0-9]{1,' . $scale . '}))?$/D', $value, $parts)) {
            throw new InvalidArgumentException(sprintf('Use a nonnegative decimal for %s with at most %d whole and %d fractional digits.', $field, $digits, $scale));
        }
        return (int) ($parts[1] . str_pad($parts[2] ?? '', $scale, '0'));
    }

    public static function format(int $units, int $scale = 4): string
    {
        $padded = str_pad((string) $units, $scale + 1, '0', STR_PAD_LEFT);
        $fraction = rtrim(substr($padded, -$scale), '0');
        return substr($padded, 0, -$scale) . ($fraction === '' ? '' : '.' . $fraction);
    }

    public function identifier(mixed $value, string $field, int $length, bool $optional = false): string
    {
        if (!is_string($value) || preg_match('/[\p{Cc}]/u', $value) !== 0) {
            throw new InvalidArgumentException(sprintf('Use valid UTF-8 without control characters for %s.', $field));
        }
        $value = trim($value);
        if ((!$optional && $value === '') || mb_strlen($value) > $length) {
            throw new InvalidArgumentException(sprintf('Check the length of %s (maximum %d characters).', $field, $length));
        }
        return $value;
    }

    public function sku(mixed $value): string
    {
        $sku = $this->identifier($value, 'Magento SKU', 64);
        if ($sku === '0') {
            throw new InvalidArgumentException('Magento does not accept a SKU of 0.');
        }
        return $sku;
    }

    public static function sourceRoutes(array $policy): array
    {
        return array_column($policy['source_routes'] ?? [], 'source_code', 'sku');
    }

    public static function sourceCodes(array $policy): array
    {
        return array_unique([$policy['source_code'], ...array_values(self::sourceRoutes($policy))]);
    }

    private function sourceCode(mixed $value): string
    {
        $sourceCode = $this->identifier($value, 'Magento source code', 255);
        if (!preg_match('/^[A-Za-z0-9_.-]+$/D', $sourceCode)) {
            throw new InvalidArgumentException('Use a valid Magento inventory source code.');
        }
        return $sourceCode;
    }

    public function ean(mixed $value): string
    {
        if (!is_string($value) || ($value !== '' && !preg_match('/^(?:[0-9]{8}|[0-9]{13})$/D', $value))) {
            throw new InvalidArgumentException('Use an eight-digit or thirteen-digit EAN string.');
        }
        return $value;
    }

    public function code(mixed $value, string $field): string
    {
        if (!is_string($value) || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $value)) {
            throw new InvalidArgumentException(sprintf('Use a lowercase code starting with a letter for %s.', $field));
        }
        return $value;
    }

    public function region(mixed $value): string
    {
        if (!is_string($value) || ($value !== '' && !preg_match('/^[A-Z]{2}$/D', $value))) {
            throw new InvalidArgumentException('Use a two-letter uppercase destination country code.');
        }
        return $value;
    }

    public function currency(mixed $value): string
    {
        if (!is_string($value) || ($value !== '' && !preg_match('/^[A-Z]{3}$/D', $value))) {
            throw new InvalidArgumentException('Use a three-letter uppercase currency code.');
        }
        return $value;
    }

    private function regions(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || in_array('', $value, true)) {
            throw new InvalidArgumentException('Provide a list of destination country codes.');
        }
        $regions = array_unique(array_map($this->region(...), $value));
        sort($regions, SORT_STRING);
        return $regions;
    }

    private function percent(mixed $value, string $field): string
    {
        $units = $this->decimal($value, $field, 2, 3);
        if ($units > 10000) {
            throw new InvalidArgumentException(sprintf('Use a value from 0 to 100 for %s.', $field));
        }
        return self::format($units, 2);
    }

    private function exchangeRate(mixed $value): string
    {
        $units = $this->decimal($value, 'exchange rate', 6, 4);
        if ($units === 0) {
            throw new InvalidArgumentException('Exchange rate must be greater than zero.');
        }
        return self::format($units, 6);
    }

    private function list(mixed $value, string $field, ?int $max = null): array
    {
        if (!is_array($value) || !array_is_list($value) || !$value || ($max !== null && count($value) > $max)) {
            throw new InvalidArgumentException(sprintf('Provide a nonempty %s list within any applicable policy limit.', $field));
        }
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException(sprintf('Provide an object for each %s entry.', $field));
            }
        }
        return $value;
    }

    private function choice(mixed $value, string $field, array $choices): string
    {
        if (!in_array($value, $choices, true)) {
            throw new InvalidArgumentException(sprintf('Choose one of %s for %s.', implode(', ', $choices), $field));
        }
        return $value;
    }

    private function boolean(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf('Use a JSON boolean for %s.', $field));
        }
        return $value;
    }
}
