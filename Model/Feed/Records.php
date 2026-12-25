<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;

final class Records
{
    public static function error(string $message, int $record): InvalidArgumentException
    {
        return new InvalidArgumentException($message . ' at record ' . $record . '.');
    }

    public static function name(string $name, int $record): void
    {
        if (
            trim($name) === '' || strlen($name) > 256 || is_int(array_key_first([$name => true]))
            || preg_match('/[\x00-\x1f\x7f]/', $name)
        ) {
            throw self::error('Invalid field name', $record);
        }
    }

    public static function value(string $value, int $record): string
    {
        if (strlen($value) > Reader::MAX_FIELD_BYTES) {
            throw self::error('Field exceeds the 16 KiB limit', $record);
        }
        if (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) {
            throw self::error('Field does not contain valid UTF-8 text', $record);
        }
        return $value;
    }

    /** @param list<string> $names */
    public static function header(array $names, int $record): void
    {
        if (count($names) > Reader::MAX_FIELDS) {
            throw self::error('Too many fields', $record);
        }
        foreach ($names as $name) {
            self::name($name, $record);
            self::value($name, $record);
        }
        if (count(array_unique($names, SORT_STRING)) !== count($names)) {
            throw self::error('Duplicate field name', $record);
        }
    }

    /** @param array<string,string> $fields */
    public static function add(array &$fields, string $name, string $value, int $record): void
    {
        self::name($name, $record);
        if (array_key_exists($name, $fields)) {
            throw self::error('Duplicate field name', $record);
        }
        if (count($fields) >= Reader::MAX_FIELDS) {
            throw self::error('Too many fields', $record);
        }
        $fields[$name] = self::value($value, $record);
    }

    /** @return list<string> */
    public static function path(string $path): array
    {
        if ($path === '') {
            return [];
        }
        if (strlen($path) > 256 || !preg_match('/^[a-zA-Z0-9_:-]+(?:\.[a-zA-Z0-9_:-]+)*$/D', $path)) {
            throw new InvalidArgumentException('Use a dotted record path with field names separated by periods.');
        }
        $segments = explode('.', $path);
        if (count($segments) > 32) {
            throw new InvalidArgumentException('The record path exceeds the nesting limit.');
        }
        return $segments;
    }
}
