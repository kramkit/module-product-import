<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange\Result;

/** Immutable receipt for a staged delivery. */
class Delivery
{
    public function __construct(private readonly array $delivery)
    {
    }

    /** @return int */
    public function getProfileId(): int
    {
        return (int) $this->delivery['profile_id'];
    }

    /** @return int */
    public function getRevision(): int
    {
        return (int) $this->delivery['revision'];
    }

    /** @return int */
    public function getRecords(): int
    {
        return (int) $this->delivery['records'];
    }

    /** @return string */
    public function getSha256(): string
    {
        return $this->delivery['sha256'];
    }

    /** @return int */
    public function getBytes(): int
    {
        return (int) $this->delivery['bytes'];
    }
}
