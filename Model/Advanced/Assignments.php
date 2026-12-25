<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;

final class Assignments
{
    public static function action(array $fields, string $key): string
    {
        $action = $fields[$key] ?? 'append';
        if (!in_array($action, ['append', 'replace', 'unassign'], true)) {
            throw new InvalidArgumentException('Use append, replace or unassign in ' . $key . '.');
        }
        return $action;
    }

    public static function targets(array $fields, string $key, array $targets): array
    {
        if (isset($fields[$key]) && !$targets) {
            throw new InvalidArgumentException('Supply an explicit list of targets for ' . $key . '.');
        }
        return $targets;
    }

    public static function update(string $action, array $current, array $requested): array
    {
        return match ($action) {
            'append' => $current + $requested,
            'replace' => $requested,
            'unassign' => array_diff_key($current, $requested),
        };
    }
}
