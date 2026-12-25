<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Manage;

use KramKit\ProductImport\Controller\Adminhtml\PageAction;
use KramKit\ProductImport\Model\Transport\ConnectionInputException;
use KramKit\ProductImport\Model\Transport\ManagedConnections;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class Connections extends PageAction implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::connections';

    public function __construct(
        Context $context,
        LoggerInterface $logger,
        PageFactory $pages,
        private readonly ManagedConnections $connections
    ) {
        parent::__construct($context, $logger, $pages);
    }

    public function execute(): Page
    {
        $data = ['connections' => [], 'connection' => []];
        try {
            $data['connections'] = $this->connections->listing();
            $alias = $this->getRequest()->getParam('alias');
            if ($alias !== null) {
                $data['connection'] = $this->connections->edit($alias);
            }
        } catch (ConnectionInputException $error) {
            $this->messageManager->addErrorMessage(__($error->getMessage()));
        } catch (Throwable) {
            $this->messageManager->addErrorMessage(__('The supplier connections could not be opened.'));
        }
        return $this->page(__('Supplier Connections'), $data);
    }
}
