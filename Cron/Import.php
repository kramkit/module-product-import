<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Cron;

use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Runner;
use KramKit\ProductImport\Model\Workflow\Consumer;
use Psr\Log\LoggerInterface;

class Import
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly Runner $runner,
        private readonly History $history,
        private readonly Consumer $consumer,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $this->history->prune();
        foreach ($this->profiles->due() as $id) {
            try {
                $this->runner->scheduled((int)$id, true);
            } catch (\Throwable $error) {
                $this->logger->error('Could not start product import profile {profile} ({type}).', [
                    'profile' => $id, 'type' => $error::class,
                ]);
            }
        }
        foreach ($this->history->pending(5) as $id) {
            $this->consumer->process((string)$id);
        }
    }
}
