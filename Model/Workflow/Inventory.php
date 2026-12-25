<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Definition;
use KramKit\ProductImport\Model\Supplier\Forecast;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Model\Indexer\Stock\Processor;
use Magento\CatalogInventory\Model\StockRegistryStorage;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface;

class Inventory
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StockConfigurationInterface $defaults,
        private readonly StoreManagerInterface $stores,
        private readonly Processor $indexer,
        private readonly StockRegistryStorage $registry,
        private readonly DefaultStockProviderInterface $defaultStock,
        private readonly Forecast $forecast
    ) {
    }

    /** Convert an adjustment once. The absolute plan is checked again against locked source quantities. */
    public function absolute(array $fields, array $data): array
    {
        $qty = $data['items'][$fields['sku']][$fields['source_code']]['quantity'] ?? null;
        if ($qty === null) {
            throw new InvalidArgumentException('An adjustment requires an existing source item.');
        }
        $next = (int)round((float)$qty * 10000) + (int)round((float)$fields['qty'] * 10000);
        if ($next < 0 || $next > 999999999999) {
            throw new InvalidArgumentException('The adjustment would exceed physical stock bounds.');
        }
        $fields['qty'] = number_format($next / 10000, 4, '.', '');
        return $fields;
    }

    /** A conservative cutoff uses all sales channels, including stores sharing the same warehouse. */
    public function activity(array $records, array $data): array
    {
        $times = array_column($records, 'snapshot_at');
        if (!$times || empty($data['products'])) {
            return [];
        }
        $db = $this->resource->getConnection();
        $ids = array_column($data['products'], 'entity_id');
        $since = gmdate('Y-m-d H:i:s', (int)min($times));
        $latest = [];
        foreach (['sales_order', 'sales_shipment'] as $table) {
            $parent = $table === 'sales_order' ? 'order_id' : 'parent_id';
            $query = $db->select()->from(['s' => $this->resource->getTableName($table)], ['last_event' => new \Zend_Db_Expr('MAX(s.created_at)')])
                ->join(['i' => $this->resource->getTableName($table . '_item')], 's.entity_id = i.' . $parent, ['product_id'])
                ->where('s.created_at >= ?', $since)->where('i.product_id IN (?)', $ids)->group('i.product_id');
            foreach ($db->fetchAll($query) as $event) {
                $id = (int)$event['product_id'];
                $latest[$id] = max($latest[$id] ?? 0, strtotime($event['last_event'] . ' UTC'));
            }
        }
        return $latest;
    }

    public function review(array $plan, array $fields, bool $lock, array $activity): array
    {
        if (isset($fields['expected_qty']) && ($plan['before']['qty'] === null
            || (float)$plan['before']['qty'] !== (float)$fields['expected_qty'])) {
            throw new InvalidArgumentException('Physical stock differs from the ERP baseline. Request a fresh delivery.');
        }
        if (isset($fields['snapshot_at'], $activity[$plan['product_id']]) && $activity[$plan['product_id']] >= (int)$fields['snapshot_at']) {
            throw new InvalidArgumentException('An order or shipment overlaps this snapshot. Refresh the ERP quantities before applying.');
        }
        $settings = array_intersect_key($fields, array_flip(Definition::CONFIG));
        if (!$settings) {
            return $plan;
        }
        $item = $this->configuration($plan['product_id'], $lock);
        foreach ($settings as $key => $value) {
            $before = $item[$this->flag($key)] ? 'default' : (string)(float)$item[$key];
            $after = $value === 'default' ? $value : (string)(float)$value;
            $plan['before'][$key] = $before;
            $plan['after'][$key] = $after;
            if ($before !== $after) {
                $plan['changes'][$key] = ['from' => $before, 'to' => $after];
                $plan['action'] = 'update';
            }
        }
        if (array_intersect_key($settings, array_flip(['min_sale_qty','max_sale_qty','qty_increments','enable_qty_increments']))) {
            $plan['cart_limits'] = $this->cartLimits($item, $plan);
        }
        return $plan;
    }

    private function cartLimits(array $item, array $plan): array
    {
        $db = $this->resource->getConnection();
        $groups = $db->fetchCol($db->select()->from($this->resource->getTableName('customer_group'), 'customer_group_id')
            ->order('customer_group_id'));
        $websites = $db->fetchCol($db->select()->from($this->resource->getTableName('catalog_product_website'), 'website_id')
            ->where('product_id = ?', $plan['product_id']));
        $value = function (string $key) use ($item, $plan) {
            $setting = $plan['after'][$key] ?? ($item[$this->flag($key)] ? 'default' : $item[$key]);
            return $setting === 'default' ? null : (float)$setting;
        };
        $limits = [];
        foreach ($this->stores->getStores() as $id => $store) {
            if (!in_array($store->getWebsiteId(), $websites)) {
                continue;
            }
            $max = $value('max_sale_qty') ?? (float)$this->defaults->getMaxSaleQty($id);
            $enabled = $value('enable_qty_increments') ?? $this->defaults->getEnableQtyIncrements($id);
            $step = $enabled ? ($value('qty_increments') ?? (float)$this->defaults->getQtyIncrements($id)) : 0;
            foreach ($groups as $group) {
                $min = $value('min_sale_qty') ?? (float)$this->defaults->getMinSaleQty($id, (int)$group);
                if ($min > $max || ($enabled && ($step <= 0 || max(1, ceil($min / $step - 1e-9)) * $step > $max + 1e-8))) {
                    throw new InvalidArgumentException('The proposed limits leave no valid cart quantity in a customer group.');
                }
                $limits[$id][$group] = [$min, $max, $step];
            }
        }
        ksort($limits);
        return $limits;
    }

    public function projection(array $plan, int $website): array
    {
        $after = $plan['after'];
        $result = $this->forecast->forWebsite($plan['sku'], $plan['source_code'], (float)$after['qty'],
            $website, (bool)$after['is_in_stock']);
        if (($result['status'] ?? '') === 'estimated') {
            if (isset($after['min_qty']) && $after['min_qty'] !== 'default') {
                $result['out_of_stock_threshold'] = (float)$after['min_qty'];
                $result = $this->forecast->replaceProposal($result, (float)$after['qty'], (bool)$after['is_in_stock']);
            }
            if (isset($after['backorders']) && $after['backorders'] !== 'default') {
                $result['backorders'] = (bool)$after['backorders'];
            }
            if (in_array('default', $after, true)) {
                $result['limitations'][] = 'Inherited settings take effect after the preview. Check the live storefront.';
                $result['projected_salable_qty'] = null;
            }
        }
        return $result;
    }

    public function save(array $plan): void
    {
        $changes = array_intersect_key($plan['changes'], array_flip(Definition::CONFIG));
        if (!$changes) {
            return;
        }
        $before = $this->configuration($plan['product_id'], true);
        // The legacy stock item save pipeline can also change MSI source status. Update only the
        // allowlisted configuration columns under the same lock as the reviewed inventory plan.
        $values = [];
        foreach ($changes as $key => $change) {
            $inherit = $change['to'] === 'default';
            $values[$this->flag($key)] = (int)$inherit;
            if (!$inherit) {
                $values[$key] = $change['to'];
            }
        }
        $this->resource->getConnection()->update($this->resource->getTableName('cataloginventory_stock_item'),
            $values, ['item_id = ?' => $before['item_id']]);
        $this->registry->removeStockItem($plan['product_id']);
        $this->registry->removeStockStatus($plan['product_id']);
        $this->indexer->reindexRow($plan['product_id']);
        $after = $this->configuration($plan['product_id'], true);
        foreach ($changes as $key => $change) {
            $actual = $after[$this->flag($key)] ? 'default' : (string)(float)$after[$key];
            if ($actual !== $change['to'] || $before['qty'] !== $after['qty'] || $before['is_in_stock'] !== $after['is_in_stock']) {
                throw new InvalidArgumentException('Magento did not preserve the planned inventory settings and physical quantity.');
            }
        }
    }

    private function configuration(int $id, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->resource->getTableName('cataloginventory_stock_item'))
            ->where('product_id = ?', $id)->where('stock_id = ?', $this->defaultStock->getId())->forUpdate($lock));
        return $row ?: throw new InvalidArgumentException('The product has no Magento inventory configuration.');
    }

    private function flag(string $key): string
    {
        return 'use_config_' . ($key === 'enable_qty_increments' ? 'enable_qty_inc' : $key);
    }
}
