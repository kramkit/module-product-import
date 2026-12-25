<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Portal;

use KramKit\ProductImport\Model\Fulfillment\Portal;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\PageFactory;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly Access $access,
        private readonly Portal $portal,
        private readonly PageFactory $pages,
        private readonly RawFactory $raw
    ) {
    }

    public function execute(): ResultInterface
    {
        if (!$this->access->secure()) {
            return Access::protect($this->raw->create()->setHttpResponseCode(403)->setContents((string)__('The supplier portal requires HTTPS.')));
        }
        $details = [];
        $grant = $this->access->grant();
        if ($grant) {
            try {
                $details = $this->portal->details($this->access->website(), $grant);
            } catch (\InvalidArgumentException) {
                $this->access->close();
            }
        }
        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set(__('Supplier fulfillment'));
        $page->getLayout()->getBlock('kramkit.supplier.portal')->addData([
            'details' => $details, 'notice' => $this->access->notice(null),
        ]);
        return Access::protect($page);
    }
}
