<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange;

use DOMElement;
use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\Records;
use KramKit\ProductImport\Model\Feed\SafeXml;
use XMLReader;

final class XmlProjection
{
    public function rows(string $path, array $options): iterable
    {
        if (array_diff(array_keys($options), ['record_path', 'fields'])
            || !is_string($options['record_path'] ?? null) || $options['record_path'] === '') {
            throw new InvalidArgumentException('Configure a dotted XML record path and field selectors.');
        }
        $fields = $this->fields($options['fields'] ?? []);
        $segments = Records::path($options['record_path']);
        $depth = count($segments) - 1;
        $pathNames = [];
        $position = 0;
        $xml = SafeXml::open($path);
        try {
            while (SafeXml::read($xml, $position + 1)) {
                if ($xml->nodeType !== XMLReader::ELEMENT || $xml->depth > $depth) {
                    continue;
                }
                $pathNames = array_slice($pathNames, 0, $xml->depth);
                $pathNames[] = $xml->name;
                if ($pathNames !== $segments) {
                    continue;
                }
                ++$position;
                $root = $xml->expand();
                if (!$root instanceof DOMElement) {
                    throw Records::error('Could not read XML record', $position);
                }
                $row = [];
                foreach ($fields as $target => [$children, $attribute, $join]) {
                    $values = $this->select($root, $children, $attribute, $position);
                    if (count($values) > 1 && $join === null) {
                        throw Records::error('An XML selector matched several values. Configure a join separator', $position);
                    }
                    if ($values) {
                        Records::add($row, $target, implode($join ?? '', $values), $position);
                    }
                }
                yield $row;
            }
        } finally {
            $xml->close();
        }
    }

    private function fields(mixed $config): array
    {
        if (!is_array($config) || !isset($config['sku']) || count($config) > 64) {
            throw new InvalidArgumentException('Configure up to 64 XML field selectors including SKU.');
        }
        $result = [];
        foreach ($config as $target => $rule) {
            $rule = is_string($rule) ? ['path' => $rule] : $rule;
            if (!is_array($rule) || array_diff(array_keys($rule), ['path', 'join'])
                || !is_string($rule['path'] ?? null) || strlen($rule['path']) > 256
                || (isset($rule['join']) && !in_array($rule['join'], [',', '|', ' '], true))
                || !is_string($target) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $target)) {
                throw new InvalidArgumentException('Use a valid Magento field code, an XML path and an optional join separator.');
            }
            $names = explode('.', $rule['path']);
            $last = end($names);
            $attribute = null;
            if (str_starts_with($last, '@') || $last === '#text') {
                array_pop($names);
                if ($last !== '#text') {
                    $attribute = substr($last, 1);
                    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_:-]*$/D', $attribute)) {
                        throw new InvalidArgumentException('Use a valid XML attribute selector.');
                    }
                }
            }
            if (count($names) > 16) {
                throw new InvalidArgumentException('An XML field path supports up to 16 child elements.');
            }
            $children = [];
            foreach ($names as $name) {
                if (!preg_match('/^([A-Za-z_][A-Za-z0-9_:-]*)(?:\[@([A-Za-z_][A-Za-z0-9_:-]*)=([A-Za-z0-9_:-]{1,128})\])?$/D', $name, $match)) {
                    throw new InvalidArgumentException('Use named XML children and optional exact attribute predicates.');
                }
                $children[] = [$match[1], $match[2] ?? null, $match[3] ?? null];
            }
            $result[$target] = [$children, $attribute, $rule['join'] ?? null];
        }
        return $result;
    }

    private function select(DOMElement $root, array $children, ?string $attribute, int $position): array
    {
        $matches = [$root];
        foreach ($children as [$name, $filter, $wanted]) {
            $next = [];
            foreach ($matches as $element) {
                foreach ($element->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->nodeName === $name
                        && ($filter === null || $child->getAttribute($filter) === $wanted)) {
                        $next[] = $child;
                        if (count($next) > 256) {
                            throw Records::error('An XML selector matched too many elements', $position);
                        }
                    }
                }
            }
            $matches = $next;
        }
        $values = [];
        foreach ($matches as $element) {
            if ($attribute !== null) {
                if ($element->hasAttribute($attribute)) {
                    $values[] = Records::value($element->getAttribute($attribute), $position);
                }
                continue;
            }
            foreach ($element->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    throw Records::error('Select a leaf XML element or an attribute', $position);
                }
            }
            $values[] = Records::value(trim($element->textContent), $position);
        }
        return $values;
    }
}
