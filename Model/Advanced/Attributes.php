<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;
use Magento\Catalog\Api\AttributeSetManagementInterface;
use Magento\Catalog\Model\Product;
use Magento\Eav\Api\Data\AttributeSetInterfaceFactory;
use Magento\Eav\Model\Config;
use Magento\Eav\Model\Entity\Attribute\Backend\ArrayBackend;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface as Scope;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;

class Attributes
{
    private const FORMATS = ['text' => 'varchar', 'textarea' => 'text', 'select' => 'int',
        'multiselect' => 'varchar', 'boolean' => 'int', 'price' => 'decimal', 'date' => 'datetime'];
    private const SCOPES = ['global' => Scope::SCOPE_GLOBAL, 'store' => Scope::SCOPE_STORE, 'website' => Scope::SCOPE_WEBSITE];
    private const PROTECTED = ['sku', 'entity_id', 'row_id', 'type_id', 'attribute_set_id', 'created_at', 'updated_at',
        'has_options', 'required_options', 'media_gallery', 'category_ids', 'website_ids', 'tier_price', 'stock_item',
        'image', 'small_image', 'thumbnail', 'swatch_image', 'image_label', 'small_image_label', 'thumbnail_label',
        'custom_layout', 'custom_layout_update', 'custom_layout_update_file', 'custom_design', 'custom_design_from',
        'custom_design_to', 'page_layout', 'url_path', 'options_container', 'gift_message_available'];
    private const CLEARABLE_CORE = ['description', 'short_description', 'meta_title', 'meta_keyword', 'meta_description',
        'manufacturer', 'cost', 'special_price', 'special_from_date', 'special_to_date', 'news_from_date', 'news_to_date'];

    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resource,
        private readonly AttributeSetInterfaceFactory $setFactory,
        private readonly AttributeSetManagementInterface $sets,
        private readonly EavSetupFactory $setupFactory
    ) {
    }

    public function set(string $name, int $existingId, bool $create): array
    {
        $entity = $this->config->getEntityType(Product::ENTITY);
        $defaultId = (int) $entity->getDefaultAttributeSetId();
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('eav_attribute_set'), ['attribute_set_id', 'attribute_set_name'])
            ->where('entity_type_id = ?', (int) $entity->getId());
        $row = $db->fetchRow($name === '' ? $query->where('attribute_set_id = ?', $existingId ?: $defaultId)
            : $query->where('attribute_set_name = ?', $name));
        if ($row && ($name === '' || $row['attribute_set_name'] === $name)) {
            $id = (int) $row['attribute_set_id'];
            if ($existingId && $id !== $existingId) {
                throw new InvalidArgumentException('An existing product must retain its attribute set.');
            }
            return ['id' => $id, 'name' => $row['attribute_set_name'], 'skeleton' => $id];
        }
        if ($row || $existingId || !$create || $name === '') {
            throw new InvalidArgumentException('Select an existing attribute set by its exact name or enable explicit set creation.');
        }
        Values::text($name, 'attribute_set_code', 100);
        return ['id' => 0, 'name' => $name, 'skeleton' => $defaultId];
    }

    public function inspect(array $fields, array $set, string $type, int $storeId, array &$changes, bool $html = false): array
    {
        $row = new DataObject(['attribute_set_id' => $set['skeleton'], 'store_id' => $storeId]);
        $models = $this->config->getEntityAttributes(Product::ENTITY, $row);
        $definitions = $this->definitions($fields['attribute_definitions'] ?? '', $models, $storeId, $changes);
        if ($set['id'] === 0) {
            Values::change($changes, 'attribute_set_code', null, $set['name']);
        }
        $descriptors = [];
        foreach ($fields['values'] as $code => $value) {
            if (in_array($code, self::PROTECTED, true)) {
                throw new InvalidArgumentException('The catalog feed cannot write the ' . $code . ' attribute directly.');
            }
            $attribute = $models[$code] ?? null;
            if ($attribute === null && !isset($definitions[$code])) {
                throw new InvalidArgumentException('The attribute set does not contain ' . $code . '.');
            }
            $def = $definitions[$code] ?? null;
            $attribute ??= $def['model'];
            $input = $attribute ? (string) $attribute->getFrontendInput() : $def['type'];
            $scope = $attribute ? (int) $attribute->getIsGlobal() : self::SCOPES[$def['scope']];
            $backend = $attribute ? $attribute->getBackendType() : self::FORMATS[$input];
            $applies = $attribute ? (array) $attribute->getApplyTo() : [];
            if ($applies && !in_array($type, $applies, true)) {
                throw new InvalidArgumentException('The ' . $code . ' attribute does not apply to ' . $type . ' products.');
            }
            if ($storeId !== 0 && $scope !== Scope::SCOPE_STORE) {
                throw new InvalidArgumentException('The ' . $code . ' attribute cannot be written at store-view scope.');
            }
            $options = in_array($input, ['select', 'multiselect'], true) && !self::enumerated($code)
                ? $this->options($attribute) : [];
            $descriptors[$code] = [
                'value' => $html && in_array($code, ['description', 'short_description'], true)
                    ? DescriptionHtml::sanitize($value, $code)
                    : $this->value($code, $value, $input, $backend, $options, $def['options'] ?? []),
                'options' => $options,
                'kind' => $input,
                'backend' => $backend,
                'scope' => $scope,
                'id' => $attribute ? (int) $attribute->getId() : 0,
            ];
        }

        return ['set' => $set, 'definitions' => $definitions, 'values' => $descriptors, 'required' => $models];
    }

    public function clearable(string $code, ?object $attribute, string $type, int $store): void
    {
        $backend = $attribute?->getBackendModel();
        if (!$attribute || !$attribute->getId() || $attribute->isStatic() || $attribute->getIsRequired()
            || in_array($code, self::PROTECTED, true)
            || ($attribute->getApplyTo() && !in_array($type, $attribute->getApplyTo(), true))
            || ($store && (int) $attribute->getIsGlobal() !== Scope::SCOPE_STORE)
            || (!in_array($code, self::CLEARABLE_CORE, true) && (!$attribute->getIsUserDefined()
                || ($backend && $backend !== ArrayBackend::class) || !isset(self::FORMATS[$attribute->getFrontendInput()])))
        ) {
            throw new InvalidArgumentException('Catalog cannot explicitly clear ' . $code . ' in this product and store scope.');
        }
    }

    public function configurableAttribute(string $code, int $setId, array $planned): array
    {
        $attr = $this->config->getEntityAttributes(Product::ENTITY, new DataObject(['attribute_set_id' => $setId]))[$code]
            ?? null;
        $def = $planned[$code] ?? null;
        if ($attr === null && $def === null) {
            throw new InvalidArgumentException('The configurable attribute set does not contain ' . $code . '.');
        }
        if ($attr !== null) {
            if (
                $attr->getFrontendInput() !== 'select' || (int) $attr->getIsGlobal() !== Scope::SCOPE_GLOBAL
                || !(bool) $attr->getIsVisible() || !$attr->usesSource() || !$attr->getSource() instanceof Table
            ) {
                throw new InvalidArgumentException('Use a visible, global dropdown with Magento options for ' . $code . '.');
            }
            return ['id' => (int) $attr->getId(), 'label' => (string) $attr->getFrontendLabel()];
        }
        if ($def['scope'] !== 'global' || $def['type'] !== 'select') {
            throw new InvalidArgumentException('A new configurable attribute must be a global dropdown.');
        }
        return ['id' => 0, 'label' => $def['label']];
    }

    public function valueForVariant(string $code, string $value, array $planned = []): string
    {
        $attribute = $this->config->getAttribute(Product::ENTITY, $code);
        return $this->optionValue($code, $value, $this->options($attribute->getId() ? $attribute : null), $planned);
    }

    public function current(mixed $value, array $descriptor): ?string
    {
        if ($value === null || $value === false || $value === '') {
            return null;
        }
        if (is_array($value)) {
            $value = implode(',', $value);
        }
        if ($descriptor['backend'] === 'decimal') {
            return str_starts_with((string) $value, '-') ? (string) $value : Values::decimal((string) $value, 'current catalog value', 16, 6);
        }
        if ($descriptor['kind'] === 'multiselect') {
            $values = explode(',', (string) $value);
            sort($values, SORT_STRING);
            return implode(',', $values);
        }
        return (string) $value;
    }

    public function resolve(string $code, string $value, string $kind): string
    {
        if (!in_array($kind, ['select', 'multiselect'], true) || self::enumerated($code)) {
            return $value;
        }
        $resolved = [];
        foreach (explode(',', $value) as $part) {
            $resolved[] = str_starts_with($part, '@') ? $this->valueForVariant($code, substr($part, 1)) : $part;
        }
        sort($resolved, SORT_STRING);
        return implode(',', $resolved);
    }

    public function provision(array $plan): int
    {
        $set = $plan['set'];
        if (!$set['id']) {
            $set = $this->set($set['name'], 0, true);
        }
        if (!$set['id']) {
            $created = $this->sets->create($this->setFactory->create()->setAttributeSetName($set['name']), $set['skeleton']);
            $set['id'] = (int) $created->getAttributeSetId();
        }
        if (!$plan['definitions']) {
            return $set['id'];
        }
        $setup = $this->setupFactory->create();
        foreach ($plan['definitions'] as $code => $definition) {
            $attributeId = (int) $setup->getAttributeId(Product::ENTITY, $code);
            if (!$attributeId) {
                $input = $definition['type'];
                $data = ['type' => self::FORMATS[$input], 'input' => $input, 'label' => $definition['label'],
                    'global' => self::SCOPES[$definition['scope']], 'user_defined' => true, 'required' => false,
                    'visible' => true, 'is_html_allowed_on_front' => false];
                if (in_array($input, ['select', 'multiselect'], true)) {
                    $data['source'] = Table::class;
                }
                if ($input === 'multiselect') {
                    $data['backend'] = ArrayBackend::class;
                }
                $setup->addAttribute(Product::ENTITY, $code, $data);
                $this->config->clear();
                $attributeId = (int) $setup->getAttributeId(Product::ENTITY, $code);
            }
            $missing = array_diff($definition['options'], array_keys($this->options(
                $this->config->getAttribute(Product::ENTITY, $code)
            )));
            if ($missing) {
                $setup->addAttributeOption(['attribute_id' => $attributeId, 'values' => array_values($missing)]);
                $this->config->clear();
            }
            if (!$definition['assigned']) {
                $setup->addAttributeToSet(Product::ENTITY, $set['id'], $setup->getDefaultAttributeGroupId(Product::ENTITY, $set['id']), $attributeId);
                $this->config->clear();
            }
        }
        return $set['id'];
    }

    private function definitions(string $input, array $models, int $storeId, array &$changes): array
    {
        if ($input === '') {
            return [];
        }
        if ($storeId !== 0) {
            throw new InvalidArgumentException('Attribute definitions require an admin-scope row.');
        }
        $definitions = [];
        foreach (Values::objects($input, 'attribute_definitions') as $row) {
            $code = (string) ($row['code'] ?? '');
            $label = Values::text(trim((string) ($row['label'] ?? '')), 'attribute label');
            $type = (string) ($row['type'] ?? 'text');
            $scope = (string) ($row['scope'] ?? 'global');
            $options = $row['options'] ?? [];
            if (
                !preg_match('/^[a-z][a-z0-9_]{1,29}$/D', $code) || !$label || isset($definitions[$code])
                || !isset(self::FORMATS[$type], self::SCOPES[$scope]) || !is_array($options) || !array_is_list($options)
                || in_array($code, self::PROTECTED, true) || self::enumerated($code)
            ) {
                throw new InvalidArgumentException('Check the attribute definition code, label, input type, scope and options.');
            }
            $labels = [];
            foreach ($options as $option) {
                if (
                    !is_string($option) || trim($option) !== $option || $option === '' || str_starts_with($option, '@') || str_contains($option, ',')
                    || ctype_digit($option) || isset($labels[mb_strtolower($option)])
                ) {
                    throw new InvalidArgumentException('Supply unique, nonnumeric dropdown labels without a leading @ or commas.');
                }
                $labels[mb_strtolower($option)] = Values::text(trim($option), 'attribute option');
            }
            $options = array_values($labels);
            $attribute = $this->config->getAttribute(Product::ENTITY, $code);
            if (!$attribute->getId()) {
                $attribute = null;
            } elseif (
                !$attribute->getIsUserDefined() || (string) $attribute->getFrontendInput() !== $type
                || (int) $attribute->getIsGlobal() !== self::SCOPES[$scope] || $attribute->getFrontendLabel() !== $label
            ) {
                throw new InvalidArgumentException('The existing ' . $code . ' definition must match its label, input type and scope.');
            }
            if (
                $options && (!in_array($type, ['select', 'multiselect'], true)
                || ($attribute && !$attribute->getSource() instanceof Table))
            ) {
                throw new InvalidArgumentException('Options can only be appended to Magento dropdown and multiselect attributes.');
            }
            $existingOptions = $options ? array_keys($this->options($attribute)) : [];
            $missing = array_diff($options, $existingOptions);
            foreach ($missing as $option) {
                if (in_array(mb_strtolower($option), array_map('mb_strtolower', $existingOptions), true)) {
                    throw new InvalidArgumentException('Match existing attribute option labels exactly, including case.');
                }
            }
            $assigned = isset($models[$code]);
            Values::change(
                $changes,
                'attribute:' . $code,
                $attribute ? ['assigned' => $assigned, 'options' => $existingOptions] : null,
                ['assigned' => true, 'options' => array_merge($existingOptions, array_values($missing))]
            );
            $definitions[$code] = ['label' => $label, 'type' => $type, 'scope' => $scope, 'options' => $options,
                'model' => $attribute, 'assigned' => $assigned];
        }
        return $definitions;
    }

    private function options(?object $attribute): array
    {
        if ($attribute === null || !$attribute->getId() || !$attribute->usesSource()) {
            return [];
        }
        $attribute = clone $attribute;
        $attribute->setStoreId(0);
        $options = [];
        foreach ($attribute->getSource()->getAllOptions(false) as $option) {
            if (!is_scalar($option['value']) || !is_scalar($option['label']) && !$option['label'] instanceof \Stringable) {
                continue;
            }
            $label = (string) $option['label'];
            $id = (string) $option['value'];
            if ($id !== '') {
                $options[$label] = isset($options[$label]) ? '' : $id;
            }
        }
        return $options;
    }

    private function value(string $code, string $value, string $input, string $backend, array $options, array $newOptions): string
    {
        $enumerations = [
            'status' => ['1' => '1', '2' => '2', 'enabled' => '1', 'disabled' => '2', 'yes' => '1', 'no' => '2', '0' => '2'],
            'visibility' => ['1' => '1', '2' => '2', '3' => '3', '4' => '4', 'not visible individually' => '1',
                'catalog' => '2', 'search' => '3', 'catalog, search' => '4', 'catalog and search' => '4'],
            'price_type' => ['fixed' => '1', 'dynamic' => '0', '1' => '1', '0' => '0'],
            'sku_type' => ['fixed' => '1', 'dynamic' => '0', '1' => '1', '0' => '0'],
            'weight_type' => ['fixed' => '1', 'dynamic' => '0', '1' => '1', '0' => '0'],
            'price_view' => ['price range' => '0', 'as low as' => '1', '0' => '0', '1' => '1'],
            'shipment_type' => ['together' => '0', 'separately' => '1', '0' => '0', '1' => '1'],
        ];
        if (isset($enumerations[$code])) {
            return $enumerations[$code][strtolower($value)] ?? throw new InvalidArgumentException('Unknown value for ' . $code . '.');
        }
        if ($code === 'url_key' && !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $value)) {
            throw new InvalidArgumentException('Use lowercase letters, digits and single hyphens for url_key.');
        }
        if ($input === 'boolean' || $code === 'links_purchased_separately') {
            return (string) Values::bool($value, $code);
        }
        if (in_array($input, ['select', 'multiselect'], true)) {
            $inputs = $input === 'select' ? [$value] : Values::list(str_replace('|', ',', $value));
            $resolved = array_unique(array_map(fn (string $item): string => $this->optionValue($code, $item, $options, $newOptions), $inputs));
            sort($resolved, SORT_STRING);
            return implode(',', $resolved);
        }
        return match ($backend) {
            'decimal' => Values::decimal($value, $code, 12, 6),
            'datetime' => Values::date($value, $code),
            'int' => (string) Values::integer($value, $code),
            'text' => Values::text($value, $code, 65535, true),
            'varchar' => Values::text($value, $code, $code === 'url_key' ? 200 : 255),
            default => throw new InvalidArgumentException('Unsupported input type for ' . $code . '.'),
        };
    }

    private static function enumerated(string $code): bool
    {
        return in_array($code, ['status', 'visibility', 'price_type', 'sku_type', 'weight_type', 'price_view', 'shipment_type',
            'links_purchased_separately'], true);
    }

    private function optionValue(string $code, string $value, array $options, array $newOptions): string
    {
        if (isset($options[$value]) && $options[$value] !== '') {
            return $options[$value];
        }
        if (in_array($value, $options, true) && $value !== '') {
            return $value;
        }
        if (in_array($value, $newOptions, true)) {
            return '@' . $value;
        }
        throw new InvalidArgumentException('Unknown or ambiguous Magento option for ' . $code . '.');
    }
}
