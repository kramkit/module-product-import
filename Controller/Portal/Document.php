<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Portal;

use KramKit\ProductImport\Model\Fulfillment\Portal;
use KramKit\ProductImport\Model\Fulfillment\PurchasePdf;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;

class Document implements HttpGetActionInterface
{
    public function __construct(
        private readonly Access $access,
        private readonly Portal $portal,
        private readonly PurchasePdf $pdf,
        private readonly RawFactory $raw
    ) {
    }

    public function execute(): ResultInterface
    {
        $result = $this->raw->create();
        try {
            if (!$this->access->secure()) {
                throw new \InvalidArgumentException('Use a secure supplier session.');
            }
            $document = $this->portal->document($this->access->website(), $this->access->grant());
            $bytes = $this->pdf->render($document);
            $result->setHeader('Content-Type', 'application/pdf', true)
                ->setHeader('Content-Disposition', 'attachment; filename="' . $document['payload']['purchase_ref'] . '.pdf"', true)
                ->setHeader('X-Content-Type-Options', 'nosniff', true)->setContents($bytes);
        } catch (\InvalidArgumentException) {
            $result->setHttpResponseCode(404)->setContents((string)__('The purchase document is unavailable.'));
        } catch (\Throwable) {
            $result->setHttpResponseCode(503)->setContents((string)__('The purchase document could not be rendered.'));
        }
        return Access::protect($result);
    }
}
