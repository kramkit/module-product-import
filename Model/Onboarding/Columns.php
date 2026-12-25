<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Onboarding;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Definition;

class Columns
{
    private const ALIASES = [
        'sku' => ['magento_sku', 'product_sku', 'item_sku', 'item_number', 'item_no', 'product_code', 'article_number', 'item_code', 'code', 'part_number', 'part', 'item'],
        'supplier_sku' => ['vendor_sku', 'supplier_item_number', 'vendor_item_number', 'part_number', 'item_code', 'item_no', 'item_number', 'sku', 'code', 'part', 'item'],
        'ean' => ['gtin', 'gtin13', 'ean13', 'barcode', 'product_barcode', 'upc'],
        'name' => ['title', 'product_name', 'item_name'],
        'price' => ['base_price', 'regular_price', 'retail_price', 'selling_price', 'unit_price', 'rrp', 'msrp'],
        'special_price' => ['sale_price', 'promotional_price', 'promo_price', 'discounted_price'],
        'cost' => ['unit_cost', 'wholesale_price', 'supplier_cost', 'cost_price', 'purchase_price', 'net_cost', 'price'],
        'qty' => ['quantity', 'available_qty', 'available_quantity', 'available_stock', 'stock_quantity', 'stock_qty', 'on_hand', 'inventory', 'stock'],
        'source_code' => ['warehouse_code', 'warehouse', 'inventory_source', 'source', 'depot', 'depot_code'],
        'is_in_stock' => ['in_stock', 'stock_status', 'available', 'availability'],
        'status' => ['product_status', 'enabled'],
        'weight' => ['item_weight', 'product_weight', 'shipping_weight'],
        'description' => ['long_description', 'product_description', 'body'],
        'short_description' => ['short_desc', 'summary'],
        'lead_days' => ['lead_time_days', 'leadtime_days', 'delivery_days', 'lead_time', 'leadtime'],
        'version' => ['snapshot_version', 'sequence', 'feed_version', 'version_number', 'timestamp', 'updated_at'],
        'product_type' => ['type_id', 'type'],
        'attribute_set_code' => ['attribute_set', 'attribute_set_name'],
        'store_view_code' => ['store_view', 'store_code'],
        'categories' => ['category_paths', 'category_path', 'category', 'category_breadcrumb', 'category_breadcrumbs', 'breadcrumb'],
        'product_websites' => ['websites', 'website_codes'],
        'url_key' => ['url_slug', 'slug'],
        'image' => ['base_image', 'product_image', 'image_url'],
    ];

    public const CATALOG_FIELDS = [
        'sku', 'name', 'price', 'qty', 'description', 'short_description', 'status', 'weight',
        'product_type', 'store_view_code', 'attribute_set_code', 'categories', 'product_websites', 'visibility', 'tax_class_name', 'url_key',
        'meta_title', 'meta_description', 'meta_keyword', 'special_price', 'special_from_date', 'special_to_date',
        'tier_prices', 'image', 'small_image', 'thumbnail', 'additional_images',
        'configurable_variations', 'configurable_variation_labels', 'generate_variations', 'bundle_values', 'associated_skus',
        'downloadable_links', 'downloadable_samples', 'related_skus', 'upsell_skus', 'crosssell_skus',
        'additional_attributes', 'attribute_definitions', 'source_code', 'is_in_stock', 'custom_options',
        'gallery_action', 'clear_fields', 'category_action', 'website_action', 'configurable_children', 'configurable_children_action',
        'create_categories', 'create_attribute_set', 'parent_sku', 'save_rewrites_history',
    ];

    /** @param array<string,string>|null $attributes Known Magento attribute codes and labels. */
    public function suggest(array $columns, ?array $attributes = null): array
    {
        return $this->inspect($columns, $attributes)['suggestions'];
    }

    public function inspect(array $columns, ?array $attributes = null): array
    {
        $normalized = [];
        foreach ($columns as $column) {
            $key = self::normalize($column);
            if ($key !== '') {
                $normalized[$key][] = $column;
            }
        }

        $global = ['sku', ...Definition::PRODUCT, ...Definition::STOCK];
        $groups = [
            'prices' => ['sku', 'price'],
            'stock' => ['sku', ...Definition::STOCK, ...Definition::CONFIG, ...Definition::AUDIT],
            'update' => $global,
            'store' => ['sku', ...Definition::TEXT],
            'upsert' => $global,
            'catalog' => self::CATALOG_FIELDS,
            'supplier' => Definition::SUPPLIER,
        ];
        $aliases = self::ALIASES;
        if ($attributes === null) {
            $attributes = array_fill_keys(array_filter($columns, static fn (string $column): bool =>
                (bool)preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $column)), '');
        }
        $reserved = array_unique(array_merge(...array_values(self::ALIASES)));
        foreach ($attributes as $code => $label) {
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code)
                || in_array($code, self::CATALOG_FIELDS, true) || in_array($code, $reserved, true)
            ) {
                continue;
            }
            $groups['catalog'][] = $code;
            $label = self::normalize($label);
            if ($label !== '' && $label !== $code && !in_array($label, self::CATALOG_FIELDS, true)
                && !in_array($label, $reserved, true)
            ) {
                $aliases[$code] = [$label];
            }
        }

        $suggestions = $ambiguities = [];
        foreach ($groups as $mode => $targets) {
            [$suggestions[$mode], $ambiguities[$mode]] = $this->match($targets, $normalized, $aliases);
        }
        return ['suggestions' => $suggestions, 'ambiguities' => $ambiguities,
            'recommended_mode' => $this->mode($suggestions, $ambiguities)];
    }

    /**
     * An unattended price or inventory update must never silently select or ignore competing source columns.
     * An explicit mapping resolves candidates, including an explicit decision to omit a field in Catalog mode.
     */
    public static function assertUnambiguous(array $record, array $profile): void
    {
        if (empty($profile['schedule']) && empty($profile['unattended'])) {
            return;
        }
        $mode = $profile['mode'];
        if ($mode === 'update' && !empty($profile['store_id'])) {
            $mode = 'store';
        }
        $mapping = $profile['mapping'] ?? [];
        // Source attributes are not inferred during execution.
        $ambiguities = (new self())->inspect(array_keys($record), [])['ambiguities'][$mode] ?? [];
        foreach ($ambiguities as $target => $sources) {
            if (isset($mapping[$target]) && array_key_exists($mapping[$target], $record)) {
                continue;
            }
            $unresolvedPrice = $target === 'price' && count($sources) > 1;
            if ($mapping && !isset($mapping[$target]) && !$unresolvedPrice
                && !in_array($target, ['sku', 'supplier_sku'], true)
            ) {
                continue;
            }
            throw new InvalidArgumentException(sprintf(
                'Resolve the mapping for %s before scheduling this feed. Candidate source fields: %s.',
                $target,
                implode(', ', $sources)
            ));
        }
    }

    private function match(array $targets, array $columns, array $aliases): array
    {
        $mapping = $ambiguous = $used = $possible = [];
        $supplier = in_array('supplier_sku', $targets, true);
        if ($supplier && empty($columns['supplier_sku']) && count($columns['sku'] ?? []) === 1
            && !array_intersect(array_diff($aliases['supplier_sku'], ['sku']), array_keys($columns))
        ) {
            $mapping['supplier_sku'] = $columns['sku'][0];
            $used[$columns['sku'][0]] = true;
        }
        foreach ($targets as $target) {
            $exact = $columns[$target] ?? [];
            if (!isset($mapping[$target]) && count($exact) === 1 && !isset($used[$exact[0]])) {
                $mapping[$target] = $exact[0];
                $used[$exact[0]] = true;
            }
        }
        foreach ($targets as $target) {
            if (isset($mapping[$target])) {
                continue;
            }
            $exact = $columns[$target] ?? [];
            $matches = $this->candidates($aliases[$target] ?? [], $columns);
            if ($target === 'price') {
                $sales = $this->candidates($aliases['special_price'], $columns);
                if ($sales && (!$matches || array_intersect(['rrp', 'msrp'], array_keys($columns)))) {
                    $ambiguous[$target] = array_values(array_unique([...$exact, ...$matches, ...$sales]));
                    continue;
                }
            }
            $matches = array_values(array_filter([...$exact, ...$matches], static fn (string $column): bool => !isset($used[$column])));
            if (count($matches) > 1) {
                $ambiguous[$target] = $matches;
            } elseif ($matches) {
                $possible[$target] = $matches[0];
            }
        }

        $frequency = array_count_values($possible);
        foreach ($possible as $target => $source) {
            // An ambiguous supplier identity cannot also be proposed as a Magento SKU.
            if ($supplier && $target === 'sku' && (($possible['supplier_sku'] ?? null) === $source
                || in_array($source, $ambiguous['supplier_sku'] ?? [], true))) {
                continue;
            }
            $preferredSupplier = $supplier && $target === 'supplier_sku' && ($possible['sku'] ?? null) === $source;
            if ($frequency[$source] > 1 && !$preferredSupplier) {
                $ambiguous[$target] = [$source];
            } elseif (count($mapping) < 512) {
                $mapping[$target] = $source;
            }
        }
        return [$mapping, $ambiguous];
    }

    private function candidates(array $keys, array $columns): array
    {
        $result = [];
        foreach ($keys as $key) {
            array_push($result, ...($columns[$key] ?? []));
        }
        return $result;
    }

    private function mode(array $suggestions, array $ambiguities): ?string
    {
        $supplier = $suggestions['supplier'];
        if (isset($supplier['cost'], $supplier['qty'], $supplier['version'])
            && (isset($supplier['supplier_sku']) || isset($supplier['ean']))) {
            return 'supplier';
        }
        $catalog = $suggestions['catalog'];
        if (!isset($catalog['sku'])) {
            return null;
        }
        $update = $suggestions['update'];
        if (array_diff_key($catalog, $update)) {
            return 'catalog';
        }
        if (isset($update['qty']) && !array_intersect(array_keys($update), Definition::PRODUCT)
            && !isset($ambiguities['update']['price'])) {
            return 'stock';
        }
        if (isset($update['price']) && count($update) === 2) {
            return 'prices';
        }
        return 'update';
    }

    private static function normalize(string $column): string
    {
        $column = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', trim($column));
        return trim((string)preg_replace('/[^\p{L}\p{N}]+/u', '_', mb_strtolower($column, 'UTF-8')), '_');
    }
}
