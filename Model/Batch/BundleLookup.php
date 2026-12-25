<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Batch;

use Magento\Bundle\Model\Product\Type;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryCatalogApi\Model\GetProductIdsBySkusInterface;

final class BundleLookup
{
    public function __construct(
        private readonly LockedUpdates $updates,
        private readonly GetProductIdsBySkusInterface $products,
        private readonly Type $bundles
    ) {
    }

    public function withoutParents(array $children): bool
    {
        try {
            $ids = $this->products->execute(array_map('strval', array_keys($children)));
        } catch (NoSuchEntityException) {
            return false;
        }
        foreach ($children as $sku => $expected) {
            if ((int)($ids[$sku] ?? 0) !== $expected) {
                return false;
            }
        }
        return !$this->bundles->getParentIdsByChild(array_values($children));
    }

    public function aroundExecute(object $subject, callable $proceed, string $sku): array
    {
        return $this->updates->noBundle($subject, $sku, $this) ? [] : $proceed($sku);
    }
}
