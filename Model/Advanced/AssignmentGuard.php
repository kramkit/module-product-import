<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use Closure;
use InvalidArgumentException;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\ResourceConnection;

class AssignmentGuard
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Product $products
    ) {
    }

    public function inspect(array $row, Closure $lookup, bool $lock): array
    {
        if (!$row['product'] || $row['store']) {
            return [];
        }
        $configurable = $row['relations']['configurable'];
        $beforeChildren = $configurable['before'] ?? [];
        $afterChildren = $configurable['after'] ?? [];
        $removedChildren = array_diff_key($beforeChildren, $afterChildren);
        $removedWebsites = array_values(array_diff($row['before_websites'], $row['websites']));
        $addedWebsites = array_values(array_diff($row['websites'], $row['before_websites']));
        $db = $this->resource->getConnection();
        $quoteItems = $this->resource->getTableName('quote_item');
        $quotes = $this->resource->getTableName('quote');
        if ($removedChildren) {
            $quoted = $db->select()->from(['parent' => $quoteItems], 'item_id')
                ->joinInner(['child' => $quoteItems], 'parent.item_id = child.parent_item_id', [])
                ->joinInner(['cart' => $quotes], 'cart.entity_id = parent.quote_id', [])
                ->where('cart.is_active = ?', 1)->where('parent.product_id = ?', $row['id'])
                ->where('child.product_id IN (?)', array_values($removedChildren))->limit(1)->forUpdate($lock);
            if ($db->fetchOne($quoted) !== false) {
                throw new InvalidArgumentException('A removed configurable child is in an active cart for this parent.');
            }
        }
        if ($removedWebsites) {
            $quoted = $db->select()->from(['item' => $quoteItems], 'item_id')
                ->joinInner(['cart' => $quotes], 'cart.entity_id = item.quote_id', [])
                ->joinInner(['store' => $this->resource->getTableName('store')], 'store.store_id = cart.store_id', [])
                ->where('cart.is_active = ?', 1)->where('item.product_id = ?', $row['id'])
                ->where('store.website_id IN (?)', $removedWebsites)->limit(1)->forUpdate($lock);
            if ($db->fetchOne($quoted) !== false) {
                throw new InvalidArgumentException('This product is in an active cart on a website being removed.');
            }
        }

        $witness = [];
        $relations = $this->resource->getTableName('catalog_product_relation');
        $linkField = $this->products->getLinkField();
        if ($removedWebsites) {
            $parents = $db->select()->from(['relation' => $relations], [])
                ->joinInner(['parent' => $this->products->getEntityTable()], 'parent.' . $linkField . ' = relation.parent_id', 'sku')
                ->where('relation.child_id = ?', $row['id'])->order('parent.sku')->forUpdate($lock);
            foreach ($db->fetchCol($parents) as $sku) {
                $parent = $lookup($sku);
                if (!$parent || array_intersect($removedWebsites, $parent['websites'])) {
                    throw new InvalidArgumentException('A parent product requires a website being removed. Check ' . $sku . '.');
                }
                $witness[$sku] = [$parent['id'], $parent['websites']];
            }
        }
        if ($addedWebsites && !$row['create']) {
            $children = $db->select()->from(['relation' => $relations], [])
                ->joinInner(['child' => $this->products->getEntityTable()], 'child.entity_id = relation.child_id', 'sku')
                ->where('relation.parent_id = ?', (int) $row['product']->getData($linkField))->order('child.sku')->forUpdate($lock);
            foreach ($db->fetchCol($children) as $sku) {
                if (isset($removedChildren[$sku])) {
                    continue;
                }
                $child = $lookup($sku);
                if (!$child || array_diff($addedWebsites, $child['websites'])) {
                    throw new InvalidArgumentException('A child product must belong to each website being added. Check ' . $sku . '.');
                }
                $witness[$sku] = [$child['id'], $child['websites']];
            }
        }
        foreach ($beforeChildren + $afterChildren as $sku => $id) {
            $witness[$sku] = [(int) $id];
        }
        ksort($witness, SORT_STRING);
        return $witness;
    }
}
