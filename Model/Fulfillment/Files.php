<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use KramKit\ProductImport\Model\Feed\LocalFile;
use Magento\Framework\App\Filesystem\DirectoryList;

class Files
{
    private const MAX_BYTES = 1048576;

    public function __construct(private readonly DirectoryList $directories)
    {
    }

    public static function validateScope(int $websiteId, string $supplier): void
    {
        if ($websiteId < 1 || $websiteId > 65535 || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $supplier)) {
            throw new \InvalidArgumentException('Choose a storefront website ID and a valid supplier code.');
        }
    }

    public function read(int $websiteId, string $supplier, string $file): string
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,112}\.json$/D', $file)) {
            throw new \InvalidArgumentException('Use a local JSON filename in the selected supplier inbox.');
        }
        $path = $this->directory($websiteId, $supplier, 'inbox') . '/' . $file;
        return $this->readLocal($path);
    }

    public function waiting(int $websiteId, string $supplier): iterable
    {
        $directory = $this->directory($websiteId, $supplier, 'inbox');
        foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $file) {
            $name = $file->getFilename();
            if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,112}\.json$/D', $name) && $file->isFile() && !$file->isLink()) {
                yield $name;
            }
        }
    }

    public function archive(int $websiteId, string $supplier, string $filename, string $bytes, bool $applied): void
    {
        if ($bytes !== $this->read($websiteId, $supplier, $filename)) {
            throw new \RuntimeException('The response file changed before it could be archived.');
        }
        $source = $this->directory($websiteId, $supplier, 'inbox') . '/' . $filename;
        $archive = $this->directory($websiteId, $supplier, $applied ? 'processed' : 'review');
        $target = $archive . '/' . bin2hex(random_bytes(12)) . '-' . $filename;
        if (!rename($source, $target)) {
            throw new \RuntimeException('Could not archive the supplier response.');
        }
    }

    public function publish(int $websiteId, string $supplier, string $reference, string $payload, bool $recover = false): string
    {
        $directory = $this->directory($websiteId, $supplier, 'outbox');
        if (!preg_match('/^kk-[a-f0-9]{32}$/D', $reference) || strlen($payload) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The outbox message reference or size is invalid.');
        }
        $name = $reference . '.json';
        $file = $directory . '/' . $name;
        if (!file_exists($file) && !is_link($file)) {
            if ($recover) {
                throw new \InvalidArgumentException('A frozen message is missing. Reconcile delivery with the supplier before restoring the exact file.');
            }
            $temp = tempnam($directory, '.dispatch-');
            if ($temp === false || dirname($temp) !== $directory) {
                if ($temp !== false) {
                    unlink($temp);
                }
                throw new \RuntimeException('Could not stage a private supplier outbox message.');
            }
            try {
                if (!chmod($temp, 0600) || file_put_contents($temp, $payload) !== strlen($payload)) {
                    throw new \RuntimeException('Could not write a private supplier outbox message.');
                }
                // The dispatch mutex covers publication and prevents a concurrent replacement.
                if (!rename($temp, $file)) {
                    throw new \RuntimeException('Could not publish the frozen supplier outbox message.');
                }
            } finally {
                if (is_file($temp)) {
                    unlink($temp);
                }
            }
        }
        if ($this->readLocal($file) !== $payload) {
            throw new \RuntimeException('Existing outbox file differs from its frozen dispatch message.');
        }
        return $name;
    }

    private function directory(int $websiteId, string $supplier, string $direction): string
    {
        self::validateScope($websiteId, $supplier);
        $path = realpath($this->directories->getPath(DirectoryList::VAR_DIR));
        if ($path === false) {
            throw new \RuntimeException('Magento does not have a local var directory.');
        }
        foreach (['kramkit_product_import_fulfillment', (string)$websiteId, $supplier, $direction] as $name) {
            $path .= '/' . $name;
            clearstatcache(true, $path);
            if (!file_exists($path) && !is_link($path)) {
                @mkdir($path, 0700);
                clearstatcache(true, $path);
            }
            $mode = @fileperms($path);
            if (!is_dir($path) || is_link($path) || realpath($path) !== $path || $mode === false || ($mode & 0077)) {
                throw new \RuntimeException('Use private, non-symlink fulfillment directories with permissions 0700.');
            }
        }
        return $path;
    }

    private function readLocal(string $path): string
    {
        $file = LocalFile::open($path, self::MAX_BYTES);
        try {
            $before = fstat($file);
            $contents = stream_get_contents($file, self::MAX_BYTES + 1);
            clearstatcache(true, $path);
            $after = fstat($file);
            $present = @lstat($path);
            if ($before === false || $after === false || $present === false || $contents === false
                || strlen($contents) > self::MAX_BYTES || strlen($contents) !== $before['size']
                || ($present['mode'] & 0077) || $before['mtime'] !== $after['mtime'] || $before['ctime'] !== $after['ctime']
                || $before['size'] !== $after['size'] || $present['dev'] !== $before['dev'] || $present['ino'] !== $before['ino']
            ) {
                throw new \InvalidArgumentException('Provide an unchanged private JSON file with permissions 0600 and publish it by atomic rename.');
            }
            return $contents;
        } finally {
            fclose($file);
        }
    }
}
