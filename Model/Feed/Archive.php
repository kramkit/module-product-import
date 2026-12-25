<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;
use ZipArchive;

final class Archive
{
    private const MAX_ENTRIES = 4096;
    private ZipArchive $zip;

    /** @var array<string,array{index:int,size:int}> */
    private array $entries = [];

    public function __construct(string $path)
    {
        $this->zip = new ZipArchive();
        if ($this->zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new InvalidArgumentException('Invalid ZIP archive or workbook.');
        }

        try {
            if ($this->zip->numFiles > self::MAX_ENTRIES) {
                throw new InvalidArgumentException('The ZIP archive exceeds the entry limit.');
            }
            $total = 0;
            $seen = [];
            for ($index = 0; $index < $this->zip->numFiles; $index++) {
                $stat = $this->zip->statIndex($index);
                if ($stat === false || ($stat['encryption_method'] ?? ZipArchive::EM_NONE) !== ZipArchive::EM_NONE) {
                    throw new InvalidArgumentException('Unreadable or encrypted ZIP entries are prohibited.');
                }
                $directory = str_ends_with($stat['name'], '/');
                $name = $directory ? substr($stat['name'], 0, -1) : $stat['name'];
                if (!self::validPath($name) || isset($seen[strtolower($name)])) {
                    throw new InvalidArgumentException('Unsafe or duplicate ZIP entry path.');
                }
                $seen[strtolower($name)] = true;
                $system = $attributes = 0;
                $this->zip->getExternalAttributesIndex($index, $system, $attributes);
                if (
                    $system === ZipArchive::OPSYS_UNIX
                    && !in_array(($attributes >> 16) & 0170000, [0, 0040000, 0100000], true)
                ) {
                    throw new InvalidArgumentException('ZIP entries must be regular files or directories.');
                }
                $total += $stat['size'];
                if ($total > Reader::MAX_INPUT_BYTES) {
                    throw new InvalidArgumentException('The ZIP archive exceeds the expanded size limit.');
                }
                if (!$directory) {
                    $this->entries[$name] = ['index' => $index, 'size' => $stat['size']];
                } elseif ($stat['size'] !== 0) {
                    throw new InvalidArgumentException('Invalid ZIP directory entry.');
                }
            }
        } catch (\Throwable $exception) {
            $this->zip->close();
            throw $exception;
        }
    }

    public static function validPath(string $path): bool
    {
        return $path !== '' && strlen($path) <= 1024
            && !preg_match('~(^|/)(\.{1,2}|)(/|$)|[\\\\:\x00-\x1f\x7f]~D', $path);
    }

    public function contains(string $name): bool
    {
        return isset($this->entries[$name]);
    }

    /** @return list<string> */
    public function files(): array
    {
        return array_keys($this->entries);
    }

    /** @return resource */
    public function copy(string $name)
    {
        $entry = $this->entries[$name] ?? null;
        if ($entry === null || $entry['size'] < 1) {
            throw new InvalidArgumentException('A required ZIP entry is missing or empty.');
        }
        $source = $this->zip->getStreamIndex($entry['index']);
        if ($source === false) {
            throw new InvalidArgumentException('Could not read the ZIP entry.');
        }
        try {
            $target = LocalFile::temporary();
            $size = 0;
            $hash = hash_init('crc32b');
            try {
                while (!feof($source)) {
                    $chunk = @fread($source, TextInput::CHUNK_BYTES);
                    if ($chunk === false) {
                        throw new InvalidArgumentException('Could not decode the ZIP entry.');
                    }
                    $size += strlen($chunk);
                    if ($size > $entry['size']) {
                        throw new InvalidArgumentException('The ZIP entry exceeds its declared size.');
                    }
                    hash_update($hash, $chunk);
                    LocalFile::write($target, $chunk);
                }
                $crc = $this->zip->statIndex($entry['index'])['crc'];
                if ($size !== $entry['size'] || hash_final($hash) !== sprintf('%08x', $crc)) {
                    throw new InvalidArgumentException('The ZIP entry is incomplete or corrupt.');
                }
                rewind($target);
                return $target;
            } catch (\Throwable $exception) {
                fclose($target);
                throw $exception;
            }
        } finally {
            fclose($source);
        }
    }

    public function close(): void
    {
        $this->zip->close();
    }

    /** @param resource $source @return resource */
    public static function gzip($source)
    {
        $decoder = inflate_init(ZLIB_ENCODING_GZIP);
        if ($decoder === false) {
            throw new InvalidArgumentException('Could not open the gzip feed.');
        }
        $output = LocalFile::temporary();
        $size = 0;
        $compressed = 0;
        try {
            while (!feof($source)) {
                $bytes = fread($source, 4096);
                if ($bytes === false) {
                    throw new InvalidArgumentException('Could not read the gzip feed.');
                }
                $compressed += strlen($bytes);
                $contents = @inflate_add($decoder, $bytes);
                if ($contents === false) {
                    throw new InvalidArgumentException('The gzip feed is invalid or corrupt.');
                }
                $size += strlen($contents);
                if ($size > Reader::MAX_INPUT_BYTES) {
                    throw new InvalidArgumentException('The gzip feed exceeds the expanded size limit.');
                }
                LocalFile::write($output, $contents);
                if (inflate_get_status($decoder) === ZLIB_STREAM_END) {
                    if (inflate_get_read_len($decoder) !== $compressed || fread($source, 1) !== '') {
                        throw new InvalidArgumentException('The gzip feed must contain a single complete member.');
                    }
                    if ($size === 0) {
                        throw new InvalidArgumentException('The gzip feed is empty.');
                    }
                    rewind($output);
                    return $output;
                }
            }
            throw new InvalidArgumentException('The gzip feed is incomplete.');
        } catch (\Throwable $exception) {
            fclose($output);
            throw $exception;
        }
    }
}
