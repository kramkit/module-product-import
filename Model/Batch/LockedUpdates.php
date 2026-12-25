<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Batch;

use Magento\Catalog\Model\ResourceModel\Attribute;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Interception\PluginListInterface;

/**
 * A short-lived set of rows locked by Planner. Only the matching core resource call may consume it.
 * Magento still owns validation, website expansion, stock synchronization, cache and indexing.
 */
final class LockedUpdates
{
    private const PRICE = 'Magento\Catalog\Model\ResourceModel\Product\Price\BasePrice';
    private const STOCK = 'Magento\Inventory\Model\ResourceModel\SourceItem\SaveMultiple';
    private const BUNDLE = 'Magento\InventoryBundleProduct\Model\GetBundleProductIdsByChildSku';

    private array $prices = [];
    private array $items = [];
    private array $children = [];
    private int $attribute = 0;
    private ?bool $noParents = null;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DeploymentConfig $deployment,
        private readonly Attribute $attributes,
        private readonly PluginListInterface $plugins
    ) {
    }

    public function disabled(): bool
    {
        return (bool)$this->deployment->get('kramkit_product_import/disable_batch_updates');
    }

    public function during(array $locked, array $prices, array $items, callable $save): void
    {
        if (
            empty($locked['locked']) || $this->prices || $this->items
            || $this->disabled()
            || !$this->resource->getConnection()->getTransactionLevel()
        ) {
            $save();
            return;
        }
        try {
            $this->attribute = (int)($locked['attribute'] ?? 0);
            if (
                $this->attribute && count($prices) > 1
                && $this->attributes->getConnection() === $this->resource->getConnection()
            ) {
                foreach ($prices as $price) {
                    $id = (int)$locked['products'][$price->getSku()]['entity_id'];
                    if (isset($locked['price_ids'][$id])) {
                        $this->prices[$id] = [(int)$locked['price_ids'][$id], (string)$price->getPrice()];
                    }
                }
            }
            if (count($items) > 1) {
                foreach ($items as $item) {
                    $sku = $item->getSku();
                    $code = $item->getSourceCode();
                    $id = (int)($locked['items'][$sku][$code]['source_item_id'] ?? 0);
                    if (!$id) {
                        $this->children = $this->items = [];
                        break;
                    }
                    $this->children[$sku] = (int)$locked['products'][$sku]['entity_id'];
                    $this->items[spl_object_id($item)] = [$sku, $code, $id];
                }
            }
            $save();
        } finally {
            $this->prices = $this->items = $this->children = [];
            $this->attribute = 0;
            $this->noParents = null;
        }
    }

    /** A preference or further resource plugin always receives the native call. */
    private function native(object $subject, string $type, string $method): bool
    {
        return get_class($subject) === $type . '\Interceptor'
            && !$this->plugins->getNext($type, $method, 'kramkit_import_locked_updates')
            && $this->resource->getConnection()->getTransactionLevel() > 0;
    }

    public function aroundUpdate(object $subject, callable $proceed, array $priceBunches): void
    {
        if (!$this->prices || !$this->native($subject, self::PRICE, 'update')) {
            $proceed($priceBunches);
            return;
        }
        $changes = [];
        foreach ($priceBunches as $price) {
            $match = $this->prices[$price['entity_id'] ?? ''] ?? null;
            if (
                !$match || $match[1] !== (string)$price['value'] || (int)$price['store_id'] !== 0
                || (int)$price['attribute_id'] !== $this->attribute || isset($changes[$match[0]])
            ) {
                $proceed($priceBunches);
                return;
            }
            $changes[$match[0]] = [$price['value']];
        }
        $this->update('catalog_product_entity_decimal', 'value_id', ['value'], $changes);
    }

    /** Accelerate existing items only. Inserts and mixed sets use Magento's own insert semantics. */
    public function aroundExecute(object $subject, callable $proceed, array $sourceItems): void
    {
        if (!$this->items || !$this->native($subject, self::STOCK, 'execute')) {
            $proceed($sourceItems);
            return;
        }
        $changes = [];
        foreach ($sourceItems as $item) {
            $match = $this->items[spl_object_id($item)] ?? null;
            if (
                !$match || !$match[2] || $match[0] !== $item->getSku() || $match[1] !== $item->getSourceCode()
                || isset($changes[$match[2]])
            ) {
                $proceed($sourceItems);
                return;
            }
            $changes[$match[2]] = [$item->getQuantity(), $item->getStatus()];
        }
        $this->update('inventory_source_item', 'source_item_id', ['quantity', 'status'], $changes);
    }

    /** Only reuse a negative lookup for a batch with no bundle members at all. */
    public function noBundle(object $subject, string $sku, BundleLookup $lookup): bool
    {
        if (!isset($this->children[$sku])) {
            return false;
        }
        return $this->noParents ??= $this->native($subject, self::BUNDLE, 'execute')
            && $lookup->withoutParents($this->children);
    }

    private function update(string $table, string $key, array $columns, array $changes): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName($table);
        foreach (array_chunk($changes, 250, true) as $chunk) {
            $bind = [];
            $set = [];
            $first = reset($chunk);
            foreach ($columns as $i => $column) {
                $values = array_column($chunk, $i);
                $field = $db->quoteIdentifier($column);
                if (count(array_unique($values, SORT_REGULAR)) === 1) {
                    $set[] = "$field = ?";
                    $bind[] = $first[$i];
                } else {
                    $set[] = "$field = CASE $key" . str_repeat(' WHEN ? THEN ?', count($chunk)) . " ELSE $field END";
                    foreach ($chunk as $id => $row) {
                        $bind[] = $id;
                        $bind[] = $row[$i];
                    }
                }
            }
            $where = $db->quoteInto($key . ' IN (?)', array_keys($chunk));
            $db->query('UPDATE ' . $db->quoteIdentifier($table) . ' SET ' . implode(', ', $set) . ' WHERE ' . $where, $bind);
        }
    }
}
