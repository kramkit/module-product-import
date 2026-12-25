<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Block\Adminhtml;

class Desk extends Workspace
{
    public function sections(): array
    {
        $sections = [
            'profiles' => __('Profile Library'),
            'evidence' => __('Run Evidence'),
            'sourcing' => __('Supplier Snapshots'),
        ];
        if ($this->canFulfill()) {
            $sections['fulfillment'] = __('Supplier Fulfillment');
        }
        return $sections;
    }

    public function cutoverCandidate(array $comparison): ?array
    {
        $daily = $comparison['daily'] ?? [];
        $latest = reset($daily);
        $cleanDays = array_filter($daily, static fn (array $day): bool =>
            $day['status'] === 'compared' && (int)$day['errors'] === 0 && (int)$day['quarantined'] === 0);
        if (
            empty($comparison['shadow']) || !$latest || $latest['status'] !== 'compared'
            || strtotime($latest['finished_at'] . ' UTC') < time() - 1800
            || count($cleanDays) < (int)$comparison['required_days']
        ) {
            return null;
        }
        return $latest;
    }

    public function sourcingTools(): array
    {
        $tools = [
            'cost-history' => [
                __('Snapshot Cost History'),
                __('Find accepted versions, timestamps, offer counts and cost-change summaries.'),
                ['supplier', 'before'],
            ],
            'offers' => [
                __('Historical Offers'),
                __('Review original mapped quantities and costs, up to 500 offers per page.'),
                ['supplier', 'version-id', 'page'],
            ],
            'correction' => [
                __('Prepare a Correction'),
                __('Download a complete historical snapshot under a higher version. Map its fields and submit it through the supplier profile for preview and approval.'),
                ['supplier', 'version-id', 'next-version'],
            ],
        ];
        if ($this->canOperate()) {
            $tools['reevaluate'] = [
                __('Reevaluate Sourcing'),
                __('Refresh live sourcing decisions for the policy. Eligible supplier, inventory and price decisions may change.'),
                [],
                __('I reviewed the selected policy and want to reevaluate live sourcing.'),
            ];
        }
        return $tools;
    }

    public function fulfillmentTools(): array
    {
        $tools = [
            'profit' => [
                __('Profitability & Stockout Forecast'),
                __('Review estimated revenue, landed cost and gross profit on shipped units by supplier and currency. The stockout forecast uses recent demand and current eligible supply.'),
                ['website', 'days', 'country'],
            ],
        ];
        if ($this->canApply()) {
            $tools += [
                'allocate' => [
                    __('Allocate Supplier Stock'),
                    __('Reassess an eligible Magento order and reserve supplier units. The allocation can queue purchase orders.'),
                    ['order-id'],
                    __('I reviewed the order and want to reserve eligible supplier units.'),
                ],
                'dispatch' => [
                    __('Dispatch Purchase Orders'),
                    __('Publish queued purchase and cancellation messages for one website and supplier to the private outbox.'),
                    ['website', 'supplier'],
                    __('I reviewed the website and supplier and want to publish their queued messages.'),
                ],
                'responses' => [
                    __('Import Supplier Response'),
                    __('Process a verified JSON response already in the private supplier inbox. A shipment response can create a Magento shipment.'),
                    ['website', 'supplier', 'inbox'],
                    __('I verified the supplier response and want to apply it to Magento.'),
                ],
                'reconcile' => [
                    __('Reconcile Shipped Stock'),
                    __('Release held supplier units after verifying that the next supplier stock count includes the shipment. Enter the cumulative quantity already accounted for on this purchase line.'),
                    ['website', 'supplier', 'purchase', 'line-id', 'qty', 'evidence'],
                    __('I verified the cumulative quantity against the cited stock evidence.'),
                ],
            ];
        }
        return $tools;
    }

    public function fieldDetails(): array
    {
        return [
            'supplier' => ['supplier', __('Supplier Code'), 'text', '', 64],
            'before' => ['before', __('Before Version (Optional)'), 'text', '', 18],
            'version-id' => ['version-id', __('Snapshot Version'), 'text', '', 18],
            'next-version' => ['next-version', __('New Version'), 'text', '', 18],
            'page' => ['page', __('Offer Page'), 'number', 1, 8589935],
            'website' => ['website', __('Website ID'), 'number', 1, 65535],
            'days' => ['days', __('Lookback Days'), 'number', 30, 365],
            'country' => ['country', __('Destination Country (Optional)'), 'text', '', 2],
            'order-id' => ['id', __('Magento Order Entity ID'), 'number', '', 4294967295],
            'line-id' => ['id', __('Purchase Line ID'), 'number', '', 4294967295],
            'inbox' => ['inbox', __('Inbox JSON Filename'), 'text', '', 128],
            'purchase' => ['purchase', __('Purchase Reference'), 'text', '', 128],
            'qty' => ['qty', __('Cumulative Quantity'), 'text', '', 13],
            'evidence' => ['evidence', __('Stock Evidence Reference'), 'text', '', 128],
        ];
    }

    public function json(array $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
    }
}
