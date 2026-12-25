<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Automation;

use InvalidArgumentException;

final class Expression
{
    private const MONTHS = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
        'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];
    private const DAYS = ['SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6];

    private array $fields = [];
    private string $expression;
    private bool $eitherDay;

    public function __construct(string $expression)
    {
        $parts = preg_split('/[ \t]+/', trim($expression));
        if (strlen($expression) > 128 || count($parts) !== 5) {
            throw new InvalidArgumentException('Enter a five-field UTC cron expression.');
        }
        $this->expression = strtoupper(implode(' ', $parts));
        $this->eitherDay = !str_starts_with($parts[2], '*') && !str_starts_with($parts[4], '*');
        foreach ([[0,59,[]], [0,23,[]], [1,31,[]], [1,12,self::MONTHS], [0,7,self::DAYS]] as $i => [$min,$max,$names]) {
            $this->fields[$i] = $this->parse($parts[$i], $min, $max, $names);
        }
        if (isset($this->fields[4][7])) {
            $this->fields[4][0] = true;
            unset($this->fields[4][7]);
        }
    }

    public function normalized(): string
    {
        return $this->expression;
    }

    public function next(int $after): int
    {
        $first = intdiv($after, 60) * 60 + 60;
        $day = intdiv($first, 86400) * 86400;
        $limit = $day + 8 * 366 * 86400;
        for (; $day <= $limit; $day += 86400) {
            if (!isset($this->fields[3][(int)gmdate('n', $day)])) {
                continue;
            }
            $monthDay = isset($this->fields[2][(int)gmdate('j', $day)]);
            $weekDay = isset($this->fields[4][(int)gmdate('w', $day)]);
            if ($this->eitherDay ? (!$monthDay && !$weekDay) : (!$monthDay || !$weekDay)) {
                continue;
            }
            foreach ($this->fields[1] as $hour => $_hour) {
                foreach ($this->fields[0] as $minute => $_minute) {
                    $candidate = $day + ($hour * 60 + $minute) * 60;
                    if ($candidate >= $first) {
                        return $candidate;
                    }
                }
            }
        }
        throw new InvalidArgumentException('The cron expression has no occurrence in the next eight years.');
    }

    private function parse(string $field, int $min, int $max, array $names): array
    {
        $values = [];
        foreach (explode(',', strtoupper($field)) as $part) {
            if (!preg_match('/^(\*|[0-9]{1,2}|[A-Z]{3})(?:-([0-9]{1,2}|[A-Z]{3}))?(?:\/([0-9]{1,2}))?$/D', $part, $m)) {
                throw new InvalidArgumentException('Use valid cron numbers, names, lists, ranges and steps.');
            }
            $last = $m[2] ?? '';
            $step = (int)($m[3] ?? 1);
            $start = $m[1] === '*' ? $min : $this->value($m[1], $names);
            $end = $last !== '' ? $this->value($last, $names) : ($m[1] === '*' || isset($m[3]) ? $max : $start);
            if (($m[1] === '*' && $last !== '') || $start < $min || $end > $max || $start > $end || $step < 1) {
                throw new InvalidArgumentException('Use values and steps within each cron field’s range.');
            }
            for ($value = $start; $value <= $end; $value += $step) {
                $values[$value] = true;
            }
        }
        ksort($values, SORT_NUMERIC);
        return $values;
    }

    private function value(string $token, array $names): int
    {
        if (ctype_digit($token)) {
            return (int)$token;
        }
        if (!isset($names[$token])) {
            throw new InvalidArgumentException('Use an English month or weekday abbreviation in its cron field.');
        }
        return $names[$token];
    }
}
