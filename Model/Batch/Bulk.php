<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Batch;

use InvalidArgumentException;
use Magento\Catalog\Api\BasePriceStorageInterface;
use Magento\Catalog\Api\Data\BasePriceInterfaceFactory;
use Magento\Catalog\Model\Indexer\Product\Price\Processor;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Eav\Model\Config;
use Magento\Framework\App\ResourceConnection;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;

/** Narrow bulk reads for default base prices and physical source items. */
class Bulk
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ProductResource $products,
        private readonly Config $eav,
        private readonly SourceItemInterfaceFactory $itemFactory,
        private readonly SourceItemsSaveInterface $items,
        private readonly BasePriceInterfaceFactory $priceFactory,
        private readonly BasePriceStorageInterface $prices,
        private readonly Processor $priceIndexer,
        private readonly LockedUpdates $updates
    ) {
    }

    public function load(array $records, bool $lock = false): array
    {
        $skus = array_values(array_unique(array_column($records, 'sku')));
        if (!$skus) {
            return [];
        }
        $db = $this->resource->getConnection();
        $link = $this->products->getLinkField();
        $query = $db->select()->from($this->products->getEntityTable(), ['sku','entity_id','type_id','linked' => $link])
            ->where('sku IN (?)', $skus)->order('entity_id ASC')->forUpdate($lock);
        $products = $db->fetchAssoc($query);
        $data = ['products' => $products, 'locked' => $lock];
        if (array_column($records, 'price') && $products) {
            $attribute = $this->eav->getAttribute(Product::ENTITY, 'price');
            $eligible = $lock && $link === 'entity_id' && $attribute->isScopeGlobal()
                && $attribute->getBackendTable() === $this->resource->getTableName('catalog_product_entity_decimal');
            $query = $db->select()->from($attribute->getBackendTable(), $eligible ? [$link,'value','value_id'] : [$link,'value'])
                ->where('store_id = 0')->where('attribute_id = ?', $attribute->getAttributeId())
                ->where($link . ' IN (?)', array_column($products, 'linked'))->forUpdate($lock);
            if ($eligible) {
                $data['attribute'] = $attribute->getAttributeId();
                foreach ($db->fetchAll($query) as $row) {
                    $data['prices'][$row[$link]] = $row['value'];
                    $data['price_ids'][$row[$link]] = $row['value_id'];
                }
            } else {
                $data['prices'] = $db->fetchPairs($query);
            }
        }
        $sources = array_values(array_unique(array_column($records, 'source_code')));
        if ($sources) {
            $sourceQuery = $db->select()->from($this->resource->getTableName('inventory_source'), ['source_code','enabled'])
                ->where('source_code IN (?)', $sources);
            $data['sources'] = $db->fetchPairs((string)$sourceQuery . ($lock ? ' LOCK IN SHARE MODE' : ''));
            $columns = ['sku','source_code','quantity','status'];
            if ($lock) {
                $columns[] = 'source_item_id';
            }
            $query = $db->select()->from($this->resource->getTableName('inventory_source_item'), $columns);
            if (count($sources) === 1 || count($sources) * count($skus) <= count($records)) {
                $query->where('sku IN (?)', $skus)->where('source_code IN (?)', $sources);
            } else {
                $groups = [];
                foreach ($records as $record) {
                    if (isset($record['source_code'])) {
                        $groups[$record['source_code']][] = $record['sku'];
                    }
                }
                ksort($groups, SORT_STRING);
                foreach ($groups as $source => $members) {
                    $query->orWhere($db->quoteInto('source_code = ?', (string)$source)
                        . ' AND ' . $db->quoteInto('sku IN (?)', $members));
                }
            }
            $query->forUpdate($lock);
            foreach ($db->fetchAll($query) as $item) {
                $data['items'][$item['sku']][$item['source_code']] = $item;
            }
        }
        return $data;
    }

    public function plan(array $fields, array $data): array
    {
        $sku = $fields['sku'];
        $product = $data['products'][$sku] ?? null;
        if (!$product || $sku === '0' || !in_array($product['type_id'], ['simple','virtual','downloadable'], true)) {
            throw new InvalidArgumentException('Use the exact SKU of an existing simple, virtual or downloadable product.');
        }
        $before = $after = [];
        if (isset($fields['price'])) {
            $before['price'] = $this->decimal($data['prices'][$product['linked']] ?? null);
            $after['price'] = $this->decimal($fields['price']);
        }
        if (isset($fields['qty'])) {
            $source = $fields['source_code'];
            if (empty($data['sources'][$source])) {
                throw new InvalidArgumentException('Select an enabled inventory source with its exact code.');
            }
            $item = $data['items'][$sku][$source] ?? [];
            $before['qty'] = $this->decimal($item['quantity'] ?? null);
            $before['is_in_stock'] = isset($item['status']) ? (string)$item['status'] : null;
            $after['qty'] = $this->decimal($fields['qty']);
            $after['is_in_stock'] = $fields['is_in_stock'] ?? ($after['qty'] === '0' ? '0' : '1');
        }
        $changes = [];
        foreach ($after as $key => $value) {
            if ($before[$key] !== $value) {
                $changes[$key] = ['from' => $before[$key],'to' => $value];
            }
        }
        return ['sku' => $sku,'product_id' => (int)$product['entity_id'],'type' => $product['type_id'],
            'action' => $changes ? 'update' : 'unchanged','changes' => $changes,'before' => $before,'after' => $after,
            'source_code' => $fields['source_code'] ?? ''];
    }

    public function write(array $plans, array $locked = []): void
    {
        $items = $prices = $ids = [];
        foreach ($plans as $plan) {
            $changes = $plan['changes'];
            if (isset($changes['price'])) {
                $price = $this->priceFactory->create();
                $price->setSku($plan['sku']);
                $price->setPrice($changes['price']['to']);
                $price->setStoreId(0);
                $prices[] = $price;
                $ids[] = $plan['product_id'];
            }
            if (isset($changes['qty']) || isset($changes['is_in_stock'])) {
                $item = $this->itemFactory->create();
                $item->setSourceCode($plan['source_code']);
                $item->setSku($plan['sku']);
                $item->setQuantity((float)$plan['after']['qty']);
                $item->setStatus((int)$plan['after']['is_in_stock']);
                $items[] = $item;
            }
        }
        $this->updates->during($locked, $prices, $items, function () use ($prices, $items): void {
            // Keep each price request within Magento's product ID locator cache.
            foreach ($this->updates->disabled() ? [$prices] : array_chunk($prices, 1000) as $chunk) {
                if ($chunk && $this->prices->update($chunk)) {
                    throw new InvalidArgumentException('Magento rejected one or more base prices. No part of this batch was committed.');
                }
            }
            if ($items) {
                $this->items->execute($items);
            }
        });
        if ($ids) {
            $this->priceIndexer->reindexList($ids);
        }
    }

    private function decimal(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        [$whole,$fraction] = array_pad(explode('.', $value, 2), 2, '');
        $fraction = rtrim($fraction, '0');
        return (ltrim($whole, '0') ?: '0') . ($fraction === '' ? '' : '.' . $fraction);
    }
}
