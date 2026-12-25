<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;

final class Filters
{
    public const OPERATORS = ['eq','ne','contains','prefix','suffix','empty','filled','lt','le','gt','ge'];

    public static function validate(mixed $tree, int $level = 0): array
    {
        if (!is_array($tree) || !in_array($tree['match'] ?? null, ['all','any'], true)
            || !is_array($tree['rules'] ?? null) || !array_is_list($tree['rules'])
            || !$tree['rules'] || count($tree['rules']) > 12) {
            throw new InvalidArgumentException('Choose AND or OR and add between one and twelve filter rules.');
        }
        $rules = [];
        foreach ($tree['rules'] as $rule) {
            if (!$level && isset($rule['rules'])) {
                $rules[] = self::validate($rule, 1);
                continue;
            }
            $field = $rule['field'] ?? '';
            $op = $rule['op'] ?? '';
            $value = $rule['value'] ?? '';
            if (!is_string($field) || trim($field) === '' || strlen($field) > 256 || !is_string($value)
                || strlen($value) > 512 || !in_array($op, self::OPERATORS, true)
                || (in_array($op, ['lt','le','gt','ge'], true) && (!is_numeric($value) || !is_finite((float)$value)))) {
                throw new InvalidArgumentException('Check the filter column, condition and comparison value.');
            }
            $rules[] = compact('field','op','value');
        }
        return ['match' => $tree['match'], 'rules' => $rules];
    }

    public static function accepts(array $tree, array $record): bool
    {
        $all = $tree['match'] === 'all';
        foreach ($tree['rules'] as $rule) {
            if (isset($rule['rules'])) {
                $pass = self::accepts($rule, $record);
            } else {
                $field = $rule['field'];
                $left = trim($record[$field] ?? throw new InvalidArgumentException('Missing filter column ' . $field . '.'));
                $right = $rule['value'];
                if (in_array($rule['op'], ['lt','le','gt','ge'], true) && (!is_numeric($left) || !is_finite((float)$left))) {
                    throw new InvalidArgumentException('A numeric filter received a nonnumeric value in ' . $field . '.');
                }
                $pass = match ($rule['op']) {
                    'eq' => $left === $right, 'ne' => $left !== $right,
                    'contains' => str_contains($left, $right), 'prefix' => str_starts_with($left, $right),
                    'suffix' => str_ends_with($left, $right), 'empty' => $left === '', 'filled' => $left !== '',
                    'lt' => $left < $right, 'le' => $left <= $right, 'gt' => $left > $right, 'ge' => $left >= $right,
                };
            }
            if ($pass !== $all) {
                return !$all;
            }
        }
        return $all;
    }
}
