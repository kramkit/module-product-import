<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Cron;

use KramKit\ProductImport\Model\Automation\Engine;
use KramKit\ProductImport\Model\Automation\Storage;
use Psr\Log\LoggerInterface;
use Throwable;

class Automation
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Engine $engine,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $now = time();
        foreach ($this->storage->due($now) as $workflow) {
            try {
                $this->engine->enqueue((int)$workflow, 'cron', $now, true);
            } catch (Throwable $error) {
                $this->logger->warning('Could not schedule product import workflow {id} ({type}).', [
                    'id' => $workflow, 'type' => $error::class,
                ]);
            }
        }
        foreach ($this->storage->ready($now) as $run) {
            try {
                $this->engine->tick((int)$run['id'], (int)$run['workflow_id'], $now);
            } catch (Throwable $error) {
                $this->logger->warning('Could not advance product import workflow run {id} ({type}).', [
                    'id' => $run['id'], 'type' => $error::class,
                ]);
            }
        }
        if ((int)gmdate('i', $now) === 0) {
            $this->storage->prune($now);
        }
    }
}
