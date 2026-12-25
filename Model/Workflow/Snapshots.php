<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Automation\Files;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Inbox;
use KramKit\ProductImport\Model\Profiles;
use Magento\Framework\App\Filesystem\DirectoryList;

class Snapshots
{
    public function __construct(
        private readonly DirectoryList $directories,
        private readonly Inbox $inbox,
        private readonly Profiles $profiles,
        private readonly ?Files $automationFiles = null
    ) {
    }

    public function freeze(int $run, array $profile): array
    {
        $sources = ['main' => $profile];
        if ($profile['join']) {
            $other = $this->profiles->get($profile['join']['profile_id']);
            if ($other['connection'] || $other['website_id'] !== $profile['website_id']) {
                throw new InvalidArgumentException('Review the secondary file profile after its change.');
            }
            if (($profile['_automation_join_revision'] ?? $other['revision']) !== $other['revision']) {
                throw new InvalidArgumentException('The secondary profile changed. Review and save the workflow.');
            }
            $sources['join'] = $other;
        }
        $files = [];
        foreach ($sources as $key => $source) {
            $original = $this->original($source);
            $path = $this->path($run, $key);
            if (!file_exists($path)) {
                $input = LocalFile::open($original);
                $temporary = tempnam(dirname($path), 'input-');
                try {
                    if (!$temporary || dirname($temporary) !== dirname($path) || !($output = fopen($temporary, 'wb'))) {
                        throw new InvalidArgumentException('Unable to create a private snapshot.');
                    }
                    try {
                        $stat = fstat($input);
                        if (stream_copy_to_stream($input, $output) !== $stat['size'] || !fflush($output)) {
                            throw new InvalidArgumentException('Unable to archive the complete delivery.');
                        }
                    } finally {
                        fclose($output);
                    }
                    if (!touch($temporary, $stat['mtime']) || !chmod($temporary, 0400) || !rename($temporary, $path)) {
                        throw new InvalidArgumentException('Unable to protect the delivery snapshot.');
                    }
                } finally {
                    fclose($input);
                    if ($temporary && is_file($temporary)) {
                        unlink($temporary);
                    }
                }
            }
            $files[$key] = ['source' => $source, 'path' => $path, 'digest' => $this->digest($path, $source)];
        }
        $this->verify($files, true);
        $files['hash'] = isset($files['join']) ? hash('sha256', $files['main']['digest'] . $files['join']['digest']
            . ':' . $files['join']['source']['revision']) : $files['main']['digest'];
        return $files;
    }

    public function verify(array $files, bool $live): void
    {
        foreach (['main', 'join'] as $name) {
            if (!isset($files[$name])) {
                continue;
            }
            $entry = $files[$name];
            $source = $entry['source'];
            $path = $live ? $this->original($source) : $entry['path'];
            if (!hash_equals($entry['digest'], $this->digest($path, $source))) {
                throw new InvalidArgumentException('The delivery changed. Review a fresh preview.');
            }
        }
    }

    private function original(array $source): string
    {
        if (isset($source['_automation_source'])) {
            if (!$this->automationFiles) {
                throw new InvalidArgumentException('Workflow file service is unavailable.');
            }
            return $this->automationFiles->source($source['_automation_source']);
        }
        return $this->inbox->pathFor($source);
    }

    public function digest(string $path, array $profile): string
    {
        $handle = LocalFile::open($path);
        try {
            $stat = fstat($handle);
            if ($profile['max_age_minutes'] && $stat['mtime'] < time() - 60 * $profile['max_age_minutes']) {
                throw new InvalidArgumentException('The delivery is older than the profile allows.');
            }
            $ctx = hash_init('sha256');
            if (hash_update_stream($ctx, $handle) !== $stat['size']) {
                throw new InvalidArgumentException('Incomplete delivery snapshot.');
            }
            return hash_final($ctx);
        } finally {
            fclose($handle);
        }
    }

    public function verifyResume(int $run, string $digest, array $profile, array $context): bool
    {
        $hash = $this->digest($this->path($run), $profile);
        if ($profile['join']) {
            $revision = (int)($context['join_revision'] ?? 0);
            $source = $this->profiles->versions($profile['join']['profile_id'], $revision);
            $other = $this->digest($this->path($run, 'join'), $source);
            $hash = hash('sha256', $hash . $other . ':' . $revision);
        }
        return hash_equals($digest, $hash);
    }

    public function remove(int $run): void
    {
        foreach (['main', 'join'] as $key) {
            $path = $this->path($run, $key);
            if (is_file($path) && !unlink($path)) {
                throw new InvalidArgumentException('Unable to expire an import snapshot.');
            }
        }
    }

    public function path(int $run, string $key = 'main'): string
    {
        $base = realpath($this->directories->getPath(DirectoryList::VAR_DIR));
        if (!$base || $run < 1 || !in_array($key, ['main', 'join'], true)) {
            throw new InvalidArgumentException('Invalid snapshot location.');
        }
        $dir = $base . '/kramkit_import_archive';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700);
        }
        $path = $dir . '/' . $run . '-' . $key;
        if (is_link($dir) || realpath($dir) !== $dir || is_link($path)) {
            throw new InvalidArgumentException('Use a private local archive directory without links.');
        }
        return $path;
    }
}
