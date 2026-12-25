<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;

class OrderObserver implements ObserverInterface
{
    public function __construct(private readonly Allocator $allocator, private readonly LoggerInterface $logger)
    {
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        if (!$order instanceof Order || !(int)$order->getEntityId()) {
            return;
        }
        $id = (int)$order->getEntityId();
        try {
            if ($this->allocator->schedule($order)) {
                $this->allocator->allocate($id);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Supplier fulfillment allocation needs retry.', [
                'order_id' => $id, 'error_type' => get_class($e),
            ]);
        }
    }
}
