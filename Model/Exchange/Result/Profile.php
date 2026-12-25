<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange\Result;

/** Profile metadata exposed by the exchange service. */
class Profile
{
    public function __construct(private readonly array $profile)
    {
    }

    /** @return int */
    public function getId(): int
    {
        return (int) $this->profile['id'];
    }

    /** @return int */
    public function getRevision(): int
    {
        return (int) $this->profile['revision'];
    }

    /** @return string */
    public function getName(): string
    {
        return $this->profile['name'];
    }

    /** @return string */
    public function getMode(): string
    {
        return $this->profile['mode'];
    }

    /** @return int */
    public function getWebsiteId(): int
    {
        return (int) $this->profile['website_id'];
    }

    /** @return int */
    public function getStoreId(): int
    {
        return (int) $this->profile['store_id'];
    }

    /** @return string */
    public function getFormat(): string
    {
        return pathinfo($this->profile['filename'], PATHINFO_EXTENSION);
    }

    /** @return bool */
    public function getScheduled(): bool
    {
        return (bool) $this->profile['schedule'];
    }

    /** @return bool */
    public function getShadow(): bool
    {
        return (bool) $this->profile['shadow'];
    }
}
