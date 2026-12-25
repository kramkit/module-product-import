<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Integration;

use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class Companions
{
    public function __construct(
        private readonly Manager $modules,
        private readonly ObjectManagerInterface $objects,
        private readonly LoggerInterface $logger
    ) {
    }

    public function enabled(string $module): bool
    {
        return $this->modules->isEnabled('KramKit_' . $module);
    }

    public function service(string $class): object
    {
        return $this->objects->get($class);
    }

    /** Capture only fixed diagnostic context because exceptions may contain connector data. */
    public function safely(string $companion, string $entity, int $id, callable $work): void
    {
        try {
            if ($this->enabled($companion)) {
                $work();
            }
        } catch (Throwable $error) {
            $this->logger->warning('Product Import companion {companion} could not process {entity} #{id} ({type}).', [
                'companion' => $companion,
                'entity' => $entity,
                'id' => $id,
                'type' => $error::class,
            ]);
        }
    }
}
