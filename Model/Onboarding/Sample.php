<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Onboarding;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Advanced\Values;
use KramKit\ProductImport\Model\Definition;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Feed\Records;
use KramKit\ProductImport\Model\Mapper;
use KramKit\ProductImport\Model\Supplier\Policy;
use KramKit\ProductImport\Model\Transform;

class Sample
{
    public const LIMIT = 20;
    private const MAX_BYTES = 4194304;

    public function __construct(
        private readonly Reader $reader,
        private readonly Columns $columns
    ) {
    }

    public function read(
        string $path,
        string $filename,
        string $delimiter = 'auto',
        string $encoding = 'auto',
        string $recordPath = '',
        ?array $attributes = null
    ): array {
        if (strlen($filename) > 128 || !preg_match(LocalFile::FILENAME_PATTERN, $filename)) {
            throw new InvalidArgumentException('Enter an inbox filename with a supported extension and no spaces or directory path.');
        }
        if (!isset(Definition::DELIMITERS[$delimiter]) || !in_array($encoding, Definition::ENCODINGS, true)) {
            throw new InvalidArgumentException('Choose a supported delimiter and encoding.');
        }
        Records::path($recordPath);

        $profile = ['filename' => $filename, 'delimiter' => $delimiter, 'encoding' => $encoding, 'record_path' => $recordPath];
        return (new Layout())->read($path, $profile, function (string $path, array $settings) use ($attributes): array {
            $headers = $rows = $source = [];
            $bytes = 0;
            foreach ($this->reader->stream($path, $settings) as $record) {
                $bytes += array_sum(array_map('strlen', $record));
                if ($bytes > self::MAX_BYTES) {
                    break;
                }
                $source[] = $record;
                foreach ($record as $name => $value) {
                    $headers[$name] = true;
                    $record[$name] = $this->clip($value);
                }
                if (count($headers) > 1024) {
                    throw new InvalidArgumentException('Too many distinct fields across the sample.');
                }
                $rows[] = $record;
                if (count($rows) >= self::LIMIT) {
                    break;
                }
            }
            if (!$rows) {
                throw new InvalidArgumentException('The sample has no data rows. Check the selected file and record path.');
            }

            $headers = array_keys($headers);
            return ['columns' => $headers, 'rows' => $rows, 'source_rows' => $source]
                + $this->columns->inspect($headers, $attributes);
        });
    }

    public function evaluate(array $payload): array
    {
        $record = $payload['record'] ?? null;
        $mapping = $payload['mapping'] ?? null;
        $rules = $payload['transforms'] ?? null;
        $identifier = $payload['identifier'] ?? 'sku';
        $default = $payload['default_source'] ?? 'default';
        $mode = $payload['mode'] ?? null;
        $targets = match ($mode) {
            'catalog' => null,
            'supplier' => Definition::SUPPLIER,
            'store' => ['sku', ...Definition::TEXT],
            'prices' => ['sku', 'price'],
            'stock' => ['sku', ...Definition::STOCK, ...Definition::CONFIG, ...Definition::AUDIT],
            'update', 'upsert' => ['sku', ...Definition::PRODUCT, ...Definition::STOCK],
            default => throw new InvalidArgumentException('Choose an import mode.'),
        };
        if (!is_array($record) || count($record) > Reader::MAX_FIELDS || !is_array($mapping) || count($mapping) > 512
            || !is_array($rules) || count($rules) > 512 || !is_string($default) || strlen($default) > 1020
            || !is_string($identifier) || !preg_match('/^[a-z][a-z0-9_]{0,59}(?:\+[a-z][a-z0-9_]{0,59}){0,2}$/D', $identifier)
            || isset($rules['version'])
            || ($targets !== null && array_diff(array_keys($mapping), $targets))
        ) {
            throw new InvalidArgumentException('Check the sample row, mappings and transformations.');
        }
        foreach ($record as $field => $value) {
            if (!is_string($field) || !is_string($value)) {
                throw new InvalidArgumentException('Use text values in the sample row.');
            }
            Records::name($field, 1);
            Records::value($value, 1);
        }
        foreach ($mapping as $target => $source) {
            if (!is_string($target) || !is_string($source) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $target)) {
                throw new InvalidArgumentException('Give each mapped source a unique Magento target field code.');
            }
            Records::name($source, 1);
        }
        if (array_diff_key($rules, $mapping ?: ($mode === 'catalog' ? $record : []))) {
            throw new InvalidArgumentException('Add transformations to mapped fields only.');
        }
        if ($targets !== null) {
            $mapping = array_replace(array_intersect_key(array_fill_keys($targets, ''), $mapping), $mapping);
        }
        $engine = new Transform();
        $profile = ['mode' => $mode, 'mapping' => $mapping, 'transforms' => $engine->validate($rules),
            'stock_operation' => $mode === 'stock' ? ($payload['stock_operation'] ?? 'absolute') : 'absolute',
            'identifier' => $identifier, 'default_source' => $default, 'allow_zero_price' => !empty($payload['allow_zero_price']),
            'html' => !empty($payload['html'])];
        $result = (new Mapper($engine))->trace($record, $profile);
        if (!$result['errors'] && in_array($mode, ['catalog', 'supplier'], true)) {
            try {
                if ($mode === 'catalog') {
                    $this->validateCatalog($result['proposed'], $profile);
                } else {
                    $this->validateSupplier($result['proposed']);
                }
            } catch (InvalidArgumentException $error) {
                $result['errors'][] = $error->getMessage();
            }
        }
        foreach ($result['fields'] as &$entry) {
            $entry['input'] = $this->clip($entry['input']);
            $entry['value'] = $entry['value'] === null ? null : $this->clip($entry['value']);
            foreach ($entry['steps'] as &$step) {
                $step['input'] = $this->clip($step['input']);
                $step['output'] = $this->clip($step['output']);
            }
            unset($step);
        }
        unset($entry);
        $result['proposed'] = array_map($this->clip(...), $result['proposed']);
        return $result;
    }

    private function validateCatalog(array $proposed, array $profile): void
    {
        $fields = Values::record($proposed);
        if ($profile['identifier'] === 'sku') {
            Values::sku($fields['sku'] ?? '');
        } elseif (!isset($fields['sku'])) {
            throw new InvalidArgumentException('Supply the selected product identifier.');
        }
        foreach (['price', 'special_price', 'cost', 'weight', 'qty'] as $key) {
            if (isset($fields[$key])) {
                if ($fields[$key] === Values::CLEAR && in_array($key, ['special_price','cost'], true)) {
                    continue;
                }
                $value = Values::decimal($fields[$key], $key);
                if (in_array($key, ['price', 'special_price'], true) && $value === '0' && !$profile['allow_zero_price']) {
                    throw new InvalidArgumentException('Zero prices are disabled for this profile.');
                }
            }
        }
        if (isset($fields['categories'])) {
            foreach (Values::list($fields['categories']) as $path) {
                foreach (Values::list($path, '/') as $segment) {
                    Values::text($segment, 'category name');
                }
            }
        }
        if (isset($fields['name'])) {
            Values::text($fields['name'], 'name');
        }
        if (!$profile['html']) {
            foreach (['description', 'short_description'] as $field) {
                if (isset($fields[$field])) {
                    Values::text($fields[$field], $field, Reader::MAX_FIELD_BYTES, true);
                }
            }
        }
    }

    private function validateSupplier(array $fields): void
    {
        $policy = new Policy();
        $sku = $policy->identifier($fields['supplier_sku'] ?? '', 'supplier SKU', 128, true);
        $ean = $policy->ean($fields['ean'] ?? '');
        if ($sku === '' && $ean === '') {
            throw new InvalidArgumentException('Supply a supplier SKU or EAN.');
        }
        if (($fields['operation'] ?? '') === 'withdraw') {
            $policy->integer($fields['base_version'] ?? '', 'base version', 0, PHP_INT_MAX);
            $policy->integer($fields['version'] ?? '', 'snapshot version', 1, PHP_INT_MAX);
            if (isset($fields['qty']) && $policy->decimal($fields['qty'], 'withdrawn quantity', 4, 8) !== 0) {
                throw new InvalidArgumentException('A withdrawn offer requires zero or blank quantity.');
            }
            return;
        }
        if ($policy->decimal($fields['cost'] ?? '', 'supplier unit cost', 4, 8) === 0) {
            throw new InvalidArgumentException('Supplier unit cost must be greater than zero.');
        }
        $policy->decimal($fields['qty'] ?? '', 'supplier quantity', 4, 8);
        $policy->integer($fields['version'] ?? '', 'snapshot version', 1, PHP_INT_MAX);
        $policy->integer($fields['lead_days'] ?? '', 'lead days', 0, 365);
    }

    private function clip(string $value): string
    {
        return mb_strlen($value, 'UTF-8') > 240 ? mb_substr($value, 0, 240, 'UTF-8') . '…' : $value;
    }
}
