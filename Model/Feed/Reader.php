<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;

class Reader
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_RECORDS = 5000;
    public const MAX_INPUT_BYTES = 512 * 1024 * 1024;
    public const MAX_INPUT_RECORDS = 2000000;
    public const MAX_FIELDS = 512;
    public const MAX_FIELD_BYTES = 16384;

    /** @return list<array<string,string>> */
    public function read(string $contents, string $format, string $delimiter = ','): array
    {
        if (strlen($contents) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The feed exceeds the 5 MiB limit.');
        }
        if (!mb_check_encoding($contents, 'UTF-8')) {
            throw new InvalidArgumentException('The feed must contain valid UTF-8.');
        }
        $format = strtolower($format);
        if (!in_array($format, ['csv', 'json', 'xml'], true)) {
            throw new InvalidArgumentException('Unsupported feed format.');
        }
        if (
            $format === 'xml'
            && (str_contains($contents, "\0")
                || (preg_match('/^\s*<\?xml\s+[^?]*\bencoding\s*=\s*([\'"])(.*?)\1/i', ltrim($contents, "\xEF\xBB\xBF"), $match)
                    && strcasecmp($match[2], 'UTF-8') !== 0))
        ) {
            throw new InvalidArgumentException('The XML feed must use UTF-8 without null bytes.');
        }
        $input = LocalFile::temporary();
        try {
            LocalFile::write($input, $contents);
            rewind($input);
            return iterator_to_array(
                $this->parse($input, LocalFile::path($input), $format, ['delimiter' => $delimiter, 'encoding' => 'UTF-8'], true),
                false
            );
        } finally {
            fclose($input);
        }
    }

    /** @return iterable<int,array<string,string>> */
    public function stream(string $path, array $profile): iterable
    {
        $filename = $profile['filename'] ?? basename($path);
        $format = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $input = LocalFile::open($path);
        try {
            yield from $this->parse($input, $path, $format, $profile);
        } finally {
            fclose($input);
        }
    }

    /** @param resource $input @return iterable<int,array<string,string>> */
    private function parse($input, string $path, string $format, array $profile, bool $legacy = false): iterable
    {
        $limit = $legacy ? self::MAX_RECORDS : self::MAX_INPUT_RECORDS;
        switch ($format) {
            case 'csv':
            case 'tsv':
                $encoding = new TextInput($input, $profile['encoding'] ?? 'auto');
                $delimiter = $profile['delimiter'] ?? 'auto';
                if ($format === 'tsv') {
                    $delimiter = 'tab';
                }
                yield from (new DelimitedReader())->stream($encoding, $delimiter, $limit);
                break;
            case 'json':
                yield from (new JsonReader())->stream($input, $profile['record_path'] ?? '', $limit, $legacy);
                break;
            case 'xml':
                yield from (new XmlReader())->stream($path, $profile['record_path'] ?? '', $limit, $legacy);
                break;
            case 'xlsx':
            case 'ods':
                $archive = new Archive($path);
                try {
                    $rows = $format === 'xlsx' ? (new XlsxReader())->rows($archive) : (new OdsReader())->rows($archive);
                    yield from $this->tabular($rows, $limit);
                } finally {
                    $archive->close();
                }
                break;
            case 'zip':
                $archive = new Archive($path);
                try {
                    $names = array_values(array_filter($archive->files(), static function (string $name): bool {
                        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['csv', 'tsv', 'json', 'xml', 'xlsx', 'ods'], true);
                    }));
                    if (count($names) !== 1) {
                        throw new InvalidArgumentException('The ZIP archive must contain exactly one supported supplier file.');
                    }
                    $member = $archive->copy($names[0]);
                    try {
                        yield from $this->parse($member, LocalFile::path($member), strtolower(pathinfo($names[0], PATHINFO_EXTENSION)), $profile);
                    } finally {
                        fclose($member);
                    }
                } finally {
                    $archive->close();
                }
                break;
            case 'gz':
                $content = Archive::gzip($input);
                try {
                    yield from $this->parse($content, LocalFile::path($content), $this->gzipFormat($content, $profile), $profile);
                } finally {
                    fclose($content);
                }
                break;
            default:
                throw new InvalidArgumentException('Unsupported supplier file format.');
        }
    }

    /** @param iterable<int,array<int,string>> $rows @return iterable<int,array<string,string>> */
    private function tabular(iterable $rows, int $limit): iterable
    {
        $header = null;
        $records = 0;
        foreach ($rows as $row => $cells) {
            if ($cells === []) {
                continue;
            }
            if ($header === null) {
                $header = [];
                for ($column = 0, $width = max(array_keys($cells)) + 1; $column < $width; $column++) {
                    $header[] = $cells[$column] ?? '';
                }
                Records::header($header, $row);
                continue;
            }
            if (max(array_keys($cells)) >= count($header)) {
                throw Records::error('Workbook cell is outside the header columns', $row);
            }
            if (++$records > $limit) {
                throw Records::error('The workbook exceeds the record limit', $row);
            }
            $record = [];
            foreach ($header as $column => $name) {
                $record[$name] = $cells[$column] ?? '';
            }
            yield $records => $record;
        }
        if ($header === null) {
            throw new InvalidArgumentException('The workbook must contain a header in its first worksheet.');
        }
    }

    /** @param resource $input */
    private function gzipFormat($input, array $profile): string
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

        $text = new TextInput($input, $profile['encoding'] ?? 'auto');
        foreach ($text->chunks() as $chunk) {
            $start = ltrim($chunk, " \t\r\n");
            if ($start === '') {
                continue;
            }
            rewind($input);
            return match ($start[0]) {
                '<' => 'xml',
                '[', '{' => 'json',
                default => 'csv',
            };
        }
        throw new InvalidArgumentException('The gzip feed is empty.');
    }
}
