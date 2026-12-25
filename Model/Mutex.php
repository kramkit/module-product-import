<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model;

use Magento\Framework\Lock\LockManagerInterface;

class Mutex
{
    public function __construct(private readonly LockManagerInterface $locks)
    {
    }

    public function exclusive(callable $operation, string $scope = 'settings'): mixed
    {
        $name = 'kramkit_import_' . $scope;
        if (!$this->locks->lock($name, 0)) {
            throw new \InvalidArgumentException('This import resource is busy. Try again shortly.');
        }
        try {
            return $operation();
        } finally {
            $this->locks->unlock($name);
        }
    }
}
