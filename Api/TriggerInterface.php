<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Api;

interface TriggerInterface
{
    /**
     * Queue a previously configured delivery, once per profile and event.
     *
     * @param int $profileId
     * @param string $eventId
     * @return int
     */
    public function trigger(int $profileId, string $eventId): int;
}
