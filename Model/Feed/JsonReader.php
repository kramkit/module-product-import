<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;
use JsonException;

/** Reads one JSON record at a time and preserves scalar number spelling. */
class JsonReader
{
    /** @var resource */
    private $input;
    private string $chunk = '';
    private int $position = 0;
    private int $record = 0;

    /** @return list<array<string,string>> */
    public function read(string $contents): array
    {
        return (new Reader())->read($contents, 'json');
    }

    /** @param resource $input @return iterable<int,array<string,string>> */
    public function stream($input, string $path, int $limit, bool $legacy = false): iterable
    {
        $this->input = $input;
        $this->chunk = '';
        $this->position = 0;
        $this->record = 0;
        rewind($input);
        if (fread($input, 3) !== "\xEF\xBB\xBF") {
            rewind($input);
        }
        yield from $this->branch(Records::path($path), 0, $limit, $legacy);
        if ($this->next() !== '') {
            throw $this->error();
        }
    }

    /** @param list<string> $path @return iterable<int,array<string,string>> */
    private function branch(array $path, int $depth, int $limit, bool $legacy): iterable
    {
        if ($depth === count($path)) {
            $this->expect('[');
            if (!$this->consume(']')) {
                do {
                    if (++$this->record > $limit) {
                        throw $this->error('The feed exceeds the record limit');
                    }
                    $fields = [];
                    $this->fields($fields, '', $depth + 1, $legacy);
                    if ($fields === []) {
                        throw $this->error('A JSON record must contain fields');
                    }
                    yield $this->record => $fields;
                } while ($this->consume(','));
                $this->expect(']');
            }
            return;
        }

        $this->expect('{');
        $found = false;
        $seen = [];
        if (!$this->consume('}')) {
            do {
                $name = $this->property($seen);
                if ($name === $path[$depth]) {
                    $found = true;
                    yield from $this->branch($path, $depth + 1, $limit, $legacy);
                } else {
                    $this->skip($depth + 1);
                }
            } while ($this->consume(','));
            $this->expect('}');
        }
        if (!$found) {
            throw new InvalidArgumentException('The JSON record path was not found.');
        }
    }

    /** @param array<string,string> $fields */
    private function fields(array &$fields, string $prefix, int $depth, bool $legacy): void
    {
        $this->depth($depth);
        $this->expect('{');
        $seen = [];
        if ($this->consume('}')) {
            return;
        }
        do {
            $name = $this->property($seen);
            Records::name($name, $this->record);
            $name = $prefix . $name;
            if ($this->next() === '{' && !$legacy) {
                $this->fields($fields, $name . '.', $depth + 1, false);
            } elseif ($this->next() === '[' && !$legacy) {
                $this->collection($fields, $name, $depth + 1);
            } else {
                Records::add($fields, $name, $this->scalar(), $this->record);
            }
        } while ($this->consume(','));
        $this->expect('}');
    }

    /** Expose array positions explicitly. Never silently select just the first offer. */
    private function collection(array &$fields, string $prefix, int $depth): void
    {
        $this->depth($depth);
        $this->expect('[');
        $index = 0;
        if ($this->consume(']')) {
            Records::add($fields, $prefix, '', $this->record);
            return;
        }
        do {
            $name = $prefix . '.' . $index++;
            if ($index > Reader::MAX_FIELDS) {
                throw $this->error('Array exceeds the field limit');
            }
            match ($this->next()) {
                '{' => $this->fields($fields, $name . '.', $depth + 1, false),
                '[' => $this->collection($fields, $name, $depth + 1),
                default => Records::add($fields, $name, $this->scalar(), $this->record),
            };
        } while ($this->consume(','));
        $this->expect(']');
    }

    private function skip(int $depth): void
    {
        $this->depth($depth);
        $start = $this->next();
        if ($start !== '[' && $start !== '{') {
            $this->scalar();
            return;
        }

        $object = $start === '{';
        $end = $object ? '}' : ']';
        $this->position++;
        $seen = [];
        if (!$this->consume($end)) {
            do {
                if ($object) {
                    $this->property($seen);
                }
                $this->skip($depth + 1);
            } while ($this->consume(','));
            $this->expect($end);
        }
    }

    /** @param array<string,true> $seen */
    private function property(array &$seen): string
    {
        $name = $this->string();
        if (strlen($name) > 256 || isset($seen[$name]) || count($seen) >= 1024) {
            throw $this->error('Invalid, duplicate or excessive JSON property');
        }
        $seen[$name] = true;
        $this->expect(':');
        return $name;
    }

    private function scalar(): string
    {
        if ($this->next() === '"') {
            return Records::value($this->string(), max(1, $this->record));
        }
        $token = '';
        while (($char = $this->peek()) !== '' && !str_contains(",]} \t\r\n", $char)) {
            $token .= $char;
            $this->position++;
            if (strlen($token) > Reader::MAX_FIELD_BYTES) {
                throw $this->error('JSON field exceeds the size limit');
            }
        }
        if (!preg_match('/^(?:true|false|null|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)$/D', $token)) {
            throw $this->error('Expected a scalar JSON value');
        }
        return $token === 'null' ? '' : $token;
    }

    private function string(): string
    {
        $this->expect('"');
        $token = '"';
        while (($char = $this->peek()) !== '') {
            $this->position++;
            $token .= $char;
            if (strlen($token) > 6 * Reader::MAX_FIELD_BYTES + 2) {
                throw $this->error('JSON string exceeds the size limit');
            }
            if ($char === '\\') {
                $token .= $this->peek();
                $this->position++;
            } elseif ($char === '"') {
                try {
                    return json_decode($token, true, 2, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw $this->error('Invalid JSON string');
                }
            }
        }
        throw $this->error('Unclosed JSON string');
    }

    private function depth(int $depth): void
    {
        if ($depth > 32) {
            throw $this->error('JSON exceeds the nesting limit');
        }
    }

    private function next(): string
    {
        while (($char = $this->peek()) !== '' && str_contains(" \t\r\n", $char)) {
            $this->position++;
        }
        return $char;
    }

    private function peek(): string
    {
        if ($this->position >= strlen($this->chunk)) {
            $chunk = fread($this->input, TextInput::CHUNK_BYTES);
            if ($chunk === false) {
                throw $this->error('Could not read the JSON feed');
            }
            $this->chunk = $chunk;
            $this->position = 0;
        }
        return $this->chunk[$this->position] ?? '';
    }

    private function consume(string $token): bool
    {
        if ($this->next() !== $token) {
            return false;
        }
        $this->position++;
        return true;
    }

    private function expect(string $token): void
    {
        if (!$this->consume($token)) {
            throw $this->error();
        }
    }

    private function error(string $message = 'Invalid JSON feed'): InvalidArgumentException
    {
        return Records::error($message, max(1, $this->record));
    }
}
