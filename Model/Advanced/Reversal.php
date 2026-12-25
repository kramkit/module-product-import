<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;
use Magento\Catalog\Api\CategoryLinkRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryLinkInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\LinkTypeProvider;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Store\Model\StoreManagerInterface;

class Reversal
{
    private const REGULAR_LINKS = ['related', 'upsell', 'crosssell'];
    private const EXCLUDED_ATTRIBUTES = ['url_key', 'price_type', 'sku_type', 'weight_type', 'price_view',
        'shipment_type', 'links_purchased_separately', 'links_title', 'samples_title'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ProductResource $productResource,
        private readonly ProductRepositoryInterface $products,
        private readonly CategoryLinkRepositoryInterface $categoryLinks,
        private readonly LinkTypeProvider $linkTypes,
        private readonly StoreManagerInterface $stores,
        private readonly Relations $relations,
        private readonly Options $options,
        private readonly Commerce $commerce,
        private readonly Filesystem $filesystem,
        private readonly CategoryLinkInterfaceFactory $categoryLinkFactory,
        private readonly AssignmentGuard $assignmentGuard
    ) {
    }

    public function capture(array $row): array
    {
        $product = $row['product'];
        $attributes = $links = [];
        foreach (array_intersect_key($row['metadata']['values'], $row['changes']) as $code => $definition) {
            if (!$definition['id'] || in_array($code, self::EXCLUDED_ATTRIBUTES, true)) {
                continue;
            }
            $attribute = $this->attribute($product, $code);
            if (!$attribute) {
                continue;
            }
            $old = $this->attributeValue($product, $attribute);
            if ($this->canRestoreAttribute($product, $attribute, $code, $old)) {
                $attributes[$code] = ['attribute' => $this->attributeIdentity($attribute), 'before' => $old];
            }
        }
        foreach (array_filter($row['clears']) as $code => $old) {
            $attribute = $this->attribute($product, $code);
            if ($attribute && $this->canRestoreAttribute($product, $attribute, $code, $old)) {
                $attributes[$code] = ['attribute' => $this->attributeIdentity($attribute), 'before' => $old, 'cleared' => true];
            }
        }
        foreach ($row['relations']['links'] as $index => $link) {
            if (in_array($link['type'], self::REGULAR_LINKS, true)) {
                $links[$index] = $this->linkState($product, $link['type'], $link['sku']);
            }
        }
        $configurable = isset($row['changes']['configurable_children']) && !isset($row['changes']['product_websites'])
            && !$row['relations']['configurable']['changed_options'] && $row['relations']['configurable']['before']
            ? $this->relations->configurableWitness($product, true) : [];
        return ['attributes' => $attributes, 'links' => $links, 'configurable' => $configurable,
            'categories' => isset($row['changes']['categories']) ? $this->categoryState($product) : [],
            'gallery' => array_map('intval', array_map(static fn ($entry) => $entry->getId(), $product->getMediaGalleryEntries() ?? []))];
    }

    public function snapshot(array $row, Product $product, array $before, array $categoryIds): array
    {
        $included = $attributes = $links = $categories = $categoryChanges = $gallery = $options = $configurable = [];
        if ($before['configurable']) {
            $after = $this->relations->configurableWitness($product, true);
            if ($after['axes'] === $before['configurable']['axes'] && $after['children'] !== $before['configurable']['children']) {
                $configurable = ['before' => $before['configurable'], 'after' => $after];
                $included['configurable_children'] = true;
            }
        }
        foreach ($before['attributes'] as $code => $value) {
            $attribute = $this->attribute($product, $code);
            $after = $attribute ? $this->attributeValue($product, $attribute) : null;
            if (($after !== null || !empty($value['cleared'])) && $value['before'] !== $after) {
                $attributes[$code] = $value + ['after' => $after];
                $included[$code] = true;
            }
        }
        foreach ($before['links'] as $index => $old) {
            $link = $row['relations']['links'][$index];
            $after = $this->linkState($product, $link['type'], $link['sku']);
            if ($after && (!$link['target_id'] || $after['product_id'] === $link['target_id']) && $old !== $after) {
                $links[] = ['type' => $link['type'], 'sku' => $link['sku'], 'before' => $old, 'after' => $after];
                $included[$link['type'] . '_skus'] = true;
            }
        }
        if (isset($row['changes']['categories'])) {
            $wanted = array_fill_keys($categoryIds, true);
            $current = $this->categoryState($product);
            $added = array_intersect_key(array_diff_key($current, $before['categories']), $wanted);
            if (isset($row['fields']['category_action'])) {
                $removed = array_diff_key($before['categories'], $current);
                foreach ($added + $removed as $id => $state) {
                    $categoryChanges[$id] = ['before' => $removed[$id] ?? null, 'after' => $added[$id] ?? null,
                        'category' => $this->categoryIdentity((int) $id)];
                }
            } else {
                $categories = $added;
            }
            if ($categories || $categoryChanges) {
                $included['categories'] = true;
            }
        }
        foreach ($row['gallery'] as $path => $asset) {
            if (!isset($row['changes']['image:' . $path]) || $asset['roles']) {
                continue;
            }
            foreach ($product->getMediaGalleryEntries() ?? [] as $entry) {
                $id = (int) $entry->getId();
                $base = pathinfo($asset['name'], PATHINFO_FILENAME);
                $ext = pathinfo($asset['name'], PATHINFO_EXTENSION);
                if (in_array($id, $before['gallery'], true) || !preg_match('/^' . preg_quote($base, '/')
                    . '(?:_\d+)?\.' . preg_quote($ext, '/') . '$/D', basename((string) $entry->getFile()))) {
                    continue;
                }
                $state = $this->galleryState($product, $id);
                $file = ['digest' => $asset['digest'], 'size' => $asset['size']];
                if ($state && !$state['roles'] && $this->galleryFileMatches($state['file'], $file)) {
                    $gallery[$id] = ['state' => $state] + $file;
                    $included['image:' . $path] = true;
                }
            }
        }
        if (isset($row['changes']['custom_options'])) {
            $current = $this->options->byTitle($product);
            foreach ($row['options'] as $title => $change) {
                $old = $change['before'];
                $after = $current[$title] ?? null;
                if ($change['before'] === $change['after'] || !$after || ($old && array_column($old['values'], 'id') !== array_column($after['values'], 'id'))) {
                    continue;
                }
                $options[$title] = ['before' => $old, 'after' => $after, 'witness' => $this->optionWitness($after)];
            }
            if ($options && count($options) === count(array_filter($row['options'], static fn ($change) => $change['before'] !== $change['after']))) {
                $included['custom_options'] = true;
            }
        }
        $websites = [];
        if (isset($row['changes']['product_websites']) && !isset($row['changes']['configurable_children'])
            && !$row['store'] && $row['before_websites'] && $row['websites']
        ) {
            $websites = ['before' => $row['before_websites'], 'after' => $row['websites'],
                'codes' => $this->websiteCodes($row['before_websites'], $row['websites'], true)];
            $included['product_websites'] = true;
        }
        if (!$attributes && !$links && !$categories && !$categoryChanges && !$gallery && !$options && !$configurable && !$websites) {
            return [];
        }
        return ['v' => 1, 'product_id' => (int) $product->getId(), 'link_id' => $this->linkId($product),
            'store' => (int) $row['store'], 'set' => (int) $product->getAttributeSetId(),
            'attributes' => $attributes, 'categories' => $categories, 'links' => $links, 'gallery' => $gallery, 'options' => $options,
            'category_changes' => $categoryChanges, 'configurable' => $configurable, 'websites' => $websites,
            'excluded' => array_keys(array_diff_key($row['changes'], $included))];
    }

    public function inspect(array $tasks, array $profile, bool $lock = false): array
    {
        $tasks = array_values($tasks);
        $rows = $seen = [];
        $summary = ['total' => count($tasks), 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0];
        $disabled = 0;
        foreach ($tasks as $index => $task) {
            $position = $index + 1;
            $row = ['row' => $position, 'sku' => $task['sku'], 'source_code' => '', 'action' => 'error',
                'changes' => [], 'error' => '', 'original' => $task['original']];
            try {
                $product = $this->product($task);
                $key = $product->getId() . ':' . $product->getStoreId();
                if (isset($seen[$key])) {
                    throw new InvalidArgumentException('Select at most one report row for each product and store view.');
                }
                $seen[$key] = true;
                $this->check($product, $task['snapshot'], $lock);
                $row['changes'] = $this->report($task['snapshot'], $profile, $product);
                $row['excluded'] = $task['snapshot']['excluded'];
                $row['action'] = 'update';
                $summary['updated']++;
                $disabled += (int) (($row['changes']['status']['to'] ?? '') === '2');
            } catch (InvalidArgumentException | LocalizedException $exception) {
                $row['error'] = $exception->getMessage();
                $summary['errors']++;
            }
            $rows[$position] = $row;
        }
        $summary['plan_hash'] = hash('sha256', Values::json([$tasks, $rows]));
        $block = !$tasks || $summary['errors'] ? 'Select applied catalog updates with complete history and resolve conflicting edits.' : '';
        if (count($tasks) > ($profile['max_changes'] ?? PHP_INT_MAX) || $disabled > ($profile['max_disabled'] ?? PHP_INT_MAX)) {
            $block = 'The catalog reversal exceeds a profile safety limit.';
        }
        return ['summary' => $summary, 'rows' => $rows, 'work' => ['records' => $tasks], 'block' => $block];
    }

    public function lockSkus(array $tasks): array
    {
        $skus = array_column($tasks, 'sku');
        foreach ($tasks as $task) {
            array_push($skus, ...array_column($task['snapshot']['links'] ?? [], 'sku'));
            $configurable = $task['snapshot']['configurable'] ?? [];
            if ($configurable) {
                array_push($skus, ...array_map('strval', array_keys($configurable['before']['children'] + $configurable['after']['children'])));
            }
        }
        return $skus;
    }

    public function apply(array $task): void
    {
        $snapshot = $task['snapshot'];
        $product = $this->product($task);
        $this->stores->setCurrentStore($snapshot['store']);
        $this->check($product, $snapshot, true);
        $db = $this->resource->getConnection();
        foreach ($snapshot['attributes'] as $code => $change) {
            $attribute = $this->attribute($product, $code);
            $table = $attribute->getBackend()->getTable();
            if ($change['after'] === null) {
                $db->insert($table, [$this->productResource->getLinkField() => $snapshot['link_id'],
                    'store_id' => $snapshot['store'], 'attribute_id' => (int) $attribute->getId(), 'value' => $change['before']['value']]);
            } elseif ($change['before'] === null) {
                $where = ['value_id = ?' => $change['after']['id']];
                $db->delete($table, $where);
            } else {
                $db->update($table, ['value' => $change['before']['value']], ['value_id = ?' => $change['after']['id']]);
            }
        }
        foreach ($snapshot['gallery'] as $id => $state) {
            $where = ['value_id = ?' => (int) $id, $this->productResource->getLinkField() . ' = ?' => $snapshot['link_id']];
            // The gallery save handler removes files. Detach only this product's rows.
            $db->delete($this->table('catalog_product_entity_media_gallery_value'), $where);
            $db->delete($this->table('catalog_product_entity_media_gallery_value_to_entity'), $where);
        }
        if ($snapshot['attributes'] || $snapshot['gallery'] || $snapshot['options'] || !empty($snapshot['category_changes']) || !empty($snapshot['websites'])) {
            $product = $this->product($task);
            $this->options->apply($product, array_map(static fn (array $change): array =>
                ['before' => $change['after'], 'after' => $change['before']], $snapshot['options']));
            if (!empty($snapshot['category_changes'])) {
                $current = $this->categoryState($product, true);
                foreach ($snapshot['category_changes'] as $id => $change) {
                    if ($change['before'] === null) {
                        unset($current[$id]);
                    } else {
                        $current[$id] = $change['before'];
                    }
                }
                $links = [];
                foreach ($current as $id => $state) {
                    $links[] = $this->categoryLinkFactory->create()->setCategoryId((int) $id)->setPosition($state['position']);
                }
                $product->setCategoryIds(array_keys($current));
                $product->getExtensionAttributes()->setCategoryLinks($links);
            }
            if (!empty($snapshot['websites'])) {
                $product->setWebsiteIds($snapshot['websites']['before']);
                $product->getExtensionAttributes()->setWebsiteIds($snapshot['websites']['before']);
            }
            $product->setIgnoreLinksFlag(true);
            $this->products->save($product);
        }
        foreach ($snapshot['categories'] as $id => $state) {
            if (!$this->categoryLinks->deleteByIds((int) $id, $task['sku'])) {
                throw new InvalidArgumentException('Magento could not remove the imported category assignment.');
            }
        }
        foreach ($snapshot['links'] as $link) {
            $this->relations->restoreLink($task['sku'], $link['type'], $link['sku'], $link['before']);
        }
        if (!empty($snapshot['configurable'])) {
            $plan = $this->configurableReversal($product, $snapshot['configurable'], true);
            $this->relations->apply($task['sku'], $plan['relations']);
        }
    }

    private function product(array $task): Product
    {
        $snapshot = $task['snapshot'];
        if (($snapshot['v'] ?? null) !== 1) {
            throw new InvalidArgumentException('This catalog update does not have a supported reversal snapshot.');
        }
        $store = (int) $snapshot['store'];
        if ($store && !$this->stores->getStore($store)->isActive()) {
            throw new InvalidArgumentException('The original store view is inactive.');
        }
        $product = $this->products->get($task['sku'], true, $store, true);
        if ($product->getSku() !== $task['sku'] || (int) $product->getId() !== $snapshot['product_id']
            || $this->linkId($product) !== $snapshot['link_id'] || (int) $product->getAttributeSetId() !== $snapshot['set']
            || ($store && !in_array($store, array_map('intval', $product->getStoreIds()), true))
        ) {
            throw new InvalidArgumentException('The product or its store scope changed after the import.');
        }
        return $product;
    }

    private function websiteCodes(array $before, array $after, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $ids = array_unique(array_merge($before, $after));
        $codes = $db->fetchPairs($db->select()->from($this->table('store_website'), ['website_id', 'code'])
            ->where('website_id IN (?)', $ids)->order('website_id')->forUpdate($lock));
        if (count($codes) !== count($ids)) {
            $this->conflict('website identity');
        }
        return $codes;
    }

    private function websiteState(Product $product, bool $lock): array
    {
        $db = $this->resource->getConnection();
        return array_map('intval', $db->fetchCol($db->select()->from($this->table('catalog_product_website'), 'website_id')
            ->where('product_id = ?', (int)$product->getId())->order('website_id')->forUpdate($lock)));
    }

    private function check(Product $product, array $snapshot, bool $lock): void
    {
        if (!empty($snapshot['websites'])) {
            $state = $snapshot['websites'];
            if ($this->websiteState($product, $lock) !== $state['after']
                || $this->websiteCodes($state['before'], $state['after'], $lock) !== $state['codes']) {
                $this->conflict('product websites');
            }
            // Without a reviewed dependency snapshot, any relevant parent or child blocks removal or addition.
            $this->assignmentGuard->inspect([
                'product' => $product, 'id' => (int)$product->getId(), 'store' => 0, 'create' => false,
                'relations' => ['configurable' => []], 'before_websites' => $state['after'], 'websites' => $state['before']
            ], static fn (string $sku): ?array => null, $lock);
        }
        foreach ($snapshot['attributes'] as $code => $change) {
            $attribute = $this->attribute($product, $code);
            if (!$attribute || $this->attributeIdentity($attribute) !== $change['attribute']
                || !$this->canRestoreAttribute($product, $attribute, $code, $change['before'])
                || $this->attributeValue($product, $attribute, $lock) !== $change['after']) {
                $this->conflict($code);
            }
        }
        if ($snapshot['categories'] && $snapshot['categories'] !== array_intersect_key($this->categoryState($product, $lock), $snapshot['categories'])) {
            $this->conflict('categories');
        }
        if (!empty($snapshot['category_changes'])) {
            $state = $this->categoryState($product, $lock);
            foreach ($snapshot['category_changes'] as $id => $change) {
                if (!$change['category'] || $this->categoryIdentity((int) $id, $lock) !== $change['category']
                    || ($state[$id] ?? null) !== $change['after']) {
                    $this->conflict('category ' . $id);
                }
            }
        }
        foreach ($snapshot['links'] as $link) {
            if ($this->linkState($product, $link['type'], $link['sku'], $lock) !== $link['after']) {
                $this->conflict($link['type'] . '_skus');
            }
        }
        foreach ($snapshot['gallery'] as $id => $image) {
            $state = $this->galleryState($product, (int) $id, $lock);
            if ($state !== $image['state'] || !$this->galleryFileMatches($state['file'], $image)) {
                $this->conflict('gallery image ' . $id);
            }
        }
        if ($snapshot['options']) {
            $options = $this->options->byTitle($product);
            foreach ($snapshot['options'] as $title => $change) {
                if (($options[$title] ?? null) !== $change['after']
                    || $this->optionWitness($change['after'], $lock) !== $change['witness']
                    || ($change['before'] === null && $this->quoted($snapshot['product_id'], $change['after']['id'], $lock))
                ) {
                    $this->conflict('custom option ' . $title);
                }
            }
        }
        if (!empty($snapshot['configurable'])) {
            $this->configurableReversal($product, $snapshot['configurable'], $lock);
        }
    }

    public function verify(array $task): void
    {
        $product = $this->product($task);
        $snapshot = $task['snapshot'];
        foreach ($snapshot['attributes'] as $code => $change) {
            $attribute = $this->attribute($product, $code);
            $actual = $attribute ? $this->attributeValue($product, $attribute, true) : null;
            if (($actual === null) !== ($change['before'] === null)
                || ($actual['value'] ?? null) !== ($change['before']['value'] ?? null)) {
                $this->conflict($code);
            }
        }
        if ($snapshot['categories'] && array_intersect_key($this->categoryState($product, true), $snapshot['categories'])) {
            $this->conflict('categories');
        }
        if (!empty($snapshot['category_changes'])) {
            $state = $this->categoryState($product, true);
            foreach ($snapshot['category_changes'] as $id => $change) {
                if (($state[$id]['position'] ?? null) !== ($change['before']['position'] ?? null)) {
                    $this->conflict('category ' . $id);
                }
            }
        }
        foreach ($snapshot['links'] as $link) {
            if ($this->linkState($product, $link['type'], $link['sku'], true) !== $link['before']) {
                $this->conflict($link['type'] . '_skus');
            }
        }
        foreach ($snapshot['gallery'] as $id => $state) {
            if ($this->galleryState($product, (int) $id, true) !== null) {
                $this->conflict('gallery image ' . $id);
            }
        }
        if ($snapshot['options']) {
            $options = $this->options->byTitle($product);
            foreach ($snapshot['options'] as $title => $change) {
                if (($options[$title] ?? null) !== $change['before']) {
                    $this->conflict('custom option ' . $title);
                }
            }
        }
        if (!empty($snapshot['websites']) && $this->websiteState($product, true) !== $snapshot['websites']['before']) {
            $this->conflict('product websites');
        }
        if (!empty($snapshot['configurable']) && $this->relations->configurableWitness($product, true) !== $snapshot['configurable']['before']) {
            $this->conflict('configurable children');
        }
        if ($snapshot['attributes']) {
            $this->refreshAttributes($product, array_map(static fn (array $change): ?string => $change['after']['value'] ?? null,
                $snapshot['attributes']));
        }
    }

    public function refreshAttributes(Product $product, array $before): void
    {
        foreach ($before as $code => $value) {
            if (!$product->hasData($code)) {
                $product->setData($code, null);
            }
            $product->setOrigData($code, $value);
        }
        $this->productResource->addCommitCallback(static function () use ($product): void {
            $product->eavReindexCallback();
            $product->priceReindexCallback();
            $product->reindex();
            $product->cleanCache();
        });
    }

    private function report(array $snapshot, array $profile, Product $product): array
    {
        $changes = [];
        if (!empty($snapshot['websites'])) {
            Values::change($changes, 'product_websites', $snapshot['websites']['after'], $snapshot['websites']['before']);
        }
        foreach ($snapshot['attributes'] as $code => $change) {
            $before = $change['before']['value'] ?? null;
            $after = $change['after']['value'] ?? null;
            if ($before !== null && in_array($code, ['price', 'special_price', 'cost'], true)) {
                if ($code !== 'cost' && (float) $before === 0.0 && empty($profile['allow_zero_price'])) {
                    throw new InvalidArgumentException('Zero prices are disabled for this profile.');
                }
                $effective = $after;
                if ($code === 'special_price' && $after === null && !empty($profile['max_price_change'])) {
                    $regular = $product->getData('price');
                    if ($regular === null || $regular === '') {
                        throw new InvalidArgumentException('A regular price is required to restore special_price under the percentage limit.');
                    }
                    $effective = (string) $regular;
                }
                $this->commerce->checkPrice($effective, $before, $profile, $code);
            }
            $changes[$code] = ['from' => $this->shorten($after), 'to' => $this->shorten($before) ?? ''];
        }
        foreach (['categories', 'gallery'] as $key) {
            if ($snapshot[$key]) {
                Values::change($changes, $key, array_keys($snapshot[$key]), []);
            }
        }
        if (!empty($snapshot['category_changes'])) {
            $added = $restored = [];
            foreach ($snapshot['category_changes'] as $id => $change) {
                if ($change['after'] !== null) {
                    $added[] = (int) $id;
                } else {
                    $restored[] = (int) $id;
                }
            }
            Values::change($changes, 'categories', $added, $restored);
        }
        if (!empty($snapshot['configurable'])) {
            Values::change($changes, 'configurable_children', $snapshot['configurable']['after']['children'],
                $snapshot['configurable']['before']['children']);
        }
        foreach ($snapshot['links'] as $link) {
            Values::change($changes, $link['type'] . ':' . $link['sku'], $link['after']['position'], $link['before']['position'] ?? '');
        }
        foreach ($snapshot['options'] as $title => $change) {
            $changes['custom_options:' . $title] = ['from' => 'Imported option', 'to' => $change['before'] === null ? 'Removed' : 'Previous settings'];
        }
        return $changes;
    }

    private function configurableReversal(Product $product, array $snapshot, bool $lock): array
    {
        $row = $this->relations->reversalPlan($product, $snapshot, $lock);
        $this->assignmentGuard->inspect($row, static fn (string $sku): ?array => null, $lock);
        return $row;
    }

    private function attribute(Product $product, string $code): ?object
    {
        $attribute = $this->productResource->getAttribute($code);
        return $attribute && $attribute->getId() && !$attribute->isStatic()
            && isset($product->getAttributes()[$code]) ? $attribute : null;
    }

    private function attributeIdentity(object $attribute): array
    {
        return [(int) $attribute->getId(), (string) $attribute->getFrontendInput(),
            (string) $attribute->getBackendType(), (int) $attribute->getIsGlobal()];
    }

    private function canRestoreAttribute(Product $product, object $attribute, string $code, ?array $before): bool
    {
        $value = $before['value'] ?? null;
        if ($value === null && (!$product->getStoreId() && ($attribute->getIsRequired() || in_array($code, ['price', 'status'], true)))) {
            return false;
        }
        if (in_array($code, ['description', 'short_description'], true) && $value !== null && (str_contains($value, '<') || str_contains($value, '{{'))) {
            try {
                if (DescriptionHtml::sanitize($value, $code) !== $value) {
                    return false;
                }
            } catch (InvalidArgumentException) {
                return false;
            }
        }
        if ($attribute->getFrontendInput() === 'select') {
            $db = $this->resource->getConnection();
            $axis = $db->select()->from(['super' => $this->table('catalog_product_super_attribute')], 'product_super_attribute_id')
                ->joinInner(['child' => $this->table('catalog_product_super_link')], 'super.product_id = child.parent_id', [])
                ->where('child.product_id = ?', (int) $product->getId())->where('super.attribute_id = ?', (int) $attribute->getId());
            if ($db->fetchOne($axis) !== false) {
                return false;
            }
        }
        if ($value !== null && in_array($attribute->getFrontendInput(), ['select', 'multiselect'], true)
            && $attribute->usesSource() && $attribute->getSource() instanceof Table
        ) {
            $available = array_map('strval', array_column($attribute->getSource()->getAllOptions(false), 'value'));
            return !array_diff(explode(',', $value), $available);
        }
        return true;
    }

    public function attributeValue(Product $product, object $attribute, bool $lock = false): ?array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($attribute->getBackend()->getTable(), ['value_id', 'value'])
            ->where($this->productResource->getLinkField() . ' = ?', $this->linkId($product))
            ->where('attribute_id = ?', (int) $attribute->getId())->where('store_id = ?', (int) $product->getStoreId())->forUpdate($lock));
        return $row ? ['id' => (int) $row['value_id'], 'value' => $row['value'] === null ? null : (string) $row['value']] : null;
    }

    public function categoryState(Product $product, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAssoc($db->select()->from($this->table('catalog_category_product'), ['category_id', 'entity_id', 'position'])
            ->where('product_id = ?', (int) $product->getId())->order('category_id')->forUpdate($lock));
        return array_map(static fn (array $row): array => ['id' => (int) $row['entity_id'], 'position' => (int) $row['position']], $rows);
    }

    private function categoryIdentity(int $id, bool $lock = false): ?array
    {
        $db = $this->resource->getConnection();
        return $db->fetchRow($db->select()->from($this->table('catalog_category_entity'), ['entity_id', 'path'])
            ->where('entity_id = ?', $id)->forUpdate($lock)) ?: null;
    }

    private function linkState(Product $product, string $type, string $target, bool $lock = false): ?array
    {
        $db = $this->resource->getConnection();
        $linked = $db->fetchRow($db->select()->from($this->productResource->getEntityTable(), ['entity_id', 'sku', 'type_id'])
            ->where('sku = ?', $target)->forUpdate($lock));
        if (!$linked || $linked['sku'] !== $target) {
            return null;
        }
        $typeId = $this->linkTypes->getLinkTypes()[$type];
        $link = $db->fetchRow($db->select()->from(['link' => $this->table('catalog_product_link')], 'link_id')
            ->joinLeft(['attribute' => $this->table('catalog_product_link_attribute')],
                "attribute.link_type_id = link.link_type_id AND attribute.product_link_attribute_code = 'position'", [])
            ->joinLeft(['position' => $this->table('catalog_product_link_attribute_int')],
                'position.link_id = link.link_id AND position.product_link_attribute_id = attribute.product_link_attribute_id', 'value')
            ->where('link.product_id = ?', $this->linkId($product))->where('link.linked_product_id = ?', (int) $linked['entity_id'])
            ->where('link.link_type_id = ?', $typeId)->forUpdate($lock));
        return $link ? ['id' => (int) $link['link_id'], 'product_id' => (int) $linked['entity_id'],
            'product_type' => $linked['type_id'], 'position' => (int) $link['value']] : null;
    }

    private function galleryState(Product $product, int $id, bool $lock = false): ?array
    {
        $db = $this->resource->getConnection();
        $field = $this->productResource->getLinkField();
        $entry = $db->fetchRow($db->select()->from(['gallery' => $this->table('catalog_product_entity_media_gallery')], ['value', 'media_type', 'disabled'])
            ->joinInner(['bound' => $this->table('catalog_product_entity_media_gallery_value_to_entity')], 'gallery.value_id = bound.value_id', [])
            ->where('gallery.value_id = ?', $id)->where('bound.' . $field . ' = ?', $this->linkId($product))->forUpdate($lock));
        if (!$entry || $entry['media_type'] !== 'image') {
            return null;
        }
        $state = $db->fetchAll($db->select()->from($this->table('catalog_product_entity_media_gallery_value'),
            ['record_id', 'store_id', 'label', 'position', 'disabled'])->where('value_id = ?', $id)
            ->where($field . ' = ?', $this->linkId($product))->order('record_id')->forUpdate($lock));
        $roles = [];
        foreach ($product->getAttributes() as $attribute) {
            if ($attribute->getFrontendInput() !== 'media_image') {
                continue;
            }
            $roles = array_merge($roles, $db->fetchCol($db->select()->from($attribute->getBackend()->getTable(), 'value_id')
                ->where($field . ' = ?', $this->linkId($product))->where('attribute_id = ?', (int) $attribute->getId())
                ->where('value = ?', $entry['value'])->order('value_id')->forUpdate($lock)));
        }
        return ['file' => $entry['value'], 'disabled' => (int) $entry['disabled'], 'state' => $state, 'roles' => $roles];
    }

    private function galleryFileMatches(string $file, array $image): bool
    {
        if (!preg_match('#^/?[a-zA-Z0-9_-]+/[a-zA-Z0-9_-]+/kramkit-[0-9a-f]{64}(?:_\d+)?\.(?:jpg|png|gif)$#D', $file)) {
            return false;
        }
        $directory = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        $path = 'catalog/product/' . ltrim($file, '/');
        try {
            if (!$directory->isFile($path) || (int) ($directory->stat($path)['size'] ?? 0) !== $image['size']) {
                return false;
            }
            $stream = $directory->openFile($path);
            try {
                $content = $stream->read($image['size'] + 1);
                return strlen($content) === $image['size'] && hash_equals($image['digest'], hash('sha256', $content));
            } finally {
                $stream->close();
            }
        } catch (FileSystemException) {
            return false;
        }
    }

    private function optionWitness(array $option, bool $lock = false): string
    {
        $db = $this->resource->getConnection();
        $id = $option['id'];
        $state = [];
        foreach (['', '_title', '_price', '_type_value'] as $suffix) {
            $select = $db->select()->from($this->table('catalog_product_option' . $suffix))->where('option_id = ?', $id);
            $state[] = $db->fetchAll($select->order($suffix === '' ? 'option_id' : match ($suffix) {
                '_title' => 'option_title_id', '_price' => 'option_price_id', '_type_value' => 'option_type_id',
            })->forUpdate($lock));
        }
        $ids = array_column($state[3], 'option_type_id');
        foreach ($ids ? ['_title', '_price'] : [] as $suffix) {
            $state[] = $db->fetchAll($db->select()->from($this->table('catalog_product_option_type' . $suffix))
                ->where('option_type_id IN (?)', $ids)->order('option_type' . $suffix . '_id')->forUpdate($lock));
        }
        return hash('sha256', Values::json($state));
    }

    private function quoted(int $productId, int $id, bool $lock): bool
    {
        $db = $this->resource->getConnection();
        return $db->fetchOne($db->select()->from(['item' => $this->table('quote_item')], [])
            ->joinInner(['value' => $this->table('quote_item_option')], 'item.item_id = value.item_id', 'option_id')
            ->where('item.product_id = ?', $productId)->where('value.code = ?', 'option_' . $id)->limit(1)->forUpdate($lock)) !== false;
    }

    private function shorten(?string $value): ?string
    {
        return $value !== null && mb_strlen($value) > 200 ? mb_substr($value, 0, 199) . '…' : $value;
    }

    private function conflict(string $field): never
    {
        throw new InvalidArgumentException('A later edit or dependent record conflicts with this reversal. Check ' . $field . '.');
    }

    private function linkId(Product $product): int
    {
        return (int) $product->getData($this->productResource->getLinkField());
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }
}
