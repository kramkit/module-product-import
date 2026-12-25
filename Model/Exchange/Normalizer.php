<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange;

use InvalidArgumentException;
use JsonException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Feed\Records;

final class Normalizer
{
    public const FORMATS = [...Connector::FORMATS, ...Migration::FORMATS, 'xml'];

    public function __construct(
        private readonly Migration $migration,
        private readonly XmlProjection $xml,
        private readonly Connector $connector
    ) {
    }

    /** @param resource $input @param resource $output */
    public function convert(string $format, $input, array $options, $output): int
    {
        $rows = match (true) {
            in_array($format, Migration::FORMATS, true) => $this->migration->rows($format, $input, $options),
            in_array($format, Connector::FORMATS, true) => $this->connector->normalize($format, self::document($input), $options),
            $format === 'xml' => $this->xml->rows(LocalFile::path($input), $options),
            default => throw new InvalidArgumentException('Choose a supported exchange format.'),
        };
        return $this->write($rows, $output);
    }

    /** @param resource $input */
    public static function document($input): array
    {
        rewind($input);
        $contents = stream_get_contents($input, Reader::MAX_BYTES + 1);
        if ($contents === false || strlen($contents) > Reader::MAX_BYTES) {
            throw new InvalidArgumentException('The exchange document exceeds the 5 MiB limit.');
        }
        try {
            $data = json_decode($contents, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new InvalidArgumentException('The exchange response is not valid JSON.');
        }
        if (!is_array($data)) {
            throw new InvalidArgumentException('Provide a JSON object or an array of items.');
        }
        return $data;
    }

    /** @param resource $output */
    public function write(iterable $rows, $output): int
    {
        $position = 0;
        $seen = [];
        LocalFile::write($output, '[');
        foreach ($rows as $row) {
            if (++$position > Reader::MAX_INPUT_RECORDS || count($row) > Reader::MAX_FIELDS) {
                throw Records::error('Delivery exceeds the record or field limit', $position);
            }
            $valid = [];
            foreach ($row as $key => $value) {
                if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) || !is_scalar($value)) {
                    throw Records::error('Use Magento field codes with scalar source values', $position);
                }
                if ($value !== '') {
                    if (is_float($value) && !is_finite($value)) {
                        throw Records::error('Use a finite numeric source value', $position);
                    }
                    $text = is_float($value) ? rtrim(rtrim(number_format($value, 8, '.', ''), '0'), '.') : (string) $value;
                    Records::add($valid, $key, $value === false ? '0' : $text, $position);
                }
            }
            $sku = $valid['sku'] ?? '';
            $store = $valid['store_view_code'] ?? '';
            $identity = mb_strtolower($sku, 'UTF-8') . "\0" . $store;
            if (
                $sku === '' || trim($sku) !== $sku || mb_strlen($sku, 'UTF-8') > 64
                || preg_match('/[\x00-\x1f\x7f]/', $sku) || isset($seen[$identity])
            ) {
                throw Records::error('Provide a unique SKU per store view with up to 64 characters', $position);
            }
            $seen[$identity] = true;
            LocalFile::write($output, ($position === 1 ? '' : ',') . json_encode($valid, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            if (ftell($output) >= Reader::MAX_INPUT_BYTES) {
                throw new InvalidArgumentException('The canonical delivery exceeds the inbox size limit.');
            }
        }
        if ($position === 0) {
            throw new InvalidArgumentException('The exchange delivery contains no products.');
        }
        LocalFile::write($output, ']');
        return $position;
    }
}
