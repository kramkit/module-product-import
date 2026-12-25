<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Controller\Adminhtml\Fulfillment;

use KramKit\ProductImport\Model\Fulfillment\Channels;
use KramKit\ProductImport\Model\Fulfillment\Files;
use KramKit\ProductImport\Model\Fulfillment\Outbox;
use KramKit\ProductImport\Model\Fulfillment\Portal;
use KramKit\ProductImport\Model\Fulfillment\Settlement;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProductImport::fulfill';

    public function __construct(
        Action\Context $context,
        private readonly Channels $channels,
        private readonly Outbox $outbox,
        private readonly Settlement $settlement,
        private readonly Portal $portal,
        private readonly RawFactory $raw,
        private readonly StoreManagerInterface $stores,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $params = [];
        try {
            $website = $this->positive('website');
            $supplier = $this->field('supplier');
            Files::validateScope($website, $supplier);
            $params = ['website' => $website, 'supplier' => $supplier];
            $action = $this->field('operation');
            if ($action === 'grant') {
                return $this->credential($website, $supplier);
            }
            $message = match ($action) {
                'channel' => $this->channel($website, $supplier),
                'delivery' => $this->delivery($website, $supplier),
                'settlement' => $this->settle($website, $supplier),
                'revoke' => $this->revoke($website, $supplier),
                default => throw new \InvalidArgumentException('Choose a supplier fulfillment operation.'),
            };
            $this->messageManager->addSuccessMessage(__($message));
        } catch (\InvalidArgumentException $error) {
            $this->messageManager->addErrorMessage(__($error->getMessage()));
        } catch (\Throwable $error) {
            $this->logger->warning('An admin supplier fulfillment operation failed.', ['error_type' => $error::class]);
            $this->messageManager->addErrorMessage(__('The supplier fulfillment operation could not be completed.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kkimport/fulfillment/index', $params);
    }

    private function channel(int $website, string $supplier): string
    {
        $this->channels->save($website, $supplier, $this->field('channel'), $this->field('destination'),
            $this->field('callback'), $this->field('inbox_enabled') === '1');
        return 'Supplier fulfillment settings were saved.';
    }

    private function delivery(int $website, string $supplier): string
    {
        $this->outbox->reconcileDelivery($website, $supplier, $this->field('reference'), $this->field('decision'), $this->field('evidence'));
        return 'The supplier delivery decision was saved.';
    }

    private function settle(int $website, string $supplier): string
    {
        $this->settlement->record($website, $supplier, $this->field('reference'), $this->positive('line_id'), [
            'revenue' => $this->field('revenue'), 'cost' => $this->field('cost'), 'fees' => $this->field('fees'),
        ], $this->field('evidence'));
        return 'The purchase line settlement was recorded.';
    }

    private function revoke(int $website, string $supplier): string
    {
        $this->portal->revoke($website, $supplier, $this->field('reference'));
        return 'The supplier portal access code was revoked.';
    }

    private function credential(int $website, string $supplier): ResultInterface
    {
        $reference = $this->field('reference');
        $store = $this->stores->getWebsite($website)->getDefaultStore();
        if (!$store) {
            throw new \InvalidArgumentException('Choose a website with a default storefront.');
        }
        $url = $store->getUrl('kksupplier/portal/index', ['_secure' => true, '_nosid' => true, '_scope' => $store->getId()]);
        if (!str_starts_with($url, 'https://')) {
            throw new \InvalidArgumentException('Configure a secure storefront base URL before issuing supplier access.');
        }
        $credential = $this->portal->issue($website, $supplier, $reference, $this->positive('days'));
        return $this->raw->create()->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)
            ->setHeader('Content-Disposition', 'attachment; filename="supplier-portal-' . $reference . '.txt"', true)
            ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setContents((string)__('Supplier portal URL: %1', $url) . "\n"
                . (string)__('Purchase reference: %1', $reference) . "\n"
                . (string)__('Access code: %1', $credential['token']) . "\n"
                . (string)__('Expires at %1 UTC', $credential['expires_at']) . "\n");
    }

    private function field(string $name): string
    {
        $value = $this->getRequest()->getPostValue($name, '');
        if (!is_string($value) || strlen($value) > 256) {
            throw new \InvalidArgumentException('Check the supplier fulfillment form fields.');
        }
        return trim($value);
    }

    private function positive(string $name): int
    {
        $value = filter_var($this->field($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false) {
            throw new \InvalidArgumentException('Enter a positive number.');
        }
        return $value;
    }
}
