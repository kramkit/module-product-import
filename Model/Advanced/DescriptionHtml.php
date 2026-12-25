<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use DOMDocument;
use DOMElement;
use DOMNode;
use InvalidArgumentException;

final class DescriptionHtml
{
    private const ELEMENTS = ['p', 'br', 'hr', 'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup', 'blockquote',
        'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'h5', 'h6', 'span', 'div', 'a', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td'];
    private const DISCARD = ['script', 'style', 'template', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'textarea', 'noscript'];

    public static function sanitize(string $value, string $field): string
    {
        if (strlen($value) > 65535 || !mb_check_encoding($value, 'UTF-8')
            || str_contains(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), '{{')
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
        ) {
            throw new InvalidArgumentException('Supply valid HTML without Magento directives within the field limit for ' . $field . '.');
        }
        $document = new DOMDocument();
        $loaded = $document->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $value
            . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $document->getElementsByTagName('body')->item(0);
        $clean = $loaded && $body ? trim(self::children($body)) : '';
        if ($clean === '' || strlen($clean) > 65535 || str_contains($clean, '{{')) {
            throw new InvalidArgumentException('The sanitized content is empty, too long, or contains a Magento directive in ' . $field . '.');
        }
        return $clean;
    }

    private static function children(DOMNode $node): string
    {
        $output = '';
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $output .= self::escape($child->nodeValue);
            } elseif ($child instanceof DOMElement) {
                $output .= self::element($child);
            }
        }
        return $output;
    }

    private static function element(DOMElement $element): string
    {
        $tag = $element->tagName;
        if (in_array($tag, self::DISCARD, true)) {
            return '';
        }
        $content = self::children($element);
        if (!in_array($tag, self::ELEMENTS, true)) {
            return $content;
        }
        if ($tag === 'br' || $tag === 'hr') {
            return '<' . $tag . '>';
        }
        $attributes = '';
        if ($tag === 'a') {
            $href = $element->getAttribute('href');
            if (self::allowedHref($href)) {
                $attributes = ' href="' . self::escape($href) . '"';
            }
        }
        return '<' . $tag . $attributes . '>' . $content . '</' . $tag . '>';
    }

    private static function allowedHref(string $href): bool
    {
        if ($href === '' || preg_match('/[\x00-\x20\x7f]/', $href) || str_contains($href, '\\')) {
            return false;
        }
        if ($href[0] === '#') {
            return true;
        }
        if ($href[0] === '/') {
            return !str_starts_with($href, '//');
        }
        $parts = parse_url($href);
        return isset($parts['scheme'], $parts['host']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            && !isset($parts['user']) && !isset($parts['pass']);
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
