<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Block\Adminhtml;

use Magento\Backend\Block\Template\Context;
use Magento\Store\Model\StoreManagerInterface;

class Profile extends Workspace
{
    public const PROTECTED_FIELDS = ['schedule', 'connection', 'media_connection', 'after_profile_id', 'trigger_enabled',
        'join', 'policy_id', 'supplier', 'feed_id', 'webhook_id', 'export_id'];

    public function __construct(
        Context $context,
        private readonly StoreManagerInterface $stores,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function values(): array
    {
        return (array)$this->getData('pending') + (array)$this->getData('profile') + [
            'id' => 0, 'revision' => 0, 'name' => '', 'filename' => '', 'mode' => 'update', 'website_id' => 0,
            'store_id' => 0, 'default_source' => 'default', 'delimiter' => 'auto', 'encoding' => 'auto',
            'record_path' => '', 'mapping' => [], 'allow_zero_price' => 0, 'schedule' => 0, 'connection' => '',
            'version_column' => '', 'policy_id' => 0, 'supplier' => '', 'feed_id' => 0, 'webhook_id' => 0,
            'export_id' => 0, 'seo_check' => 0, 'transforms' => [], 'max_changes' => 500, 'max_price_change' => 0,
            'max_zero_stock' => 50, 'max_unavailable' => 50, 'max_disabled' => 50, 'max_shrink' => 25,
            'min_rows' => 1, 'max_age_minutes' => 0, 'max_qty_change' => 0, 'batch_size' => 500,
            'shadow' => 0, 'shadow_days' => 7, 'cutover_run' => 0, 'skip_invalid' => 0, 'adaptive' => 0,
            'filters' => [], 'group_related' => 0, 'preserve_edits' => 0, 'forecast' => 0,
            'manifest_column' => '', 'identity_create' => 0, 'stock_operation' => 'absolute',
            'workers' => 1, 'after_profile_id' => 0, 'identifier' => 'sku', 'html' => 0, 'media_connection' => '',
            'trigger_enabled' => 0, 'join' => [],
        ];
    }

    public function delimiters(): array
    {
        return [
            'auto' => __('Auto-detect'), 'comma' => __('Comma'), 'semicolon' => __('Semicolon'),
            'pipe' => __('Pipe'), 'tab' => __('Tab'),
        ];
    }

    public function websiteOptions(): array
    {
        $websites = [];
        foreach ($this->stores->getWebsites() as $website) {
            $websites[(int)$website->getId()] = $website->getName();
        }
        return $websites;
    }

    public function storeOptions(): array
    {
        $stores = [0 => __('Global Values')];
        foreach ($this->stores->getStores() as $store) {
            $stores[(int)$store->getId()] = __('%1 (%2)', $store->getName(), $store->getCode());
        }
        return $stores;
    }

    public function appliesTo(string $field): string
    {
        return match ($field) {
            'sku' => 'upsert update prices stock store supplier',
            'name', 'description', 'short_description' => 'upsert update store',
            'price' => 'upsert update prices',
            'qty' => 'upsert update stock supplier',
            'source_code', 'is_in_stock' => 'upsert update stock',
            'supplier_sku', 'ean', 'cost', 'lead_days', 'version', 'operation', 'base_version' => 'supplier',
            'expected_qty', 'snapshot_at', 'backorders', 'min_qty', 'min_sale_qty', 'max_sale_qty',
            'qty_increments', 'enable_qty_increments' => 'stock',
            default => 'upsert update',
        };
    }

    public function mappingRows(array $profile): array
    {
        $rows = [];
        $mapping = is_array($profile['mapping']) ? $profile['mapping'] : [];
        if (isset($profile['mapping_rows'])) {
            $mapping = [];
            foreach ($profile['mapping_rows'] as $row) {
                if ($profile['mode'] === 'catalog') {
                    $rows[] = $row + ['custom' => true];
                } elseif (isset($this->fields()[$row['target']])) {
                    $mapping[$row['target']] = $row['source'];
                }
            }
        }
        foreach ($this->fields() as $field => $label) {
            $rows[] = [
                'target' => $field,
                'source' => ($profile['mode'] === 'catalog' ? '' : (string)($mapping[$field] ?? '')),
                'label' => $label,
                'custom' => false,
            ];
        }
        if ($profile['mode'] === 'catalog' && !isset($profile['mapping_rows'])) {
            foreach ($mapping as $target => $source) {
                $rows[] = ['target' => $target, 'source' => $source, 'custom' => true];
            }
        }
        return $rows;
    }
}
