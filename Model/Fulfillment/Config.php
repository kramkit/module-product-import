<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    public const ENABLED = 'kramkit_productimport/fulfillment/enabled';
    public const DISPATCH = 'kramkit_productimport/fulfillment/dispatch';

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function isEnabled(int $websiteId): bool
    {
        return $websiteId > 0 && $this->config->isSetFlag(self::ENABLED, ScopeInterface::SCOPE_WEBSITE, $websiteId);
    }

    public function canDispatch(int $websiteId): bool
    {
        return $this->isEnabled($websiteId)
            && $this->config->isSetFlag(self::DISPATCH, ScopeInterface::SCOPE_WEBSITE, $websiteId);
    }
}
