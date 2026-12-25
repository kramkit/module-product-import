<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use KramKit\ProductImport\Model\Runner;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Psr\Log\LoggerInterface;

class Consumer
{
    public function __construct(
        private readonly Runner $runner,
        private readonly Partitions $partitions,
        private readonly State $state,
        private readonly LoggerInterface $logger
    ) {
    }

    public function process(string $message): void
    {
        if (!preg_match('/^([1-9]\d{0,9})(?:\.([1-7]))?$/D', $message, $matches)) {
            return;
        }
        try {
            $this->state->emulateAreaCode(Area::AREA_ADMINHTML, fn () => isset($matches[2])
                ? $this->partitions->drain((int)$matches[1], (int)$matches[2])
                : $this->runner->work((int)$matches[1]));
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Import job {id} was unavailable ({type}). The schedule will recheck pending jobs.',
                ['id' => $message, 'type' => $e::class]
            );
        }
    }
}
