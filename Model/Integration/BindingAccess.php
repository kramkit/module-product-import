<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Integration;

use KramKit\ProductImport\Model\Profiles;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;

class BindingAccess
{
    private const PERMISSIONS = [
        'feed_id' => 'KramKit_ProductFeed::run',
        'webhook_id' => 'KramKit_Webhooks::manage',
        'export_id' => 'KramKit_OrderExport::run',
    ];

    public function __construct(
        private readonly State $state,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function beforeSave(Profiles $subject, array $data, bool $canSchedule): void
    {
        if (PHP_SAPI === 'cli' && $this->state->isAreaCodeEmulated()) {
            return;
        }
        foreach (self::PERMISSIONS as $key => $resource) {
            if (!empty($data[$key]) && !$this->authorization->isAllowed($resource)) {
                throw new AuthorizationException(__('You need permission in the companion module to save this connection.'));
            }
        }
    }
}
