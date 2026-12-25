<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange\Result;

/** Safe row projection without raw records or internal work data. */
class Row
{
    public function __construct(private readonly array $row)
    {
    }

    /** @return int */
    public function getPosition(): int
    {
        return (int) $this->row['row'];
    }

    /** @return string */
    public function getSku(): string
    {
        return $this->row['sku'] ?? '';
    }

    /** @return string */
    public function getAction(): string
    {
        return $this->row['action'] ?? '';
    }

    /** @return bool */
    public function getApplied(): bool
    {
        return (bool) $this->row['applied'];
    }

    /** @return bool */
    public function getHasError(): bool
    {
        return !empty($this->row['error']);
    }

    /** @return string[] */
    public function getChangedFields(): array
    {
        return array_values(array_filter(array_keys($this->row['changes'] ?? []),
            static fn ($name): bool => is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name)));
    }
}
