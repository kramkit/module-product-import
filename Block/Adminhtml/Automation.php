<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Block\Adminhtml;

use KramKit\ProductImport\Model\Automation\Workflows;
use Magento\Framework\Phrase;

class Automation extends Workspace
{
    public function canViewImports(): bool
    {
        return $this->_authorization->isAllowed('KramKit_ProductImport::view');
    }

    public function initialization(int $workflow): string
    {
        return json_encode(['KramKit_ProductImport/js/automation' => [
            'workflow' => $workflow,
            'maxSteps' => Workflows::MAX_STEPS,
        ]], JSON_THROW_ON_ERROR);
    }

    public function workflowStatus(string $status): Phrase
    {
        return match ($status) {
            'backoff' => __('Retry scheduled'),
            'notifying' => __('Sending notifications'),
            'no_input' => __('No new delivery'),
            'waiting_file' => __('Awaiting a missing delivery'),
            'configured' => __('Configured'),
            'unavailable' => __('Unavailable'),
            'enabled' => __('Enabled'),
            'missing' => __('Unavailable'),
            'sending' => __('Sending'),
            'delivered' => __('Delivered'),
            'unknown' => __('Delivery unconfirmed'),
            default => $this->statusLabel($status),
        };
    }
}
