<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Callback;

use KramKit\ProductImport\Model\Fulfillment\Channels;
use KramKit\ProductImport\Model\Fulfillment\Config;
use KramKit\ProductImport\Model\Fulfillment\PendingDispatch;
use KramKit\ProductImport\Model\Fulfillment\Responses;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Model\StoreManagerInterface;

class Response implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Channels $channels,
        private readonly Responses $responses,
        private readonly JsonFactory $json
    ) {
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // This endpoint accepts bearer credentials and does not use storefront permissions or cookies.
        return true;
    }

    public function execute(): ResultInterface
    {
        $result = $this->json->create()->setHeader('Cache-Control', 'private, no-store', true);
        $website = (int)$this->stores->getStore()->getWebsiteId();
        $supplier = $this->request->getQuery('supplier', '');
        try {
            $authorized = $this->request->isSecure() && $this->config->isEnabled($website) && is_string($supplier)
                && $this->channels->authenticates($website, $supplier, (string)$this->request->getHeader('Authorization'));
        } catch (\Throwable) {
            $authorized = false;
        }
        if (!$authorized) {
            return $result->setHttpResponseCode(401)->setData(['status' => 'unauthorized']);
        }
        $contentType = strtolower(trim(explode(';', (string)$this->request->getHeader('Content-Type'), 2)[0]));
        if ($contentType !== 'application/json') {
            return $result->setHttpResponseCode(415)->setData(['status' => 'unsupported_media_type']);
        }
        $body = (string)$this->request->getContent();
        if (strlen($body) > 1048576) {
            return $result->setHttpResponseCode(413)->setData(['status' => 'too_large']);
        }
        try {
            $receipt = $this->responses->apply($website, $supplier, $body);
            return $result->setData(['status' => $receipt['status']]);
        } catch (PendingDispatch) {
            return $result->setHttpResponseCode(409)->setData(['status' => 'pending_dispatch']);
        } catch (\InvalidArgumentException $error) {
            return $result->setHttpResponseCode(422)->setData(['status' => 'rejected', 'message' => $error->getMessage()]);
        } catch (\Throwable) {
            return $result->setHttpResponseCode(503)->setData(['status' => 'unavailable']);
        }
    }
}
