<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange\Result;

/** Run counters and timestamps exposed by the exchange service. */
class Run
{
    public function __construct(private readonly array $run)
    {
    }

    /** @return int */
    public function getId(): int
    {
        return (int) $this->run['id'];
    }

    /** @return int */
    public function getProfileId(): int
    {
        return (int) $this->run['profile_id'];
    }

    /** @return int */
    public function getRevision(): int
    {
        return (int) $this->run['revision'];
    }

    /** @return string */
    public function getKind(): string
    {
        return $this->run['kind'];
    }

    /** @return string */
    public function getStatus(): string
    {
        return $this->run['status'];
    }

    /** @return string */
    public function getCreatedAt(): string
    {
        return $this->run['created_at'];
    }

    /** @return string */
    public function getFinishedAt(): string
    {
        return $this->run['finished_at'] ?? '';
    }

    /** @return int */
    public function getPreviewId(): int
    {
        return (int) ($this->run['preview_id'] ?? 0);
    }

    /** @return int */
    public function getTotal(): int
    {
        return (int) $this->run['total'];
    }

    /** @return int */
    public function getCreated(): int
    {
        return (int) $this->run['created'];
    }

    /** @return int */
    public function getUpdated(): int
    {
        return (int) $this->run['updated'];
    }

    /** @return int */
    public function getUnchanged(): int
    {
        return (int) $this->run['unchanged'];
    }

    /** @return int */
    public function getQuarantined(): int
    {
        return (int) $this->run['quarantined'];
    }

    /** @return int */
    public function getErrors(): int
    {
        return (int) $this->run['errors'];
    }

    /** @return int */
    public function getApplied(): int
    {
        return (int) $this->run['applied'];
    }
}
