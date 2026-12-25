<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model;

use InvalidArgumentException;

class Definition
{
    public const DELIMITERS = ['auto' => '', 'comma' => ',', 'semicolon' => ';', 'pipe' => '|', 'tab' => "\t"];
    public const TEXT = ['name', 'description', 'short_description'];
    public const STOCK = ['qty', 'source_code', 'is_in_stock'];
    public const CONFIG = ['backorders', 'min_qty', 'min_sale_qty', 'max_sale_qty', 'qty_increments', 'enable_qty_increments'];
    public const AUDIT = ['expected_qty', 'snapshot_at'];
    public const PRODUCT = ['price', 'weight', 'status', ...self::TEXT];

    public const SUPPLIER = ['supplier_sku', 'sku', 'ean', 'cost', 'qty', 'lead_days', 'version', 'operation', 'base_version'];
    public const ENCODINGS = ['auto', 'UTF-8', 'Windows-1252', 'ISO-8859-1', 'UTF-16LE', 'UTF-16BE'];

    public function normalize(array $data): array
    {
        $name = $this->label($data['name'] ?? '', 120, 'Enter a profile name of up to 120 characters.');
        $filename = $data['filename'] ?? '';
        if (
            !is_string($filename) || strlen($filename) > 128
            || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*\.(csv|tsv|xml|json|ods|xlsx|zip|gz)$/D', $filename)
        ) {
            throw new InvalidArgumentException('Choose a unique alphanumeric filename with a supported extension. Do not include a path.');
        }
        $mode = $data['mode'] ?? 'update';
        $store = $this->integer($data, 'store_id', 0, 0, 65535);
        if ($store !== 0 && !in_array($mode, ['update','catalog'], true)) {
            throw new InvalidArgumentException('Choose Update Existing Products or Catalog for store view text imports.');
        }
        $targets = match ($mode) {
            'catalog' => [],
            'supplier' => self::SUPPLIER,
            'prices' => ['sku', 'price'],
            'stock' => ['sku', ...self::STOCK],
            'update', 'upsert' => $store ? ['sku', ...self::TEXT] : ['sku', ...self::PRODUCT, ...self::STOCK],
            default => throw new InvalidArgumentException('Choose an import mode.'),
        };
        $mapping = $data['mapping'] ?? array_combine($targets, $targets);
        if ($mode === 'stock') {
            $targets = [...$targets, ...self::CONFIG, ...self::AUDIT];
        }
        if (
            !is_array($mapping) || count($mapping) > 512 || ($mode !== 'catalog'
            && array_diff(array_keys($mapping), [...self::SUPPLIER, ...self::PRODUCT, ...self::STOCK, ...self::CONFIG, ...self::AUDIT]))
        ) {
            throw new InvalidArgumentException('Use supported target fields in the mapping.');
        }
        if ($mode === 'catalog') {
            $targets = array_keys($mapping);
        }
        $map = [];
        foreach ($targets as $target) {
            if (!is_string($target) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $target)) {
                throw new InvalidArgumentException('Use a Magento field code for the mapping target.');
            }
            $source = $mapping[$target] ?? '';
            if ($source === '') {
                continue;
            }
            if (
                !is_string($source) || strlen($source) > 256 || trim($source) === ''
                || !mb_check_encoding($source, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $source)
                || (in_array($source, $map, true)
                    && !Transform::usesSplit($data['transforms'][$target] ?? [])
                    && array_filter(array_keys($map, $source, true), static fn ($prior) =>
                        !Transform::usesSplit($data['transforms'][$prior] ?? [])))
            ) {
                throw new InvalidArgumentException('Choose a different valid source column for each mapped field.');
            }
            $map[$target] = $source;
        }
        if ($mode === 'supplier') {
            if (!isset($map['qty'], $map['cost'], $map['version']) || (!isset($map['supplier_sku']) && !isset($map['ean']))) {
                throw new InvalidArgumentException('Map supplier SKU or EAN, cost, quantity and snapshot version.');
            }
        } elseif ($mode === 'catalog') {
            if ($map && !isset($map['sku'])) {
                throw new InvalidArgumentException('Include SKU in the catalog mapping or use the original field names.');
            }
        } elseif (!isset($map['sku']) || !array_intersect(array_keys($map), [...self::PRODUCT, 'qty', ...self::CONFIG])) {
            throw new InvalidArgumentException('Map SKU and at least one product value or quantity for the selected mode.');
        }
        if (!isset($map['qty']) && (isset($map['source_code']) || isset($map['is_in_stock']) || array_intersect(array_keys($map), self::AUDIT))) {
            throw new InvalidArgumentException('Map quantity when mapping inventory source or stock status.');
        }
        $delimiter = $data['delimiter'] ?? 'comma';
        if (!is_string($delimiter) || !isset(self::DELIMITERS[$delimiter])) {
            throw new InvalidArgumentException('Choose a supported CSV delimiter.');
        }
        $schedule = $this->integer($data, 'schedule', 0, 0, 1440);
        if (!in_array($schedule, [0, 15, 60, 360, 1440], true)) {
            throw new InvalidArgumentException('Choose a valid schedule interval.');
        }
        $encoding = $data['encoding'] ?? 'auto';
        if (!in_array($encoding, self::ENCODINGS, true)) {
            throw new InvalidArgumentException('Select a supported source encoding.');
        }
        $extra = [];
        foreach (['manifest_column', 'record_path', 'connection', 'media_connection', 'version_column', 'supplier'] as $key) {
            $value = $data[$key] ?? '';
            $extra[$key] = $value === '' ? '' : $this->label($value, 256, 'Check the connection, supplier and field names.');
            if (
                $extra[$key] && in_array($key, ['connection','media_connection','supplier'], true)
                && !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $extra[$key])
            ) {
                throw new InvalidArgumentException('Use a short deployment alias or supplier code without credentials.');
            }
        }
        if ($extra['record_path'] !== '' && !preg_match('/^[a-zA-Z0-9_:-]+(?:\.[a-zA-Z0-9_:-]+){0,31}$/D', $extra['record_path'])) {
            throw new InvalidArgumentException('Use a dotted record path with up to 32 elements.');
        }
        foreach (['policy_id','feed_id','webhook_id','export_id','after_profile_id'] as $key) {
            $extra[$key] = $this->integer($data, $key, 0, 0, 4294967295);
        }
        if ($mode === 'supplier') {
            if (!$extra['policy_id'] || $extra['supplier'] === '') {
                throw new InvalidArgumentException('Choose a sourcing policy and a supplier code.');
            }
            $extra['version_column'] = $map['version'];
        } elseif ($extra['export_id']) {
            throw new InvalidArgumentException('Order routing requires a supplier profile.');
        }
        foreach (['preserve_edits', 'group_related', 'identity_create', 'forecast', 'shadow', 'skip_invalid', 'adaptive', 'html', 'trigger_enabled'] as $key) {
            $extra[$key] = $this->integer($data, $key, 0, 0, 1);
        }
        $extra['workers'] = $this->integer($data, 'workers', 1, 1, 8);
        $extra['shadow_days'] = $this->integer($data, 'shadow_days', 7, 7, 30);
        $extra['identifier'] = $data['identifier'] ?? 'sku';
        if (
            !is_string($extra['identifier']) || !preg_match('/^[a-z][a-z0-9_]{0,59}(?:\+[a-z][a-z0-9_]{0,59}){0,2}$/D', $extra['identifier'])
            || ($extra['identifier'] !== 'sku' && in_array($mode, ['supplier', 'upsert'], true))
        ) {
            throw new InvalidArgumentException('Choose SKU or an existing unique product text attribute for updates.');
        }
        $keys = explode('+', $extra['identifier']);
        if (count($keys) > 1 && ($mode !== 'catalog' || array_intersect($keys, ['sku','entity_id'])
            || count(array_unique($keys)) !== count($keys))) {
            throw new InvalidArgumentException('Combine distinct global text attributes only in Catalog mode.');
        }
        if ($extra['identity_create'] && ($mode !== 'catalog' || array_intersect($keys, ['sku','entity_id']))) {
            throw new InvalidArgumentException('Create by alternative text identifiers only in Catalog mode with a separate SKU.');
        }
        if ($extra['group_related'] && ($mode !== 'catalog' || $extra['identifier'] !== 'sku')) {
            throw new InvalidArgumentException('Group related records in SKU-based Catalog mode.');
        }
        $extra['stock_operation'] = $data['stock_operation'] ?? 'absolute';
        if (!in_array($extra['stock_operation'], ['absolute','adjust'], true)
            || ($extra['stock_operation'] === 'adjust' && ($mode !== 'stock' || !isset($map['qty'])
            || !$extra['version_column'] || $extra['skip_invalid']))) {
            throw new InvalidArgumentException('Adjustments require Stock mode, quantity, a unique delivery version and no quarantine.');
        }
        if ($extra['forecast'] && ($mode !== 'stock' || !isset($map['qty']))) {
            throw new InvalidArgumentException('Select Stock mode and map quantity to project availability.');
        }
        if ($extra['preserve_edits'] && !in_array($mode, ['update','upsert','prices'], true)) {
            throw new InvalidArgumentException('Use Update, Upsert or Prices for field ownership.');
        }
        $extra['filters'] = empty($data['filters']) ? [] : Workflow\Filters::validate($data['filters']);
        if ($extra['filters'] && ($mode === 'supplier' || $extra['skip_invalid'] || $extra['stock_operation'] === 'adjust')) {
            throw new InvalidArgumentException('Use filters on independent absolute deliveries without quarantine.');
        }
        if ($extra['manifest_column'] !== '' && (!in_array($mode, ['update','upsert'], true) || $store
            || $extra['filters'] || $extra['skip_invalid'] || !$extra['version_column']
            || $extra['identifier'] !== 'sku' || isset($map['status'])
            || $extra['manifest_column'] === $extra['version_column'])) {
            throw new InvalidArgumentException('Lifecycle needs full global SKU updates, no status mapping, no filters or quarantine, and separate count and version columns.');
        }
        if ($extra['skip_invalid'] && in_array($mode, ['catalog', 'supplier'], true)) {
            throw new InvalidArgumentException('Quarantine is available only for independent records.');
        }
        if ($extra['workers'] > 1 && !in_array($mode, ['prices', 'stock'], true)) {
            throw new InvalidArgumentException('Choose stock or prices for concurrent writes.');
        }
        $join = $data['join'] ?? [];
        if (!is_array($join) || array_diff(array_keys($join), ['profile_id','left','right','prefix','required'])) {
            throw new InvalidArgumentException('Check the secondary file join settings.');
        }
        $extra['join'] = [];
        if ($join) {
            $prefix = $join['prefix'] ?? 'aux_';
            if (!is_string($prefix) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,31}$/D', $prefix)) {
                throw new InvalidArgumentException('Enter a short prefix for joined columns.');
            }
            $extra['join'] = [
                'profile_id' => $this->integer($join, 'profile_id', 0, 1, 4294967295),
                'left' => $this->label($join['left'] ?? '', 256, 'Choose a primary key column.'),
                'right' => $this->label($join['right'] ?? '', 256, 'Choose a secondary key column.'),
                'prefix' => $prefix,
                'required' => $this->integer($join, 'required', 1, 0, 1),
            ];
        }
        $rules = $data['transforms'] ?? [];
        if (
            !is_array($rules) || count($rules) > 512 || ($map && array_diff_key($rules, $map))
            || isset($rules['version']) || strlen(json_encode($rules, JSON_THROW_ON_ERROR)) > 48000
        ) {
            throw new InvalidArgumentException('Use transformation steps on mapped fields only, without changing the sequence.');
        }
        return $extra + [
            'encoding' => $encoding,
            'transforms' => (new Transform())->validate($rules),
            'seo_check' => $this->integer($data, 'seo_check', 0, 0, 1),
            'max_unavailable' => $this->integer($data, 'max_unavailable', 50, 0, 1000000),
            'max_disabled' => $this->integer($data, 'max_disabled', 50, 0, 1000000),
            'max_shrink' => $this->integer($data, 'max_shrink', 25, 0, 100),
            'min_rows' => $this->integer($data, 'min_rows', 1, 1, 1000000),
            'max_age_minutes' => $this->integer($data, 'max_age_minutes', 0, 0, 525600),
            'max_qty_change' => $this->integer($data, 'max_qty_change', 0, 0, 100000000),
            'batch_size' => $this->integer($data, 'batch_size', 500, 1, 2000),
            'name' => $name,
            'filename' => $filename,
            'mode' => $mode,
            'website_id' => $this->integer($data, 'website_id', 1, 1, 65535),
            'store_id' => $store,
            'default_source' => $this->label($data['default_source'] ?? 'default', 255, 'Enter a default inventory source code.'),
            'delimiter' => $delimiter,
            'mapping' => $map,
            'allow_zero_price' => $this->integer($data, 'allow_zero_price', 0, 0, 1),
            'schedule' => $schedule,
            'max_changes' => $this->integer($data, 'max_changes', 500, 1, 1000000),
            'max_price_change' => $this->integer($data, 'max_price_change', 0, 0, 10000),
            'max_zero_stock' => $this->integer($data, 'max_zero_stock', 50, 0, 1000000),
        ];
    }

    private function label(mixed $value, int $limit, string $error): string
    {
        if (
            !is_string($value) || !mb_check_encoding($value, 'UTF-8') || trim($value) === ''
            || mb_strlen($value) > $limit || preg_match('/[\x00-\x1f\x7f<>]/', $value)
        ) {
            throw new InvalidArgumentException($error);
        }
        return trim($value);
    }

    private function integer(array $data, string $key, int $default, int $min, int $max): int
    {
        $value = $data[$key] ?? $default;
        if ($min === 0 && $max === 1 && is_bool($value)) {
            return (int)$value;
        }
        if (
            (!is_int($value) && !is_string($value)) || !preg_match('/^\d{1,10}$/D', (string)$value)
            || (int)$value < $min || (int)$value > $max
        ) {
            throw new InvalidArgumentException(sprintf('Enter a whole number from %d to %d for %s.', $min, $max, $key));
        }
        return (int)$value;
    }
}
