<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;
use XMLReader;

final class OdsReader
{
    private const TABLE = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
    private const OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
    private const TEXT = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';

    /** @return iterable<int,array<int,string>> */
    public function rows(Archive $archive): iterable
    {
        $source = $archive->copy('content.xml');
        try {
            $xml = SafeXml::open(LocalFile::path($source));
            try {
                while (SafeXml::read($xml)) {
                    if ($this->isElement($xml, self::TABLE, 'table')) {
                        yield from $this->table($xml);
                        return;
                    }
                }
                throw new InvalidArgumentException('The ODS workbook has no worksheet.');
            } finally {
                $xml->close();
            }
        } finally {
            fclose($source);
        }
    }

    /** @return iterable<int,array<int,string>> */
    private function table(XMLReader $xml): iterable
    {
        $depth = $xml->depth;
        $empty = $xml->isEmptyElement;
        $row = 0;
        while (!$empty && SafeXml::read($xml, $row + 1)) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) {
                return;
            }
            if (!$this->isElement($xml, self::TABLE, 'table-row')) {
                continue;
            }
            $repeat = $this->repeat($xml, 'number-rows-repeated', $row + 1);
            $cells = $this->row($xml, $row + 1);
            if ($row + $repeat > Reader::MAX_INPUT_RECORDS + 1) {
                throw Records::error('The worksheet exceeds the row limit', $row + 1);
            }
            if ($cells === []) {
                $row += $repeat;
                continue;
            }
            for ($i = 0; $i < $repeat; $i++) {
                yield ++$row => $cells;
            }
        }
    }

    /** @return array<int,string> */
    private function row(XMLReader $xml, int $row): array
    {
        $depth = $xml->depth;
        $empty = $xml->isEmptyElement;
        $cells = [];
        $column = 0;
        while (!$empty && SafeXml::read($xml, $row)) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) {
                break;
            }
            if ($xml->depth !== $depth + 1 || $xml->nodeType !== XMLReader::ELEMENT || $xml->namespaceURI !== self::TABLE) {
                continue;
            }
            if (!in_array($xml->localName, ['table-cell', 'covered-table-cell'], true)) {
                continue;
            }
            $repeat = $this->repeat($xml, 'number-columns-repeated', $row);
            $value = $xml->localName === 'covered-table-cell' ? '' : $this->cell($xml, $row);
            if ($value !== '') {
                if ($column + $repeat > Reader::MAX_FIELDS) {
                    throw Records::error('Too many workbook columns', $row);
                }
                for ($i = 0; $i < $repeat; $i++) {
                    $cells[$column + $i] = $value;
                }
            }
            $column += $repeat;
        }
        return $cells;
    }

    private function cell(XMLReader $xml, int $row): string
    {
        $kind = $xml->getAttributeNs('value-type', self::OFFICE) ?? 'string';
        $attribute = match ($kind) {
            'string' => 'string-value',
            'date' => 'date-value',
            'time' => 'time-value',
            'boolean' => 'boolean-value',
            default => 'value',
        };
        $value = $xml->getAttributeNs($attribute, self::OFFICE);
        $formula = $xml->getAttributeNs('formula', self::TABLE) !== null;
        $depth = $xml->depth;
        $empty = $xml->isEmptyElement;
        $text = '';
        $paragraph = false;
        $hasParagraph = false;
        while (!$empty && SafeXml::read($xml, $row)) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) {
                break;
            }
            if ($xml->namespaceURI === self::TEXT && $xml->localName === 'p') {
                if ($xml->nodeType === XMLReader::ELEMENT) {
                    $text .= $hasParagraph ? "\n" : '';
                    $hasParagraph = true;
                    $paragraph = !$xml->isEmptyElement;
                } elseif ($xml->nodeType === XMLReader::END_ELEMENT) {
                    $paragraph = false;
                }
            } elseif ($paragraph) {
                if (in_array($xml->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                    $text .= $xml->value;
                } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->namespaceURI === self::TEXT) {
                    $text .= match ($xml->localName) {
                        's' => str_repeat(' ', min($this->repeat($xml, 'c', $row, self::TEXT), Reader::MAX_FIELD_BYTES + 1)),
                        'tab' => "\t",
                        'line-break' => "\n",
                        default => '',
                    };
                }
            }
            if (strlen($text) > Reader::MAX_FIELD_BYTES) {
                throw Records::error('Workbook field exceeds the size limit', $row);
            }
        }
        if ($kind === 'error' || ($formula && $value === null && !$hasParagraph)) {
            throw Records::error('Workbook formula has an error or lacks a cached value', $row);
        }
        return Records::value($value ?? $text, $row);
    }

    private function repeat(XMLReader $xml, string $name, int $row, string $namespace = self::TABLE): int
    {
        $value = $xml->getAttributeNs($name, $namespace) ?? '1';
        if (!preg_match('/^[1-9][0-9]{0,6}$/D', $value) || (int) $value > Reader::MAX_INPUT_RECORDS) {
            throw Records::error('Invalid workbook repetition count', $row);
        }
        return (int) $value;
    }

    private function isElement(XMLReader $xml, string $namespace, string $name): bool
    {
        return $xml->nodeType === XMLReader::ELEMENT && $xml->namespaceURI === $namespace && $xml->localName === $name;
    }
}
