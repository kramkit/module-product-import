<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\Reader;

class Transform
{
    private const TESTS = ['equals', 'not_equals', 'contains', 'starts_with', 'blank', 'not_blank',
        'greater_than', 'greater_or_equal', 'less_than', 'less_or_equal'];
    private const ARITHMETIC = ['add', 'subtract', 'multiply', 'divide', 'min', 'max'];

    public function validate(array $rules): array
    {
        foreach ($rules as $target => $steps) {
            if (!is_string($target) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $target)) {
                throw new InvalidArgumentException('Use a Magento field code for each transformation target.');
            }
            $count = 0;
            $this->validateSteps($steps, 0, $count);
        }
        return $rules;
    }

    public static function usesSplit(mixed $steps): bool
    {
        foreach (is_array($steps) ? $steps : [] as $step) {
            if (!is_array($step)) {
                continue;
            }
            if (($step['op'] ?? null) === 'split'
                || (($step['op'] ?? null) === 'if'
                    && (self::usesSplit($step['then'] ?? []) || self::usesSplit($step['else'] ?? [])))
            ) {
                return true;
            }
        }
        return false;
    }

    private function validateSteps(mixed $steps, int $depth, int &$count): void
    {
        if (!is_array($steps) || !array_is_list($steps) || $depth > 3) {
            throw new InvalidArgumentException('Use ordered transformation steps and up to three levels of conditions.');
        }
        $count += count($steps);
        if ($count > 16) {
            throw new InvalidArgumentException('Provide up to 16 steps per target field, including both branches.');
        }
        foreach ($steps as $step) {
            if (!is_array($step) || !is_string($step['op'] ?? null)) {
                throw new InvalidArgumentException('Each transformation requires an operation.');
            }
            $value = $step['value'] ?? null;
            $valid = match ($step['op']) {
                'trim', 'lower', 'upper', 'decimal_comma', 'decimal_point', 'ending_99' => true,
                'prefix', 'suffix', 'default', 'constant' => $this->shortText($value),
                'replace' => is_string($value) && is_string($step['find'] ?? null) && $step['find'] !== '',
                'map' => is_array($value) && count($value) <= 500
                    && count(array_filter($value, 'is_scalar')) === count($value),
                'lookup' => $this->validLookup($value) && $this->optionalSource($step)
                    && in_array($step['missing'] ?? 'error', ['error', 'keep', 'blank'], true),
                'combine' => $this->shortText($step['separator'] ?? null)
                    && is_bool($step['include_current'] ?? true) && $this->validSources($step['sources'] ?? null),
                'split' => $this->shortText($step['separator'] ?? null) && $step['separator'] !== ''
                    && is_int($step['index'] ?? null) && $step['index'] >= 0 && $step['index'] < 64,
                'calculate' => in_array($step['operator'] ?? null, self::ARITHMETIC, true)
                    && $this->validSource($step['source'] ?? null),
                'if' => $this->validCondition($step['condition'] ?? null),
                'round' => is_int($value) && $value >= 0 && $value <= 4,
                'add', 'multiply', 'markup', 'discount', 'margin', 'currency', 'buffer', 'floor', 'ceiling'
                    => is_numeric($value) && is_finite((float)$value) && abs((float)$value) <= 100000000
                        && ($step['op'] !== 'currency' || $value > 0)
                        && ($step['op'] !== 'margin' || ($value >= 0 && $value < 100)),
                default => false,
            };
            if (!$valid) {
                throw new InvalidArgumentException('Check the transformation operation and its settings.');
            }
            if ($step['op'] === 'if') {
                $this->validateSteps($step['then'] ?? null, $depth + 1, $count);
                $this->validateSteps($step['else'] ?? [], $depth + 1, $count);
            }
        }
    }

    public function apply(string $raw, array $steps, array $record = [], ?array &$trace = null): string
    {
        return trim($this->run(trim($raw), $steps, $record, $trace, ''));
    }

    private function run(string $text, array $steps, array $record, ?array &$trace, string $branch): string
    {
        foreach ($steps as $step) {
            $op = $step['op'];
            $value = $step['value'] ?? null;
            $index = null;
            $skipped = $text === '' && !in_array($op, ['default', 'constant', 'combine', 'if', 'lookup'], true);
            if ($trace !== null) {
                $index = count($trace);
                $trace[] = ['operation' => $op, 'branch' => $branch, 'input' => $text, 'output' => $text,
                    'skipped' => $skipped];
            }
            if ($skipped) {
                continue;
            }
            try {
                if ($op === 'if') {
                    $matched = $this->matches($step['condition'], $text, $record);
                    $selected = $matched ? 'then' : 'else';
                    if ($index !== null) {
                        $trace[$index]['selected'] = $selected;
                    }
                    $text = $this->run($text, $step[$selected] ?? [], $record, $trace, $branch . ($branch ? '.' : '') . $selected);
                } else {
                    $text = match ($op) {
                        'trim' => trim($text),
                        'lower' => mb_strtolower($text),
                        'upper' => mb_strtoupper($text),
                        'prefix' => $value . $text,
                        'suffix' => $text . $value,
                        'constant' => $value,
                        'default' => $text === '' ? $value : $text,
                        'replace' => $this->replace($text, $step['find'], $value),
                        'map' => $this->lookup($text, $value, 'error'),
                        'lookup' => $this->lookup($this->operand($step, $text, $record), $value, $step['missing'] ?? 'error'),
                        'combine' => $this->combine($text, $step, $record),
                        'split' => explode($step['separator'], $text, $step['index'] + 2)[$step['index']]
                            ?? throw new InvalidArgumentException('The selected segment is missing from the supplier value.'),
                        'calculate' => $this->crossCalculate($text, $step, $record),
                        'decimal_comma', 'decimal_point' => $this->decimal($text, $op === 'decimal_comma'),
                        default => $this->calculate($op, $text, $value),
                    };
                }
                if (strlen($text) > Reader::MAX_FIELD_BYTES) {
                    throw new InvalidArgumentException('A transformed value exceeds 16 KiB.');
                }
                if ($index !== null) {
                    $trace[$index]['output'] = $text;
                }
            } catch (InvalidArgumentException $error) {
                if ($index !== null) {
                    $trace[$index]['error'] = $error->getMessage();
                }
                throw $error;
            }
        }
        return $text;
    }

    private function shortText(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 1024 && mb_check_encoding($value, 'UTF-8')
            && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value);
    }

    private function validSource(mixed $source): bool
    {
        return is_string($source) && trim($source) !== '' && strlen($source) <= 256
            && mb_check_encoding($source, 'UTF-8') && !preg_match('/[\x00-\x1f\x7f]/', $source);
    }

    private function optionalSource(array $config): bool
    {
        return !array_key_exists('source', $config) || $this->validSource($config['source']);
    }

    private function validSources(mixed $sources): bool
    {
        return is_array($sources) && array_is_list($sources) && count($sources) >= 1 && count($sources) <= 8
            && count(array_filter($sources, $this->validSource(...))) === count($sources)
            && count(array_unique($sources, SORT_STRING)) === count($sources);
    }

    private function validLookup(mixed $values): bool
    {
        if (!is_array($values) || count($values) > 500) {
            return false;
        }
        foreach ($values as $key => $value) {
            if (!$this->shortText((string)$key) || !is_scalar($value) || !$this->shortText((string)$value)) {
                return false;
            }
        }
        return true;
    }

    private function validCondition(mixed $condition): bool
    {
        if (!is_array($condition) || !$this->optionalSource($condition)) {
            return false;
        }
        $test = $condition['operator'] ?? '';
        $value = $condition['value'] ?? null;
        return in_array($test, self::TESTS, true)
            && (in_array($test, ['blank', 'not_blank'], true) || $this->shortText($value))
            && (!$this->numericTest($test) || $this->isDecimal($value));
    }

    private function numericTest(string $operator): bool
    {
        return in_array($operator, ['greater_than', 'greater_or_equal', 'less_than', 'less_or_equal'], true);
    }

    private function matches(array $condition, string $text, array $record): bool
    {
        $input = $this->operand($condition, $text, $record);
        $value = $condition['value'] ?? '';
        $operator = $condition['operator'];
        if ($this->numericTest($operator) && !$this->isDecimal($input)) {
            throw new InvalidArgumentException('A numeric condition requires a decimal value.');
        }
        return match ($operator) {
            'blank' => $input === '',
            'not_blank' => $input !== '',
            'equals' => $input === $value,
            'not_equals' => $input !== $value,
            'contains' => str_contains($input, $value),
            'starts_with' => str_starts_with($input, $value),
            'greater_than' => (float)$input > (float)$value,
            'greater_or_equal' => (float)$input >= (float)$value,
            'less_than' => (float)$input < (float)$value,
            'less_or_equal' => (float)$input <= (float)$value,
        };
    }

    private function sourceValue(string $source, array $record): string
    {
        $raw = $record[$source] ?? '';
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $raw)) {
            throw new InvalidArgumentException('Remove control characters from referenced source fields.');
        }
        return trim($raw);
    }

    private function operand(array $step, string $text, array $record): string
    {
        return isset($step['source']) ? $this->sourceValue($step['source'], $record) : $text;
    }

    private function lookup(string $key, array $values, string $missing): string
    {
        if (array_key_exists($key, $values)) {
            return (string)$values[$key];
        }
        return match ($missing) {
            'keep' => $key,
            'blank' => '',
            default => throw new InvalidArgumentException('Unmapped supplier value.'),
        };
    }

    private function combine(string $text, array $step, array $record): string
    {
        $parts = ($step['include_current'] ?? true) ? [$text] : [];
        foreach ($step['sources'] as $source) {
            $parts[] = $this->sourceValue($source, $record);
        }
        return implode($step['separator'], array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    private function replace(string $text, string $find, string $replacement): string
    {
        if (strlen($replacement) * substr_count($text, $find) > Reader::MAX_FIELD_BYTES) {
            throw new InvalidArgumentException('Replacement exceeds the field limit.');
        }
        return str_replace($find, $replacement, $text);
    }

    private function decimal(string $text, bool $comma): string
    {
        $text = strtr($text, ["\u{00a0}" => ' ', "\u{202f}" => ' ']);
        $pattern = $comma ? '/^-?(?:\d+|\d{1,3}(?:[. ]\d{3})+)(?:,\d+)?$/D'
            : '/^-?(?:\d+|\d{1,3}(?:[, ]\d{3})+)(?:\.\d+)?$/D';
        if (!preg_match($pattern, $text)) {
            throw new InvalidArgumentException('Check the supplier decimal and grouping separators.');
        }
        return $comma ? strtr($text, ['.' => '', ' ' => '', ',' => '.']) : strtr($text, [',' => '', ' ' => '']);
    }

    private function isDecimal(string $value): bool
    {
        return (bool)preg_match('/^-?\d{1,14}(?:\.\d{1,10})?$/D', $value);
    }

    private function crossCalculate(string $text, array $step, array $record): string
    {
        $operand = $this->sourceValue($step['source'], $record);
        if (!$this->isDecimal($text) || !$this->isDecimal($operand)) {
            throw new InvalidArgumentException('Calculations between fields require two decimal values.');
        }
        $left = (float)$text;
        $right = (float)$operand;
        $result = match ($step['operator']) {
            'add' => $left + $right,
            'subtract' => $left - $right,
            'multiply' => $left * $right,
            'divide' => $right === 0.0 ? throw new InvalidArgumentException('Cannot divide by zero.') : $left / $right,
            'min' => min($left, $right),
            'max' => max($left, $right),
        };
        return $this->number($result);
    }

    private function calculate(string $op, string $text, mixed $value): string
    {
        if (!$this->isDecimal($text)) {
            throw new InvalidArgumentException('A numeric transformation requires a decimal value.');
        }
        $n = (float)$text;
        $v = (float)$value;
        $result = match ($op) {
            'multiply', 'currency' => $n * $v,
            'add' => $n + $v,
            'markup' => $n * (1 + $v / 100),
            'discount' => $n * (1 - $v / 100),
            'margin' => $n / (1 - $v / 100),
            'buffer' => max(0, $n - $v),
            'round' => round($n, (int)$v),
            'floor' => max($n, $v),
            'ceiling' => min($n, $v),
            'ending_99' => ceil($n - 0.99 - 0.0000001) + 0.99,
            default => throw new InvalidArgumentException('Unknown calculation.'),
        };
        return $this->number($result);
    }

    private function number(float $result): string
    {
        return rtrim(rtrim(number_format($result, 8, '.', ''), '0'), '.');
    }
}
