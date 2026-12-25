<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Transport\RemoteFeed;
use Magento\Framework\App\Filesystem\DirectoryList;

class Inbox
{
    public function __construct(
        private readonly DirectoryList $directories,
        private readonly Profiles $profiles,
        private readonly Mutex $mutex,
        private readonly RemoteFeed $remote
    ) {
    }

    public function upload(array $profile, array $file, bool $canSchedule): void
    {
        $this->mutex->exclusive(function () use ($profile, $file, $canSchedule) {
            $current = $this->profiles->get($profile['id']);
            if ($current['revision'] !== $profile['revision']) {
                throw new InvalidArgumentException('This profile has changed. Check the current filename before uploading again.');
            }
            if (
                !$canSchedule && (
                $current['schedule'] || $current['trigger_enabled'] || $this->profiles->referenced($current['id']) || ($current['mode'] ?? '') === 'supplier' || ($current['connection'] ?? '') !== ''
                || !empty($current['export_id'])
                || !empty($current['webhook_id']) || !empty($current['feed_id'])
                )
            ) {
                throw new InvalidArgumentException('You need permission to apply imports to replace this profile file.');
            }
            if (($current['connection'] ?? '') !== '') {
                throw new InvalidArgumentException('Select the local inbox source before uploading a supplier file.');
            }
            $source = $file['tmp_name'] ?? '';
            if (
                ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($source) || !is_uploaded_file($source)
                || !is_string($file['name'] ?? null)
                || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== pathinfo($current['filename'], PATHINFO_EXTENSION)
            ) {
                throw new InvalidArgumentException('Choose an uploaded file matching the profile format and PHP upload limit.');
            }
            $handle = LocalFile::open($source);
            fclose($handle);

            $path = $this->path($current['filename'], true);
            $temporary = $this->stage($path);
            try {
                if (!move_uploaded_file($source, $temporary)) {
                    throw new InvalidArgumentException('Could not move the upload to the import inbox.');
                }
                $this->publish($temporary, $path);
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        }, 'profile_' . $profile['id']);
    }

    /** Publish a complete, verified exchange delivery to an existing local profile. */
    public function publishDelivery(array $profile, callable $write): array
    {
        return $this->mutex->exclusive(function () use ($profile, $write) {
            return $this->mutex->exclusive(function () use ($profile, $write) {
                $current = $this->profiles->get($profile['id']);
                if ($current['revision'] !== $profile['revision'] || $current['connection'] !== '') {
                    throw new InvalidArgumentException('Reload the local import profile before staging the delivery.');
                }
                $path = $this->path($current['filename'], true);
                $temporary = $this->stage($path);
                try {
                    $file = @fopen($temporary, 'r+b');
                    if ($file === false) {
                        throw new InvalidArgumentException('Could not open the staged exchange file.');
                    }
                    try {
                        $records = $write($file);
                        if (!fflush($file)) {
                            throw new InvalidArgumentException('Could not flush the staged exchange file.');
                        }
                        $bytes = fstat($file)['size'] ?? 0;
                        $hash = hash_file('sha256', $temporary);
                        if ($hash === false) {
                            throw new InvalidArgumentException('Could not verify the staged exchange file.');
                        }
                    } finally {
                        fclose($file);
                    }
                    $this->publish($temporary, $path);
                    return ['profile_id' => $current['id'], 'revision' => $current['revision'],
                        'records' => $records, 'sha256' => $hash, 'bytes' => $bytes];
                } finally {
                    if (is_file($temporary)) {
                        unlink($temporary);
                    }
                }
            }, 'profile_' . $profile['id']);
        });
    }

    public function pathFor(array $profile): string
    {
        $path = $this->path($profile['filename'], false);
        if (!is_file($path)) {
            throw new InvalidArgumentException('No readable file is available in the profile inbox.');
        }
        $file = LocalFile::open($path);
        fclose($file);
        return $path;
    }

    /** @return array{exists:bool,size:int,modified:string} */
    public function info(array $profile): array
    {
        try {
            $path = $this->pathFor($profile);
            $stat = stat($path);
            if ($stat !== false) {
                return ['exists' => true, 'size' => $stat['size'], 'modified' => gmdate('Y-m-d H:i:s', $stat['mtime'])];
            }
        } catch (InvalidArgumentException) {
            // This summary describes whether a usable local file is available.
        }
        return ['exists' => false, 'size' => 0, 'modified' => ''];
    }

    /** The caller holds the import mutex during a remote refresh. */
    public function refresh(array $profile): void
    {
        $alias = $profile['connection'] ?? '';
        if ($alias === '') {
            return;
        }

        $path = $this->path($profile['filename'], true);
        $temporary = $this->stage($path);
        try {
            $file = @fopen($temporary, 'r+b');
            if ($file === false) {
                throw new InvalidArgumentException('Could not open the staged supplier file.');
            }
            try {
                $started = time();
                $this->remote->download(
                    $alias,
                    $profile['filename'],
                    $file,
                    $this->profiles->watermark($profile),
                    $profile['mode'] === 'supplier'
                );
                if (!fflush($file)) {
                    throw new InvalidArgumentException('Could not flush the staged supplier file.');
                }
            } finally {
                fclose($file);
            }
            if (!touch($temporary, $started)) {
                throw new InvalidArgumentException('Could not record the retrieval time.');
            }
            $this->publish($temporary, $path);
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function read(array $profile): string
    {
        $path = $this->pathFor($profile);
        $handle = LocalFile::open($path, Reader::MAX_BYTES);
        try {
            $before = fstat($handle);
            $contents = stream_get_contents($handle, Reader::MAX_BYTES + 1);
            clearstatcache(true, $path);
            $after = fstat($handle);
            $published = @lstat($path);
            if (
                $before === false || $contents === false || strlen($contents) !== $before['size'] || $after === false
                || $after['mtime'] !== $before['mtime'] || $after['ctime'] !== $before['ctime'] || $after['size'] !== $before['size']
                || $published === false || $published['ino'] !== $before['ino'] || $published['dev'] !== $before['dev']
            ) {
                throw new InvalidArgumentException('The inbox file changed while reading. Publish the complete file by atomic rename.');
            }
            return $contents;
        } finally {
            fclose($handle);
        }
    }

    private function stage(string $path): string
    {
        $directory = dirname($path);
        $temporary = @tempnam($directory, '.supplier-');
        if ($temporary === false || dirname($temporary) !== $directory) {
            if ($temporary !== false) {
                unlink($temporary);
            }
            throw new InvalidArgumentException('Could not stage the supplier file in the import inbox.');
        }
        return $temporary;
    }

    private function publish(string $temporary, string $path): void
    {
        $file = LocalFile::open($temporary);
        fclose($file);
        if (!chmod($temporary, 0600) || !rename($temporary, $path)) {
            throw new InvalidArgumentException('Could not publish the supplier file to the import inbox.');
        }
    }

    private function path(string $filename, bool $create): string
    {
        $base = realpath($this->directories->getPath(DirectoryList::VAR_DIR));
        if (!$base || strlen($filename) > 128 || !preg_match(LocalFile::FILENAME_PATTERN, $filename)) {
            throw new InvalidArgumentException('Invalid import inbox or filename.');
        }
        clearstatcache();
        foreach (['import', 'kramkit_product_import'] as $name) {
            $base .= '/' . $name;
            if ($create && !file_exists($base) && !is_link($base)) {
                @mkdir($base, 0750);
            }
            if (!is_dir($base) || is_link($base) || realpath($base) !== $base) {
                throw new InvalidArgumentException('Create a local var/import/kramkit_product_import directory or upload a file first.');
            }
        }
        $path = $base . '/' . $filename;
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new InvalidArgumentException('Only regular files are supported in the import inbox.');
        }
        return $path;
    }
}
