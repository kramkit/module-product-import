<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Automation;

use FilesystemIterator;
use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use Magento\Framework\App\Filesystem\DirectoryList;

class Files
{
    public const MAX_FILES = 25;

    public function __construct(private readonly DirectoryList $directories)
    {
    }

    public static function mask(string $mask, string $filename): string
    {
        if (strlen($mask) > 128 || !preg_match('/^[A-Za-z0-9*?][A-Za-z0-9_*?-]*\.[a-z]+$/D', $mask)
            || pathinfo($mask, PATHINFO_EXTENSION) !== pathinfo($filename, PATHINFO_EXTENSION)
        ) {
            throw new InvalidArgumentException('Use a flat file mask with the profile’s extension, such as stock-*.csv.');
        }
        return $mask;
    }

    public function select(int $workflow, int $step, string $mask, bool $latest, ?array $watermark): array
    {
        $directory = $this->directory($workflow, $step, 'inbox');
        if (!is_dir($directory)) {
            return [];
        }
        $matches = [];
        $scanned = 0;
        foreach (new FilesystemIterator($directory) as $file) {
            if (++$scanned > 10000) {
                throw new InvalidArgumentException('Keep the workflow inbox below 10,000 entries.');
            }
            $name = $file->getFilename();
            if (strlen($name) > 128 || !preg_match(LocalFile::FILENAME_PATTERN, $name) || !fnmatch($mask, $name)) {
                continue;
            }
            $path = $directory . '/' . $name;
            $stat = $this->stat($path);
            $entry = ['workflow' => $workflow, 'step' => $step, 'name' => $name] + $stat;
            if ($watermark !== null && self::compare($entry, $watermark) <= 0) {
                continue;
            }
            if ($latest) {
                if (!$matches || self::compare($entry, $matches[0]) > 0) {
                    $matches = [$entry];
                }
                continue;
            }
            $matches[] = $entry;
            if (count($matches) > self::MAX_FILES) {
                throw new InvalidArgumentException('Keep at most 25 matching files in each workflow inbox.');
            }
        }
        usort($matches, self::compare(...));
        return $matches;
    }

    public function source(array $entry): string
    {
        $path = $this->directory($entry['workflow'], $entry['step'], 'inbox') . '/' . $this->filename($entry['name']);
        if ($this->stat($path) !== array_intersect_key($entry, array_flip(['dev','ino','size','mtime','ctime']))) {
            throw new InvalidArgumentException('The selected workflow file changed. Publish complete files using unique names.');
        }
        return $path;
    }

    public function archive(array $entry, int $run, int $position): void
    {
        $directory = $this->directory($entry['workflow'], $entry['step'], 'processed', true);
        $target = $directory . '/' . $run . '-' . $position . '-' . $this->filename($entry['name']);
        $expected = array_intersect_key($entry, array_flip(['dev','ino','size','mtime']));
        if (file_exists($target) || is_link($target)) {
            if (array_intersect_key($this->stat($target), $expected) !== $expected) {
                throw new InvalidArgumentException('The processed-file archive has a conflicting entry.');
            }
            return;
        }
        $source = $this->source($entry);
        if (!@rename($source, $target)) {
            throw new Retryable('Could not move the processed file into the workflow archive.');
        }
        if (array_intersect_key($this->stat($target), $expected) !== $expected) {
            // Preserve a replacement that arrived during the move. Keep it private if the original name is occupied.
            if (@link($target, $source)) {
                @unlink($target);
            }
            throw new InvalidArgumentException('A replacement arrived during archiving. Review the inbox and archive.');
        }
    }

    private static function compare(array $left, array $right): int
    {
        return ($left['mtime'] <=> $right['mtime']) ?: strcmp($left['name'], $right['name']);
    }

    private function stat(string $path): array
    {
        $handle = LocalFile::open($path);
        try {
            $stat = fstat($handle);
            if ($stat === false) {
                throw new InvalidArgumentException('Could not inspect the selected workflow file.');
            }
            return array_intersect_key($stat, array_flip(['dev','ino','size','mtime','ctime']));
        } finally {
            fclose($handle);
        }
    }

    private function filename(string $name): string
    {
        if (strlen($name) > 128 || !preg_match(LocalFile::FILENAME_PATTERN, $name)) {
            throw new InvalidArgumentException('Invalid workflow filename.');
        }
        return $name;
    }

    private function directory(int $workflow, int $step, string $kind, bool $create = false): string
    {
        $path = realpath($this->directories->getPath(DirectoryList::VAR_DIR));
        if ($path === false || $workflow < 1 || $step < 1 || !in_array($kind, ['inbox','processed'], true)) {
            throw new InvalidArgumentException('Invalid workflow directory.');
        }
        foreach (['import', 'kramkit_product_import', 'automation', (string)$workflow, (string)$step, $kind] as $name) {
            $path .= '/' . $name;
            clearstatcache(true, $path);
            if ($create && !is_dir($path) && !is_link($path)) {
                @mkdir($path, 0700);
            }
            if (is_link($path) || (file_exists($path) && (!is_dir($path) || realpath($path) !== $path))) {
                throw new InvalidArgumentException('Use private local workflow directories without links.');
            }
            if ($create && !is_dir($path)) {
                throw new Retryable('Could not create the private archive directory.');
            }
        }
        return $path;
    }
}
