<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use Closure;
use InvalidArgumentException;
use Magento\Catalog\Api\Data\ProductLinkExtensionFactory;
use Magento\Catalog\Api\Data\ProductLinkInterfaceFactory;
use Magento\Catalog\Api\ProductLinkRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Indexer\Product\Price\Processor as PriceIndexer;
use Magento\CatalogInventory\Model\Indexer\Stock\Processor as StockIndexer;
use Magento\ConfigurableProduct\Api\Data\OptionInterfaceFactory;
use Magento\ConfigurableProduct\Api\Data\OptionValueInterfaceFactory;
use Magento\ConfigurableProduct\Api\OptionRepositoryInterface;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable;
use Magento\Eav\Model\Config;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;

class Relations
{
    public const FIELDS = ['related_skus', 'related_position', 'upsell_skus', 'upsell_position',
        'crosssell_skus', 'crosssell_position', 'associated_skus', 'parent_sku', 'configurable_attributes',
        'configurable_variations', 'configurable_variation_labels', 'configurable_children', 'configurable_children_action'];

    public function __construct(
        private readonly Attributes $attributes,
        private readonly Config $eav,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductLinkRepositoryInterface $links,
        private readonly ProductLinkInterfaceFactory $linkFactory,
        private readonly ProductLinkExtensionFactory $linkExtensions,
        private readonly Configurable $configurable,
        private readonly ProductResource $productResource,
        private readonly OptionRepositoryInterface $options,
        private readonly OptionInterfaceFactory $optionFactory,
        private readonly OptionValueInterfaceFactory $optionValues,
        private readonly PriceIndexer $priceIndexer,
        private readonly StockIndexer $stockIndexer
    ) {
    }

    public function inspect(array $row, array $automatic, Closure $lookup, array &$changes, bool $lock = false): array
    {
        $fields = $row['fields'];
        if ($row['store'] && array_intersect_key($fields, array_flip(self::FIELDS))) {
            throw new InvalidArgumentException('Product relationships require an admin-scope row.');
        }
        $links = $this->inspectLinks($row, $lookup, $changes);
        $configurable = $this->inspectConfigurable($row, $automatic, $lookup, $changes, $lock);
        return ['links' => $links, 'configurable' => $configurable];
    }

    public function apply(string $sku, array $plan): void
    {
        foreach ($plan['links'] as $link) {
            $data = $this->linkFactory->create()->setSku($sku)->setLinkType($link['type'])
                ->setLinkedProductSku($link['sku'])->setLinkedProductType($link['product_type'])->setPosition($link['position']);
            $extension = $this->linkExtensions->create();
            if ($link['qty'] !== null) {
                $extension->setQty((float) $link['qty']);
            }
            $data->setExtensionAttributes($extension);
            if (!$this->links->save($data)) {
                throw new InvalidArgumentException('Magento could not save a product relationship.');
            }
        }
        $plan = $plan['configurable'];
        if (!$plan) {
            return;
        }
        $parent = $this->products->get($sku, true, 0, true);
        foreach ($plan['options'] as $code => $option) {
            if (!isset($plan['changed_options'][$code])) {
                continue;
            }
            $attribute = $this->eav->getAttribute(Product::ENTITY, $code);
            $values = [];
            foreach (array_unique(array_column($plan['combinations'], $code)) as $value) {
                $resolved = str_starts_with($value, '@') ? $this->attributes->valueForVariant($code, substr($value, 1)) : $value;
                $values[] = $this->optionValues->create()->setValueIndex((int) $resolved);
            }
            $data = $this->optionFactory->create()->setAttributeId((int) $attribute->getId())
                ->setLabel($option['label'])->setPosition($option['position'])
                ->setIsUseDefault($option['default'])->setValues($values);
            if ($option['id']) {
                $data->setId($option['id']);
            }
            $this->options->save($sku, $data);
        }
        $ids = [];
        foreach ($plan['children'] as $childSku) {
            $ids[] = (int) $this->products->get($childSku, false, 0, true)->getId();
        }
        $this->configurable->saveProducts($parent, $ids);
        $this->productResource->addCommitCallback(function () use ($parent): void {
            $this->priceIndexer->reindexRow((int) $parent->getId());
            $this->stockIndexer->reindexRow((int) $parent->getId());
            $parent->reindex();
            $parent->cleanCache();
        });
    }

    public function restoreLink(string $sku, string $type, string $target, ?array $before): void
    {
        if ($before === null) {
            if (!$this->links->delete($this->linkFactory->create()->setSku($sku)->setLinkType($type)->setLinkedProductSku($target))) {
                throw new InvalidArgumentException('Magento could not remove the imported product link.');
            }
            return;
        }
        $this->apply($sku, ['links' => [['type' => $type, 'sku' => $target, 'position' => $before['position'],
            'product_type' => $before['product_type'], 'qty' => null]], 'configurable' => []]);
    }

    public function belongsTo(Product $child, Product $parent): bool
    {
        $parents = array_map('intval', $this->configurable->getParentIdsByChild((int) $child->getId()));
        return in_array((int) $parent->getId(), $parents, true);
    }

    public function usesVariationAttribute(Product $child, int $attributeId): bool
    {
        $db = $this->configurable->getConnection();
        return $db->fetchOne($db->select()->from(['child' => $this->configurable->getMainTable()], [])
            ->joinInner(['axis' => $this->configurable->getTable('catalog_product_super_attribute')],
                'axis.product_id = child.parent_id', 'attribute_id')
            ->where('child.product_id = ?', (int) $child->getId())->where('axis.attribute_id = ?', $attributeId)
            ->limit(1)) !== false;
    }

    public function configurableState(Product $parent, bool $lock = false): array
    {
        $axes = $children = [];
        foreach ($this->options->getList((string) $parent->getSku()) as $option) {
            $attribute = $this->eav->getAttribute(Product::ENTITY, (int) $option->getAttributeId());
            $axes[$attribute->getAttributeCode()] = $option;
        }
        $db = $this->configurable->getConnection();
        $id = (int) $parent->getData($this->productResource->getLinkField());
        $ids = $db->fetchCol($db->select()->from($this->configurable->getMainTable(), 'product_id')
            ->where('parent_id = ?', $id)->order('product_id')->forUpdate($lock));
        foreach ($ids as $childId) {
            $child = $this->products->getById((int) $childId, false, 0, true);
            $children[$child->getSku()] = (int) $childId;
        }
        ksort($children, SORT_STRING);
        return ['axes' => $axes, 'children' => $children];
    }

    public function configurableWitness(Product $parent, bool $lock = false): array
    {
        $state = $this->configurableState($parent, $lock);
        $state['axes'] = array_map(static fn ($option): array => [(int) $option->getId(), (int) $option->getAttributeId(),
            (string) $option->getLabel(), (int) $option->getPosition(), (int) $option->getIsUseDefault()], $state['axes']);
        ksort($state['axes'], SORT_STRING);
        return $state;
    }

    public function reversalPlan(Product $product, array $snapshot, bool $lock): array
    {
        if ($product->getTypeId() !== 'configurable' || $this->configurableWitness($product, $lock) !== $snapshot['after']) {
            throw new InvalidArgumentException('A later configurable membership or variation axis edit conflicts with this reversal.');
        }
        $websiteIds = array_map('intval', $product->getWebsiteIds());
        $row = ['sku' => (string) $product->getSku(), 'id' => (int) $product->getId(), 'product' => $product,
            'type' => 'configurable', 'store' => 0, 'create' => false, 'websites' => $websiteIds, 'before_websites' => $websiteIds,
            'metadata' => ['set' => ['skeleton' => (int) $product->getAttributeSetId()], 'definitions' => []],
            'fields' => ['configurable_children_action' => 'replace']];
        $lookup = function (string $sku) use ($snapshot): ?array {
            $child = $this->products->get($sku, false, 0, true);
            $id = (int) $child->getId();
            if ($child->getSku() !== $sku || $id !== $snapshot['before']['children'][$sku]) {
                return null;
            }
            return ['sku' => $sku, 'id' => $id, 'type' => $child->getTypeId(), 'product' => $child,
                'websites' => array_map('intval', $child->getWebsiteIds())];
        };
        $changes = [];
        $row['relations'] = $this->inspect($row, array_map('strval', array_keys($snapshot['before']['children'])), $lookup, $changes, $lock);
        return $row;
    }

    public function target(array $row, string $sku, Closure $lookup, array $allowed = []): array
    {
        Values::sku($sku);
        if (mb_strtolower($sku) === mb_strtolower($row['sku'])) {
            throw new InvalidArgumentException('A product cannot be related to itself.');
        }
        $linked = $lookup($sku);
        if (!$linked || $linked['sku'] !== $sku) {
            throw new InvalidArgumentException('A linked SKU is missing or its case does not match the catalog.');
        }
        if ($allowed && !in_array($linked['type'], $allowed, true)) {
            throw new InvalidArgumentException('A linked SKU has an incompatible product type.');
        }
        if ($allowed && array_diff($row['websites'], $linked['websites'])) {
            throw new InvalidArgumentException('Composite products and their child SKUs must share all parent websites.');
        }
        return $linked;
    }

    private function inspectLinks(array $row, Closure $lookup, array &$changes): array
    {
        $fields = $row['fields'];
        $current = [];
        if ($row['product'] && array_intersect_key($fields, array_flip(['related_skus', 'upsell_skus', 'crosssell_skus']))) {
            foreach ($this->links->getList($row['product']) as $entry) {
                $current[$entry->getLinkType()][$entry->getLinkedProductSku()] = [
                    'position' => (int) $entry->getPosition(), 'qty' => null,
                ];
            }
        }
        if ($row['product'] && $row['type'] === 'grouped' && isset($fields['associated_skus'])) {
            // The grouped storefront provider filters products by saleable status.
            $products = $row['product']->getTypeInstance()->getAssociatedProductCollection($row['product']);
            foreach ($products as $entry) {
                $current['associated'][$entry->getSku()] = [
                    'position' => (int) $entry->getPosition(),
                    'qty' => Values::decimal((string) ($entry->getQty() ?? 0), 'associated qty', 8),
                ];
            }
        }
        $work = [];
        foreach (['related', 'upsell', 'crosssell', 'associated'] as $type) {
            $key = $type . '_skus';
            $requested = Values::list($fields[$key] ?? '');
            $positions = Values::list($fields[$type . '_position'] ?? '');
            if ($positions && count($requested) !== count($positions)) {
                throw new InvalidArgumentException('Supply a product link position for each requested SKU.');
            }
            if ($type === 'associated' && $requested && $row['type'] !== 'grouped') {
                throw new InvalidArgumentException('The associated_skus column applies to grouped products.');
            }
            if ($type === 'associated' && $row['type'] === 'grouped' && !$row['store'] && !$row['product'] && !$requested) {
                throw new InvalidArgumentException('A new grouped product requires associated_skus.');
            }
            $seen = $from = $to = [];
            foreach ($requested as $index => $request) {
                [$sku, $qty] = $type === 'associated' ? array_pad(explode('=', $request, 2), 2, null) : [$request, null];
                $linked = $this->target($row, $sku, $lookup, $type === 'associated' ? ['simple', 'virtual', 'downloadable'] : []);
                if ($type === 'associated' && ($linked['required_options'] ?? (bool) $linked['product']?->getRequiredOptions())) {
                    throw new InvalidArgumentException('Grouped children cannot have required custom options.');
                }
                if (isset($seen[$sku])) {
                    throw new InvalidArgumentException('Each linked SKU must be unique within its relation type.');
                }
                $seen[$sku] = true;
                $old = $current[$type][$sku] ?? null;
                $oldQty = $old['qty'] ?? null;
                $position = isset($positions[$index]) ? Values::integer($positions[$index], $type . ' position')
                    : ($old['position'] ?? $index + 1);
                $quantity = $type === 'associated' ? ($qty !== null ? Values::decimal($qty, 'associated qty', 8) : ($oldQty ?? '0')) : null;
                $target = ['type' => $type, 'sku' => $sku, 'product_type' => $linked['type'], 'position' => $position,
                    'qty' => $quantity, 'target_id' => $linked['id']];
                $oldData = $old ? array_replace($target, $old) : null;
                $from[] = $oldData;
                $to[] = $target;
                if ($oldData !== $target) {
                    $work[] = $target;
                }
            }
            Values::change($changes, $key, $from, $to);
        }
        return $work;
    }

    private function inspectConfigurable(array $row, array $automatic, Closure $lookup, array &$changes, bool $lock): array
    {
        $fields = $row['fields'];
        $hasFields = isset($fields['configurable_variations']) || isset($fields['configurable_attributes'])
            || isset($fields['configurable_variation_labels']) || isset($fields['configurable_children'])
            || isset($fields['configurable_children_action']) || $automatic;
        if ($hasFields && $row['type'] !== 'configurable') {
            throw new InvalidArgumentException('Configurable variation columns require a configurable parent.');
        }
        if ($row['type'] !== 'configurable' || $row['store'] || (!$hasFields && $row['product'])) {
            return [];
        }
        $requests = [];
        $action = Assignments::action($fields, 'configurable_children_action');
        if ($action === 'unassign' && (!$row['product'] || $automatic || isset($fields['configurable_variations']))) {
            throw new InvalidArgumentException('Unassign children from an existing configurable using the configurable_children column.');
        }
        foreach (Values::list($fields['configurable_children'] ?? '') as $sku) {
            Values::sku($sku);
            if (isset($requests[$sku])) {
                throw new InvalidArgumentException('Each explicitly listed configurable child must be unique.');
            }
            $requests[$sku] = [];
        }
        $axes = Values::list($fields['configurable_attributes'] ?? '');
        foreach (Values::list($fields['configurable_variations'] ?? '', '|') as $input) {
            $variation = Values::pairs($input);
            $sku = $variation['sku'] ?? '';
            Values::sku($sku);
            if (isset($requests[$sku])) {
                throw new InvalidArgumentException('A configurable child is repeated in the variation column.');
            }
            unset($variation['sku']);
            $axes = array_values(array_unique(array_merge($axes, array_keys($variation))));
            $requests[$sku] = $variation;
        }
        foreach ($automatic as $sku) {
            $requests[$sku] ??= [];
        }
        Assignments::targets($fields, 'configurable_children_action', $requests);
        $product = $row['product'];
        $existingOptions = $oldChildren = [];
        if ($product) {
            $state = $this->configurableState($product, $lock);
            $existingOptions = $state['axes'];
            $oldChildren = $state['children'];
        }
        if ($action === 'unassign') {
            foreach (array_keys($requests) as $sku) {
                $this->target($row, (string) $sku, $lookup);
            }
        }
        $requests = Assignments::update($action, $requests + array_fill_keys(array_keys($oldChildren), []), $requests);
        if (!$axes) {
            $axes = array_keys($existingOptions);
        }
        if (!$axes || !$requests || count($axes) !== count(array_unique($axes))) {
            throw new InvalidArgumentException('A configurable parent requires distinct attribute codes and child SKUs.');
        }
        if (array_diff(array_keys($existingOptions), $axes) || ($oldChildren && array_diff($axes, array_keys($existingOptions)))) {
            throw new InvalidArgumentException('An existing configurable with children must retain its variation axes.');
        }
        $labels = Values::pairs(str_replace('|', ',', $fields['configurable_variation_labels'] ?? ''));
        if (array_diff(array_keys($labels), $axes)) {
            throw new InvalidArgumentException('Variation labels must refer to a configured attribute.');
        }
        $options = $old = $changedOptions = [];
        foreach ($axes as $index => $code) {
            $attribute = $this->attributes->configurableAttribute($code, $row['metadata']['set']['skeleton'], $row['metadata']['definitions']);
            $current = $existingOptions[$code] ?? null;
            $position = $current ? (int) $current->getPosition() : $index;
            $label = isset($labels[$code]) ? Values::text($labels[$code], 'configurable label')
                : ($current ? (string) $current->getLabel() : $attribute['label']);
            $options[$code] = ['id' => $current ? (int) $current->getId() : 0, 'label' => $label, 'position' => $position,
                'default' => isset($labels[$code]) ? 0 : ($current ? (int) $current->getIsUseDefault() : 1)];
            $old[$code] = $current ? array_replace($options[$code], ['label' => (string) $current->getLabel(),
                'default' => (int) $current->getIsUseDefault()]) : null;
            if ($old[$code] !== $options[$code]) {
                $changedOptions[$code] = true;
            }
        }
        $combinations = $known = $nextChildren = [];
        foreach ($requests as $sku => $provided) {
            $sku = (string) $sku;
            $child = $this->target($row, $sku, $lookup, ['simple', 'virtual']);
            if ($child['required_options'] ?? (bool) $child['product']?->getRequiredOptions()) {
                throw new InvalidArgumentException('Configurable children cannot have required custom options.');
            }
            $nextChildren[$sku] = $child['id'];
            foreach ($axes as $code) {
                $value = array_key_exists($code, $child['clears'] ?? []) ? ''
                    : ($child['metadata']['values'][$code]['value'] ?? (string) $child['product']?->getData($code));
                if ($value === '') {
                    throw new InvalidArgumentException('A configurable child is missing ' . $code . '.');
                }
                if (isset($provided[$code])) {
                    $expected = $this->attributes->valueForVariant($code, $provided[$code], $child['metadata']['definitions'][$code]['options'] ?? []);
                    if ($expected !== $value) {
                        throw new InvalidArgumentException('A configurable variation value does not match its child product.');
                    }
                }
                $combinations[$sku][$code] = $value;
            }
            $signature = Values::json($combinations[$sku]);
            if (isset($known[$signature])) {
                throw new InvalidArgumentException('Two configurable children use the same variation values.');
            }
            $known[$signature] = true;
        }
        ksort($oldChildren);
        ksort($nextChildren);
        Values::change($changes, 'configurable_attributes', $old, $options);
        Values::change($changes, 'configurable_children', $oldChildren, $nextChildren);
        if (!isset($changes['configurable_attributes']) && !isset($changes['configurable_children'])) {
            return [];
        }
        return ['options' => $options, 'changed_options' => $changedOptions, 'children' => array_map('strval', array_keys($nextChildren)),
            'combinations' => $combinations, 'before' => $oldChildren, 'after' => $nextChildren];
    }
}
