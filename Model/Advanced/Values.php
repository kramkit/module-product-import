<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;
use JsonException;

final class Values
{
    public const CLEAR = '__EMPTY__VALUE__';

    public static function record(array $record): array
    {
        $values = [];
        foreach ($record as $key => $value) {
            if (!is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException('Catalog fields must be scalar. Encode structured helper fields as JSON text.');
            }
            $key = trim((string) $key);
            $value = trim(is_bool($value) ? (string) (int) $value : (string) $value);
            if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
                throw new InvalidArgumentException('Catalog fields must contain valid UTF-8 text without control characters.');
            }
            if ($value === '') {
                continue;
            }
            $values[$key] = $value;
        }

        $aliases = [
            '_store' => 'store_view_code', '_attribute_set' => 'attribute_set_code',
            'attribute_set' => 'attribute_set_code', 'type_id' => 'product_type', 'website_code' => 'product_websites',
            '_product_websites' => 'product_websites', 'product_online' => 'status',
            'base_image' => 'image', 'base_image_label' => 'image_label', 'thumbnail_image' => 'thumbnail',
            'thumbnail_image_label' => 'thumbnail_label', 'url_key_create_redirect' => 'save_rewrites_history',
            '_related_sku' => 'related_skus', '_upsell_sku' => 'upsell_skus', '_crosssell_sku' => 'crosssell_skus',
            '_related_position' => 'related_position', '_upsell_position' => 'upsell_position',
            '_crosssell_position' => 'crosssell_position', 'meta_keywords' => 'meta_keyword',
            'new_from_date' => 'news_from_date', 'new_to_date' => 'news_to_date',
            'special_price_from_date' => 'special_from_date', 'special_price_to_date' => 'special_to_date',
            'bundle_price_type' => 'price_type', 'bundle_sku_type' => 'sku_type', 'bundle_weight_type' => 'weight_type',
            'bundle_shipment_type' => 'shipment_type', 'bundle_price_view' => 'price_view', 'tax_class_name' => 'tax_class_id',
            '_media_image' => 'additional_images', '_media_image_label' => 'additional_image_labels',
            '_media_is_disabled' => 'hide_from_product_page',
        ];
        foreach ($aliases as $alias => $canonical) {
            if (!isset($values[$alias])) {
                continue;
            }
            if (isset($values[$canonical]) && $values[$canonical] !== $values[$alias]) {
                throw new InvalidArgumentException('Conflicting values for ' . $canonical . '.');
            }
            $values[$canonical] = $values[$alias];
            unset($values[$alias]);
        }

        return $values;
    }

    public static function sku(string $sku): string
    {
        if ($sku === '' || $sku === '0' || mb_strlen($sku) > 64 || preg_match('/[\r\n\t]/', $sku)) {
            throw new InvalidArgumentException('Supply a SKU of 1 to 64 characters other than 0, without line breaks or tabs.');
        }

        return $sku;
    }

    public static function list(string $text, string $separator = ','): array
    {
        if ($text === '') {
            return [];
        }
        $items = array_map('trim', explode($separator, $text));
        if (in_array('', $items, true)) {
            throw new InvalidArgumentException('Remove empty entries from the list.');
        }
        return $items;
    }

    public static function pairs(string $text, string $separator = ','): array
    {
        $pairs = [];
        foreach (self::list($text, $separator) as $entry) {
            [$key, $value] = array_pad(explode('=', $entry, 2), 2, '');
            $key = trim($key);
            $value = trim($value);
            if ($key === '' || $value === '' || isset($pairs[$key])) {
                throw new InvalidArgumentException('Supply unique key=value entries with nonblank values.');
            }
            $pairs[$key] = $value;
        }
        return $pairs;
    }

    public static function objects(string $value, string $field): array
    {
        try {
            $input = json_decode($value, true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Supply valid JSON in ' . $field . '.', 0, $exception);
        }
        if (!is_array($input) || !array_is_list($input)) {
            throw new InvalidArgumentException('Supply a JSON array of objects in ' . $field . '.');
        }
        foreach ($input as $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new InvalidArgumentException('Supply a JSON array of objects in ' . $field . '.');
            }
            foreach ($item as $key => $value) {
                if (
                    $value === null || is_scalar($value)
                    || ($field === 'attribute_definitions' && $key === 'options' && is_array($value) && array_is_list($value))
                    || ($field === 'custom_options' && $key === 'values' && is_array($value) && array_is_list($value))
                ) {
                    continue;
                }
                throw new InvalidArgumentException('Supply scalar object values in ' . $field . '.');
            }
        }
        return $input;
    }

    public static function decimal(string|int|float $value, string $field, int $integer = 12, int $scale = 4): string
    {
        $value = (string) $value;
        if (!preg_match('/^\d+(?:\.\d+)?$/D', $value)) {
            throw new InvalidArgumentException('Supply a nonnegative decimal value for ' . $field . '.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';
        $fraction = rtrim($fraction, '0');
        if (strlen($whole) > $integer || strlen($fraction) > $scale) {
            throw new InvalidArgumentException('The decimal precision exceeds Magento storage for ' . $field . '.');
        }
        return $whole . ($fraction !== '' ? '.' . $fraction : '');
    }

    public static function bool(string|bool|int $value, string $field): int
    {
        return match (strtolower((string) $value)) {
            '1', 'yes', 'true' => 1,
            '0', '', 'no', 'false' => 0,
            default => throw new InvalidArgumentException('Use 1 or 0 for ' . $field . '.'),
        };
    }

    public static function integer(string|int $value, string $field, int $max = 2147483647): int
    {
        $raw = (string) $value;
        if (!ctype_digit($raw) || (float) $raw > $max) {
            throw new InvalidArgumentException('Supply a nonnegative integer for ' . $field . '.');
        }
        return (int) $value;
    }

    public static function text(string $value, string $field, int $max = 255, bool $long = false): string
    {
        // Plain product content avoids directives and active markup in imported store pages.
        if (
            !mb_check_encoding($value, 'UTF-8') || str_contains($value, '{{')
            || strpbrk($value, '<>') !== false || strlen($value) > ($long ? $max : $max * 4)
            || (!$long && (mb_strlen($value) > $max || preg_match('/[\r\n\t]/u', $value)))
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
        ) {
            throw new InvalidArgumentException('Supply plain text within the Magento field limit for ' . $field . '.');
        }
        return $value;
    }

    public static function date(string $value, string $field): string
    {
        if (
            !preg_match('/^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}):(\d{2}):(\d{2}))?$/D', $value, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || (int) $parts[1] < 1000
            || (isset($parts[4]) && ((int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59))
        ) {
            throw new InvalidArgumentException('Use YYYY-MM-DD or YYYY-MM-DD HH:MM:SS for ' . $field . '.');
        }
        return strlen($value) === 10 ? $value . ' 00:00:00' : $value;
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function change(array &$changes, string $field, mixed $from, mixed $to): void
    {
        if ($from !== $to) {
            $changes[$field] = [
                'from' => is_array($from) ? self::json($from) : ($from !== null ? (string) $from : null),
                'to' => is_array($to) ? self::json($to) : (string) $to,
            ];
        }
    }
}
