<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Supplier;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\GetSourcesAssignedToStockOrderedByPriorityInterface;
use Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface;
use Magento\InventoryConfigurationApi\Api\Data\StockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Exception\SkuIsNotAssignedToStockException;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Model\GetStockItemDataInterface;
use Magento\Store\Api\WebsiteRepositoryInterface;

class Forecast
{
    public function __construct(
        private readonly WebsiteRepositoryInterface $websites,
        private readonly StockResolverInterface $stocks,
        private readonly GetSourcesAssignedToStockOrderedByPriorityInterface $links,
        private readonly GetSourceItemsBySkuInterface $items,
        private readonly GetStockItemConfigurationInterface $configuration,
        private readonly GetStockItemDataInterface $indexedItems,
        private readonly GetReservationsQuantityInterface $reservations,
        private readonly ProductResource $products,
        private readonly DefaultStockProviderInterface $defaultStock
    ) {
    }

    public function scope(int $websiteId): array
    {
        if ($websiteId <= 0) {
            throw new \InvalidArgumentException('Choose a storefront website for the stock forecast.');
        }
        try {
            $website = $this->websites->getById($websiteId);
            $stock = $this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, (string) $website->getCode());
            $stockId = (int) $stock->getStockId();
            $sources = [];
            foreach ($this->links->execute($stockId) as $source) {
                $sources[(string) $source->getSourceCode()] = $source->isEnabled();
            }
        } catch (LocalizedException $e) {
            throw new \InvalidArgumentException('Magento could not resolve the inventory stock and sources for that website.', 0, $e);
        }
        return ['website_id' => $websiteId, 'website_code' => (string) $website->getCode(), 'stock_id' => $stockId, 'sources' => $sources,
            'base_currency' => method_exists($website, 'getBaseCurrencyCode') ? (string) $website->getBaseCurrencyCode() : ''];
    }

    public function forWebsite(string $sku, string $sourceCode, float $quantity, int $websiteId, ?bool $inStock = null): array
    {
        try {
            return $this->estimate($sku, $sourceCode, $quantity, $this->scope($websiteId), $inStock);
        } catch (\InvalidArgumentException $e) {
            return [
                'website_id' => $websiteId,
                'sku' => $sku,
                'source_code' => $sourceCode,
                'status' => 'unavailable',
                'limitations' => [$e->getMessage()],
            ];
        }
    }

    public function estimate(string $sku, string $sourceCode, float $quantity, array $scope, ?bool $inStock = null): array
    {
        $stockId = $scope['stock_id'];
        $linked = array_key_exists($sourceCode, $scope['sources']);
        $enabled = $scope['sources'][$sourceCode] ?? false;
        $proposedInStock = $inStock ?? ($quantity > 0);
        $result = [
            'sku' => $sku,
            'website_id' => $scope['website_id'],
            'website_code' => $scope['website_code'],
            'stock_id' => $stockId,
            'source_code' => $sourceCode,
            'source_linked' => $linked,
            'source_enabled' => $enabled,
            'proposed_source_qty' => $quantity,
            'proposed_source_in_stock' => $proposedInStock,
            'current_salable_qty' => null,
            'projected_salable_qty' => null,
        ];
        if (!is_finite($quantity) || $quantity < 0.0) {
            throw new \InvalidArgumentException('The proposed source quantity must be finite and nonnegative.');
        }

        $productId = $this->products->getIdBySku($sku);
        if (!$productId) {
            return $result + ['status' => 'pending_product', 'limitations' => ['Magento has no existing product or stock configuration for this SKU.']];
        }
        $websiteIds = $this->products->getWebsiteIdsByProductIds([(int) $productId]);
        if (!in_array($scope['website_id'], array_map('intval', $websiteIds[$productId] ?? []), true)) {
            return $result + ['status' => 'outside_website', 'limitations' => ['The SKU is outside the selected Magento website.']];
        }

        try {
            $sourceItems = $this->items->execute($sku);
            $configuration = $this->stockConfiguration($sku, $stockId);
            $indexed = $this->indexedItems->execute($sku, $stockId);
            $reserved = $this->reservations->execute($sku, $stockId);
        } catch (LocalizedException $e) {
            return $result + ['status' => 'unavailable', 'limitations' => ['Magento stock configuration or inventory data is unavailable for this SKU.']];
        }

        $rawSource = $currentContribution = $otherContribution = 0.0;
        $currentSourceStatus = null;
        foreach ($sourceItems as $item) {
            $code = (string) $item->getSourceCode();
            $qty = (float) $item->getQuantity();
            $status = $item->getStatus() === SourceItemInterface::STATUS_IN_STOCK;
            $contribution = ($scope['sources'][$code] ?? false) && $status ? $qty : 0.0;
            if ($code === $sourceCode) {
                $rawSource = $qty;
                $currentContribution = $contribution;
                $currentSourceStatus = $status;
            } else {
                $otherContribution += $contribution;
            }
        }
        $min = $configuration->getMinQty();
        $manageStock = $configuration->isManageStock();
        $backorders = $configuration->getBackorders() !== StockItemConfigurationInterface::BACKORDERS_NO;
        $currentPhysical = $currentContribution + $otherContribution;
        $replacement = $linked && $enabled && $proposedInStock ? $quantity : 0.0;
        $projectedPhysical = $otherContribution + $replacement;
        $indexedQty = $indexed === null ? null : (float) $indexed[GetStockItemDataInterface::QUANTITY];
        $indexedSalable = $indexed !== null && (bool) $indexed[GetStockItemDataInterface::IS_SALABLE];
        $currentSalable = $indexedSalable ? $this->net((float) $indexedQty, $reserved, $min) : 0.0;
        $projectedAfterReservations = $this->net($projectedPhysical, $reserved, $min);
        $limitations = ['The forecast uses reservations captured at preview time. Indexers, concurrent orders and checkout rules can change live availability.'];
        if (!$linked || !$enabled) {
            $limitations[] = 'The source has no effect on the selected website stock because it is unlinked or disabled.';
        }
        if (!$manageStock || $backorders) {
            $limitations[] = 'Stock management or backorder settings can allow sales beyond the estimated quantity.';
        }
        if ($indexedQty === null || abs($indexedQty - $currentPhysical) > 0.00005) {
            $limitations[] = 'The stock index and enabled, in-stock source quantities differ at preview time.';
        }
        return array_replace($result, [
            'status' => $linked && $enabled ? 'estimated' : 'no_stock_effect',
            'current_source_qty' => $rawSource,
            'current_source_in_stock' => $currentSourceStatus,
            'other_sources_qty' => round($otherContribution, 4),
            'current_physical_qty' => round($currentPhysical, 4),
            'projected_physical_qty' => round($projectedPhysical, 4),
            'reserved_qty' => $reserved,
            'out_of_stock_threshold' => $min,
            'manage_stock' => $manageStock,
            'backorders' => $backorders,
            'indexed_qty' => $indexedQty,
            'indexed_salable' => $indexedSalable,
            'current_salable_qty' => $currentSalable,
            'projected_after_reservations' => $projectedAfterReservations,
            'projected_salable_qty' => !$linked || !$enabled ? $currentSalable : max(0.0, $projectedAfterReservations),
            'limitations' => $limitations,
        ]);
    }

    public function replaceProposal(array $forecast, float $quantity, bool $inStock): array
    {
        $forecast['proposed_source_qty'] = $quantity;
        $forecast['proposed_source_in_stock'] = $inStock;
        if ($forecast['status'] !== 'estimated') {
            return $forecast;
        }
        $physical = $forecast['other_sources_qty'] + ($inStock ? $quantity : 0.0);
        $net = $this->net($physical, $forecast['reserved_qty'], $forecast['out_of_stock_threshold']);
        return array_replace($forecast, [
            'projected_physical_qty' => round($physical, 4),
            'projected_after_reservations' => $net,
            'projected_salable_qty' => max(0.0, $net),
        ]);
    }

    private function stockConfiguration(string $sku, int $stockId): StockItemConfigurationInterface
    {
        try {
            return $this->configuration->execute($sku, $stockId);
        } catch (SkuIsNotAssignedToStockException) {
            // A first source item can assign an existing product to this stock. Its product settings already exist.
            return $this->configuration->execute($sku, $this->defaultStock->getId());
        }
    }

    private function net(float $physical, float $reserved, float $min): float
    {
        return round($physical + $reserved - $min, 4);
    }
}
