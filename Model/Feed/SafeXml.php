<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;
use XMLReader;

final class SafeXml
{
    public static function open(string $path): XMLReader
    {
        $xml = new XMLReader();
        $previous = libxml_use_internal_errors(true);
        try {
            $absolute = realpath($path);
            $flags = LIBXML_NONET | (defined('LIBXML_NO_XXE') ? constant('LIBXML_NO_XXE') : 0);
            if ($absolute === false || !$xml->open($absolute, null, $flags)) {
                throw new InvalidArgumentException('Could not open the supplier XML.');
            }
            $xml->setParserProperty(XMLReader::LOADDTD, false);
            $xml->setParserProperty(XMLReader::VALIDATE, false);
            $xml->setParserProperty(XMLReader::SUBST_ENTITIES, false);
            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public static function read(XMLReader $xml, int $record = 1): bool
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $hasNode = $xml->read();
            if (libxml_get_last_error() !== false) {
                throw Records::error('Invalid supplier XML', $record);
            }
            if (in_array($xml->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY, XMLReader::ENTITY_REF], true)) {
                throw Records::error('XML document types and custom entities are prohibited', $record);
            }
            if ($xml->depth > 64) {
                throw Records::error('XML exceeds the nesting limit', $record);
            }
            return $hasNode;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
