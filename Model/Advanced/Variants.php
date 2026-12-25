<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;
use JsonException;

class Variants
{
    public const FIELD = 'generate_variations';
    public const MARKER = 'generated_variant';
    private const PARENT_LIMIT = 100;
    private const FEED_LIMIT = 1000;
    private const BYTE_LIMIT = 16777216;
    private const INHERIT = ['attribute_set_code', 'create_attribute_set', 'attribute_definitions', 'product_websites',
        'status', 'tax_class_id', 'description', 'short_description', 'meta_description'];
    private const OPTIONS = ['name', 'price', 'weight', 'cost', 'special_price', 'special_from_date', 'special_to_date',
        'status', 'visibility', 'tax_class_id', 'description', 'short_description', 'meta_title', 'meta_keyword',
        'meta_description', 'url_key', 'qty', 'is_in_stock', 'source_code'];

    public function expand(array $records): array
    {
        $seen = [];
        $bytes = 0;
        foreach ($records as $record) {
            $bytes += $this->recordBytes($record);
            if (isset($record['sku']) && is_scalar($record['sku'])) {
                $seen[mb_strtolower(trim((string) $record['sku']))] = true;
            }
        }
        $generated = [];
        foreach ($records as $index => $record) {
            if (!array_key_exists(self::FIELD, $record) || $record[self::FIELD] === '' || $record[self::FIELD] === null) {
                continue;
            }
            try {
                $parent = Values::record($record);
                $sku = Values::sku($parent['sku'] ?? '');
                if (
                    strtolower($parent['product_type'] ?? '') !== 'configurable'
                    || !in_array($parent['store_view_code'] ?? '', ['', 'admin', '0'], true)
                ) {
                    throw new InvalidArgumentException('Variant generation requires an admin-scope configurable parent.');
                }
                $plan = $this->plan($parent[self::FIELD] ?? '');
                $variants = $plan['variants'];
                $axes = Values::list($parent['configurable_attributes'] ?? '');
                if (!$axes) {
                    $axes = array_keys($this->attributes($variants[0] ?? null));
                }
                if (count($axes) !== count(array_unique($axes))) {
                    throw new InvalidArgumentException('Variant generation requires distinct configurable attribute codes.');
                }
                $planFields = $this->fields($plan['defaults'] ?? []);
                $inherit = array_filter(array_intersect_key($parent, array_flip(self::INHERIT)),
                    static fn (string $value): bool => $value !== Values::CLEAR);
                foreach ($variants as $variant) {
                    $values = $this->attributes($variant);
                    if (array_diff($axes, array_keys($values)) || array_diff(array_keys($values), $axes)) {
                        throw new InvalidArgumentException('Each generated variant must specify exactly the configurable attributes.');
                    }
                    $values = array_replace(array_fill_keys($axes, ''), $values);
                    $explicit = $variant['sku'] ?? '';
                    if (!is_string($explicit) || trim($explicit) !== $explicit) {
                        throw new InvalidArgumentException('Generated variant SKUs must be strings.');
                    }
                    $childSku = Values::sku($explicit === '' ? $this->sku($plan['sku_pattern'] ?? '', $sku, $values) : $explicit);
                    $fold = mb_strtolower($childSku);
                    if (isset($seen[$fold])) {
                        throw new InvalidArgumentException('A generated SKU conflicts with another record or variant.');
                    }
                    $seen[$fold] = true;
                    $childFields = $this->fields($variant['fields'] ?? []) + $planFields + $inherit;
                    if (!isset($childFields['name']) && isset($parent['name'])) {
                        $childFields['name'] = $parent['name'] . ' - ' . implode(' / ', array_values($values));
                    }
                    if (array_intersect_key($values, $childFields)) {
                        throw new InvalidArgumentException('Supply variation options in attributes and simple-product values in fields.');
                    }
                    $child = ['sku' => $childSku, 'product_type' => 'simple', 'store_view_code' => 'admin',
                        'parent_sku' => $sku, self::MARKER => implode(',', $axes)] + $values + $childFields + ['visibility' => '1'];
                    $bytes += $this->recordBytes($child);
                    if ($bytes > self::BYTE_LIMIT) {
                        throw new InvalidArgumentException('Expanded catalog records must fit within 16 MiB.');
                    }
                    $generated[] = $child;
                    if (count($generated) > self::FEED_LIMIT) {
                        throw new InvalidArgumentException('A feed can generate up to 1,000 variants.');
                    }
                }
                $records[$index]['configurable_attributes'] = implode(',', $axes);
                unset($records[$index][self::FIELD]);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException(sprintf('Catalog record %d could not generate variants. %s', $index + 1, $exception->getMessage()), 0, $exception);
            }
        }
        return array_merge(array_values($records), $generated);
    }

    private function recordBytes(array $fields): int
    {
        $bytes = 0;
        foreach ($fields as $key => $value) {
            $bytes += strlen((string) $key) + (is_scalar($value) ? strlen((string) $value) : 0);
        }
        return $bytes;
    }

    private function plan(string $json): array
    {
        try {
            $plan = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('The generate_variations field requires valid JSON.', 0, $exception);
        }
        if (
            !is_array($plan) || array_diff(array_keys($plan), ['sku_pattern', 'defaults', 'variants'])
            || !isset($plan['variants']) || !is_array($plan['variants']) || !array_is_list($plan['variants'])
            || !$plan['variants'] || count($plan['variants']) > self::PARENT_LIMIT
            || (isset($plan['sku_pattern']) && !is_string($plan['sku_pattern']))
        ) {
            throw new InvalidArgumentException('Supply a generate_variations object with 1 to 100 variant rows.');
        }
        return $plan;
    }

    private function attributes(mixed $variant): array
    {
        if (
            !is_array($variant) || array_diff(array_keys($variant), ['sku', 'attributes', 'fields'])
            || !isset($variant['attributes']) || !is_array($variant['attributes']) || !$variant['attributes']
        ) {
            throw new InvalidArgumentException('Supply an attributes object on each generated variant.');
        }
        $attributes = [];
        foreach ($variant['attributes'] as $code => $value) {
            if (
                !preg_match('/^[a-z][a-z0-9_]{0,29}$/D', (string) $code) || !is_scalar($value) || is_bool($value)
                || trim((string) $value) === '' || in_array($code, ['sku', 'type_id', 'parent', 'parent_sku', self::MARKER], true)
                || in_array($code, self::OPTIONS, true) || in_array($code, self::INHERIT, true)
            ) {
                throw new InvalidArgumentException('Supply exact Magento attribute codes and nonblank option labels or IDs.');
            }
            $attributes[$code] = Values::text(trim((string) $value), 'generated variant option');
        }
        return $attributes;
    }

    private function fields(mixed $fields): array
    {
        if (!is_array($fields)) {
            throw new InvalidArgumentException('Supply an object for generated variant defaults or field overrides.');
        }
        $fields = Values::record($fields);
        if (array_diff(array_keys($fields), self::OPTIONS)) {
            throw new InvalidArgumentException('A generated variant contains an unsupported simple-product field.');
        }
        return $fields;
    }

    private function sku(string $pattern, string $parent, array $values): string
    {
        if (!preg_match('/^[a-zA-Z0-9._{}-]{1,180}$/D', $pattern) || !str_contains($pattern, '{')) {
            throw new InvalidArgumentException('Supply a SKU for each variant or a valid SKU pattern with placeholders.');
        }
        $tokens = ['{parent}' => $parent];
        foreach ($values as $attribute => $label) {
            $slug = trim((string) preg_replace('/[^\pL\pN]+/u', '-', mb_strtolower($label)), '-');
            if ($slug === '') {
                throw new InvalidArgumentException('The option label cannot be used in a SKU pattern. Supply an explicit SKU.');
            }
            $tokens['{' . $attribute . '}'] = $slug;
        }
        $sku = strtr($pattern, $tokens);
        if (strpbrk($sku, '{}') !== false) {
            throw new InvalidArgumentException('A SKU pattern contains an unknown placeholder.');
        }
        return $sku;
    }
}
