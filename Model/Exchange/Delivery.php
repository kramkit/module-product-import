<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Inbox;
use KramKit\ProductImport\Model\Integration\ExchangeFeed;
use KramKit\ProductImport\Model\Profiles;

class Delivery
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly History $history,
        private readonly Inbox $inbox,
        private readonly Access $access,
        private readonly Reader $reader,
        private readonly Normalizer $normalizer,
        private readonly ConnectorPull $puller,
        private readonly ExchangeFeed $feeds
    ) {
    }

    public function convert(int $profileId, int $revision, string $format, string $path, array $options = []): array
    {
        $profile = $this->target($profileId, $revision, true);
        $input = LocalFile::open($path, Reader::MAX_BYTES);
        try {
            $snapshot = LocalFile::temporary();
            try {
                $before = fstat($input);
                $copied = stream_copy_to_stream($input, $snapshot, Reader::MAX_BYTES + 1);
                $after = fstat($input);
                if (!$before || !$after || $copied !== $before['size'] || $after['size'] !== $before['size']
                    || $after['mtime'] !== $before['mtime'] || $after['ctime'] !== $before['ctime'] || !fflush($snapshot)
                    || !rewind($snapshot)) {
                    throw new InvalidArgumentException('The local file changed while staging. Publish the complete file by atomic rename.');
                }
                return $this->prepare($profile, fn ($output) => $this->normalizer->convert($format, $snapshot, $options, $output));
            } finally {
                fclose($snapshot);
            }
        } finally {
            fclose($input);
        }
    }

    public function upload(int $profileId, int $revision, string $format, #[\SensitiveParameter] string $contents, array $options = []): array
    {
        if ($contents === '' || strlen($contents) > Reader::MAX_BYTES || !mb_check_encoding($contents, 'UTF-8')) {
            throw new InvalidArgumentException('Supply a nonempty UTF-8 delivery of at most 5 MiB.');
        }
        $profile = $this->target($profileId, $revision, $format !== 'native');
        $input = LocalFile::temporary();
        try {
            LocalFile::write($input, $contents);
            rewind($input);
            if ($format === 'native') {
                if ($options || !in_array(pathinfo($profile['filename'], PATHINFO_EXTENSION), ['csv', 'tsv', 'xml', 'json'], true)) {
                    throw new InvalidArgumentException('Use a matching CSV, TSV, XML or JSON inbox for native API deliveries.');
                }
                return $this->prepare($profile, function ($output) use ($profile, $input): int {
                    $this->copy($input, $output);
                    return $this->records($output, $profile);
                });
            }
            return $this->prepare($profile, fn ($output) => $this->normalizer->convert($format, $input, $options, $output));
        } finally {
            fclose($input);
        }
    }

    public function pull(int $profileId, int $revision, string $alias, array $options = []): array
    {
        $profile = $this->target($profileId, $revision, true);
        $this->access->global();
        $this->access->assertAllowed('KramKit_ProductImport::connections');
        return $this->prepare($profile, fn ($output) => $this->normalizer->write($this->puller->rows($alias, $profileId, $options), $output));
    }

    public function feed(int $profileId, int $revision, int $feedId, int $runId = 0): array
    {
        $profile = $this->target($profileId, $revision, false);
        $this->access->global();
        $this->access->assertAllowed('KramKit_ProductFeed::download');
        if ($runId < 0) {
            throw new InvalidArgumentException('Choose a published feed run or use the latest run.');
        }
        return $this->prepare($profile, function ($output) use ($profile, $feedId, $runId): int {
            $this->feeds->copy($profile, $feedId, $runId, $output);
            return $this->records($output, $profile);
        });
    }

    private function target(int $profileId, int $revision, bool $canonical): array
    {
        $profile = $this->profiles->get($profileId);
        $this->access->profile($profile);
        $this->assertTarget($profile, $revision, $canonical);
        $this->assertIdle((int) $profile['id']);
        return $profile;
    }

    private function assertTarget(array $profile, int $revision, bool $canonical): void
    {
        if ($revision < 1 || (int) $profile['revision'] !== $revision || $profile['connection'] !== '') {
            throw new InvalidArgumentException('Choose the current revision of a local inbox profile.');
        }
        if ($canonical && (!str_ends_with($profile['filename'], '.json') || $profile['record_path'] !== '' || $profile['encoding'] !== 'auto' && $profile['encoding'] !== 'UTF-8')) {
            throw new InvalidArgumentException('Use a UTF-8 JSON inbox with the default record path for converted deliveries.');
        }
        if (!$this->access->canApply() && ($profile['schedule'] || $profile['trigger_enabled'] || $this->profiles->referenced($profile['id'])
            || $profile['mode'] === 'supplier' || $profile['feed_id'] || $profile['webhook_id'] || $profile['export_id'])) {
            throw new InvalidArgumentException('Apply permission is required to stage a delivery for this profile.');
        }
    }

    private function prepare(array $profile, callable $write): array
    {
        $output = LocalFile::temporary();
        try {
            $count = $write($output);
            return $this->inbox->publishDelivery($profile, function ($destination) use ($profile, $output, $count): int {
                $this->assertTarget($profile, (int) $profile['revision'], false);
                $this->assertIdle((int) $profile['id']);
                $this->copy($output, $destination);
                return $count;
            });
        } finally {
            fclose($output);
        }
    }

    private function assertIdle(int $profileId): void
    {
        if ($this->history->active($profileId)) {
            throw new InvalidArgumentException('Finish or cancel the active import before staging a delivery.');
        }
    }

    private function copy($source, $destination): void
    {
        if (!fflush($source) || !rewind($source)
            || stream_copy_to_stream($source, $destination) !== (fstat($source)['size'] ?? null)) {
            throw new InvalidArgumentException('The exchange delivery could not be copied completely.');
        }
    }

    private function records($file, array $profile): int
    {
        if (!fflush($file)) {
            throw new InvalidArgumentException('The exchange delivery could not be flushed.');
        }
        $path = LocalFile::path($file);
        $count = 0;
        foreach ($this->reader->stream($path, $profile) as $row) {
            ++$count;
        }
        if (!$count) {
            throw new InvalidArgumentException('The exchange delivery contains no products.');
        }
        return $count;
    }
}
