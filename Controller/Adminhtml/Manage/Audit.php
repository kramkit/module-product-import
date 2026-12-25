<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\PageAction;
use KramKit\ProductImport\Model\Governance\AdminTrail;
use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;

class Audit extends PageAction implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::audit';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        PageFactory $pages,
        private readonly AdminTrail $trail
    ) {
        parent::__construct($context, $logger, $pages);
    }

    public function execute(): Page
    {
        return $this->page(__('Import Audit Trail'), [
            'entries' => $this->trail->page(max(0, (int)$this->getRequest()->getParam('before')))
        ])->setHeader('Cache-Control', 'private, no-store', true);
    }
}
