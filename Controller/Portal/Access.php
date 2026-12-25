<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Portal;

use Magento\Customer\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Model\StoreManagerInterface;

class Access
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Session $session,
        private readonly Http $request
    ) {
    }

    public function secure(): bool
    {
        return $this->request->isSecure();
    }

    public function website(): int
    {
        return (int)$this->stores->getStore()->getWebsiteId();
    }

    public function grant(): array
    {
        $grant = $this->session->getData('kramkit_supplier_grant');
        return is_array($grant) ? $grant : [];
    }

    public function start(array $grant): void
    {
        $this->session->regenerateId();
        $this->session->setData('kramkit_supplier_grant', $grant);
    }

    public function close(): void
    {
        $this->session->unsetData('kramkit_supplier_grant');
    }

    public function notice(?string $message): string
    {
        if ($message !== null) {
            $this->session->setData('kramkit_supplier_notice', $message);
            return '';
        }
        $value = (string)$this->session->getData('kramkit_supplier_notice');
        $this->session->unsetData('kramkit_supplier_notice');
        return $value;
    }

    public static function protect(ResultInterface $result): ResultInterface
    {
        return $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setHeader('X-Frame-Options', 'DENY', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
    }
}
