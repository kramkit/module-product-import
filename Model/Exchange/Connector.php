<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\Records;

final class Connector
{
    public const FORMATS = ['odoo', 'akeneo', 'pimcore', 'dynamics'];

    public function normalize(string $source, array $document, array $options): iterable
    {
        if (!empty($document['error']) || !empty($document['errors'])) {
            throw new InvalidArgumentException('The connector returned an error or a partial response.');
        }
        $this->validateOptions($source, $options);
        $path = match ($source) {
            'odoo' => array_is_list($document) ? '' : 'result',
            'akeneo' => '_embedded.items',
            'pimcore' => $options['items_path'] ?? 'data.getProductListing.edges',
            'dynamics' => 'value',
            default => throw new InvalidArgumentException('Choose a supported ERP or PIM connector.'),
        };
        $rows = self::at($document, $path);
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new InvalidArgumentException('The connector response does not contain the expected item list.');
        }
        foreach ($rows as $position => $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw Records::error('The connector item must be an object', $position + 1);
            }
            if ($source === 'pimcore') {
                $row = $row['node'] ?? $row;
                if (!is_array($row) || array_is_list($row)) {
                    throw Records::error('The Pimcore item node must be an object', $position + 1);
                }
            }
            $output = match ($source) {
                'odoo' => self::mapped($row, [
                    'sku' => 'default_code', 'name' => 'name', 'description' => 'description_sale',
                    'price' => 'lst_price', 'weight' => 'weight', 'qty' => 'qty_available',
                ]) + self::mapped($row, ['price' => 'list_price']),
                'akeneo' => $this->akeneo($row, $options),
                'pimcore' => self::mapped($row, [
                    'sku' => 'sku', 'name' => 'name', 'description' => 'description',
                    'price' => 'price', 'weight' => 'weight', 'qty' => 'qty',
                ]),
                'dynamics' => self::mapped($row, [
                    'sku' => 'number', 'name' => 'displayName', 'price' => 'unitPrice', 'qty' => 'inventory',
                ]),
            };
            if (isset($options['fields']) && $source !== 'akeneo') {
                $output = self::mapped($row, $options['fields']) + $output;
            }
            if (empty($options['inventory'])) {
                unset($output['qty'], $output['is_in_stock'], $output['source_code']);
            }
            yield $output;
        }
    }

    public static function at(array $data, string $path): mixed
    {
        $value = $data;
        foreach ($path === '' ? [] : explode('.', $path) as $name) {
            if (!is_array($value) || !array_key_exists($name, $value)) {
                return null;
            }
            $value = $value[$name];
        }
        return $value;
    }

    private function validateOptions(string $source, array $options): void
    {
        $allowed = match ($source) {
            'akeneo' => ['locale', 'scope', 'currency'],
            'pimcore' => ['items_path'],
            default => [],
        };
        if (array_diff(array_keys($options), [...$allowed, 'inventory', 'fields'])) {
            throw new InvalidArgumentException('The connector options include an unknown key.');
        }
        foreach (['locale', 'scope', 'currency', 'items_path'] as $key) {
            if (isset($options[$key]) && (!is_string($options[$key])
                || !preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+){0,12}$/D', $options[$key])
                || strlen($options[$key]) > 120)) {
                throw new InvalidArgumentException('Check the connector locale, channel, currency or item path.');
            }
        }
        if (isset($options['inventory']) && !is_bool($options['inventory'])) {
            throw new InvalidArgumentException('Use a boolean inventory option.');
        }
        $fields = $options['fields'] ?? [];
        if (!is_array($fields) || count($fields) > 64) {
            throw new InvalidArgumentException('Supply a target-to-source connector field map with up to 64 entries.');
        }
        foreach ($fields as $target => $path) {
            if (!is_string($target) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $target)
                || !is_string($path) || strlen($path) > 256
                || !preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+){0,12}$/D', $path)) {
                throw new InvalidArgumentException('Use Magento field codes and dotted source paths in the connector field map.');
            }
        }
    }

    private function akeneo(array $row, array $options): array
    {
        $output = ['sku' => $row['identifier'] ?? ''];
        $fields = ($options['fields'] ?? []) + ['name' => 'name', 'description' => 'description', 'price' => 'price',
            'weight' => 'weight', 'qty' => 'qty'];
        foreach ($fields as $target => $attribute) {
            if ($target === 'sku' && ($identifier = self::at($row, $attribute)) !== null) {
                $output['sku'] = $identifier;
                continue;
            }
            $values = $row['values'][$attribute] ?? [];
            if (!is_array($values) || !array_is_list($values)) {
                throw new InvalidArgumentException('The Akeneo attribute values must be a list.');
            }
            $matches = [];
            foreach ($values as $value) {
                if (!is_array($value) || !array_key_exists('data', $value)) {
                    throw new InvalidArgumentException('Each Akeneo attribute value must have data.');
                }
                $locale = $value['locale'] ?? null;
                $scope = $value['scope'] ?? null;
                if (($locale !== null && $locale !== ($options['locale'] ?? null))
                    || ($scope !== null && $scope !== ($options['scope'] ?? null))) {
                    continue;
                }
                $data = $value['data'];
                if (is_array($data)) {
                    if (isset($data['amount'])) {
                        $data = $data['amount'];
                    } elseif (isset($options['currency']) && array_is_list($data)) {
                        $amounts = array_column(array_filter($data, static fn ($item): bool =>
                            is_array($item) && ($item['currency'] ?? '') === $options['currency']), 'amount');
                        if (count($amounts) > 1) {
                            throw new InvalidArgumentException('The Akeneo price has ambiguous values for the chosen currency.');
                        }
                        $data = $amounts[0] ?? null;
                    } else {
                        continue;
                    }
                }
                if ($data !== null) {
                    $matches[] = $data;
                }
            }
            if (count($matches) > 1) {
                throw new InvalidArgumentException('The Akeneo field has ambiguous values for the chosen locale and channel.');
            }
            if ($matches) {
                $output[$target] = $matches[0];
            }
        }
        return $output;
    }

    private static function mapped(array $record, array $fields): array
    {
        $result = [];
        foreach ($fields as $target => $source) {
            $value = self::at($record, $source);
            if ($value !== null && ($value !== false || in_array($target, ['status', 'is_in_stock'], true))) {
                $result[$target] = $value;
            }
        }
        return $result;
    }
}
