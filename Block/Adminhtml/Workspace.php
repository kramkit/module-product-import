<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Workspace extends Template
{
    public function actionUrl(string $action, array $params = []): string
    {
        return $this->getUrl('kkimport/manage/' . $action, $params);
    }

    public function canReview(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductImport::review');
    }

    public function canAudit(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductImport::audit');
    }

    public function canManage(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductImport::manage');
    }

    public function canConnect(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductImport::connections');
    }

    public function canApply(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductImport::apply');
    }

    public function canFulfill(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductImport::fulfill');
    }

    public function canOperate(): bool
    {
        return $this->canManage() && $this->canApply();
    }

    public function deskUrl(string $section, array $params = []): string
    {
        return $this->actionUrl('desk', ['section' => $section] + $params);
    }

    public function modes(): array
    {
        return [
            'upsert' => __('Create and Update Products'),
            'update' => __('Update Existing Products'),
            'prices' => __('Update Prices'),
            'stock' => __('Update Inventory'),
            'catalog' => __('Catalog Import'),
            'supplier' => __('Supplier Sourcing'),
        ];
    }

    public function schedules(): array
    {
        return [
            0 => __('Disabled'),
            15 => __('Every 15 Minutes'),
            60 => __('Every Hour'),
            360 => __('Every 6 Hours'),
            1440 => __('Daily'),
        ];
    }

    public function fields(): array
    {
        return [
            'sku' => __('SKU'),
            'name' => __('Product Name'),
            'price' => __('Price'),
            'weight' => __('Weight'),
            'status' => __('Product Status'),
            'description' => __('Description'),
            'short_description' => __('Short Description'),
            'qty' => __('Quantity'),
            'source_code' => __('Inventory Source'),
            'is_in_stock' => __('Stock Status'),
            'supplier_sku' => __('Supplier SKU'),
            'ean' => __('EAN or GTIN'),
            'cost' => __('Supplier Unit Cost'),
            'lead_days' => __('Lead Time in Days'),
            'version' => __('Snapshot Version'),
            'operation' => __('Offer Operation'),
            'base_version' => __('Previous Supplier Version'),
            'expected_qty' => __('Expected Physical Quantity'),
            'snapshot_at' => __('Inventory Snapshot Time (Unix seconds)'),
            'backorders' => __('Backorders'),
            'min_qty' => __('Out-of-Stock Threshold'),
            'min_sale_qty' => __('Minimum Cart Quantity'),
            'max_sale_qty' => __('Maximum Cart Quantity'),
            'qty_increments' => __('Quantity Increment'),
            'enable_qty_increments' => __('Enable Quantity Increments'),
        ];
    }

    public function statusLabel(string $status): Phrase
    {
        return match ($status) {
            'ready' => __('Ready'),
            'compared' => __('Compared'),
            'blocked' => __('Blocked'),
            'running' => __('Running'),
            'queued' => __('Queued'),
            'retryable' => __('Retryable'),
            'paused' => __('Paused'),
            'cancelled' => __('Cancelled'),
            'completed' => __('Completed'),
            'failed' => __('Failed'),
            'partial' => __('Partial'),
            'stale' => __('Stale'),
            'skipped' => __('Skipped'),
            'used' => __('Used'),
            'fresh' => __('Fresh'),
            'disabled' => __('Disabled'),
            'outage' => __('Outage'),
            'never_received' => __('Awaiting Snapshot'),
            'invalid_timestamp' => __('Invalid Timestamp'),
            default => __('Unknown'),
        };
    }

    public function statusClass(string $status): string
    {
        return match ($status) {
            'ready', 'completed', 'compared', 'fresh' => 'grid-severity-notice',
            'blocked', 'failed', 'stale', 'outage', 'invalid_timestamp' => 'grid-severity-critical',
            default => 'grid-severity-minor',
        };
    }

    public function isActive(array $run): bool
    {
        return in_array($run['status'], \KramKit\ProductImport\Model\History::ACTIVE, true);
    }

    public function runKind(string $kind): Phrase
    {
        return match ($kind) {
            'preview' => __('Dry Run'),
            'apply' => __('Manual Import'),
            'cron' => __('Scheduled Import'),
            'automation' => __('Workflow Import'),
            'undo' => __('Rollback Preview'),
            'repair' => __('Correction Preview'),
            'restore' => __('Rollback'),
            default => __('Unknown'),
        };
    }
}
