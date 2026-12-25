<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use Psr\Log\LoggerInterface;

class RetryCron
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Allocator $allocator,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $db = $this->storage->db();
        $orders = $db->fetchCol($db->select()->from($this->storage->table('order'), 'order_id')
            ->where('next_check <= ?', $this->storage->now())->order(['next_check ASC', 'order_id ASC'])->limit(100));
        foreach ($orders as $orderId) {
            $orderId = (int)$orderId;
            try {
                $this->allocator->allocate($orderId);
            } catch (\Throwable $e) {
                $this->storage->update('order', ['next_check' => gmdate('Y-m-d H:i:s', time() + 300)], ['order_id = ?' => $orderId]);
                $this->logger->warning('Supplier fulfillment scheduled retry failed.', [
                    'order_id' => $orderId, 'error_type' => get_class($e),
                ]);
            }
        }
    }
}
