<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Test\Unit;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Catalog\Gateway;
use Magento\Catalog\Api\BasePriceStorageInterface;
use Magento\Catalog\Api\Data\BasePriceInterface;
use Magento\Catalog\Api\Data\BasePriceInterfaceFactory;
use Magento\Catalog\Api\Data\EavAttributeInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Indexer\Product\Price\Processor as PriceIndexer;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\Catalog\Model\ProductFactory;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Type;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\InventoryApi\Api\Data\SourceInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Api\WebsiteRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class CatalogGatewayTest extends TestCase
{
    private Gateway $gateway;
    private ProductResource&MockObject $resource;
    private AdapterInterface&MockObject $connection;
    private EavConfig&MockObject $eav;
    private ProductFactory&MockObject $productFactory;
    private ProductRepositoryInterface&MockObject $products;
    private ProductAction&MockObject $action;
    private BasePriceStorageInterface&MockObject $prices;
    private BasePriceInterfaceFactory&MockObject $priceFactory;
    private PriceIndexer&MockObject $priceIndexer;
    private StoreRepositoryInterface&MockObject $stores;
    private WebsiteRepositoryInterface&MockObject $websites;
    private StoreManagerInterface&MockObject $storeManager;
    private SourceRepositoryInterface&MockObject $sources;
    private GetSourceItemsBySkuInterface&MockObject $sourceItems;
    private SourceItemInterfaceFactory&MockObject $sourceItemFactory;
    private SourceItemsSaveInterface&MockObject $saveSourceItems;

    protected function setUp(): void
    {
        $this->resource = $this->createMock(ProductResource::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->resource->method('getConnection')->willReturn($this->connection);
        $this->resource->method('getEntityTable')->willReturn('catalog_product_entity');

        $this->gateway = new Gateway(
            $this->resource,
            $this->productFactory = $this->createMock(ProductFactory::class),
            $this->products = $this->createMock(ProductRepositoryInterface::class),
            $this->action = $this->createMock(ProductAction::class),
            $this->eav = $this->createMock(EavConfig::class),
            $this->prices = $this->createMock(BasePriceStorageInterface::class),
            $this->priceFactory = $this->createMock(BasePriceInterfaceFactory::class),
            $this->priceIndexer = $this->createMock(PriceIndexer::class),
            $this->stores = $this->createMock(StoreRepositoryInterface::class),
            $this->websites = $this->createMock(WebsiteRepositoryInterface::class),
            $this->storeManager = $this->createMock(StoreManagerInterface::class),
            $this->sources = $this->createMock(SourceRepositoryInterface::class),
            $this->sourceItems = $this->createMock(GetSourceItemsBySkuInterface::class),
            $this->sourceItemFactory = $this->createMock(SourceItemInterfaceFactory::class),
            $this->saveSourceItems = $this->createMock(SourceItemsSaveInterface::class)
        );
    }

    public function testPlansNewProductWithDisabledStatusAndSelectedWebsiteWithoutSaving(): void
    {
        $this->connection->method('fetchRow')->willReturn(false);
        $website = $this->createStub(WebsiteInterface::class);
        $website->method('getId')->willReturn('6');
        $this->websites->expects(self::once())->method('getById')->with(6)->willReturn($website);
        $type = $this->getMockBuilder(Type::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getDefaultAttributeSetId'])
            ->getMock();
        $type->method('getDefaultAttributeSetId')->willReturn('4');
        $this->eav->method('getEntityType')->willReturn($type);
        $this->mockAttributes('name', 'price', 'weight', 'status');
        $draft = $this->createMock(Product::class);
        $draft->expects(self::once())->method('addData')->with([
            'name' => 'Tasse en grès', 'price' => '14.5', 'weight' => '0.3', 'status' => '2',
            'sku' => 'CUP-1', 'type_id' => 'simple', 'attribute_set_id' => 4, 'store_id' => 0,
            'website_ids' => [6], 'visibility' => 4,
        ]);
        $this->productFactory->expects(self::once())->method('create')->willReturn($draft);
        $this->resource->expects(self::once())->method('validate')->with($draft)->willReturn(true);
        $this->products->expects(self::never())->method('save');
        $this->saveSourceItems->expects(self::never())->method('execute');

        $plan = $this->gateway->plan([
            'sku' => 'CUP-1', 'name' => 'Tasse en grès', 'price' => '14.5000', 'weight' => '0.30',
        ], $this->profile('upsert'));

        self::assertSame('create', $plan['action']);
        self::assertSame(['from' => null, 'to' => '2'], $plan['changes']['status']);
        self::assertSame(6, $plan['website_id']);
    }

    public function testRejectsCaseMismatchFromACaseInsensitiveCatalogLookup(): void
    {
        $this->mockProduct();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('including case');
        $this->gateway->plan(['sku' => 'cup-1', 'price' => '12'], $this->profile('prices'));
    }

    public function testUpdatesOnlyBasePriceAndKeepsEquivalentDecimalsUnchanged(): void
    {
        $this->mockProduct();
        $this->mockAttributes('price');
        $this->resource->method('getAttributeRawValue')->with(13, 'price', 0)->willReturn('12.000000');
        $price = $this->createMock(BasePriceInterface::class);
        $price->expects(self::once())->method('setSku')->with('CUP-1');
        $price->expects(self::once())->method('setStoreId')->with(0);
        $price->expects(self::once())->method('setPrice')->with('14.5');
        $this->priceFactory->expects(self::once())->method('create')->willReturn($price);
        $this->prices->expects(self::once())->method('update')->with([$price])->willReturn([]);
        $this->priceIndexer->expects(self::once())->method('reindexRow')->with(13);
        $this->action->expects(self::never())->method('updateAttributes');
        $this->saveSourceItems->expects(self::never())->method('execute');

        $profile = $this->profile('prices');
        $same = $this->gateway->plan(['sku' => 'CUP-1', 'price' => '012.00'], $profile);
        self::assertSame('unchanged', $same['action']);
        $this->gateway->apply($same);

        $changed = $this->gateway->plan(['sku' => 'CUP-1', 'price' => '14.5000'], $profile);
        self::assertSame(['price' => ['from' => '12', 'to' => '14.5']], $changed['changes']);
        $this->gateway->apply($changed);
    }

    public function testWritesOnlyTheChangedTextToTheAssignedStoreView(): void
    {
        $this->mockProduct();
        $this->mockAttributes('name');
        $store = $this->createStub(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn('6');
        $this->stores->method('getActiveStoreById')->with(2)->willReturn($store);
        $this->resource->method('getWebsiteIdsByProductIds')->with([13])->willReturn([13 => ['6']]);
        $this->resource->method('getAttributeRawValue')->with(13, 'name', 2)->willReturn('Cup');
        $this->action->expects(self::once())->method('updateAttributes')->with([13], ['name' => 'Tasse'], 2);
        $this->products->expects(self::never())->method('save');

        $plan = $this->gateway->plan(['sku' => 'CUP-1', 'name' => 'Tasse'], $this->profile('update', 2));
        $this->gateway->apply($plan);
    }

    public function testReindexesThePriceAfterEnablingAProduct(): void
    {
        $this->mockProduct();
        $this->mockAttributes('status');
        $this->resource->method('getAttributeRawValue')->with(13, 'status', 0)->willReturn('2');
        $statusWritten = false;
        $this->action->expects(self::once())->method('updateAttributes')->with([13], ['status' => '1'], 0)
            ->willReturnCallback(function () use (&$statusWritten): ProductAction {
                $statusWritten = true;
                return $this->action;
            });
        $this->priceIndexer->expects(self::once())->method('reindexRow')->with(13)
            ->willReturnCallback(static function () use (&$statusWritten): void {
                self::assertTrue($statusWritten);
            });

        $plan = $this->gateway->plan(['sku' => 'CUP-1', 'status' => '1'], $this->profile('update'));
        $this->gateway->apply($plan);
    }

    public function testSingleStoreModeRejectsAnExplicitStoreViewWrite(): void
    {
        $this->mockProduct();
        $this->storeManager->method('hasSingleStore')->willReturn(true);
        $this->action->expects(self::never())->method('updateAttributes');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('separate store values');
        $this->gateway->plan(['sku' => 'CUP-1', 'name' => 'Tasse'], $this->profile('update', 2));
    }

    public function testAppliesAbsoluteQuantityOnlyToTheNamedSourceAndInfersStatus(): void
    {
        $this->mockProduct();
        $source = $this->createStub(SourceInterface::class);
        $source->method('getSourceCode')->willReturn('warehouse');
        $source->method('isEnabled')->willReturn(true);
        $this->sources->method('get')->with('warehouse')->willReturn($source);
        $this->sourceItems->method('execute')->with('CUP-1')->willReturn([
            $this->sourceItem('other', 100.0, 1),
            $this->sourceItem('warehouse', 3.5, 1),
        ]);
        $item = $this->createMock(SourceItemInterface::class);
        $item->expects(self::once())->method('setSourceCode')->with('warehouse');
        $item->expects(self::once())->method('setSku')->with('CUP-1');
        $item->expects(self::once())->method('setQuantity')->with(0.0);
        $item->expects(self::once())->method('setStatus')->with(0);
        $this->sourceItemFactory->expects(self::once())->method('create')->willReturn($item);
        $this->saveSourceItems->expects(self::once())->method('execute')->with([$item]);
        $this->action->expects(self::never())->method('updateAttributes');

        $plan = $this->gateway->plan(['sku' => 'CUP-1', 'source_code' => 'warehouse', 'qty' => '0.0000'], $this->profile('stock'));
        self::assertSame([
            'is_in_stock' => ['from' => '1', 'to' => '0'],
            'qty' => ['from' => '3.5', 'to' => '0'],
        ], $plan['changes']);
        $this->gateway->apply($plan);
    }

    private function mockProduct(): void
    {
        $this->connection->method('fetchRow')->willReturn([
            'entity_id' => '13', 'sku' => 'CUP-1', 'type_id' => 'simple', 'attribute_set_id' => '4',
        ]);
    }

    private function mockAttributes(string ...$fields): void
    {
        $attribute = $this->createStub(Attribute::class);
        $attribute->method('getApplyTo')->willReturn([]);
        $attribute->method('getScope')->willReturn(EavAttributeInterface::SCOPE_STORE_TEXT);
        $this->eav->method('getEntityAttributes')->willReturn(array_fill_keys($fields, $attribute));
    }

    private function profile(string $mode, int $storeId = 0): array
    {
        return ['mode' => $mode, 'store_id' => $storeId, 'website_id' => 6, 'allow_zero_price' => false];
    }

    private function sourceItem(string $source, float $quantity, int $status): SourceItemInterface
    {
        $item = $this->createStub(SourceItemInterface::class);
        $item->method('getSourceCode')->willReturn($source);
        $item->method('getQuantity')->willReturn($quantity);
        $item->method('getStatus')->willReturn($status);

        return $item;
    }
}
