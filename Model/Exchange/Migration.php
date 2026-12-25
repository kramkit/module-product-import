<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\DelimitedReader;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Feed\Records;
use KramKit\ProductImport\Model\Feed\TextInput;

final class Migration
{
    public const FORMATS = ['shopify', 'woocommerce', 'magento1', 'magmi'];

    /** @param resource $input */
    public function rows(string $format, $input, array $options): iterable
    {
        $this->validateOptions($options);
        $rows = (new DelimitedReader())->stream(new TextInput($input, $options['encoding'] ?? 'auto'), $options['delimiter'] ?? 'auto', Reader::MAX_INPUT_RECORDS);
        return match ($format) {
            'shopify' => $this->shopify($rows, $options),
            'woocommerce' => $this->woocommerce($rows, $options),
            'magento1', 'magmi' => $this->legacy($rows, $options),
            default => throw new InvalidArgumentException('Choose a supported migration format.'),
        };
    }

    private function shopify(iterable $records, array $options): iterable
    {
        $groups = [];
        foreach ($records as $position => $raw) {
            $handle = trim($raw['Handle'] ?? $raw['URL handle'] ?? '');
            if ($handle === '') {
                throw Records::error('The Shopify product handle is required', $position);
            }
            $name = trim($raw['Title'] ?? '');
            if ($name !== '') {
                if (isset($groups[$handle]['base'])) {
                    throw Records::error('The Shopify product title is repeated for one handle', $position);
                }
                $groups[$handle]['base'] = ['name' => $name, 'description' => $raw['Body (HTML)'] ?? $raw['Description'] ?? '',
                    'url_key' => $handle];
            }
            $sku = trim($raw['Variant SKU'] ?? $raw['SKU'] ?? '');
            if ($sku === '' && $name === '' && ($raw['Variant Price'] ?? $raw['Price'] ?? '') === ''
                && ($raw['Option1 Value'] ?? $raw['Option1 value'] ?? '') === '') {
                continue;
            }
            if ($sku === '') {
                throw Records::error('Assign a Shopify SKU to each actual product variant before exporting', $position);
            }
            $row = ['sku' => $sku, 'product_type' => 'simple', 'price' => $raw['Variant Price'] ?? $raw['Price'] ?? ''];
            $weight = $raw['Variant Grams'] ?? $raw['Weight value (grams)'] ?? '';
            if ($weight !== '' && is_numeric($weight) && (float) $weight >= 0) {
                $row['weight'] = (float) $weight * (float) ($options['weight_factor'] ?? 0.001);
            } elseif (isset($options['default_weight'])) {
                $row['weight'] = $options['default_weight'];
            }
            if (!empty($options['inventory'])) {
                $row['qty'] = $raw['Variant Inventory Qty'] ?? $raw['Inventory quantity'] ?? '';
            }
            $axes = [];
            for ($slot = 1; $slot <= 3; ++$slot) {
                $label = trim($raw['Option' . $slot . ' Name'] ?? $raw['Option' . $slot . ' name'] ?? '');
                if ($label !== '') {
                    $groups[$handle]['labels'][$slot] = $label;
                }
                $value = trim($raw['Option' . $slot . ' Value'] ?? $raw['Option' . $slot . ' value'] ?? '');
                if ($value !== '' && $value !== 'Default Title') {
                    $axes[$slot] = $value;
                }
            }
            $groups[$handle]['variants'][] = [$row, $axes];
        }
        foreach ($groups as $handle => $group) {
            if (empty($group['base']) || empty($group['variants'])) {
                throw new InvalidArgumentException('Each Shopify handle must have a product title and at least one SKU.');
            }
            $base = $group['base'];
            if (count($group['variants']) === 1) {
                yield $group['variants'][0][0] + $base;
                continue;
            }
            if (empty($group['labels'])) {
                throw new InvalidArgumentException('A Shopify configurable product needs named variation axes.');
            }
            $axes = $this->axes($group['labels'], $options['attribute_map'] ?? []);
            $parent = ($options['parent_prefix'] ?? 'shopify-') . $handle;
            yield ['sku' => $parent, 'product_type' => 'configurable', 'configurable_attributes' => implode(',', $axes)] + $base;
            foreach ($group['variants'] as [$variant, $values]) {
                $attributes = [];
                foreach ($axes as $slot => $axis) {
                    if (!isset($values[$slot])) {
                        throw new InvalidArgumentException('Every Shopify configurable child needs a value for every variation axis.');
                    }
                    $attributes[$axis] = $values[$slot];
                }
                yield $variant + $attributes + ['parent_sku' => $parent, 'name' => $base['name'] . ' ' . implode(' ', $attributes),
                    'visibility' => '1'];
            }
        }
    }

    private function woocommerce(iterable $records, array $options): iterable
    {
        $parents = $rows = $used = [];
        foreach ($records as $position => $raw) {
            $type = $raw['Type'] ?? '';
            $sku = trim($raw['SKU'] ?? '');
            if ($sku === '' || !in_array($type, ['simple', 'virtual', 'simple, virtual', 'variable', 'variation'], true)) {
                throw Records::error('Use SKU-bearing WooCommerce simple, virtual, variable or variation rows', $position);
            }
            $product = [
                'sku' => $sku, 'name' => $raw['Name'] ?? '', 'description' => $raw['Description'] ?? '',
                'short_description' => $raw['Short description'] ?? '',
                'product_type' => match ($type) {'variable' => 'configurable', 'virtual', 'simple, virtual' => 'virtual', default => 'simple'},
            ];
            if ($type !== 'variable') {
                $product['price'] = $raw['Regular price'] ?? '';
                foreach ($raw as $key => $value) {
                    if (str_starts_with($key, 'Weight (') && $value !== '' && is_numeric($value)) {
                        $product['weight'] = (float) $value * (float) ($options['weight_factor'] ?? 1);
                    }
                }
                if (isset($options['default_weight']) && $product['product_type'] === 'simple') {
                    $product['weight'] ??= $options['default_weight'];
                }
                if (!empty($options['inventory']) && ($raw['Stock'] ?? '') !== '') {
                    $product['qty'] = $raw['Stock'];
                }
            }
            if ($type === 'variable') {
                $parents[$sku] = [$sku, $product['name']];
                if (($raw['ID'] ?? '') !== '') {
                    $parents['id:' . $raw['ID']] = $parents[$sku];
                }
            }
            if ($type === 'variation') {
                $axes = [];
                foreach ($raw as $key => $value) {
                    if ($value !== '' && preg_match('/^Attribute ([1-9][0-9]?) name$/D', $key, $match)) {
                        $axes[$match[1]] = $value;
                    }
                }
                $values = [];
                foreach ($this->axes($axes, $options['attribute_map'] ?? []) as $slot => $axis) {
                    $values[$axis] = $raw['Attribute ' . $slot . ' value(s)'] ?? '';
                }
                $used[] = [$product, $raw['Parent'] ?? '', $values, $position];
                continue;
            }
            $rows[$position] = $product;
        }
        $parentAxes = [];
        foreach ($used as [$product, $reference, $values, $position]) {
            if (!isset($parents[$reference]) || !$values || in_array('', $values, true)) {
                throw Records::error('A WooCommerce variant needs an exported parent and explicit variation values', $position);
            }
            [$parent, $parentName] = $parents[$reference];
            $keys = array_keys($values);
            sort($keys, SORT_STRING);
            if (isset($parentAxes[$parent]) && $parentAxes[$parent] !== $keys) {
                throw Records::error('All WooCommerce variants must use the same variation axes', $position);
            }
            $parentAxes[$parent] = $keys;
            $product['name'] = $product['name'] !== '' ? $product['name'] : $parentName . ' ' . implode(' ', $values);
            $rows[$position] = $product + $values + ['parent_sku' => $parent, 'visibility' => '1'];
        }
        ksort($rows);
        foreach ($rows as $position => $row) {
            if ($row['product_type'] === 'configurable') {
                if (empty($parentAxes[$row['sku']])) {
                    throw Records::error('The WooCommerce variable product has no exported variations', $position);
                }
                $row['configurable_attributes'] = implode(',', $parentAxes[$row['sku']]);
            }
            yield $row;
        }
    }

    private function legacy(iterable $records, array $options): iterable
    {
        $map = [
            'sku' => ['sku'], 'name' => ['name'], 'description' => ['description'], 'short_description' => ['short_description'],
            'attribute_set_code' => ['attribute_set', '_attribute_set', 'attribute_set_code'],
            'product_type' => ['type', '_type', 'type_id', 'product_type'], 'price' => ['price'],
            'special_price' => ['special_price'], 'weight' => ['weight'], 'url_key' => ['url_key'],
            'meta_title' => ['meta_title'], 'meta_description' => ['meta_description'], 'visibility' => ['visibility'],
            'configurable_attributes' => ['configurable_attributes'], 'configurable_children' => ['simples_skus', 'simple_skus', 'configurable_children'],
            'parent_sku' => ['parent_sku'], 'related_skus' => ['related_skus'], 'upsell_skus' => ['upsell_skus'],
            'crosssell_skus' => ['crosssell_skus'], 'associated_skus' => ['associated_skus', '_associated_skus'],
        ];
        if (!empty($options['inventory'])) {
            $map += ['qty' => ['qty'], 'is_in_stock' => ['is_in_stock']];
        }
        foreach ($options['attribute_map'] ?? [] as $old => $new) {
            if (isset($map[$new]) || in_array($new, ['product_websites', 'store_view_code', 'create_categories', 'create_attribute_set'], true)) {
                throw new InvalidArgumentException('Map legacy attributes to additional product fields only.');
            }
            $map[$new] = [$old];
        }
        $rows = [];
        $last = null;
        foreach ($records as $position => $raw) {
            $sku = trim($raw['sku'] ?? '');
            if ($sku === '') {
                $child = $raw['_super_products_sku'] ?? '';
                $axis = $raw['_super_attribute_code'] ?? '';
                if ($last === null || ($child === '' && $axis === '')) {
                    throw Records::error('A Magento 1 continuation row requires a configurable parent and a child or attribute', $position);
                }
                $this->legacyRelation($rows[$last], $child, $axis);
                continue;
            }
            $row = ['sku' => $sku];
            foreach ($map as $target => $sources) {
                foreach ($sources as $source) {
                    if (isset($raw[$source]) && $raw[$source] !== '') {
                        $row[$target] = $raw[$source];
                        break;
                    }
                }
            }
            $row['product_type'] ??= 'simple';
            if (!in_array($row['product_type'], ['simple', 'configurable', 'virtual', 'grouped'], true)) {
                throw Records::error('Choose simple, configurable, virtual or grouped legacy products', $position);
            }
            if ($row['product_type'] === 'simple') {
                $row['weight'] ??= $options['default_weight'] ?? '';
            }
            $scope = $raw['_store'] ?? $raw['store'] ?? '';
            if ($scope !== '' && $scope !== 'admin') {
                $mapped = $options['store_map'][$scope] ?? '';
                if ($mapped === '') {
                    throw Records::error('Map the legacy store code to an active destination store view', $position);
                }
                $row = array_intersect_key($row, array_flip(['sku', 'name', 'description', 'short_description', 'url_key', 'meta_title', 'meta_description']))
                    + ['store_view_code' => $mapped];
            } else {
                $this->legacyRelation($row, $raw['_super_products_sku'] ?? '', $raw['_super_attribute_code'] ?? '');
            }
            $rows[$position] = $row;
            $last = $position;
        }
        foreach ($rows as $row) {
            if (isset($row['configurable_attributes'], $options['attribute_map'])) {
                $axis = array_map(static fn (string $code): string => $options['attribute_map'][$code] ?? $code, explode(',', $row['configurable_attributes']));
                $row['configurable_attributes'] = implode(',', $axis);
            }
            yield $row;
        }
    }

    private function legacyRelation(array &$row, string $child, string $axis): void
    {
        foreach (['configurable_children' => $child, 'configurable_attributes' => $axis] as $key => $value) {
            if ($value !== '') {
                if (($row['product_type'] ?? '') !== 'configurable') {
                    throw new InvalidArgumentException('Legacy configurable continuation rows must follow their configurable parent.');
                }
                $current = explode(',', $row[$key] ?? '');
                $row[$key] = implode(',', array_unique(array_filter([...$current, $value], static fn ($item): bool => $item !== '')));
            }
        }
    }

    private function axes(array $labels, array $map): array
    {
        $result = [];
        foreach ($labels as $slot => $label) {
            if (!isset($map[$label])) {
                throw new InvalidArgumentException('Map each variation axis label to an existing global Magento select attribute.');
            }
            $result[$slot] = $map[$label];
        }
        if (count($result) !== count(array_unique($result))) {
            throw new InvalidArgumentException('Map each variation axis to a distinct Magento attribute.');
        }
        return $result;
    }

    private function validateOptions(array $options): void
    {
        if (array_diff(array_keys($options), ['encoding', 'delimiter', 'inventory', 'default_weight', 'weight_factor', 'parent_prefix', 'attribute_map', 'store_map'])) {
            throw new InvalidArgumentException('The migration options include an unknown key.');
        }
        foreach (['weight_factor', 'default_weight'] as $key) {
            if (isset($options[$key]) && (!is_numeric($options[$key]) || !is_finite((float) $options[$key]) || (float) $options[$key] < 0)) {
                throw new InvalidArgumentException('Use finite nonnegative weight values.');
            }
        }
        if (isset($options['inventory']) && !is_bool($options['inventory'])) {
            throw new InvalidArgumentException('Use a boolean inventory option.');
        }
        foreach (['attribute_map', 'store_map'] as $key) {
            $map = $options[$key] ?? [];
            if (!is_array($map) || count($map) > 100) {
                throw new InvalidArgumentException('Supply a migration field map with up to 100 entries.');
            }
            foreach ($map as $from => $to) {
                if (!is_string($from) || $from === '' || strlen($from) > 256 || !is_string($to)
                    || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $to)) {
                    throw new InvalidArgumentException('Use source labels and valid Magento attribute or store codes.');
                }
            }
        }
        if (isset($options['parent_prefix']) && (!is_string($options['parent_prefix']) || !preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $options['parent_prefix']))) {
            throw new InvalidArgumentException('Use a short alphanumeric prefix for generated parent SKUs.');
        }
        foreach (['encoding', 'delimiter'] as $key) {
            if (isset($options[$key]) && !is_string($options[$key])) {
                throw new InvalidArgumentException('Choose a supported CSV encoding and delimiter.');
            }
        }
    }
}
