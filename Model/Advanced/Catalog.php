<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ProductFactory;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogUrlRewrite\Model\ProductUrlPathGenerator;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Api\WebsiteRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Throwable;

class Catalog
{
    private const TYPES = ['simple', 'configurable', 'bundle', 'grouped', 'virtual', 'downloadable'];
    private const KEYS = ['sku', 'store_view_code', 'attribute_set_code', 'product_type', 'product_websites',
        'categories', 'create_categories', 'create_attribute_set', 'attribute_definitions', 'additional_attributes',
        'save_rewrites_history', 'custom_options', 'clear_fields', 'category_action', 'website_action', Variants::MARKER];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductFactory $productFactory,
        private readonly ProductResource $productResource,
        private readonly StoreRepositoryInterface $storeRepository,
        private readonly WebsiteRepositoryInterface $websiteRepository,
        private readonly StoreManagerInterface $stores,
        private readonly ProductUrlPathGenerator $urlPaths,
        private readonly UrlFinderInterface $urls,
        private readonly Attributes $attributes,
        private readonly Categories $categories,
        private readonly Gallery $gallery,
        private readonly Commerce $commerce,
        private readonly Relations $relations,
        private readonly Composite $composite,
        private readonly Variants $variants,
        private readonly Options $options,
        private readonly Reversal $reversal,
        private readonly AssignmentGuard $assignmentGuard
    ) {
    }

    public function expand(array $records): array
    {
        return $this->variants->expand($records);
    }

    public function inspect(array $records, array $profile, bool $lock = false): array
    {
        $records = array_values($records);
        $rows = $inputs = $prepared = $default = $seen = $children = [];
        foreach ($records as $index => $record) {
            $p = $index + 1;
            $rows[$p] = ['row' => $p, 'sku' => '', 'source_code' => '', 'action' => 'error', 'changes' => [], 'error' => ''];
            try {
                $fields = Values::record($record);
                foreach (array_keys($fields, Values::CLEAR, true) as $key) {
                    if (in_array($key, array_merge(self::KEYS, Gallery::FIELDS, Commerce::FIELDS, Relations::FIELDS, Composite::FIELDS), true)) {
                        throw new InvalidArgumentException('The clear marker requires a supported product attribute column. Check ' . $key . '.');
                    }
                }
                $sku = Values::sku($fields['sku'] ?? '');
                $rows[$p]['sku'] = $sku;
                $scope = $this->scope($fields, $profile);
                $fold = mb_strtolower($sku);
                if (isset($seen[$fold][$scope['id']])) {
                    throw new InvalidArgumentException('A SKU can appear only once in each store scope.');
                }
                if (isset($seen[$fold]['sku']) && $seen[$fold]['sku'] !== $sku) {
                    throw new InvalidArgumentException('Use consistent SKU case across scopes.');
                }
                $seen[$fold]['sku'] = $sku;
                $seen[$fold][$scope['id']] = $p;
                $inputs[$p] = ['sku' => $sku, 'fields' => $fields, 'scope' => $scope];
            } catch (InvalidArgumentException | LocalizedException $exception) {
                $rows[$p]['error'] = $exception->getMessage();
            }
        }
        uasort($inputs, static fn (array $a, array $b): int => $a['scope']['id'] <=> $b['scope']['id']);
        foreach ($inputs as $p => $input) {
            try {
                $row = $this->prepare($input, $profile, $default[$input['sku']] ?? null);
                $prepared[$p] = $row;
                if (!$row['store']) {
                    $default[$row['sku']] = $row;
                }
            } catch (InvalidArgumentException | LocalizedException $exception) {
                $rows[$p]['error'] = $exception->getMessage();
            }
        }
        foreach ($default as $sku => $row) {
            if (!isset($row['fields']['parent_sku'])) {
                continue;
            }
            $parent = $row['fields']['parent_sku'];
            if (!isset($default[$parent]) || $default[$parent]['type'] !== 'configurable' || !in_array($row['type'], ['simple', 'virtual'], true)) {
                $p = $seen[mb_strtolower((string) $sku)][0];
                $rows[$p]['error'] = 'A parent_sku requires a configurable admin-scope row and a simple or virtual child.';
                continue;
            }
            $children[$parent][] = (string) $sku;
        }
        $targets = $default;
        $lookup = function (string $sku) use (&$targets): ?array {
            if (!array_key_exists($sku, $targets)) {
                $product = $this->find($sku, 0);
                $targets[$sku] = $product ? ['sku' => $sku, 'id' => (int) $product->getId(),
                    'type' => $product->getTypeId(), 'websites' => $this->websiteIds($product),
                    'metadata' => ['values' => [], 'definitions' => []], 'product' => $product] : null;
            }
            return $targets[$sku];
        };
        $work = $claims = $definitions = $fingerprints = [];
        $zero = $disabled = 0;
        foreach ($prepared as $p => $row) {
            if ($rows[$p]['error'] !== '') {
                continue;
            }
            try {
                $changes = $row['changes'];
                $this->claimMetadata($row, $definitions);
                $this->claimUrls($row, $claims);
                $row['relations'] = $this->relations->inspect($row, $children[$row['sku']] ?? [], $lookup, $changes, $lock);
                $row['assignment_witness'] = $this->assignmentGuard->inspect($row, $lookup, $lock);
                $row['composite'] = $this->composite->inspect($row, $lookup, $profile, $changes);
                $row['commerce'] = $this->commerce->inspect($row['fields'], $row, $profile, $changes);
                $row['changes'] = $changes;
                $rows[$p]['source_code'] = $row['commerce']['inventory']['source']
                    ?? ($row['fields']['source_code'] ?? (isset($row['fields']['qty']) ? ($profile['default_source'] ?? 'default') : ''));
                $rows[$p]['changes'] = $this->report($changes);
                $rows[$p]['action'] = $row['create'] ? 'create' : ($changes ? 'update' : 'unchanged');
                if ($rows[$p]['action'] !== 'unchanged') {
                    $work[$p] = $row;
                    $zero += (int) (($changes['qty']['to'] ?? null) === '0');
                    $disabled += (int) (($changes['status']['to'] ?? null) === '2');
                }
                $fingerprints[$p] = $this->fingerprint($row);
            } catch (InvalidArgumentException | LocalizedException $exception) {
                $rows[$p]['error'] = $exception->getMessage();
            }
        }

        $summary = ['total' => count($records), 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0];
        foreach ($rows as $row) {
            $summary[match ($row['action']) {
                'create' => 'created', 'update' => 'updated', 'unchanged' => 'unchanged', default => 'errors',
            }]++;
        }
        ksort($fingerprints);
        $summary['plan_hash'] = hash('sha256', Values::json([$records, $fingerprints, $rows]));
        $reasons = [];
        if (!$records || $summary['errors']) {
            $reasons[] = 'Correct all catalog record errors and preview the file again.';
        }
        if (count($work) > ($profile['max_changes'] ?? PHP_INT_MAX)) {
            $reasons[] = 'The number of changed records exceeds the profile limit.';
        }
        if ($zero > ($profile['max_zero_stock'] ?? PHP_INT_MAX)) {
            $reasons[] = 'The number of records changing quantity to zero exceeds the profile limit.';
        }
        if ($disabled > ($profile['max_disabled'] ?? PHP_INT_MAX)) {
            $reasons[] = 'The number of records changing to disabled exceeds the profile limit.';
        }
        return ['summary' => $summary, 'rows' => $rows, 'work' => ['records' => $records, 'items' => $work],
            'block' => implode(' ', $reasons)];
    }

    public function apply(array $batch, array $profile, ?callable $persistSnapshots = null): array
    {
        if (($batch['block'] ?? 'Invalid catalog plan.') !== '' || !isset($batch['work']['records'], $batch['summary']['plan_hash'])) {
            throw new InvalidArgumentException('A complete, clean catalog preview is required.');
        }
        $skus = array_column($batch['rows'], 'sku');
        $sensitive = ['product_websites', '_product_websites', 'website_code', 'website_action', 'configurable_children',
            'configurable_children_action', 'configurable_variations', 'parent_sku'];
        $items = $batch['work']['items'] ?? null;
        if ($items === null && array_filter($batch['work']['records'], static fn (array $fields): bool =>
            (bool) array_intersect_key($fields, array_flip($sensitive)))) {
            $items = $this->inspect($batch['work']['records'], $profile)['work']['items'];
        }
        foreach ($items ?? [] as $row) {
            array_push($skus, ...array_map('strval', array_keys($row['assignment_witness'])));
        }
        return $this->transaction($skus, function () use ($batch, $profile, $persistSnapshots): array {
            $current = $this->inspect($batch['work']['records'], $profile, true);
            if ($current['block'] !== '' || !hash_equals($batch['summary']['plan_hash'], $current['summary']['plan_hash'])) {
                throw new InvalidArgumentException('Catalog values or media changed after preview. Review the new plan.');
            }
            $items = $current['work']['items'];
            $sets = $categories = $before = [];
            foreach ($items as $position => $row) {
                if ($persistSnapshots && $row['product']) {
                    $before[$position] = $this->reversal->capture($row);
                }
                $sets[$position] = $this->attributes->provision($row['metadata']);
                $categories[$position] = $this->categories->provision($row['categories']['paths'] ?? []);
            }
            foreach ($items as $position => $row) {
                $this->saveProduct($row, $sets[$position], $categories[$position], $profile);
            }
            $this->stores->setCurrentStore(0);
            foreach ($items as $row) {
                if (array_filter($row['clears'])) {
                    $this->clearFields($row);
                }
                $this->relations->apply($row['sku'], $row['relations']);
                $this->composite->apply($row['sku'], $row['composite']);
                $this->commerce->save($row['sku'], $row['commerce']);
            }
            $verified = $this->inspect($batch['work']['records'], $profile);
            if ($verified['block'] !== '' || $verified['summary']['unchanged'] !== count($batch['work']['records'])) {
                foreach ($verified['rows'] as $record) {
                    if ($record['action'] !== 'unchanged') {
                        $details = $record['error'] ?: implode(', ', array_keys($record['changes']));
                        throw new InvalidArgumentException(sprintf('Magento could not verify catalog record %d (%s).', $record['row'], $details));
                    }
                }
                throw new InvalidArgumentException('Magento could not verify the imported catalog data.');
            }
            if ($persistSnapshots) {
                $snapshots = [];
                foreach ($before as $position => $state) {
                    $row = $items[$position];
                    $product = $this->find($row['sku'], $row['store']);
                    $snapshot = $this->reversal->snapshot($row, $product, $state, $categories[$position]);
                    if ($snapshot) {
                        $snapshots[$position] = $snapshot;
                    }
                }
                $persistSnapshots($snapshots);
            }
            $positions = array_keys($items);
            sort($positions, SORT_NUMERIC);
            return $positions;
        });
    }

    public function inspectReversal(array $tasks, array $profile): array
    {
        return $this->reversal->inspect($tasks, $profile);
    }

    public function applyReversal(array $batch, array $profile): array
    {
        if (($batch['block'] ?? 'Invalid reversal plan.') !== '' || !isset($batch['work']['records'], $batch['summary']['plan_hash'])) {
            throw new InvalidArgumentException('A complete, clean catalog reversal preview is required.');
        }
        $tasks = $batch['work']['records'];
        return $this->transaction($this->reversal->lockSkus($tasks), function () use ($batch, $tasks, $profile): array {
            $current = $this->reversal->inspect($tasks, $profile, true);
            if ($current['block'] !== '' || !hash_equals($batch['summary']['plan_hash'], $current['summary']['plan_hash'])) {
                throw new InvalidArgumentException('Catalog reversal conflicts with the current catalog. Review the latest preview.');
            }
            foreach ($tasks as $task) {
                $this->reversal->apply($task);
            }
            foreach ($tasks as $task) {
                $this->reversal->verify($task);
            }
            return array_keys($current['rows']);
        });
    }

    private function transaction(array $skus, callable $operation): array
    {
        $db = $this->resource->getConnection();
        $level = $db->getTransactionLevel();
        $store = $this->stores->getStore()->getId();
        $singleStore = $this->stores->hasSingleStore();
        $this->stores->setCurrentStore(0);
        if ($singleStore) {
            $this->stores->setIsSingleStoreModeAllowed(false);
        }
        $db->beginTransaction();
        try {
            if ($skus) {
                sort($skus, SORT_STRING);
                $db->fetchCol($db->select()->from($this->productResource->getEntityTable(), 'sku')
                    ->where('sku IN (?)', array_values(array_unique($skus)))->order('sku')->forUpdate(true));
            }
            $result = $operation();
            $db->commit();
            return $result;
        } catch (Throwable $exception) {
            while ($db->getTransactionLevel() > $level) {
                $db->rollBack();
            }
            throw $exception;
        } finally {
            if ($singleStore) {
                $this->stores->setIsSingleStoreModeAllowed(true);
            }
            $this->stores->setCurrentStore($store);
        }
    }

    private function prepare(array $input, array $profile, ?array $default): array
    {
        $fields = $input['fields'];
        $sku = $input['sku'];
        $store = $input['scope']['id'];
        $product = $this->find($sku, $store);
        $base = $store && $product ? $this->find($sku, 0) : $product;
        $id = (int) $product?->getId();
        $create = !$store && !$product;
        if ($store && !$product && !$default) {
            throw new InvalidArgumentException('A store-view row requires the SKU in Magento or an admin-scope row in this feed.');
        }
        $type = strtolower($fields['product_type'] ?? (string) ($base?->getTypeId() ?? $default['type'] ?? 'simple'));
        if (!in_array($type, self::TYPES, true) || ($base && $type !== $base->getTypeId()) || ($default && $type !== $default['type'])) {
            throw new InvalidArgumentException('Select a supported product type and retain the type of an existing SKU.');
        }
        $website = $store ? $input['scope']['website'] : (int) ($profile['website_id'] ?? 0);
        $beforeWebsites = $this->websiteIds($base);
        $websites = $store ? ($default['websites'] ?? $beforeWebsites) : $this->websitePlan($beforeWebsites, $fields, $website, $create);
        if (
            $store && (isset($fields['product_websites']) || isset($fields['categories']) || isset($fields['create_attribute_set'])
            || isset($fields['create_categories']) || isset($fields['website_action']) || isset($fields['category_action'])
            || !in_array($website, $websites, true))
        ) {
            throw new InvalidArgumentException('Store-view rows require an assigned website and store-scoped product values.');
        }
        $createSet = isset($fields['create_attribute_set']) && Values::bool($fields['create_attribute_set'], 'create_attribute_set');
        $set = $store && $default ? $default['metadata']['set'] : $this->attributes->set(
            $fields['attribute_set_code'] ?? '',
            (int) $base?->getAttributeSetId(),
            $createSet
        );
        if ($store && isset($fields['attribute_set_code']) && $fields['attribute_set_code'] !== $set['name']) {
            throw new InvalidArgumentException('Store-view rows must use the same attribute set as the admin-scope product.');
        }

        $values = array_diff_key($fields, array_flip(array_merge(
            self::KEYS,
            Gallery::FIELDS,
            Commerce::FIELDS,
            Relations::FIELDS,
            Composite::FIELDS
        )));
        foreach (Values::pairs($fields['additional_attributes'] ?? '') as $key => $value) {
            if (isset($values[$key]) && $values[$key] !== $value) {
                throw new InvalidArgumentException('Conflicting values for ' . $key . '.');
            }
            $values[$key] = $value;
        }
        foreach ($this->composite->titles($fields) as $key => $value) {
            $values[$key] ??= $value;
        }
        $clear = Values::list($fields['clear_fields'] ?? '');
        if (count($clear) !== count(array_unique($clear))) {
            throw new InvalidArgumentException('List each attribute only once in clear_fields.');
        }
        foreach (array_keys($values, Values::CLEAR, true) as $code) {
            $clear[] = $code;
            unset($values[$code]);
        }
        if ($clear && !$product) {
            throw new InvalidArgumentException('Explicit clearing requires an existing product.');
        }
        if ($create) {
            $this->creationDefaults($values, $type);
        }
        $changes = [];
        if (!$store) {
            Values::change($changes, 'product_websites', $beforeWebsites, $websites);
        }
        if ($create) {
            Values::change($changes, 'product_type', null, $type);
        }
        if (isset($values['custom_options'])) {
            throw new InvalidArgumentException('Supply custom_options as its own catalog field.');
        }
        $update = $this->attributes->inspect(['values' => $values] + $fields, $set, $type, $store, $changes, !empty($profile['html']));
        if ($create) {
            $this->required($update, $type);
        }
        if (isset($fields[Variants::MARKER]) && $product) {
            $parent = $this->find($fields['parent_sku'] ?? '', 0);
            if (!$parent || $parent->getTypeId() !== 'configurable' || !$this->relations->belongsTo($product, $parent)) {
                throw new InvalidArgumentException('A generated SKU already belongs to another catalog product.');
            }
            foreach (Values::list($fields[Variants::MARKER]) as $code) {
                $option = $update['values'][$code]['value'] ?? null;
                if ($option === null || $option !== (string) $product->getData($code)) {
                    throw new InvalidArgumentException('A generated SKU already uses a different variation option.');
                }
            }
        }
        foreach ($update['values'] as $key => $value) {
            $before = $this->attributes->current($product?->getData($key), $value);
            if (in_array($key, ['price', 'special_price', 'cost'], true)) {
                if ($key !== 'cost' && $value['value'] === '0' && empty($profile['allow_zero_price'])) {
                    throw new InvalidArgumentException('Zero prices are disabled for this profile.');
                }
                $this->commerce->checkPrice($before, $value['value'], $profile, $key);
            }
            Values::change($changes, $key, $before, $value['value']);
        }
        $clears = [];
        foreach (array_unique($clear) as $code) {
            if (array_key_exists($code, $values) || isset($update['definitions'][$code])) {
                throw new InvalidArgumentException('Supply either a value or a clear instruction for ' . $code . '.');
            }
            $attribute = $update['required'][$code] ?? null;
            $this->attributes->clearable($code, $attribute, $type, $store);
            if ($this->relations->usesVariationAttribute($product, (int) $attribute->getId())) {
                throw new InvalidArgumentException('A configurable child uses the ' . $code . ' attribute as a variation axis.');
            }
            $state = $this->reversal->attributeValue($product, $attribute);
            $clears[$code] = $state;
            if ($state !== null) {
                if ($code === 'special_price' && $state['value'] !== null && $state['value'] !== '' && !empty($profile['max_price_change'])) {
                    $regular = $update['values']['price']['value'] ?? $product->getData('price');
                    if ($regular === null || $regular === '') {
                        throw new InvalidArgumentException('A regular price is required to check the percentage limit when clearing special_price.');
                    }
                    $this->commerce->checkPrice($state['value'], (string) $regular, $profile, $code);
                }
                $changes[$code] = ['from' => $state['value'] ?? '[Empty override]', 'to' => $store ? '[Use default value]' : ''];
            }
        }
        foreach ([['special_from_date', 'special_to_date'], ['news_from_date', 'news_to_date']] as [$from, $to]) {
            if (!isset($values[$from]) && !isset($values[$to])) {
                continue;
            }
            $start = in_array($from, $clear, true) ? ($store ? $this->inheritedValue($from, $base, $default) : null)
                : ($update['values'][$from]['value'] ?? $product?->getData($from));
            $end = in_array($to, $clear, true) ? ($store ? $this->inheritedValue($to, $base, $default) : null)
                : ($update['values'][$to]['value'] ?? $product?->getData($to));
            if ($start && $end && $start > $end) {
                throw new InvalidArgumentException('The end date must follow the start date.');
            }
        }
        $categoryAction = Assignments::action($fields, 'category_action');
        Assignments::targets($fields, 'category_action', Values::list($fields['categories'] ?? ''));
        if ($create && $categoryAction === 'unassign') {
            throw new InvalidArgumentException('Category unassignment requires an existing product.');
        }
        $categoryState = $base && isset($fields['category_action']) ? $this->reversal->categoryState($base) : [];
        $categoryWebsites = $websites;
        if ($categoryAction === 'unassign') {
            $categoryWebsites = array_values(array_map(static fn ($site): int => (int) $site->getId(), $this->stores->getWebsites()));
            sort($categoryWebsites, SORT_NUMERIC);
        }
        $categories = $this->categories->inspect(
            $fields['categories'] ?? '',
            $categoryWebsites,
            $website,
            isset($fields['create_categories']) && (bool) Values::bool($fields['create_categories'], 'create_categories'),
            array_map('intval', (array) $base?->getCategoryIds()),
            $changes,
            $fields['category_action'] ?? null
        );
        $gallery = $this->gallery->inspect($fields, $product, $store, $changes, $profile);
        $options = $this->options->inspect($fields, $product, $store, $changes);
        $requiredOptions = (bool) $product?->getRequiredOptions() || (bool) array_filter(
            array_column($options, 'after'), static fn (array $option): bool => (bool) $option['required']
        );
        $redirect = isset($fields['save_rewrites_history']) ? Values::bool($fields['save_rewrites_history'], 'save_rewrites_history') : 1;
        if (isset($fields['save_rewrites_history']) && !isset($values['url_key'])) {
            throw new InvalidArgumentException('Supply url_key together with save_rewrites_history.');
        }

        return ['sku' => $sku, 'id' => $id, 'create' => $create, 'type' => $type, 'store' => $store, 'websites' => $websites,
            'product' => $product, 'fields' => $fields, 'metadata' => $update, 'changes' => $changes,
            'before_websites' => $beforeWebsites, 'category_witness' => $categoryState,
            'categories' => $categories, 'gallery' => $gallery, 'options' => $options, 'clears' => $clears,
            'required_options' => $requiredOptions, 'redirect' => $redirect];
    }

    private function creationDefaults(array &$values, string $type): void
    {
        $required = match ($type) {
            'simple' => ['name', 'price', 'weight'],
            'virtual', 'downloadable' => ['name', 'price'],
            'bundle' => isset($values['price_type']) && in_array(strtolower($values['price_type']), ['1', 'fixed'], true)
                ? ['name', 'price'] : ['name'],
            default => ['name'],
        };
        foreach ($required as $key) {
            if (!isset($values[$key])) {
                throw new InvalidArgumentException('A new ' . $type . ' product requires ' . $key . '.');
            }
        }
        $values += ['status' => '2', 'visibility' => '4'];
        if ($type === 'bundle') {
            $values += ['price_type' => 'dynamic', 'sku_type' => 'dynamic', 'weight_type' => 'dynamic',
                'price_view' => '0', 'shipment_type' => '0'];
        }
        if ($type === 'downloadable') {
            $values += ['links_purchased_separately' => '0'];
        }
        if (!isset($values['url_key'])) {
            $urlKey = $this->productFactory->create()->formatUrlKey($values['name']);
            if (!$urlKey) {
                throw new InvalidArgumentException('Supply a URL key for this product name.');
            }
            $values['url_key'] = substr($urlKey, 0, 200);
        }
    }

    private function required(array $metadata, string $type): void
    {
        foreach ($metadata['required'] as $code => $attribute) {
            if (
                isset($metadata['values'][$code]) || !$attribute->getIsRequired() || ($attribute->getDefaultValue() !== null && $attribute->getDefaultValue() !== '')
                || !$attribute->getIsUserDefined() || ($attribute->getApplyTo() && !in_array($type, $attribute->getApplyTo(), true))
            ) {
                continue;
            }
            throw new InvalidArgumentException('Supply the required product attribute ' . $code . '.');
        }
    }

    private function find(string $sku, int $store): ?Product
    {
        try {
            $product = $this->products->get($sku, true, $store, true);
        } catch (NoSuchEntityException) {
            return null;
        }
        if (!$product instanceof Product || $product->getSku() !== $sku) {
            throw new InvalidArgumentException('Use the exact Magento product SKU, including case.');
        }
        return $product;
    }

    private function scope(array $fields, array $profile): array
    {
        $code = $fields['store_view_code'] ?? '';
        if (in_array($code, ['admin', '0'], true)) {
            return ['id' => 0, 'website' => 0];
        }
        $id = (int) ($profile['store_id'] ?? 0);
        if ($code === '' && $id === 0) {
            return ['id' => 0, 'website' => 0];
        }
        $store = $code === '' ? $this->storeRepository->getActiveStoreById($id) : $this->storeRepository->getActiveStoreByCode($code);
        if ($code !== '' && $store->getCode() !== $code) {
            throw new InvalidArgumentException('Use the exact code of an active store view.');
        }
        return ['id' => (int) $store->getId(), 'website' => (int) $store->getWebsiteId()];
    }

    private function websiteIds(?Product $product): array
    {
        $ids = array_map('intval', (array) $product?->getWebsiteIds());
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function websitePlan(array $before, array $fields, int $preferred, bool $create): array
    {
        $action = Assignments::action($fields, 'website_action');
        $targets = Assignments::targets($fields, 'website_action', Values::list($fields['product_websites'] ?? ''));
        if ($create && $action === 'unassign') {
            throw new InvalidArgumentException('Website unassignment requires an existing product.');
        }
        $requested = [];
        foreach ($targets as $code) {
            $website = $this->websiteRepository->get($code);
            if ($website->getCode() !== $code || !(int) $website->getId()) {
                throw new InvalidArgumentException('Use the exact codes of storefront websites.');
            }
            $id = (int) $website->getId();
            if (isset($fields['website_action']) && isset($requested[$id])) {
                throw new InvalidArgumentException('List each website only once.');
            }
            $requested[$id] = $id;
        }
        $websites = array_values(Assignments::update($action, $before ? array_combine($before, $before) : [], $requested));
        if (!$websites) {
            if ($action !== 'append') {
                throw new InvalidArgumentException('A product must retain at least one storefront website.');
            }
            if (!$preferred || (int) $this->websiteRepository->getById($preferred)->getId() !== $preferred) {
                throw new InvalidArgumentException('Select a storefront website for this product.');
            }
            $websites[] = $preferred;
        }
        $websites = array_values(array_unique($websites));
        sort($websites, SORT_NUMERIC);
        return $websites;
    }

    private function claimMetadata(array $row, array &$definitions): void
    {
        foreach ($row['metadata']['definitions'] as $code => $definition) {
            $spec = array_intersect_key($definition, array_flip(['label', 'type', 'scope']));
            if (isset($definitions[$code]) && $definitions[$code] !== $spec) {
                throw new InvalidArgumentException('The same attribute has conflicting definitions in the feed.');
            }
            $definitions[$code] = $spec;
        }
    }

    public function checkSimpleUrl(array $fields, int $websiteId, array &$claims): void
    {
        $key = $this->productFactory->create()->formatUrlKey($fields['name']);
        if (!$key || strlen($key) > 255) {
            throw new InvalidArgumentException('Supply a unique URL key in Catalog mode for this product name.');
        }
        $this->claimUrls([
            'sku' => $fields['sku'],
            'id' => null,
            'store' => 0,
            'websites' => [$websiteId],
            'create' => true,
            'changes' => [],
            'metadata' => ['values' => ['url_key' => ['value' => $key], 'visibility' => ['value' => '4']]],
        ], $claims);
    }

    private function claimUrls(array $row, array &$claims): void
    {
        $key = $row['metadata']['values']['url_key']['value'] ?? (string) $row['product']?->getData('url_key');
        $urlChanges = array_intersect_key($row['changes'], array_flip(['url_key', 'product_websites', 'visibility']));
        if (
            !$key || ($row['metadata']['values']['visibility']['value'] ?? (string) $row['product']?->getVisibility()) === '1'
            || (!$row['create'] && !$urlChanges)
        ) {
            return;
        }
        $stores = $row['store'] ? [$this->stores->getStore($row['store'])] : array_filter(
            $this->stores->getStores(),
            static fn ($store): bool => in_array((int) $store->getWebsiteId(), $row['websites'], true)
        );
        foreach ($stores as $store) {
            $storeId = (int) $store->getId();
            $path = $this->urlPaths->getUrlPathWithSuffix($this->productFactory->create()->setUrlKey($key), $storeId);
            $claim = $storeId . ':' . $path;
            if (isset($claims[$claim]) && $claims[$claim] !== $row['sku']) {
                throw new InvalidArgumentException('Two products claim the same storefront URL path.');
            }
            $claims[$claim] = $row['sku'];
            $match = $this->urls->findOneByData(['request_path' => $path, 'store_id' => $storeId]);
            if ($match && ($match->getEntityType() !== 'product' || (int) $match->getEntityId() !== $row['id'])) {
                throw new InvalidArgumentException('The storefront URL path is already assigned.');
            }
        }
    }

    private function saveProduct(array $row, int $set, array $categories, array $profile): void
    {
        $changed = array_intersect_key($row['metadata']['values'], $row['changes']);
        if (
            !$row['create'] && !$changed && !isset($row['changes']['product_websites']) && !isset($row['changes']['categories'])
            && !isset($row['changes']['custom_options'])
            && !array_filter(array_keys($row['changes']), static fn (string $key): bool => str_starts_with($key, 'image:'))
        ) {
            return;
        }
        $this->stores->setCurrentStore($row['store']);
        $product = $this->find($row['sku'], $row['store']);
        if (!$product) {
            if (!$row['create']) {
                throw new InvalidArgumentException('A catalog product disappeared before the save.');
            }
            $product = $this->productFactory->create()->setSku($row['sku'])->setTypeId($row['type'])->setStoreId(0)
                ->setAttributeSetId($set);
            $changed = $row['metadata']['values'];
        }
        $product->setIgnoreLinksFlag(true);
        if (!$row['store']) {
            $product->setWebsiteIds($row['websites']);
            $product->getExtensionAttributes()->setWebsiteIds($row['websites']);
            if (isset($row['changes']['categories'])) {
                $product->getExtensionAttributes()->setCategoryLinks(null);
                $retained = array_diff((array) $product->getCategoryIds(), $row['categories']['remove']);
                $product->setCategoryIds(array_values(array_unique(array_merge($retained, $categories))));
            }
        }
        foreach ($changed as $code => $descriptor) {
            $product->setData($code, $this->attributes->resolve($code, $descriptor['value'], $descriptor['kind']));
        }
        if (isset($changed['url_key'])) {
            $product->setData('save_rewrites_history', $row['redirect']);
        }
        $this->gallery->apply($product, $row['gallery'], $profile);
        $this->options->apply($product, $row['options']);
        $saved = $this->products->save($product);
        if (!$saved->getId() || $saved->getSku() !== $row['sku']) {
            throw new InvalidArgumentException('Magento could not save the exact requested SKU.');
        }
    }

    private function inheritedValue(string $code, ?Product $base, ?array $planned): mixed
    {
        return array_key_exists($code, $planned['clears'] ?? []) ? null
            : ($planned['metadata']['values'][$code]['value'] ?? $base?->getData($code));
    }

    private function clearFields(array $row): void
    {
        $product = $this->find($row['sku'], $row['store']);
        if (!$product || (int) $product->getId() !== $row['id']) {
            throw new InvalidArgumentException('The product changed before explicit clearing.');
        }
        $db = $this->resource->getConnection();
        foreach (array_filter($row['clears']) as $code => $before) {
            $attribute = $this->productResource->getAttribute($code);
            if ($this->reversal->attributeValue($product, $attribute, true) !== $before) {
                throw new InvalidArgumentException('The ' . $code . ' value changed before explicit clearing.');
            }
            $db->delete($attribute->getBackend()->getTable(), ['value_id = ?' => $before['id']]);
        }
        $reloaded = $this->find($row['sku'], $row['store']);
        $this->reversal->refreshAttributes($reloaded, array_map(static fn (array $state): ?string => $state['value'],
            array_filter($row['clears'])));
    }

    private function fingerprint(array $row): array
    {
        $meta = $row['metadata'];
        $definitions = array_map(static fn (array $value): array => array_diff_key($value, ['model' => true]), $meta['definitions']);
        return array_diff_key($row, ['product' => true, 'metadata' => true]) +
            ['metadata' => ['set' => $meta['set'], 'definitions' => $definitions, 'values' => $meta['values']]];
    }

    private function report(array $changes): array
    {
        foreach ($changes as $key => &$change) {
            if (in_array($key, ['categories', 'product_websites', 'configurable_children'], true)) {
                continue;
            }
            foreach ($change as &$value) {
                if ($value !== null && mb_strlen($value) > 200) {
                    $value = mb_substr($value, 0, 199) . '…';
                }
            }
            unset($value);
        }
        unset($change);
        return $changes;
    }
}
