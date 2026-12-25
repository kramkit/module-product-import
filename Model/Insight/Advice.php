<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Insight;

final class Advice
{
    /** A content match is a review candidate. Never put it into the unattended mapping. */
    public static function columns(array $rows, array $known = []): array
    {
        $values = $result = [];
        foreach ($rows as $row) {
            foreach ($row as $column => $value) {
                $value = trim((string)$value);
                if ($value !== '' && strlen($value) <= 256) {
                    $values[$column][] = $value;
                }
            }
        }
        foreach ($values as $column => $sample) {
            $evidence = $units = $currencies = [];
            foreach ($sample as $value) {
                $targets = $known[$value] ?? [];
                if (preg_match('/^([0-9]+(?:[.,][0-9]+)?)\s*(kg|g|oz|lb|lbs|mg|cm|mm|m|in|ml|l|pcs|pieces)$/iD', $value, $m)) {
                    $unit = strtolower($m[2]);
                    $units[$unit] = true;
                    if (in_array($unit, ['kg','g','oz','lb','lbs','mg'], true)) {
                        $targets[] = 'weight';
                    } elseif (in_array($unit, ['pcs','pieces'], true)) {
                        $targets[] = 'qty';
                    }
                } elseif (preg_match('/^([A-Z]{3}|[€£¥$])?\s*[0-9]+(?:[.,][0-9]{1,4})?\s*([A-Z]{3}|[€£¥$])?$/Du', $value, $m)
                    && ($currency = $m[2] ?? $m[1] ?? '') !== ''
                    && in_array($currency, ['USD','CAD','EUR','GBP','PLN','CHF','AUD','JPY','CNY','INR','BRL','SEK','NOK','DKK','CZK','MXN','NZD','€','£','¥','$'], true)) {
                    $currencies[match ($currency) { '€' => 'EUR', '£' => 'GBP', default => $currency }] = true;
                    $targets[] = 'price';
                } elseif (preg_match('~^https://[^\s]+\.(?:jpg|jpeg|webp|png)(?:\?.*)?$~iD', $value)) {
                    $targets[] = 'image';
                } elseif (self::barcode($value)) {
                    $targets[] = 'ean';
                } elseif (str_contains($value, ' > ') || preg_match('~^Default Category/[^/]+~D', $value)) {
                    $targets[] = 'categories';
                } elseif (preg_match('/^(?=.*[a-z])(?=.*[0-9])[a-z0-9_-]{3,64}$/iD', $value)) {
                    $targets[] = 'sku';
                }
                foreach (array_unique($targets) as $target) {
                    $evidence[$target] = ($evidence[$target] ?? 0) + 1;
                }
            }
            arsort($evidence);
            $matches = array_filter($evidence, static fn ($n) => $n >= max(2, ceil(count($sample) * 0.8)));
            if ($matches || $units || $currencies) {
                $result[] = ['source' => $column, 'total' => count($sample), 'matches' => $matches,
                    'units' => array_keys($units), 'currencies' => array_keys($currencies)];
            }
        }
        return $result;
    }

    public static function explain(string $error): string
    {
        return match (true) {
            (bool)preg_match('/decimal|fractional|numeric|zero prices/i', $error) =>
                'Check decimal separators and units. Preview a decimal-comma rule for a whole column or correct this row.',
            (bool)preg_match('/duplicat|more than once/i', $error) =>
                'Keep one delivery per product and inventory source. Check whether two identifiers resolve to the same SKU.',
            (bool)preg_match('/version|newer|already accepted/i', $error) =>
                'Compare the last accepted version with this file. Resume an interrupted job before issuing a new adjustment.',
            (bool)preg_match('/source|warehouse/i', $error) =>
                'Check the inventory source code, its enabled status and the stock linked to this website.',
            (bool)preg_match('/column|field|header|mapping/i', $error) =>
                'Inspect a current sample, compare its headings with the mapping and run a fresh preview.',
            (bool)preg_match('/sku|product|identifier/i', $error) =>
                'Check the exact identifier and website assignment. Preserve leading zeros in supplier codes.',
            default => 'Compare the original record with the mapped fields in the row explanation before retrying.',
        };
    }

    public static function corrections(array $record, array $profile): array
    {
        $changes = [];
        foreach ($profile['mapping'] as $field => $column) {
            if (!isset($record[$column]) || !empty($profile['transforms'][$field])
                || !in_array($field, ['price','weight','qty','expected_qty'], true)
                || ($field === 'qty' && $profile['stock_operation'] === 'adjust')
                || count(array_keys($profile['mapping'], $column, true)) > 1) {
                continue;
            }
            $raw = trim($record[$column]);
            if (preg_match('/^[0-9]{1,8},[0-9]{1,2}$/D', $raw)) {
                $changes[$column] = str_replace(',', '.', $raw);
            }
        }
        return $changes;
    }

    public static function unusual(array $values, float $proposed, float $minimumFraction): ?float
    {
        if (count($values) < 3) {
            return null;
        }
        $median = self::median($values);
        $spread = self::median(array_map(static fn ($v) => abs($v - $median), $values));
        $distance = abs($proposed - $median);
        return $distance > max(4.5 * $spread, abs($median) * $minimumFraction, 0.0001) ? $median : null;
    }

    private static function median(array $values): float
    {
        sort($values, SORT_NUMERIC);
        $mid = intdiv(count($values), 2);
        return ($values[$mid] + $values[intdiv(count($values) - 1, 2)]) / 2;
    }

    private static function barcode(string $value): bool
    {
        if (!ctype_digit($value) || !in_array(strlen($value), [8,12,13,14], true)) {
            return false;
        }
        $sum = 0;
        foreach (str_split(strrev($value)) as $i => $digit) {
            $sum += (int)$digit * ($i % 2 ? 3 : 1);
        }
        return $sum % 10 === 0;
    }
}
