<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Block\Adminhtml;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\Phrase;

class Report extends Workspace
{
    private const PREVIEW_LIFETIME_SECONDS = 1800;

    public function isCleanPreview(array $run): bool
    {
        return in_array($run['kind'], ['preview', 'undo', 'repair'], true) && $run['status'] === 'ready' && (int)$run['errors'] === 0;
    }

    public function isFreshPreview(array $run): bool
    {
        $createdAt = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            (string)$run['created_at'],
            new DateTimeZone('UTC')
        );
        return $createdAt && $createdAt->getTimestamp() + self::PREVIEW_LIFETIME_SECONDS > time();
    }

    public function canReverse(array $run, array $profile): bool
    {
        return $this->canApply() && (int)$run['applied'] > 0 && (int)$run['revision'] === (int)$profile['revision']
            && $profile['mode'] !== 'supplier'
            && in_array($run['status'], ['completed', 'partial', 'cancelled', 'failed'], true);
    }

    public function impact(array $run): array
    {
        $data = json_decode((string)($run['impact'] ?? ''), true);
        if (!is_array($data)) {
            return [];
        }

        $metrics = [
            'filtered' => __('Filtered Out'),
            'stock_drift' => __('Physical Quantity Differences'),
            'preserved' => __('Rows with Manual Edits Preserved'),
            'withdrawn' => __('Missing Managed Products'),
            'returned' => __('Reactivated Products'),
            'price_up' => __('Price Increases'),
            'price_down' => __('Price Decreases'),
            'price_anomalies' => __('Price Anomalies'),
            'stock_anomalies' => __('Stock Anomalies'),
            'zero' => __('Zero Quantity'),
            'unavailable' => __('Unavailable'),
            'disabled' => __('Products Disabled'),
            'supplier_changes' => __('Supplier Changes'),
            'margin_at_risk' => __('Margin at Risk'),
            'margin_declines' => __('Lower Projected Gross Margin'),
            'shortages' => __('Stockout Before Delivery'),
            'projected_unavailable' => __('Projected Salable Quantity at or Below Zero'),
        ];
        $impact = [];
        foreach ($metrics as $key => $label) {
            if (isset($data[$key])) {
                $impact[$key] = ['label' => $label, 'value' => (int)$data[$key]];
            }
        }
        return $impact;
    }

    public function offerReason(string $reason): Phrase
    {
        return match ($reason) {
            'pool_representative' => __('Pool Representative'),
            'shared_pool_duplicate' => __('Shared Pool Route'),
            'stale' => __('Stale Snapshot'),
            'outage' => __('Supplier Outage'),
            'disabled' => __('Supplier Disabled'),
            'invalid_timestamp' => __('Invalid Timestamp'),
            'never_received' => __('Awaiting Snapshot'),
            'lead_time_exceeded' => __('Outside Lead Time Limit'),
            'covered_by_buffer' => __('Buffer Exhausted'),
            'crosswalk_changed' => __('Crosswalk Changed'),
            'reported_out_of_stock' => __('Reported Out of Stock'),
            default => __(str_replace('_', ' ', $reason)),
        };
    }

    public function forecastStatus(string $status): Phrase
    {
        return match ($status) {
            'estimated' => __('Estimated'),
            'pending_product' => __('Product Pending'),
            'outside_website' => __('Outside Website'),
            'no_stock_effect' => __('No Stock Effect'),
            default => __('Unavailable'),
        };
    }

    public function quantityValue(mixed $value): string|Phrase
    {
        return $value === null ? __('Unavailable') : (string)$value;
    }

    public function displayValue(string $field, string $value): string|Phrase
    {
        return match ($field . '=' . $value) {
            'status=1' => __('Enabled (1)'),
            'status=2' => __('Disabled (2)'),
            'is_in_stock=1' => __('In Stock (1)'),
            'is_in_stock=0' => __('Out of Stock (0)'),
            default => $value,
        };
    }

    public function rowAction(string $action): Phrase
    {
        return match ($action) {
            'create' => __('Create'),
            'update' => __('Update'),
            'unchanged' => __('Unchanged'),
            'error' => __('Error'),
            'quarantine' => __('Quarantined'),
            default => __('Unknown'),
        };
    }
}
