<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Profiles;

class Guard
{
    public function __construct(private readonly Profiles $profiles)
    {
    }

    public function inspect(array $summary, array $stats, array $profile, array $baseline, bool $automatic, bool $undo = false): string
    {
        $failures = [];
        if ($summary['total'] <= ($summary['quarantined'] ?? 0) || $summary['errors']) {
            $failures[] = 'Supply a nonempty file and correct all record errors.';
        }
        $checks = [
            'max_changes' => [$summary['created'] + $summary['updated'], 'changed records'],
            'max_zero_stock' => [$stats['zero'], 'changes with zero quantity'],
            'max_disabled' => [$stats['disabled'], 'disabled products'],
            'max_unavailable' => [$stats['unavailable'], 'changes to out of stock'],
        ];
        foreach ($checks as $key => [$count,$label]) {
            if ($count > $profile[$key]) {
                $failures[] = sprintf('Limit exceeded for %s (%d, maximum %d).', $label, $count, $profile[$key]);
            }
        }
        if ($stats['count'] - ($stats['filtered'] ?? 0) - ($summary['quarantined'] ?? 0) < $profile['min_rows']) {
            $failures[] = 'Fewer supplier rows than the required minimum.';
        }
        if (isset($baseline['count']) && empty($stats['incremental']) && $profile['stock_operation'] !== 'adjust'
            && ($stats['count'] - ($stats['filtered'] ?? 0)) * 100
                < ($baseline['count'] - ($baseline['filtered'] ?? 0)) * (100 - $profile['max_shrink'])) {
            $failures[] = 'The delivery shrank beyond the allowed percentage. Verify that the file is complete.';
        }
        if (!$undo) {
            foreach ($profile['mapping'] as $target => $header) {
                if ($header !== $target && !in_array($header, $stats['headers'], true)) {
                    $failures[] = sprintf('The mapped supplier column for %s is missing.', $target);
                }
            }
        }
        if (
            isset($baseline['headers']) && $baseline['headers'] !== $stats['headers']
            && ($automatic || $baseline['revision'] === $profile['revision'])
        ) {
            $failures[] = 'Supplier fields changed. Review and save the mapping, then manually preview and apply the new layout.';
        }
        if (!$undo && ($profile['stock_operation'] === 'adjust' || $profile['manifest_column'] !== '')
            && $stats['version'] && $stats['version'] <= ($baseline['version'] ?? 0)) {
            $failures[] = 'This operation was already accepted. Resume the original job or issue a newer operation.';
        }
        if ($stats['version'] && $stats['version'] < ($baseline['version'] ?? 0)) {
            $failures[] = 'This supplier version is older than the accepted version.';
        }
        if (
            $stats['version'] && $stats['version'] === ($baseline['version'] ?? 0)
            && $stats['digest'] !== $baseline['digest']
        ) {
            $failures[] = 'A supplier version cannot be reused for different content.';
        }
        if (!$stats['version'] && !empty($baseline['version'])) {
            $failures[] = 'Keep the version column on a versioned profile.';
        }
        if (
            !$undo && !$stats['version'] && $stats['digest'] !== ($baseline['digest'] ?? '')
            && $this->profiles->seen($profile['id'], $stats['digest'])
        ) {
            $failures[] = 'A previous delivery reappeared. Request a fresh, versioned snapshot.';
        }
        if ($automatic && $stats['mtime'] < ($baseline['mtime'] ?? 0) && !$stats['version']) {
            $failures[] = 'An older file cannot replace a newer delivery.';
        }
        return implode(' ', $failures);
    }

    public function version(array $row, string $column, int &$version): void
    {
        if ($column === '') {
            return;
        }
        $value = trim((string)($row[$column] ?? ''));
        if (!preg_match('/^[1-9][0-9]{0,17}$/D', $value) || ($version && $version !== (int)$value)) {
            throw new InvalidArgumentException('Every record must carry the same positive supplier version.');
        }
        $version = (int)$value;
    }
}
