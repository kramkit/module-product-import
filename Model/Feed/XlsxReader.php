<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;
use XMLReader;

final class XlsxReader
{
    /** @return iterable<int,array<int,string>> */
    public function rows(Archive $archive): iterable
    {
        $sheet = $archive->copy($this->sheet($archive));
        try {
            $strings = new SharedStrings($archive);
            try {
                $xml = SafeXml::open(LocalFile::path($sheet));
                try {
                    $row = 0;
                    while (SafeXml::read($xml, $row + 1)) {
                        if ($xml->nodeType !== XMLReader::ELEMENT || $xml->localName !== 'row') {
                            continue;
                        }
                        $number = $xml->getAttribute('r');
                        if ($number !== null && (!preg_match('/^[1-9][0-9]{0,6}$/D', $number) || (int) $number <= $row)) {
                            throw Records::error('Invalid or out-of-order workbook row number', $row + 1);
                        }
                        $row = $number === null ? $row + 1 : (int) $number;
                        yield $row => $this->row($xml, $strings, $row);
                    }
                } finally {
                    $xml->close();
                }
            } finally {
                $strings->close();
            }
        } finally {
            fclose($sheet);
        }
    }

    private function sheet(Archive $archive): string
    {
        $id = $this->findAttribute($archive, 'xl/workbook.xml', 'sheet', 'r:id');
        $target = $this->findAttribute($archive, 'xl/_rels/workbook.xml.rels', 'Relationship', 'Target', $id);
        $path = str_starts_with($target, '/') ? substr($target, 1) : 'xl/' . $target;
        if (!Archive::validPath($path) || !str_starts_with($path, 'xl/') || !str_ends_with($path, '.xml')) {
            throw new InvalidArgumentException('Invalid workbook worksheet path.');
        }
        return $path;
    }

    private function findAttribute(Archive $archive, string $file, string $element, string $attribute, ?string $id = null): string
    {
        $source = $archive->copy($file);
        try {
            $xml = SafeXml::open(LocalFile::path($source));
            try {
                while (SafeXml::read($xml)) {
                    if (
                        $xml->nodeType === XMLReader::ELEMENT && $xml->localName === $element
                        && ($id === null || $xml->getAttribute('Id') === $id)
                    ) {
                        $value = $attribute === 'r:id'
                            ? ($xml->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships')
                                ?? $xml->getAttributeNs('id', 'http://purl.oclc.org/ooxml/officeDocument/relationships'))
                            : $xml->getAttribute($attribute);
                        if (
                            $value === null || $value === ''
                            || $xml->getAttribute('TargetMode') === 'External'
                            || ($id !== null && !str_ends_with((string) $xml->getAttribute('Type'), '/worksheet'))
                        ) {
                            break;
                        }
                        return $value;
                    }
                }
            } finally {
                $xml->close();
            }
        } finally {
            fclose($source);
        }
        throw new InvalidArgumentException('The first workbook sheet is missing or is not a local worksheet.');
    }

    /** @return array<int,string> */
    private function row(XMLReader $xml, SharedStrings $strings, int $row): array
    {
        $cells = [];
        $column = -1;
        $depth = $xml->depth;
        $empty = $xml->isEmptyElement;
        while (!$empty && SafeXml::read($xml, $row)) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) {
                break;
            }
            if ($xml->nodeType !== XMLReader::ELEMENT || $xml->localName !== 'c' || $xml->depth !== $depth + 1) {
                continue;
            }
            $next = $this->column($xml->getAttribute('r'), $column, $row);
            $value = $this->cell($xml, $strings, $row);
            if ($value !== '') {
                if ($next >= Reader::MAX_FIELDS) {
                    throw Records::error('Too many workbook columns', $row);
                }
                $cells[$next] = $value;
            }
            $column = $next;
        }
        return $cells;
    }

    private function column(?string $reference, int $previous, int $row): int
    {
        if ($reference === null) {
            return $previous + 1;
        }
        if (!preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,6})$/D', $reference, $match) || (int) $match[2] !== $row) {
            throw Records::error('Invalid workbook cell reference', $row);
        }
        $number = 0;
        foreach (str_split($match[1]) as $letter) {
            $number = $number * 26 + ord($letter) - 64;
        }
        if ($number - 1 <= $previous) {
            throw Records::error('Duplicate or out-of-order workbook cell', $row);
        }
        return $number - 1;
    }

    private function cell(XMLReader $xml, SharedStrings $strings, int $row): string
    {
        $type = $xml->getAttribute('t') ?? 'n';
        $formula = false;
        $value = null;
        $depth = $xml->depth;
        $empty = $xml->isEmptyElement;
        while (!$empty && SafeXml::read($xml, $row)) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) {
                break;
            }
            if ($xml->nodeType !== XMLReader::ELEMENT || $xml->depth !== $depth + 1) {
                continue;
            }
            if ($xml->localName === 'f') {
                $formula = true;
            } elseif ($xml->localName === 'v' || $xml->localName === 'is') {
                $value = self::stringItem($xml, $row);
            }
        }
        if ($type === 'e' || ($formula && ($value === null || $value === ''))) {
            throw Records::error('Workbook formula has an error or lacks a cached value', $row);
        }
        if ($value === null) {
            return '';
        }

        return match ($type) {
            's' => $strings->get($value, $row),
            'b' => match ($value) {
                '1' => 'true',
                '0' => 'false',
                default => throw Records::error('Invalid workbook Boolean', $row),
            },
            'n', 'str', 'inlineStr', 'd' => $value,
            default => throw Records::error('Unsupported worksheet cell type', $row),
        };
    }

    public static function stringItem(XMLReader $xml, int $row): string
    {
        $text = '';
        $depth = $xml->depth;
        $plain = $xml->localName === 'v';
        $inText = $plain;
        $phonetic = false;
        $empty = $xml->isEmptyElement;
        while (!$empty && SafeXml::read($xml, $row)) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) {
                break;
            }
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'rPh') {
                $phonetic = !$xml->isEmptyElement;
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'rPh') {
                $phonetic = false;
            } elseif ($xml->localName === 't' && $xml->nodeType === XMLReader::ELEMENT) {
                $inText = !$xml->isEmptyElement;
            } elseif ($xml->localName === 't' && $xml->nodeType === XMLReader::END_ELEMENT) {
                $inText = false;
            } elseif (
                $inText && !$phonetic
                && in_array($xml->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)
            ) {
                $text .= $xml->value;
                if (strlen($text) > Reader::MAX_FIELD_BYTES) {
                    throw Records::error('Workbook field exceeds the size limit', $row);
                }
            }
        }
        // Office Open XML encodes control characters and literal escape sequences this way.
        $text = preg_replace_callback(
            '/_x([dD][89a-bA-B][0-9a-fA-F]{2})__x([dD][c-fC-F][0-9a-fA-F]{2})_|_x([0-9a-fA-F]{4})_/',
            static function (array $match) use ($row): string {
                $code = isset($match[3]) ? pack('n', hexdec($match[3])) : pack('nn', hexdec($match[1]), hexdec($match[2]));
                if (!mb_check_encoding($code, 'UTF-16BE')) {
                    throw Records::error('Invalid workbook character escape', $row);
                }
                return mb_convert_encoding($code, 'UTF-8', 'UTF-16BE');
            },
            $text
        );
        return Records::value($text, $row);
    }
}
