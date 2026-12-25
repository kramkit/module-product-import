<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;
use XMLReader as Cursor;

final class XmlReader
{
    /** @return iterable<int,array<string,string>> */
    public function stream(string $path, string $recordPath, int $limit, bool $legacy = false): iterable
    {
        $segments = Records::path($recordPath === '' ? 'products.product' : $recordPath);
        $recordDepth = count($segments) - 1;
        $record = 0;
        $foundParent = false;
        $names = [];
        $xml = SafeXml::open($path);
        try {
            while (SafeXml::read($xml, $record + 1)) {
                if ($xml->nodeType !== Cursor::ELEMENT) {
                    if ($legacy && $this->unexpectedText($xml)) {
                        throw Records::error('Unexpected XML content', $record + 1);
                    }
                    continue;
                }
                $names = array_slice($names, 0, $xml->depth);
                $names[] = $xml->name;
                if ($legacy && ($xml->hasAttributes || $xml->namespaceURI !== '')) {
                    throw Records::error('Unexpected XML attributes or namespace', $record + 1);
                }
                if ($xml->depth === $recordDepth - 1 && $names === array_slice($segments, 0, -1)) {
                    $foundParent = true;
                }
                if ($names === $segments) {
                    if (++$record > $limit) {
                        throw Records::error('The feed exceeds the record limit', $record);
                    }
                    $fields = [];
                    $this->element($xml, $fields, '', $record, $legacy, true);
                    if ($fields === []) {
                        throw Records::error('An XML record must contain fields', $record);
                    }
                    yield $record => $fields;
                } elseif ($legacy && $xml->depth !== 0) {
                    throw Records::error('Expected a product element', $record + 1);
                }
            }
            if ($record === 0 && !$foundParent) {
                throw new InvalidArgumentException('The XML record path was not found.');
            }
        } finally {
            $xml->close();
        }
    }

    /** @param array<string,string> $fields */
    private function element(Cursor $xml, array &$fields, string $prefix, int $record, bool $legacy, bool $root = false): void
    {
        $depth = $xml->depth;
        $name = $root ? '' : $prefix . $xml->name;
        $prefix = $root ? '' : $name . '.';
        $empty = $xml->isEmptyElement;
        if ($xml->hasAttributes) {
            if ($legacy) {
                throw Records::error('Unexpected XML field attributes', $record);
            }
            while ($xml->moveToNextAttribute()) {
                if ($xml->namespaceURI !== 'http://www.w3.org/2000/xmlns/') {
                    Records::add($fields, $prefix . '@' . $xml->name, $xml->value, $record);
                }
            }
            $xml->moveToElement();
        }

        $text = '';
        $nested = false;
        while (!$empty && SafeXml::read($xml, $record)) {
            if ($xml->nodeType === Cursor::END_ELEMENT && $xml->depth === $depth) {
                break;
            }
            if ($xml->nodeType === Cursor::ELEMENT) {
                if ($legacy && !$root) {
                    throw Records::error('Nested XML fields are not supported', $record);
                }
                $nested = true;
                $this->element($xml, $fields, $prefix, $record, $legacy);
            } elseif (in_array($xml->nodeType, [Cursor::TEXT, Cursor::CDATA, Cursor::WHITESPACE, Cursor::SIGNIFICANT_WHITESPACE], true)) {
                $text .= $xml->value;
                if (strlen($text) > Reader::MAX_FIELD_BYTES) {
                    throw Records::error('XML field exceeds the size limit', $record);
                }
            } elseif ($legacy && (!$root || $xml->nodeType !== Cursor::COMMENT)) {
                throw Records::error('Unexpected XML content', $record);
            }
        }
        if ($root || $nested) {
            if (trim($text) !== '') {
                throw Records::error('Unexpected XML text in a record container', $record);
            }
        } else {
            Records::add($fields, $name, $text, $record);
        }
    }

    private function unexpectedText(Cursor $xml): bool
    {
        return in_array($xml->nodeType, [Cursor::TEXT, Cursor::CDATA, Cursor::PI], true) && trim($xml->value) !== '';
    }
}
