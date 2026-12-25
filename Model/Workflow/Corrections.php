<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\History;

final class Corrections
{
    public static function build(History $history, array $source, array $profile, array $rows): array
    {
        if (!$profile['skip_invalid'] || $profile['join'] || (int)$source['revision'] !== $profile['revision']
            || !array_is_list($rows) || count($rows) > 1000 || in_array('_row', $profile['mapping'], true)) {
            throw new InvalidArgumentException('Use up to 1,000 corrections on the current unjoined quarantine profile.');
        }
        if (!empty($profile['transforms']['source_code']) || !empty($profile['transforms']['sku'])
            || $profile['identifier'] !== 'sku') {
            throw new InvalidArgumentException('Use a full preview to review transformed or alternative product and source identities.');
        }
        $existing = json_decode($source['context'] ?: '{}', true, 32, JSON_THROW_ON_ERROR)['patches'] ?? [];
        $pending = [];
        foreach ($rows as $row) {
            $position = $row['_row'] ?? null;
            if (!is_string($position) || !preg_match('/^[1-9][0-9]{0,6}$/D', $position) || isset($pending[$position])) {
                throw new InvalidArgumentException('Include a unique positive _row column from the rejected records report.');
            }
            unset($row['_row']);
            $pending[$position] = $row;
        }
        $protected = array_filter([$profile['mapping']['sku'], $profile['mapping']['source_code'] ?? '',
            $profile['version_column']], 'strlen');
        $records = $history->slice((int)$source['id'], 0, count($pending), false, array_keys($pending));
        foreach ($records as $entry) {
            $position = $entry['row'];
            $changes = $pending[$position] ?? [];
            $before = $entry['rejected'] ?? [];
            if ($entry['action'] !== 'quarantine' || !$changes || array_diff_key($changes, $before)) {
                throw new InvalidArgumentException('Correct only rejected rows and original supplier columns.');
            }
            foreach ($changes as $field => $value) {
                if (!is_string($value) || strlen($value) > Reader::MAX_FIELD_BYTES || !mb_check_encoding($value, 'UTF-8')
                    || (in_array($field, $protected, true) && $value !== $before[$field])) {
                    throw new InvalidArgumentException('Keep the SKU, inventory source and version unchanged and use valid text values.');
                }
            }
            $existing[$position] = $changes + $before;
            unset($pending[$position]);
        }
        if ($pending || strlen(json_encode($existing, JSON_THROW_ON_ERROR)) > 4194304) {
            throw new InvalidArgumentException('Use only recorded positions and keep combined corrections under 4 MiB.');
        }
        return $existing;
    }
}
