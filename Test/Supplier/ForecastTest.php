<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Test\Supplier;

use KramKit\ProductImport\Model\Supplier\Forecast;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\Phrase;
use Magento\InventoryApi\Api\Data\SourceInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\StockInterface;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\GetSourcesAssignedToStockOrderedByPriorityInterface;
use Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface;
use Magento\InventoryConfigurationApi\Api\Data\StockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventoryConfigurationApi\Exception\SkuIsNotAssignedToStockException;
use Magento\InventoryReservationsApi\Model\GetReservationsQuantityInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Model\GetStockItemDataInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Api\WebsiteRepositoryInterface;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Model/Supplier/Forecast.php';

final class ForecastTest extends TestCase
{
    private Forecast $forecast;

    protected function setUp(): void
    {
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getCode')->willReturn('uk');
        $websites = $this->createStub(WebsiteRepositoryInterface::class);
        $websites->method('getById')->willReturnMap([[2, $website]]);
        $stock = $this->createStub(StockInterface::class);
        $stock->method('getStockId')->willReturn(7);
        $stocks = $this->createStub(StockResolverInterface::class);
        $stocks->method('execute')->willReturnMap([['website', 'uk', $stock]]);
        $links = $this->createStub(GetSourcesAssignedToStockOrderedByPriorityInterface::class);
        $links->method('execute')->willReturnMap([[7, [
            $this->source('supplier', true),
            $this->source('warehouse', true),
            $this->source('inactive', false),
        ]]]);
        $items = $this->createStub(GetSourceItemsBySkuInterface::class);
        $items->method('execute')->willReturnMap([['DEMO', [
            $this->item('supplier', 5.0, 1),
            $this->item('warehouse', 4.0, 1),
            $this->item('inactive', 100.0, 1),
            $this->item('outside', 200.0, 1),
        ]], ['UNASSIGNED', []]]);
        $configuration = $this->createStub(StockItemConfigurationInterface::class);
        $configuration->method('getMinQty')->willReturn(1.25);
        $configuration->method('isManageStock')->willReturn(true);
        $config = $this->createStub(GetStockItemConfigurationInterface::class);
        $config->method('execute')->willReturnCallback(
            static function (string $sku, int $stockId) use ($configuration): StockItemConfigurationInterface {
                if ($sku === 'UNASSIGNED' && $stockId !== 1) {
                    throw new SkuIsNotAssignedToStockException(new Phrase('The SKU has no source item in this stock.'));
                }
                return $configuration;
            }
        );
        $indexed = $this->createStub(GetStockItemDataInterface::class);
        $indexed->method('execute')->willReturnMap([['DEMO', 7, ['quantity' => 9.0, 'is_salable' => 1]]]);
        $reservations = $this->createStub(GetReservationsQuantityInterface::class);
        $reservations->method('execute')->willReturnMap([['DEMO', 7, -2.5], ['UNASSIGNED', 7, 0.0]]);
        $products = $this->createStub(Product::class);
        $products->method('getIdBySku')->willReturnMap([['DEMO', 42], ['UNASSIGNED', 43], ['NEW', false]]);
        $products->method('getWebsiteIdsByProductIds')->willReturnMap([[[42], [42 => ['2']]], [[43], [43 => ['2']]]]);
        $defaultStock = $this->createStub(DefaultStockProviderInterface::class);
        $defaultStock->method('getId')->willReturn(1);
        $this->forecast = new Forecast($websites, $stocks, $links, $items, $config, $indexed, $reservations, $products, $defaultStock);
    }

    public function testReplacesOnlyTheTargetContributionAndAppliesReservationsOnce(): void
    {
        $result = $this->forecast->forWebsite('DEMO', 'supplier', 7.5, 2);
        self::assertSame(7, $result['stock_id']);
        self::assertSame(true, $result['source_linked']);
        self::assertSame(4.0, $result['other_sources_qty']);
        self::assertSame(9.0, $result['current_physical_qty']);
        self::assertSame(11.5, $result['projected_physical_qty']);
        self::assertSame(-2.5, $result['reserved_qty']);
        self::assertSame(5.25, $result['current_salable_qty']);
        self::assertSame(7.75, $result['projected_salable_qty']);
    }

    public function testUnlinkedAndDisabledSourcesDoNotChangeTheWebsiteStock(): void
    {
        $unlinked = $this->forecast->forWebsite('DEMO', 'outside', 9999.0, 2);
        $disabled = $this->forecast->forWebsite('DEMO', 'inactive', 9999.0, 2);
        self::assertSame(false, $unlinked['source_linked']);
        self::assertSame('no_stock_effect', $unlinked['status']);
        self::assertSame(true, $disabled['source_linked']);
        self::assertSame(false, $disabled['source_enabled']);
        self::assertSame('no_stock_effect', $disabled['status']);
        self::assertSame(5.25, $unlinked['projected_salable_qty']);
        self::assertSame(5.25, $disabled['projected_salable_qty']);
    }

    public function testExplicitOutOfStockStatusExcludesTheProposedQuantity(): void
    {
        $result = $this->forecast->forWebsite('DEMO', 'supplier', 7.5, 2, false);
        self::assertSame(false, $result['proposed_source_in_stock']);
        self::assertSame(4.0, $result['projected_physical_qty']);
        self::assertSame(0.25, $result['projected_salable_qty']);
    }

    public function testFutureProductHasNoInventedReservationEstimate(): void
    {
        $result = $this->forecast->forWebsite('NEW', 'supplier', 7.5, 2);
        self::assertSame('pending_product', $result['status']);
        self::assertNull($result['projected_salable_qty']);
    }

    public function testExistingProductCanBeForecastBeforeItsFirstNonDefaultSourceItem(): void
    {
        $result = $this->forecast->forWebsite('UNASSIGNED', 'supplier', 7.5, 2);
        self::assertSame('estimated', $result['status']);
        self::assertNull($result['current_source_in_stock']);
        self::assertSame(7.5, $result['projected_physical_qty']);
        self::assertSame(6.25, $result['projected_salable_qty']);
    }

    private function source(string $code, bool $enabled): SourceInterface
    {
        $source = $this->createStub(SourceInterface::class);
        $source->method('getSourceCode')->willReturn($code);
        $source->method('isEnabled')->willReturn($enabled);
        return $source;
    }

    private function item(string $code, float $quantity, int $status): SourceItemInterface
    {
        $item = $this->createStub(SourceItemInterface::class);
        $item->method('getSourceCode')->willReturn($code);
        $item->method('getQuantity')->willReturn($quantity);
        $item->method('getStatus')->willReturn($status);
        return $item;
    }
}
