<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsExtensionFactory;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentItemCreationInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentTrackCreationInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterfaceFactory;
use Magento\Sales\Api\ShipOrderInterfaceFactory;

class Shipment
{
    public function __construct(
        private readonly ShipOrderInterfaceFactory $shipOrder,
        private readonly OrderRepositoryInterfaceFactory $orders,
        private readonly ShipmentItemCreationInterfaceFactory $items,
        private readonly ShipmentTrackCreationInterfaceFactory $tracks,
        private readonly ShipmentCreationArgumentsInterfaceFactory $arguments,
        private readonly ShipmentCreationArgumentsExtensionFactory $extensions,
        private readonly ResourceConnection $resource
    ) {
    }

    public function create(int $orderId, string $source, array $quantities, array $tracking): int
    {
        $items = [];
        foreach ($quantities as $id => $qty) {
            $item = $this->items->create();
            $item->setOrderItemId($id);
            $item->setQty($qty);
            $items[] = $item;
        }
        $tracks = [];
        foreach ($tracking as $entry) {
            $track = $this->tracks->create();
            $track->setCarrierCode('custom');
            $track->setTitle($entry['title']);
            $track->setTrackNumber($entry['number']);
            $tracks[] = $track;
        }
        $extension = $this->extensions->create();
        $extension->setSourceCode($source);
        $arguments = $this->arguments->create();
        $arguments->setExtensionAttributes($extension);
        $service = $this->shipOrder->create(['orderRepository' => $this->orders->create()]);
        $shipmentId = (int)$service->execute($orderId, $items, false, false, null, $tracks, [], $arguments);
        $db = $this->resource->getConnection();
        $actual = $db->fetchPairs($db->select()->from($this->resource->getTableName('sales_shipment_item'), ['order_item_id', 'qty'])
            ->where('parent_id = ?', $shipmentId));
        $actual = array_map(static fn ($qty): float => round((float)$qty, 4), $actual);
        $quantities = array_map(static fn ($qty): float => round((float)$qty, 4), $quantities);
        ksort($actual, SORT_NUMERIC);
        ksort($quantities, SORT_NUMERIC);
        $actualSource = $db->fetchOne($db->select()->from($this->resource->getTableName('inventory_shipment_source'), 'source_code')
            ->where('shipment_id = ?', $shipmentId));
        if ($shipmentId < 1 || $actual !== $quantities || $actualSource !== $source) {
            throw new \RuntimeException('Magento shipment quantities or inventory source differed from the supplier response. Review the Magento order.');
        }
        return $shipmentId;
    }
}
