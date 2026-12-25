<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Catalog;

use InvalidArgumentException;
use Magento\Catalog\Api\BasePriceStorageInterface;
use Magento\Catalog\Api\Data\BasePriceInterfaceFactory;
use Magento\Catalog\Api\Data\EavAttributeInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Indexer\Product\Price\Processor as PriceIndexer;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\Catalog\Model\Product\Attribute\Backend\Sku;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ProductFactory;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Api\WebsiteRepositoryInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreIsInactiveException;
use Magento\Store\Model\StoreManagerInterface;

class Gateway
{
    private const CATALOG_FIELDS = ['name', 'price', 'weight', 'status', 'description', 'short_description'];
    private const TEXT_FIELDS = ['name', 'description', 'short_description'];

    public function __construct(
        private readonly ProductResource $productResource,
        private readonly ProductFactory $productFactory,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductAction $productAction,
        private readonly EavConfig $eavConfig,
        private readonly BasePriceStorageInterface $prices,
        private readonly BasePriceInterfaceFactory $priceFactory,
        private readonly PriceIndexer $priceIndexer,
        private readonly StoreRepositoryInterface $stores,
        private readonly WebsiteRepositoryInterface $websites,
        private readonly StoreManagerInterface $storeManager,
        private readonly SourceRepositoryInterface $sources,
        private readonly GetSourceItemsBySkuInterface $sourceItems,
        private readonly SourceItemInterfaceFactory $sourceItemFactory,
        private readonly SourceItemsSaveInterface $saveSourceItems
    ) {
    }

    /**
     * Plan changes from normalized import fields without writing to the catalog.
     */
    public function plan(array $fields, array $profile): array
    {
        $sku = $fields['sku'];
        if ($sku === '0') {
            throw new InvalidArgumentException('Magento does not accept a SKU of 0.');
        }
        if (mb_strlen($sku) > Sku::SKU_MAX_LENGTH) {
            throw new InvalidArgumentException('The SKU may contain at most 64 characters.');
        }

        $storeId = (int) $profile['store_id'];
        $product = $this->findSimpleProduct($sku);
        $productId = $product['id'] ?? null;
        $catalogValues = $this->catalogValues($fields, (bool) $profile['allow_zero_price']);
        $websiteId = null;

        if ($product === null) {
            if ($profile['mode'] !== 'upsert' || $storeId !== Store::DEFAULT_STORE_ID) {
                throw new InvalidArgumentException('The SKU must already exist for this import mode and scope.');
            }
            if (!isset($catalogValues['name'], $catalogValues['price'], $catalogValues['weight'])) {
                throw new InvalidArgumentException('A new simple product requires name, price, and weight.');
            }
            $websiteId = (int) $profile['website_id'];
            $this->validateWebsite($websiteId);
            $attributeSetId = (int) $this->eavConfig->getEntityType(Product::ENTITY)->getDefaultAttributeSetId();
            $catalogValues += ['status' => (string) Status::STATUS_DISABLED];
        } else {
            $attributeSetId = $product['attribute_set_id'];
            if ($storeId !== Store::DEFAULT_STORE_ID) {
                $websiteId = $this->validateStore($storeId, $productId);
            }
        }

        $this->validateAttributes($catalogValues, $attributeSetId, $storeId);
        if ($productId === null) {
            $draft = $this->newProduct($sku, $catalogValues, $attributeSetId, $websiteId);
            try {
                $valid = $this->productResource->validate($draft);
            } catch (LocalizedException $exception) {
                throw new InvalidArgumentException('Magento rejected the new product attributes.', 0, $exception);
            }
            if ($valid !== true) {
                throw new InvalidArgumentException('Magento rejected the new product attributes.');
            }
        }

        $changes = [];
        foreach ($catalogValues as $field => $value) {
            $before = $productId === null ? null : $this->readAttribute($productId, $field, $storeId);
            if ($before !== $value) {
                $changes[$field] = ['from' => $before, 'to' => $value];
            }
        }

        $inventory = isset($fields['qty']) ? $this->planInventory($sku, $productId, $fields, $changes) : null;
        ksort($changes);

        return [
            'action' => $productId === null ? 'create' : ($changes !== [] ? 'update' : 'unchanged'),
            'changes' => $changes,
            'sku' => $sku,
            'product_id' => $productId,
            'store_id' => $storeId,
            'website_id' => $websiteId,
            'attribute_set_id' => $attributeSetId,
            'inventory' => $inventory,
        ];
    }

    public function apply(array $plan): void
    {
        if ($plan['action'] === 'unchanged') {
            return;
        }

        $sku = $plan['sku'];
        $product = $this->findSimpleProduct($sku);
        $productId = $product['id'] ?? null;
        $storeId = $plan['store_id'];
        $websiteId = $plan['website_id'];
        $attributeSetId = $plan['attribute_set_id'];
        if ($productId !== $plan['product_id'] || ($product !== null && $product['attribute_set_id'] !== $attributeSetId)) {
            throw new InvalidArgumentException('The catalog product changed after preview.');
        }
        if ($storeId !== Store::DEFAULT_STORE_ID && $this->validateStore($storeId, $productId) !== $websiteId) {
            throw new InvalidArgumentException('The store scope changed after preview.');
        }

        $changes = $plan['changes'];
        $inventory = $plan['inventory'];
        $writeInventory = $inventory !== null && (isset($changes['qty']) || isset($changes['is_in_stock']));
        if ($writeInventory) {
            $this->validateSource($inventory['source_code']);
        }

        $catalogValues = array_map(
            static fn (array $change): string => $change['to'],
            array_intersect_key($changes, array_flip(self::CATALOG_FIELDS))
        );

        if ($productId === null) {
            $this->validateWebsite($websiteId);
            $draft = $this->newProduct($sku, $catalogValues, $attributeSetId, $websiteId);
            $saved = $this->products->save($draft);
            if ($saved->getSku() !== $sku || !$saved->getId()) {
                throw new InvalidArgumentException('Magento could not create the exact requested SKU.');
            }
        } else {
            $this->updateCatalog($productId, $sku, $storeId, $catalogValues);
        }

        if ($writeInventory) {
            $item = $this->sourceItemFactory->create();
            $item->setSku($sku);
            $item->setSourceCode($inventory['source_code']);
            $item->setQuantity((float) $inventory['qty']);
            $item->setStatus((int) $inventory['is_in_stock']);
            $this->saveSourceItems->execute([$item]);
        }

        if ($productId !== null && (isset($catalogValues['price']) || isset($catalogValues['status']))) {
            $this->priceIndexer->reindexRow($productId);
        }
    }

    private function findSimpleProduct(string $sku): ?array
    {
        $connection = $this->productResource->getConnection();
        $query = $connection->select()
            ->from($this->productResource->getEntityTable(), ['entity_id', 'sku', 'type_id', 'attribute_set_id'])
            ->where('sku = ?', $sku);
        $data = $connection->fetchRow($query);
        if (!$data) {
            return null;
        }
        if ($data['sku'] !== $sku) {
            throw new InvalidArgumentException('The SKU must match the existing catalog SKU exactly, including case.');
        }
        if ($data['type_id'] !== Type::TYPE_SIMPLE) {
            throw new InvalidArgumentException('Only simple products are supported.');
        }

        return ['id' => (int) $data['entity_id'], 'attribute_set_id' => (int) $data['attribute_set_id']];
    }

    private function validateWebsite(int $websiteId): void
    {
        try {
            if ($websiteId > 0 && (int) $this->websites->getById($websiteId)->getId() === $websiteId) {
                return;
            }
        } catch (NoSuchEntityException) {
            // Report the same validation error for all invalid website IDs.
        }
        throw new InvalidArgumentException('Select a valid storefront website for new products.');
    }

    private function validateStore(int $storeId, int $productId): int
    {
        if ($this->storeManager->hasSingleStore()) {
            throw new InvalidArgumentException('Store-view imports require Magento to allow separate store values.');
        }
        try {
            $store = $this->stores->getActiveStoreById($storeId);
        } catch (NoSuchEntityException | StoreIsInactiveException) {
            throw new InvalidArgumentException('Select an active store view.');
        }
        $websiteId = (int) $store->getWebsiteId();
        $websites = $this->productResource->getWebsiteIdsByProductIds([$productId]);
        if ($websiteId <= 0 || !in_array($websiteId, array_map('intval', $websites[$productId] ?? []), true)) {
            throw new InvalidArgumentException('The product must already belong to the selected store view’s website.');
        }

        return $websiteId;
    }

    private function catalogValues(array $fields, bool $allowZeroPrice): array
    {
        $values = array_intersect_key($fields, array_flip(self::CATALOG_FIELDS));
        foreach (['price', 'weight'] as $field) {
            if (isset($values[$field])) {
                $values[$field] = $this->decimalInput($values[$field], $field, 14, 6);
            }
        }
        if (($values['price'] ?? null) === '0' && !$allowZeroPrice) {
            throw new InvalidArgumentException('A zero price requires the profile to allow zero prices.');
        }
        if (isset($values['name']) && mb_strlen($values['name']) > 255) {
            throw new InvalidArgumentException('The product name may contain at most 255 characters.');
        }
        foreach (['description', 'short_description'] as $field) {
            if (isset($values[$field]) && strlen($values[$field]) > 65535) {
                throw new InvalidArgumentException('The product description exceeds the Magento field size.');
            }
        }

        return $values;
    }

    private function validateAttributes(array $values, int $attributeSetId, int $storeId): void
    {
        if ($values === []) {
            return;
        }
        if ($attributeSetId <= 0) {
            throw new InvalidArgumentException('Configure a valid product attribute set before importing catalog fields.');
        }
        $attributes = $this->eavConfig->getEntityAttributes(Product::ENTITY, new DataObject([
            'attribute_set_id' => $attributeSetId,
            'store_id' => $storeId,
        ]));
        foreach (array_keys($values) as $field) {
            $attribute = $attributes[$field] ?? null;
            if ($attribute === null) {
                throw new InvalidArgumentException(sprintf('The product attribute set does not contain %s.', $field));
            }
            $appliesTo = $attribute->getApplyTo();
            if ($appliesTo !== [] && !in_array(Type::TYPE_SIMPLE, $appliesTo, true)) {
                throw new InvalidArgumentException(sprintf('The %s attribute does not apply to simple products.', $field));
            }
            if (
                $storeId !== Store::DEFAULT_STORE_ID
                && (!in_array($field, self::TEXT_FIELDS, true) || $attribute->getScope() !== EavAttributeInterface::SCOPE_STORE_TEXT)
            ) {
                throw new InvalidArgumentException(sprintf('The %s attribute cannot be updated for one store view.', $field));
            }
        }
    }

    private function readAttribute(int $productId, string $field, int $storeId): ?string
    {
        $value = $this->productResource->getAttributeRawValue($productId, $field, $storeId);
        if (!is_scalar($value) || $value === false) {
            return null;
        }

        return in_array($field, ['price', 'weight'], true)
            ? $this->normalizeDecimal((string) $value)
            : (string) $value;
    }

    private function planInventory(string $sku, ?int $productId, array $fields, array &$changes): array
    {
        $sourceCode = $fields['source_code'] ?? '';
        $this->validateSource($sourceCode);
        $qty = $this->decimalInput($fields['qty'], 'qty', 8, 4);
        $status = $fields['is_in_stock'] ?? ($qty === '0' ? '0' : '1');
        $currentQty = null;
        $currentStatus = null;
        if ($productId !== null) {
            foreach ($this->sourceItems->execute($sku) as $item) {
                if ($item->getSourceCode() === $sourceCode) {
                    $currentQty = $this->normalizeDecimal(number_format((float) $item->getQuantity(), 4, '.', ''));
                    $currentStatus = (string) $item->getStatus();
                    break;
                }
            }
        }
        if ($currentQty !== $qty) {
            $changes['qty'] = ['from' => $currentQty, 'to' => $qty];
        }
        if ($currentStatus !== $status) {
            $changes['is_in_stock'] = ['from' => $currentStatus, 'to' => $status];
        }

        return ['source_code' => $sourceCode, 'qty' => $qty, 'is_in_stock' => $status];
    }

    private function validateSource(string $sourceCode): void
    {
        try {
            $source = $sourceCode !== '' ? $this->sources->get($sourceCode) : null;
        } catch (NoSuchEntityException) {
            $source = null;
        }
        if ($source === null || $source->getSourceCode() !== $sourceCode || $source->isEnabled() !== true) {
            throw new InvalidArgumentException('Quantity requires the exact code of an enabled inventory source.');
        }
    }

    private function decimalInput(string $value, string $field, int $integerDigits, int $fractionDigits): string
    {
        if (preg_match('/^\d+(?:\.\d+)?$/D', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('The %s value must be a nonnegative decimal.', $field));
        }
        $normalized = $this->normalizeDecimal($value);
        [$integer, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');
        if (strlen($integer) > $integerDigits || strlen($fraction) > $fractionDigits) {
            throw new InvalidArgumentException(sprintf('The %s value exceeds Magento’s supported decimal precision.', $field));
        }

        return $normalized;
    }

    private function normalizeDecimal(string $value): string
    {
        [$integer, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $integer = ltrim($integer, '0') ?: '0';
        $fraction = rtrim($fraction, '0');

        return $integer . ($fraction === '' ? '' : '.' . $fraction);
    }

    private function newProduct(string $sku, array $values, int $attributeSetId, int $websiteId): Product
    {
        $product = $this->productFactory->create();
        $product->addData($values + [
            'sku' => $sku,
            'type_id' => Type::TYPE_SIMPLE,
            'attribute_set_id' => $attributeSetId,
            'store_id' => Store::DEFAULT_STORE_ID,
            'website_ids' => [$websiteId],
            'visibility' => Visibility::VISIBILITY_BOTH,
        ]);

        return $product;
    }

    private function updateCatalog(int $productId, string $sku, int $storeId, array $values): void
    {
        if (isset($values['price'])) {
            $price = $this->priceFactory->create();
            $price->setSku($sku);
            $price->setStoreId(Store::DEFAULT_STORE_ID);
            $price->setPrice($values['price']);
            if ($this->prices->update([$price]) !== []) {
                throw new InvalidArgumentException('Magento rejected the base price update.');
            }
            unset($values['price']);
        }
        if ($values === []) {
            return;
        }

        // Magento's single-store mass action deletes existing scoped values for the updated attributes.
        // An explicit store-0 import must preserve these overrides.
        $preserveOverrides = $storeId === Store::DEFAULT_STORE_ID && $this->storeManager->hasSingleStore();
        if ($preserveOverrides) {
            $this->storeManager->setIsSingleStoreModeAllowed(false);
        }
        try {
            $this->productAction->updateAttributes([$productId], $values, $storeId);
        } finally {
            if ($preserveOverrides) {
                $this->storeManager->setIsSingleStoreModeAllowed(true);
            }
        }
    }
}
