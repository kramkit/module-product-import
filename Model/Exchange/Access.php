<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange;

use KramKit\ProductImport\Model\Governance\Access as Scope;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;

class Access
{
    public function __construct(private readonly Scope $scope, private readonly AuthorizationInterface $auth)
    {
    }

    public function assertWebsite(int $websiteId): void
    {
        $this->scope->website($websiteId);
    }

    public function profile(array $profile): void
    {
        $this->scope->profile($profile);
    }

    public function global(): void
    {
        $this->scope->global();
    }

    public function actor(): string
    {
        return $this->scope->actor();
    }

    public function canApply(): bool
    {
        return $this->trustedCli() || $this->auth->isAllowed('KramKit_ProductImport::exchange_apply');
    }

    private function trustedCli(): bool
    {
        return PHP_SAPI === 'cli' && $this->scope->actor() === 'system';
    }

    public function assertAllowed(string $resource): void
    {
        if (!$this->trustedCli() && !$this->auth->isAllowed($resource)) {
            throw new AuthorizationException(__('This account cannot perform the requested exchange operation.'));
        }
    }
}
