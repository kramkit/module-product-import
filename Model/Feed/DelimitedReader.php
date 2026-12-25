<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use Generator;
use InvalidArgumentException;

final class DelimitedReader
{
    public const DELIMITERS = ['comma' => ',', 'semicolon' => ';', 'tab' => "\t", 'pipe' => '|'];

    /** @return iterable<int,array<string,string>> */
    public function stream(TextInput $input, string $delimiter, int $limit): iterable
    {
        if ($delimiter === 'auto') {
            $delimiter = $this->detect($input);
        }
        $separator = self::DELIMITERS[$delimiter] ?? $delimiter;
        if (!in_array($separator, self::DELIMITERS, true)) {
            throw new InvalidArgumentException('Choose a supported CSV delimiter.');
        }
        $header = null;
        $records = 0;
        foreach ($this->rows($input, $separator) as $number => $fields) {
            if ($header === null) {
                Records::header($fields, $number);
                $header = $fields;
                continue;
            }
            if (count($fields) !== count($header)) {
                throw Records::error('CSV field count does not match the header', $number);
            }
            if (++$records > $limit) {
                throw Records::error('The feed exceeds the record limit', $number);
            }
            yield $records => array_combine($header, $fields);
        }
        if ($header === null) {
            throw new InvalidArgumentException('The CSV feed must contain a header.');
        }
    }

    private function detect(TextInput $input): string
    {
        $best = 'comma';
        $bestWidth = 0;
        $bestConsistent = false;
        foreach (self::DELIMITERS as $name => $separator) {
            $width = 0;
            $rows = 0;
            $consistent = true;
            try {
                foreach ($this->rows($input, $separator) as $number => $fields) {
                    if ($rows === 0) {
                        Records::header($fields, $number);
                        $width = count($fields);
                    } elseif (count($fields) !== $width) {
                        $consistent = false;
                        break;
                    }
                    if (++$rows >= 6) {
                        break;
                    }
                }
            } catch (InvalidArgumentException) {
                $consistent = false;
            }

            // A one-column interpretation does not outweigh a multicolumn header.
            $consistent = $consistent && $width > 1;
            if (($consistent && !$bestConsistent) || ($consistent === $bestConsistent && $width > $bestWidth)) {
                $best = $name;
                $bestWidth = $width;
                $bestConsistent = $consistent;
            }
        }
        return $best;
    }

    /** @return iterable<int,list<string>> */
    private function rows(TextInput $input, string $separator): iterable
    {
        $record = 1;
        $fields = [];
        $field = '';
        $state = 'start';
        $skipLf = false;
        $special = $separator . "\"\r\n";

        foreach ($input->chunks() as $chunk) {
            $length = strlen($chunk);
            $plainChunk = !str_contains($chunk, '"');
            $position = 0;
            if ($plainChunk && $state === 'start' && $fields === []) {
                [$position, $record, $skipLf] = yield from $this->plainRows($chunk, $separator, $position, $record, $skipLf);
            }
            for (; $position < $length;) {
                $char = $chunk[$position];
                if ($skipLf) {
                    $skipLf = false;
                    if ($char === "\n") {
                        $position++;
                        continue;
                    }
                }
                if ($state === 'quoted' && $char !== '"') {
                    $run = strcspn($chunk, '"', $position);
                    $field .= substr($chunk, $position, $run);
                    $position += $run;
                } elseif ($char === '"') {
                    $position++;
                    switch ($state) {
                        case 'start':
                        case 'closed':
                            if ($state === 'closed') {
                                $field .= '"';
                            }
                            $state = 'quoted';
                            break;
                        case 'quoted':
                            $state = 'closed';
                            break;
                        default:
                            throw Records::error('Unexpected CSV quote', $record);
                    }
                } elseif ($char === $separator) {
                    $position++;
                    $fields[] = Records::value($field, $record);
                    if (count($fields) >= Reader::MAX_FIELDS) {
                        throw Records::error('Too many CSV fields', $record);
                    }
                    $field = '';
                    $state = 'start';
                } elseif ($char === "\r" || $char === "\n") {
                    $position++;
                    if ($state !== 'start' || $fields !== []) {
                        $fields[] = Records::value($field, $record);
                        yield $record => $fields;
                    }
                    $skipLf = $char === "\r";
                    $record++;
                    $fields = [];
                    $field = '';
                    $state = 'start';
                    if ($plainChunk) {
                        [$position, $record, $skipLf] = yield from $this->plainRows(
                            $chunk,
                            $separator,
                            $position,
                            $record,
                            $skipLf
                        );
                    }
                } else {
                    if ($state === 'closed') {
                        throw Records::error('Unexpected text after a CSV quote', $record);
                    }
                    $run = strcspn($chunk, $special, $position);
                    $field .= substr($chunk, $position, $run);
                    $position += $run;
                    $state = 'plain';
                }
                if (strlen($field) > Reader::MAX_FIELD_BYTES) {
                    throw Records::error('CSV field exceeds the size limit', $record);
                }
            }
        }
        if ($state === 'quoted') {
            throw Records::error('Unclosed CSV quote', $record);
        }
        if ($state !== 'start' || $fields !== []) {
            $fields[] = Records::value($field, $record);
            yield $record => $fields;
        }
    }

    /** @return Generator<int,list<string>,mixed,array{int,int,bool}> */
    private function plainRows(string $chunk, string $separator, int $position, int $record, bool $skipLf): Generator
    {
        $length = strlen($chunk);
        if ($skipLf && $position < $length) {
            $position += (int) ($chunk[$position] === "\n");
            $skipLf = false;
        }
        // Leave partial rows and rows that need field-level validation for the state machine.
        while ($position < $length && preg_match('/\G([^\r\n]*+)(\r\n|\r|\n)/', $chunk, $line, 0, $position) === 1) {
            if (
                strlen($line[1]) > Reader::MAX_FIELD_BYTES
                || str_contains($line[1], "\0") || !mb_check_encoding($line[1], 'UTF-8')
            ) {
                break;
            }
            if ($line[1] !== '') {
                $fields = explode($separator, $line[1], Reader::MAX_FIELDS + 1);
                if (count($fields) > Reader::MAX_FIELDS) {
                    break;
                }
                yield $record => $fields;
            }
            $record++;
            $position += strlen($line[0]);
            $skipLf = $line[2] === "\r" && $position === $length;
        }
        return [$position, $record, $skipLf];
    }
}
