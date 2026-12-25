<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Fulfillment;

use KramKit\ProductImport\Model\Fulfillment\Portal;
use KramKit\ProductImport\Model\Fulfillment\PurchasePdf;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;

class Document extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::fulfill';

    public function __construct(
        Action\Context $context,
        private readonly Portal $portal,
        private readonly PurchasePdf $pdf,
        private readonly RawFactory $raw
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        try {
            $website = filter_var($this->getRequest()->getParam('website'), FILTER_VALIDATE_INT);
            $supplier = $this->getRequest()->getParam('supplier', '');
            $reference = $this->getRequest()->getParam('reference', '');
            if (!$website || !is_string($supplier) || !is_string($reference)) {
                throw new \InvalidArgumentException('Choose a dispatched supplier purchase order.');
            }
            $document = $this->portal->documentForAdmin($website, $supplier, $reference);
            return $this->raw->create()->setHeader('Content-Type', 'application/pdf', true)
                ->setHeader('Content-Disposition', 'attachment; filename="' . $reference . '.pdf"', true)
                ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
                ->setHeader('X-Content-Type-Options', 'nosniff', true)->setContents($this->pdf->render($document));
        } catch (\InvalidArgumentException $error) {
            $this->messageManager->addErrorMessage(__($error->getMessage()));
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The purchase document could not be rendered.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kkimport/fulfillment/index');
    }
}
