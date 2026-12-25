<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml;

use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\Phrase;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;

abstract class PageAction extends ManageAction
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly PageFactory $pages
    ) {
        parent::__construct($context, $logger);
    }

    protected function page(Phrase $title, array $data): Page
    {
        $page = $this->pages->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend($title);
        $page->getLayout()->getBlock('kramkit.product.import')->addData($data);
        return $page;
    }
}
