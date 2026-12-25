<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

use KramKit\ProductImport\Model\Feed\LocalFile;

/** Keep only offsets and sort keys in PHP. The temporary file is closed at the end of the proposal. */
final class OfferStream implements \IteratorAggregate, \Countable
{
    private $handle;
    private array $sorted = [];
    private array $bySku = [];

    public function __construct()
    {
        $this->handle = LocalFile::temporary();
    }

    public function append(array $offer): void
    {
        $offset = ftell($this->handle);
        if ($offset === false) {
            throw new \RuntimeException('Cannot determine the position in the supplier spool.');
        }
        $key = $offer['supplier_sku'] . "\0" . $offer['ean'];
        LocalFile::write($this->handle, json_encode($offer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n");
        $this->sorted[$key] = $offset;
        $this->bySku[$offer['sku']][$key] = $offset;
    }

    public function discard(string $sku, string $key): void
    {
        unset($this->sorted[$key], $this->bySku[$sku][$key]);
        if (empty($this->bySku[$sku])) {
            unset($this->bySku[$sku]);
        }
    }

    public function count(): int
    {
        return count($this->sorted);
    }

    public function skus(): array
    {
        return array_map('strval', array_keys($this->bySku));
    }

    public function select(array $skus): array
    {
        $offsets = [];
        foreach ($skus as $sku) {
            $offsets += $this->bySku[$sku] ?? [];
        }
        ksort($offsets, SORT_STRING);
        return array_map($this->read(...), array_values($offsets));
    }

    public function getIterator(): \Traversable
    {
        ksort($this->sorted, SORT_STRING);
        foreach ($this->sorted as $offset) {
            yield $this->read($offset);
        }
    }

    private function read(int $offset): array
    {
        if (fseek($this->handle, $offset) !== 0 || ($line = fgets($this->handle)) === false) {
            throw new \RuntimeException('Cannot read the supplier spool.');
        }
        return json_decode($line, true, 8, JSON_THROW_ON_ERROR);
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }
}
