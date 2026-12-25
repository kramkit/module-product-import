<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Response;

use Magento\Framework\App\PageCache\NotCacheableInterface;
use Magento\Framework\App\Response\Http;

class CsvResponse extends Http implements NotCacheableInterface
{
    /** @var resource|null */
    private $stream;

    /** @param resource $stream */
    public function attach($stream, int $id, int $bytes): self
    {
        $this->stream = $stream;
        $this->setHttpResponseCode(200);
        $this->setHeader('Content-Type', 'text/csv; charset=UTF-8', true);
        $this->setHeader('Content-Disposition', 'attachment; filename="product-import-' . $id . '.csv"', true);
        $this->setHeader('Cache-Control', 'private, no-store', true);
        $this->setHeader('Content-Length', (string)$bytes, true);
        $this->setHeader('X-Content-Type-Options', 'nosniff', true);
        return $this;
    }

    public function sendResponse()
    {
        if (!is_resource($this->stream)) {
            parent::sendResponse();
            return;
        }
        try {
            $this->sendHeaders();
            if (!$this->request->isHead()) {
                fpassthru($this->stream);
            }
        } finally {
            fclose($this->stream);
            $this->stream = null;
        }
    }
}
