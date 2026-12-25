<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Fulfillment;

use KramKit\ProductImport\Model\Fulfillment\Desk;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::fulfill';

    public function __construct(
        Action\Context $context,
        private readonly Desk $desk,
        private readonly PageFactory $pages
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $website = filter_var($this->getRequest()->getParam('website', 0), FILTER_VALIDATE_INT);
        $supplier = $this->getRequest()->getParam('supplier', '');
        try {
            if ($website === false || !is_string($supplier)) {
                throw new \InvalidArgumentException('Choose a website and a valid supplier code.');
            }
            $data = $this->desk->overview(
                $website, $supplier, $this->_authorization->isAllowed('KramKit_ProductImport::view')
            );
        } catch (\InvalidArgumentException $error) {
            $data = [];
            $this->messageManager->addErrorMessage(__($error->getMessage()));
        }
        $page = $this->pages->create();
        $page->setActiveMenu('KramKit_ProductImport::fulfillment');
        $page->getConfig()->getTitle()->prepend(__('Supplier Fulfillment'));
        $page->getLayout()->getBlock('kramkit.fulfillment.desk')->setData('overview', $data);
        $page->setHeader('Cache-Control', 'private, no-store', true);
        return $page;
    }
}
