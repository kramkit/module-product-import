<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Onboarding;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Mapper;
use KramKit\ProductImport\Model\Transform;
use KramKit\ProductImport\Model\Workflow\Filters;

final class ProfileSample
{
    private const EXAMPLES = [
        'sku' => 'SAMPLE-SKU-001', 'supplier_sku' => 'SAMPLE-SUPPLIER-001', 'ean' => '2000000000015',
        'name' => 'Sample product', 'description' => 'Example product description.', 'short_description' => 'Example summary.',
        'price' => '19.95', 'special_price' => '17.95', 'cost' => '12.50', 'weight' => '0.75', 'status' => '2',
        'qty' => '25', 'source_code' => 'SAMPLE-SOURCE', 'is_in_stock' => '1', 'expected_qty' => '24',
        'snapshot_at' => '1700000000', 'backorders' => 'default', 'min_qty' => 'default', 'min_sale_qty' => 'default',
        'max_sale_qty' => 'default', 'qty_increments' => 'default', 'enable_qty_increments' => 'default',
        'lead_days' => '3', 'version' => '1', 'base_version' => '0', 'operation' => 'upsert',
        'product_type' => 'simple', 'visibility' => '4', 'url_key' => 'sample-product', 'meta_title' => 'Sample product',
        'meta_description' => 'Example product description.', 'meta_keyword' => 'sample,product',
    ];

    /** @return array{columns:list<string>,rows:list<array<string,string>>,notes:list<string>} */
    public function generate(array $profile): array
    {
        $mapping = $profile['mapping'];
        $transforms = $profile['transforms'];
        $identity = explode('+', $profile['identifier']);
        $explicitIdentity = count($identity) > 1 || $profile['identity_create'];
        $notes = ['This UTF-8 comma-delimited example uses fictional values. Replace them and preview against a test catalog before use.'];
        if (!$mapping) {
            $fields = $profile['store_id'] ? ['sku', 'name', 'description'] : ['sku', 'name', 'price', 'weight', 'status'];
            if ($explicitIdentity) {
                array_push($fields, ...$identity);
            }
            $fields = array_values(array_unique([...$fields, ...array_keys($transforms)]));
            $mapping = array_combine($fields, $fields);
        }

        $cells = $splits = $transformInputs = [];
        foreach ($mapping as $target => $source) {
            $steps = $transforms[$target] ?? [];
            $example = $this->example($target, $profile, $identity, (bool) $explicitIdentity);
            if (is_numeric($example) && $this->hasOperation($steps, 'decimal_comma')) {
                $example = str_replace('.', ',', $example);
            }
            $cells[$source] ??= $example;
            foreach ($steps as $step) {
                if ($step['op'] === 'split' && preg_match('/^[\pP\pS ]{1,8}$/uD', $step['separator'])) {
                    $splits[$source][$step['separator']][$step['index']] = $example;
                    break;
                }
            }
            $this->transformationInputs($steps, $transformInputs);
        }
        foreach ($splits as $source => $separators) {
            if (count($separators) === 1) {
                $separator = (string) array_key_first($separators);
                $segments = $separators[$separator];
                $cells[$source] = implode($separator, array_replace(array_fill(0, max(array_keys($segments)) + 1, 'example'), $segments));
            }
        }
        $cells += $transformInputs;
        if ($transforms) {
            $notes[] = 'Review inputs for your transformations, including lookup keys, split layouts and conditions. The example uses no saved lookup values.';
        }

        $filters = $profile['filters'];
        if ($filters) {
            $cells += $this->filterInputs($filters);
        }
        if ($profile['version_column'] !== '') {
            $cells[$profile['version_column']] = '1';
            $notes[] = 'Use a delivery version newer than the last accepted run. Repeat that same version on every row of the delivery.';
        }
        if ($profile['manifest_column'] !== '') {
            $cells[$profile['manifest_column']] = '1';
            $notes[] = 'Set the manifest count on each row to the exact size of the complete delivery. Use a full, reviewed snapshot when managing missing products.';
        }
        if ($profile['min_rows'] > 1) {
            $notes[] = sprintf('Meet the saved profile’s minimum row count of %d with genuine delivery rows.', $profile['min_rows']);
        }
        if ($profile['mode'] === 'supplier') {
            $notes[] = 'Replace the sample supplier identifiers with crosswalk entries for the selected sourcing policy. Use the latest accepted base version for incremental deliveries.';
        } elseif ($profile['identifier'] !== 'sku') {
            $notes[] = 'Supply product identifiers that match the configured Magento attributes. Use a separate SKU when the profile is configured to create by an alternative identifier.';
            if ($explicitIdentity && array_diff($identity, array_keys($mapping))) {
                $notes[] = 'Add every configured identity component to the saved mapping before previewing.';
            }
        }
        if (isset($mapping['qty'])) {
            $notes[] = $profile['stock_operation'] === 'adjust'
                ? 'Use a signed, nonzero adjustment and the actual expected source quantity or export timestamp if mapped.'
                : 'Use an absolute source quantity. Supply the actual expected quantity or export timestamp if mapped.';
            $notes[] = isset($mapping['source_code'])
                ? 'Replace the example source with an enabled MSI inventory source assigned to the intended website.'
                : 'The profile’s configured default inventory source applies to these rows.';
        }
        if ($profile['mode'] === 'catalog') {
            $notes[] = 'Complete catalog lookups and structured fields with values appropriate to your Magento installation. Optional catalog actions are left blank.';
        }
        if (pathinfo($profile['filename'], PATHINFO_EXTENSION) !== 'csv' || $profile['record_path'] !== ''
            || !in_array($profile['delimiter'], ['comma', 'auto'], true) || !in_array($profile['encoding'], ['auto', 'UTF-8'], true)) {
            $notes[] = 'Convert the example to the saved file format, delimiter, encoding and record path, or use a separate CSV test profile.';
        }

        $primary = $cells;
        $join = $profile['join'];
        if ($join) {
            if (empty($cells[$join['left']])) {
                $cells[$join['left']] = 'SAMPLE-JOIN-001';
            }
            $primary = $cells;
            $secondary = [$join['right'] => true];
            foreach (array_keys($cells) as $source) {
                if ($source !== $join['left'] && str_starts_with((string) $source, $join['prefix'])) {
                    unset($primary[$source]);
                    $secondary[substr((string) $source, strlen($join['prefix']))] = true;
                }
            }
            $notes[] = sprintf('Prepare the secondary profile’s file with the same sample key in %s and %s. Its headers are %s. The join adds their prefix.',
                $join['left'], $join['right'], implode(', ', array_keys($secondary)));
        }
        if (!$profile['mapping'] && array_diff_key($cells, $mapping)) {
            $notes[] = 'Add a catalog mapping when control or helper columns do not represent product fields.';
        }
        if ($filters) {
            try {
                $passes = Filters::accepts($filters, $cells);
            } catch (InvalidArgumentException) {
                $passes = false;
            }
            $notes[] = $passes ? 'Review the example’s filter columns against the saved rules when replacing the values.'
                : 'The fictional values may be filtered out. Set the filter columns to values that satisfy the saved rules.';
        }
        if ((new Mapper(new Transform()))->trace($cells, $profile)['errors']) {
            $notes[] = 'Adjust the example values to satisfy the saved transformations and field validation before importing.';
        }
        if (count($primary) > Reader::MAX_FIELDS) {
            $notes[] = sprintf('Reduce the number of required primary source columns to the importer’s limit of %d.', Reader::MAX_FIELDS);
        }
        return ['columns' => array_map('strval', array_keys($primary)), 'rows' => [$primary], 'notes' => $notes];
    }

    private function example(string $target, array $profile, array $identity, bool $explicitIdentity): string
    {
        return match (true) {
            $target === 'sku' && $profile['identifier'] === 'entity_id' => '999999999',
            $target === 'sku' && !$explicitIdentity && $profile['identifier'] !== 'sku' => 'SAMPLE-IDENTIFIER-001',
            $explicitIdentity && in_array($target, $identity, true) => 'SAMPLE-' . strtoupper($target) . '-001',
            $target === 'qty' && $profile['stock_operation'] === 'adjust' => '+2',
            default => self::EXAMPLES[$target] ?? '',
        };
    }

    private function transformationInputs(array $steps, array &$inputs): void
    {
        foreach ($steps as $step) {
            if (isset($step['source'])) {
                $inputs[$step['source']] ??= $step['op'] === 'calculate' ? '1' : 'Example value';
            }
            foreach ($step['sources'] ?? [] as $source) {
                $inputs[$source] ??= 'Example detail';
            }
            if ($step['op'] === 'if') {
                $condition = $step['condition'];
                if (isset($condition['source'])) {
                    $inputs[$condition['source']] ??= isset($condition['value']) && is_numeric($condition['value']) ? '1' : 'Example value';
                }
                $this->transformationInputs($step['then'], $inputs);
                $this->transformationInputs($step['else'] ?? [], $inputs);
            }
        }
    }

    private function hasOperation(array $steps, string $operation): bool
    {
        foreach ($steps as $step) {
            if ($step['op'] === $operation) {
                return true;
            }
        }
        return false;
    }

    private function filterInputs(array $tree): array
    {
        $inputs = [];
        foreach ($tree['rules'] as $rule) {
            if (isset($rule['rules'])) {
                $inputs += $this->filterInputs($rule);
            } else {
                $inputs[$rule['field']] ??= match ($rule['op']) {
                    'empty' => '',
                    'lt', 'le', 'gt', 'ge' => '10',
                    default => 'Example value',
                };
            }
        }
        return $inputs;
    }
}
