<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model;

use InvalidArgumentException;

class Mapper
{
    public function __construct(private readonly Transform $transform)
    {
    }

    public function translate(array $record, array $profile): array
    {
        $mapped = [];
        $mapping = $profile['mapping'] ?: array_combine(array_keys($record), array_keys($record));
        foreach ($mapping as $target => $source) {
            $value = $this->value($record, $profile, $target, $source);
            if ($value !== '') {
                $mapped[$target] = $value;
            }
        }
        return $mapped;
    }

    /** An absent or blank value never clears existing catalog data. */
    public function fields(array $record, array $profile): array
    {
        $fields = [];
        foreach ($profile['mapping'] as $target => $source) {
            $value = $this->value($record, $profile, $target, $source, strict: true);
            if ($value === '') {
                continue;
            }
            $this->validateField($target, $value, $profile);
            $fields[$target] = $value;
        }
        return $this->validateRow($fields, $record, $profile);
    }

    public function trace(array $record, array $profile): array
    {
        $mode = $profile['mode'];
        $strict = !in_array($mode, ['catalog', 'supplier'], true);
        $mapped = $fields = $errors = [];
        foreach ($this->mapping($record, $profile) as $target => $source) {
            $raw = $record[$source] ?? '';
            $entry = ['target' => $target, 'source' => $source, 'input' => $raw, 'value' => null, 'steps' => []];
            try {
                $value = $this->value($record, $profile, $target, $source, $entry['steps'], $strict);
                if ($value !== '') {
                    if ($strict) {
                        $this->validateField($target, $value, $profile);
                    }
                    $mapped[$target] = $value;
                    $entry['value'] = $value;
                }
            } catch (InvalidArgumentException $error) {
                $entry['error'] = $error->getMessage();
                $errors[] = $error->getMessage();
            }
            $fields[] = $entry;
        }
        $proposed = $mapped;
        if ($strict && !$errors) {
            try {
                $proposed = $this->validateRow($proposed, $record, $profile);
            } catch (InvalidArgumentException $error) {
                $errors[] = $error->getMessage();
            }
        }
        return ['fields' => $fields, 'proposed' => $proposed, 'errors' => array_values(array_unique($errors))];
    }

    private function mapping(array $record, array $profile): array
    {
        if (!$profile['mapping'] && $profile['mode'] === 'catalog') {
            return array_combine(array_keys($record), array_keys($record));
        }
        return $profile['mapping'];
    }

    private function value(
        array $record,
        array $profile,
        string $target,
        string $source,
        ?array &$steps = null,
        bool $strict = false
    ): string {
        $raw = $record[$source] ?? '';
        if ($strict && $raw !== '' && preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $raw)) {
            throw new InvalidArgumentException('Remove control characters from mapped fields.');
        }
        return isset($profile['transforms'][$target])
            ? $this->transform->apply($raw, $profile['transforms'][$target], $record, $steps) : trim($raw);
    }

    private function validateField(string $target, string $value, array $profile): void
    {
        switch ($target) {
            case 'sku':
            case 'source_code':
            case 'name':
                $limit = $target === 'sku' && ($profile['identifier'] ?? 'sku') === 'sku' ? 64 : 255;
                if ((strlen($value) > $limit && mb_strlen($value) > $limit) || strpbrk($value, "\r\n\t") !== false) {
                    throw new InvalidArgumentException('Check SKU, source code and product name lengths and line breaks.');
                }
                if ($target !== 'name') {
                    return;
                }
                break;
            case 'backorders':
            case 'enable_qty_increments':
                $allowed = $target === 'backorders' ? ['0','1','2','default'] : ['0','1','default'];
                if (!in_array($value, $allowed, true)) {
                    throw new InvalidArgumentException('Check the inventory setting for ' . $target . '.');
                }
                return;
            case 'min_qty':
            case 'min_sale_qty':
            case 'max_sale_qty':
            case 'qty_increments':
                if ($value !== 'default' && (!preg_match('/^-?[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $value)
                    || ($target !== 'min_qty' && (float)$value <= 0))) {
                    throw new InvalidArgumentException('Check the inventory limit for ' . $target . '.');
                }
                return;
            case 'snapshot_at':
                if (!preg_match('/^[1-9][0-9]{8,9}$/D', $value) || (int)$value > time()) {
                    throw new InvalidArgumentException('Supply the inventory snapshot time in Unix seconds, no later than now.');
                }
                return;
            case 'qty':
                if (($profile['stock_operation'] ?? '') === 'adjust') {
                    if (!preg_match('/^[+-][0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $value) || (float)$value === 0.0) {
                        throw new InvalidArgumentException('Supply a signed, nonzero adjustment such as +5 or -3.');
                    }
                    return;
                }
                // Absolute quantities use the same decimal bounds as prices and weight.
                // fall through
            case 'expected_qty':
            case 'price':
            case 'weight':
                if (!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', $value)) {
                    throw new InvalidArgumentException('Use a nonnegative decimal with up to eight integer and four fractional digits for ' . $target . '.');
                }
                if ($target === 'price' && (float)$value === 0.0 && !$profile['allow_zero_price']) {
                    throw new InvalidArgumentException('Zero prices are disabled for this profile.');
                }
                return;
            case 'status':
                if ($value !== '1' && $value !== '2') {
                    throw new InvalidArgumentException('Product status must be 1 (enabled) or 2 (disabled).');
                }
                return;
            case 'is_in_stock':
                if ($value !== '0' && $value !== '1') {
                    throw new InvalidArgumentException('Stock status must be 0 or 1.');
                }
                return;
        }
        if (
            in_array($target, Definition::TEXT, true)
            && (str_contains($value, '{{') || strpbrk($value, '<>') !== false)
        ) {
            throw new InvalidArgumentException('Use plain product text without HTML or template directives.');
        }
    }

    private function validateRow(array $fields, array $record, array $profile): array
    {
        if (!isset($fields['sku'])) {
            throw new InvalidArgumentException('SKU is required. Check the SKU mapping and CSV delimiter.');
        }
        if ($profile['mode'] === 'stock' && (isset($profile['mapping']['snapshot_at'])
            || isset($profile['mapping']['expected_qty']) || ($profile['stock_operation'] ?? '') === 'adjust')) {
            foreach (Definition::AUDIT as $key) {
                if (isset($profile['mapping'][$key]) && !isset($fields[$key])) {
                    throw new InvalidArgumentException('Every record requires the mapped ' . $key . ' value.');
                }
            }
            if (!isset($fields['qty']) && (isset($fields['expected_qty']) || isset($fields['snapshot_at'])
                || ($profile['stock_operation'] ?? '') === 'adjust')) {
                throw new InvalidArgumentException('Guarded deliveries require a quantity on every row.');
            }
        }
        if (isset($fields['qty'])) {
            if (
                !isset($fields['source_code']) && isset($profile['mapping']['source_code'])
                && ($profile['mapping']['source_code'] !== 'source_code' || array_key_exists('source_code', $record))
            ) {
                throw new InvalidArgumentException('A mapped inventory source is missing. Check the supplier header and source code.');
            }
            $fields['source_code'] ??= $profile['default_source'];
        } elseif (isset($fields['source_code']) || isset($fields['is_in_stock'])) {
            throw new InvalidArgumentException('Supply a quantity for inventory changes.');
        }
        if (count($fields) < 2) {
            throw new InvalidArgumentException('No mapped value accompanies this SKU. Check the selected mode and column names.');
        }
        return $fields;
    }

    public function checkPrice(array $changes, int $percent): void
    {
        $from = $changes['price']['from'] ?? null;
        if (!$percent || $from === null) {
            return;
        }
        $old = (float)$from;
        $new = (float)$changes['price']['to'];
        if (abs($new - $old) * 100 > abs($old) * $percent + 0.0000001) {
            throw new InvalidArgumentException('Price change exceeds the profile percentage limit.');
        }
    }
}
