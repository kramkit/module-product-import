<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Onboarding;

use InvalidArgumentException;
use JsonException;
use KramKit\ProductImport\Model\Feed\Archive;
use KramKit\ProductImport\Model\Feed\DelimitedReader;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Feed\Records;
use KramKit\ProductImport\Model\Feed\SafeXml;
use KramKit\ProductImport\Model\Feed\TextInput;
use XMLReader;

final class Layout
{
    private const FORMATS = ['csv', 'tsv', 'json', 'xml', 'xlsx', 'ods'];
    private const JSON_DISCOVERY_BYTES = 1048576;
    private const XML_DISCOVERY_NODES = 12000;
    private const XML_RECORD_NAMES = '/(?:^|:)(?:item|product|offer|record|row|entry|article)$/iD';

    public function read(string $path, array $profile, callable $reader): array
    {
        $format = pathinfo($profile['filename'], PATHINFO_EXTENSION);
        $archive = $member = $input = null;
        try {
            if ($format === 'zip') {
                $archive = new Archive($path);
                $names = array_values(array_filter($archive->files(), static fn (string $name): bool =>
                    in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::FORMATS, true)));
                if (count($names) !== 1) {
                    throw new InvalidArgumentException('The ZIP archive must contain exactly one supported supplier file.');
                }
                $member = $archive->copy($names[0]);
                $format = strtolower(pathinfo($names[0], PATHINFO_EXTENSION));
            } elseif ($format === 'gz') {
                $input = LocalFile::open($path);
                $member = Archive::gzip($input);
                $format = $this->gzipFormat($member, $profile['encoding']);
            }
            if ($member !== null) {
                $path = LocalFile::path($member);
            }

            $layout = ['format' => $format, 'record_path' => $profile['record_path'], 'delimiter' => '',
                'encoding' => $profile['encoding'], 'detected_path' => false];
            if ($format === 'tsv') {
                $layout['delimiter'] = 'tab';
            } elseif ($format === 'csv') {
                $layout['delimiter'] = $profile['delimiter'] === 'auto'
                    ? $this->delimiter($path, $profile['encoding']) : $profile['delimiter'];
            } elseif ($profile['record_path'] === '' && in_array($format, ['xml', 'json'], true)) {
                $layout['record_path'] = $format === 'xml' ? $this->xmlPath($path) : $this->jsonPath($path);
                $layout['detected_path'] = $layout['record_path'] !== '';
            }
            $settings = ['filename' => 'sample.' . $format, 'record_path' => $layout['record_path'],
                'delimiter' => $layout['delimiter'] ?: $profile['delimiter']] + $profile;
            return $reader($path, $settings) + ['layout' => $layout];
        } finally {
            if (is_resource($member)) {
                fclose($member);
            }
            if (is_resource($input)) {
                fclose($input);
            }
            $archive?->close();
        }
    }

    /** @param resource $input */
    private function gzipFormat($input, string $encoding): string
    {
        $signature = fread($input, 4);
        rewind($input);
        if ($signature === "PK\x03\x04") {
            $archive = new Archive(LocalFile::path($input));
            try {
                if ($archive->contains('xl/workbook.xml')) {
                    return 'xlsx';
                }
                if ($archive->contains('content.xml') && $archive->contains('mimetype')) {
                    return 'ods';
                }
                throw new InvalidArgumentException('Nested ZIP bundles are not supported.');
            } finally {
                $archive->close();
            }
        }
        foreach ((new TextInput($input, $encoding))->chunks() as $chunk) {
            $start = ltrim($chunk, " \t\r\n");
            if ($start !== '') {
                return match ($start[0]) {
                    '<' => 'xml',
                    '[', '{' => 'json',
                    default => 'csv',
                };
            }
        }
        throw new InvalidArgumentException('The gzip feed is empty.');
    }

    private function delimiter(string $path, string $encoding): string
    {
        $input = LocalFile::open($path);
        $best = [];
        $width = 1;
        try {
            $text = new TextInput($input, $encoding);
            $reader = new DelimitedReader();
            foreach (array_keys(DelimitedReader::DELIMITERS) as $delimiter) {
                try {
                    $rows = 0;
                    $fields = 0;
                    foreach ($reader->stream($text, $delimiter, 5) as $row) {
                        $fields = count($row);
                        if (++$rows === 5) {
                            break;
                        }
                    }
                    if ($fields > $width) {
                        $best = [$delimiter];
                        $width = $fields;
                    } elseif ($fields === $width && $width > 1) {
                        $best[] = $delimiter;
                    }
                } catch (InvalidArgumentException) {
                    // A candidate with inconsistent rows cannot identify the delimiter.
                }
            }
        } finally {
            fclose($input);
        }
        if (count($best) > 1) {
            throw new InvalidArgumentException('Several delimiters fit the sample. Select the delimiter explicitly and preview again.');
        }
        return $best[0] ?? 'auto';
    }

    private function jsonPath(string $path): string
    {
        $input = LocalFile::open($path);
        try {
            $contents = fread($input, self::JSON_DISCOVERY_BYTES + 1);
        } finally {
            fclose($input);
        }
        if ($contents === false) {
            throw new InvalidArgumentException('Could not read the JSON feed layout.');
        }
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        $start = ltrim($contents, " \t\r\n");
        if (str_starts_with($start, '[')) {
            return '';
        }
        if (strlen($contents) > self::JSON_DISCOVERY_BYTES) {
            throw new InvalidArgumentException('Enter the record path for this nested JSON file. Automatic discovery reads up to 1 MiB.');
        }
        try {
            $root = json_decode($contents, false, 33, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Use valid JSON or specify the exact record path.');
        }
        $found = [];
        if (is_object($root)) {
            $this->jsonPaths($root, '', $found);
        }
        return $this->uniquePath($found);
    }

    private function jsonPaths(object $node, string $parent, array &$found): void
    {
        foreach (get_object_vars($node) as $key => $value) {
            if (!preg_match('/^[a-zA-Z0-9_:-]+$/D', (string)$key)) {
                continue;
            }
            $path = $parent === '' ? $key : $parent . '.' . $key;
            if (is_array($value) && $value && is_object($value[0]) && count($found) < 64) {
                $found[] = (string)$path;
            } elseif (is_object($value)) {
                $this->jsonPaths($value, (string)$path, $found);
            }
        }
    }

    private function xmlPath(string $path): string
    {
        $input = LocalFile::open($path);
        $xml = null;
        $stack = $candidates = [];
        $node = 0;
        try {
            $xml = SafeXml::open($path);
            while ($node++ < self::XML_DISCOVERY_NODES && SafeXml::read($xml)) {
                if ($xml->nodeType !== XMLReader::ELEMENT || $xml->depth >= 32) {
                    continue;
                }
                $stack = array_slice($stack, 0, $xml->depth);
                $stack[] = $xml->name;
                $current = implode('.', $stack);
                $parent = implode('.', array_slice($stack, 0, -1));
                $candidates[$current] ??= ['count' => 0, 'children' => [], 'record' => false, 'attributes' => false];
                ++$candidates[$current]['count'];
                $candidates[$current]['record'] = (bool)preg_match(self::XML_RECORD_NAMES, $xml->name);
                $candidates[$current]['attributes'] = $candidates[$current]['attributes'] || $xml->hasAttributes;
                if ($parent !== '') {
                    $candidates[$parent]['children'][$xml->name] = true;
                }
            }
        } finally {
            $xml?->close();
            fclose($input);
        }
        $paths = array_keys(array_filter($candidates, static fn (array $candidate): bool =>
            ($candidate['record'] && ($candidate['attributes'] || $candidate['children']))
                || ($candidate['count'] > 1 && $candidate['children'])));
        $paths = array_values(array_filter($paths, static function (string $candidate) use ($paths): bool {
            foreach ($paths as $parent) {
                if (str_starts_with($candidate, $parent . '.')) {
                    return false;
                }
            }
            return true;
        }));
        return $this->uniquePath($paths);
    }

    private function uniquePath(array $paths): string
    {
        if (count($paths) !== 1) {
            throw new InvalidArgumentException($paths
                ? 'Several record paths were found: ' . implode(', ', array_slice($paths, 0, 6)) . '. Choose one explicitly.'
                : 'The record path could not be detected. Enter the path to the repeating records.');
        }
        Records::path($paths[0]);
        return $paths[0];
    }
}
