<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Integration;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use Magento\Store\Model\StoreManagerInterface;

class ExchangeFeed
{
    public function __construct(
        private readonly Companions $companions,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /** @param resource $destination */
    public function copy(array $target, int $feedId, int $runId, $destination): void
    {
        if (!$this->companions->enabled('ProductFeed') || $feedId < 1) {
            throw new InvalidArgumentException('Enable KramKit Product Feed and select a published feed profile.');
        }
        if ((int) $target['feed_id'] === $feedId) {
            throw new InvalidArgumentException('Choose a feed other than the one this import automatically regenerates.');
        }
        $profiles = $this->companions->service('KramKit\ProductFeed\Model\Profiles');
        $artifacts = $this->companions->service('KramKit\ProductFeed\Model\Artifacts');
        $profiles->locked($feedId, function (array $profile) use ($target, $feedId, $runId, $artifacts, $profiles, $destination): void {
            $store = $this->stores->getStore((int) $profile['definition']['store_id']);
            if (!$store->isActive() || (int) $store->getWebsiteId() !== (int) $target['website_id']
                || ((int) $target['store_id'] !== 0 && (int) $store->getId() !== (int) $target['store_id'])) {
                throw new InvalidArgumentException('The feed and import must use the same website and compatible store views.');
            }
            $runId = $runId ?: (int) $profile['published_id'];
            if ($runId < 1) {
                throw new InvalidArgumentException('Generate and publish the selected feed first.');
            }
            $run = $profiles->run($runId);
            $format = $run['summary']['format'] ?? '';
            if (
                (int) $run['profile_id'] !== $feedId || $run['status'] !== 'published'
                || !in_array($format, ['csv', 'tsv', 'xml', 'json'], true)
                || $format !== pathinfo($target['filename'], PATHINFO_EXTENSION)
            ) {
                throw new InvalidArgumentException('Choose a published feed run in the same supported format as the import inbox.');
            }
            $file = LocalFile::open($artifacts->download($run, 'feed'));
            try {
                $bytes = stream_copy_to_stream($file, $destination);
                if ($bytes !== (fstat($file)['size'] ?? null) || !fflush($destination)
                    || !hash_equals($run['summary']['feed_hash'] ?? '', hash_file('sha256', LocalFile::path($destination)) ?: '')) {
                    throw new InvalidArgumentException('The published feed changed during the exchange.');
                }
            } finally {
                fclose($file);
            }
        });
    }
}
