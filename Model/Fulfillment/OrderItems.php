<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use Magento\InventorySalesApi\Model\GetSkuFromOrderItemInterface;
use Magento\Sales\Model\Order;

class OrderItems
{
    public function __construct(private readonly GetSkuFromOrderItemInterface $inventorySku)
    {
    }

    public function canFulfill(Order $order): bool
    {
        return in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PROCESSING], true)
            && $order->canShip();
    }

    public function terminal(Order $order): bool
    {
        return in_array($order->getState(), [Order::STATE_CANCELED, Order::STATE_CLOSED, Order::STATE_COMPLETE], true);
    }

    public function from(Order $order): array
    {
        $lines = [];
        foreach ($order->getAllItems() as $item) {
            if ($item->getProductType() !== 'simple' || $item->getIsVirtual()) {
                continue;
            }
            $parent = $item->getParentItem();
            if ($parent && $parent->getProductType() !== 'configurable') {
                continue;
            }
            $shipmentItem = $parent ?: $item;
            if (!empty($shipmentItem->getProductOptions()['options']) || !empty($item->getProductOptions()['options'])) {
                continue;
            }
            $sku = $this->inventorySku->execute($shipmentItem);
            $ordered = (float)$shipmentItem->getQtyOrdered();
            if ($sku === '' || mb_strlen($sku) > 64 || $ordered <= 0) {
                continue;
            }
            $itemId = (int)$item->getItemId();
            $lines[$itemId] = [
                'id' => $itemId,
                'sku' => $sku,
                'shipment_item_id' => (int)$shipmentItem->getItemId(),
                'ordered' => $ordered,
                'demand' => max(0.0, $ordered - (float)$shipmentItem->getQtyCanceled() - (float)$shipmentItem->getQtyRefunded()),
                'open' => $this->terminal($order) ? 0.0 : (float)$shipmentItem->getQtyToShip(),
                'decimal' => (bool)$shipmentItem->getIsQtyDecimal(),
                'locked' => (bool)$shipmentItem->getLockedDoShip() || (bool)$item->getLockedDoShip(),
                'revenue' => round(((float)$shipmentItem->getBaseRowTotal() - (float)$shipmentItem->getBaseDiscountAmount()) / $ordered, 6),
            ];
        }
        ksort($lines, SORT_NUMERIC);
        return $lines;
    }
}
