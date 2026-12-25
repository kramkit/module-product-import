<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use Magento\Sales\Model\Order;

class Responses
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Files $files,
        private readonly Protocol $protocol,
        private readonly Planner $planner,
        private readonly OrderItems $items,
        private readonly Shipment $shipments,
        private readonly Allocator $allocator
    ) {
    }

    public function import(int $websiteId, string $supplierCode, string $filename): array
    {
        return $this->apply($websiteId, $supplierCode, $this->files->read($websiteId, $supplierCode, $filename));
    }

    public function apply(int $websiteId, string $supplierCode, string $json, ?callable $authorize = null): array
    {
        Files::validateScope($websiteId, $supplierCode);
        $data = $this->protocol->decode($json);
        $purchase = $this->purchase($websiteId, $supplierCode, $data['purchase_ref']);
        $digest = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $scope = ['website_id' => $websiteId, 'supplier_code' => $supplierCode, 'event_id' => $data['event_id']];
        $result = $this->storage->transaction(function () use ($purchase, $scope, $data, $digest, $authorize): array {
            $order = $this->storage->order((int)$purchase['order_id'], true);
            if ($authorize !== null) {
                $authorize();
            }
            $receipt = $this->storage->find('receipt', $scope);
            if ($receipt) {
                if (!hash_equals($receipt['digest'], $digest)) {
                    throw new \InvalidArgumentException('The supplier event_id was already used for different response data.');
                }
                return ['status' => 'replayed', 'shipment_id' => $receipt['shipment_id'] === null ? null : (int)$receipt['shipment_id']];
            }
            $current = $this->storage->find('purchase', ['id' => (int)$purchase['id']], true);
            if (in_array($current['status'] ?? '', ['queued', 'exporting'], true)) {
                throw new PendingDispatch('Dispatch this purchase order fully before importing a supplier response.');
            }
            if ($current['status'] !== 'sent') {
                throw new \InvalidArgumentException('The purchase order is unavailable for supplier responses.');
            }
            $this->storage->insert('receipt', $scope + [
                'purchase_id' => $current['id'], 'event_type' => $data['type'], 'digest' => $digest,
                'created_at' => $this->storage->now(),
            ]);
            $shipmentId = null;
            if ($data['type'] === 'cancel') {
                $this->cancel($current, $data['message_ref']);
            } elseif ($data['type'] === 'shipment') {
                $shipmentId = $this->ship($current, $order, $data['lines'], $data['tracks']);
                $this->storage->update('receipt', ['shipment_id' => $shipmentId], [
                    'website_id = ?' => $scope['website_id'], 'supplier_code = ?' => $scope['supplier_code'],
                    'event_id = ?' => $scope['event_id'],
                ]);
            } else {
                $this->acknowledge($current, $data['lines'], $data['type'] === 'reject');
            }
            if ($data['type'] === 'reject') {
                $this->storage->update('order', ['next_check' => $this->storage->now()], ['order_id = ?' => (int)$current['order_id']]);
            }
            return ['status' => 'applied', 'shipment_id' => $shipmentId];
        });
        if ($result['status'] === 'applied' && $data['type'] === 'reject') {
            try {
                $result['reallocation'] = $this->allocator->allocate((int)$purchase['order_id']);
            } catch (\Throwable) {
                // The rejection and next_check were committed together. The scheduled worker owns the retry.
                $result['reallocation'] = ['status' => 'pending', 'created' => []];
            }
        }
        return $result;
    }

    public function reconcile(
        int $websiteId,
        string $supplierCode,
        string $purchaseReference,
        int $lineId,
        float $cumulativeQty,
        string $evidence
    ): array {
        Files::validateScope($websiteId, $supplierCode);
        $quantity = $this->protocol->quantity($cumulativeQty);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_:\/. -]{0,127}$/D', $evidence)) {
            throw new \InvalidArgumentException('Supply a stock reconciliation evidence reference of up to 128 characters.');
        }
        $purchase = $this->purchase($websiteId, $supplierCode, $purchaseReference);
        return $this->storage->transaction(function () use ($purchase, $lineId, $quantity, $evidence): array {
            $this->storage->order((int)$purchase['order_id'], true);
            $line = $this->storage->find('line', ['id' => $lineId, 'purchase_id' => (int)$purchase['id']], true);
            if (!$line || $quantity > (float)$line['shipped_qty'] || $quantity < (float)$line['reconciled_qty']) {
                throw new \InvalidArgumentException('Reconciliation must be cumulative and cannot exceed shipped quantity on the selected purchase line.');
            }
            $delta = round($quantity - (float)$line['reconciled_qty'], 4);
            if ($delta > 0.0) {
                $this->storage->lockPools([$line['pool_key']]);
                $this->storage->adjustPool($line['pool_key'], -$delta);
                $this->storage->update('line', ['reconciled_qty' => $quantity, 'reconciled_evidence' => $evidence], ['id = ?' => $lineId]);
            } elseif ($evidence !== $line['reconciled_evidence']) {
                throw new \InvalidArgumentException('That cumulative quantity already has a different reconciliation evidence reference.');
            }
            return ['line_id' => $lineId, 'reconciled_qty' => $quantity, 'released_qty' => $delta];
        });
    }

    private function purchase(int $websiteId, string $supplierCode, string $reference): array
    {
        $purchase = $this->storage->find('purchase', ['reference' => $reference, 'website_id' => $websiteId, 'supplier_code' => $supplierCode]);
        if (!$purchase || $purchase['reference'] !== $reference) {
            throw new \InvalidArgumentException('The purchase reference is not available in the selected website and supplier scope.');
        }
        return $purchase;
    }

    private function responseLines(array $purchase, array $entries): array
    {
        $lines = [];
        foreach ($entries as $entry) {
            $id = (int)$entry['line_id'];
            $line = $this->storage->find('line', ['id' => $id, 'purchase_id' => (int)$purchase['id']]);
            if (!$line) {
                throw new \InvalidArgumentException('A response line does not belong to this purchase order.');
            }
            $lines[$id] = $line;
        }
        return $lines;
    }

    private function acknowledge(array $purchase, array $entries, bool $rejected): void
    {
        $lines = $this->responseLines($purchase, $entries);
        if ($rejected) {
            $this->storage->lockPools(array_column($lines, 'pool_key'));
        }
        foreach ($lines as $id => $line) {
            $open = $this->planner->open($line);
            if ($open <= 0.0 || (float)$line['cancel_qty'] > 0.0 || $line['status'] === 'rejected') {
                throw new \InvalidArgumentException('Resolve pending cancellations first and acknowledge or reject only outstanding lines.');
            }
            if ($rejected) {
                $this->storage->adjustPool($line['pool_key'], -$open);
                $this->storage->update('line', [
                    'status' => 'rejected', 'released_qty' => round((float)$line['released_qty'] + $open, 4),
                    'rejected_qty' => $open,
                ], ['id = ?' => $id]);
            } else {
                $this->storage->update('line', ['status' => 'accepted'], ['id = ?' => $id]);
            }
        }
    }

    private function cancel(array $purchase, string $reference): void
    {
        $id = (int)$purchase['id'];
        $message = $this->storage->find('message', ['purchase_id' => $id, 'reference' => $reference, 'kind' => 'cancel'], true);
        if (in_array($message['status'] ?? '', ['queued', 'exporting'], true)) {
            throw new PendingDispatch('Dispatch the cancellation before confirming it.');
        }
        if (!$message || $message['status'] !== 'sent') {
            throw new \InvalidArgumentException('Confirm only a dispatched cancellation message that is still awaiting confirmation.');
        }
        $entries = json_decode($message['payload'], true, 12, JSON_THROW_ON_ERROR)['lines'];
        $lines = $this->responseLines($purchase, $entries);
        $this->storage->lockPools(array_column($lines, 'pool_key'));
        foreach ($entries as $entry) {
            $id = (int)$entry['line_id'];
            $line = $lines[$id];
            $qty = (float)$entry['quantity'];
            if ((float)$line['cancel_qty'] < $qty || $this->planner->open($line) < $qty) {
                throw new \InvalidArgumentException('The cancellation exceeds the quantity still held on this line.');
            }
            $this->storage->adjustPool($line['pool_key'], -$qty);
            $this->storage->update('line', [
                'cancel_qty' => round((float)$line['cancel_qty'] - $qty, 4),
                'released_qty' => round((float)$line['released_qty'] + $qty, 4),
            ], ['id = ?' => $id]);
        }
        $this->storage->update('message', ['status' => 'confirmed'], ['id = ?' => (int)$message['id']]);
    }

    private function ship(array $purchase, Order $order, array $entries, array $tracks): int
    {
        if ((int)$order->getStore()->getWebsiteId() !== (int)$purchase['website_id'] || !$this->items->canFulfill($order)) {
            throw new \InvalidArgumentException('The Magento order cannot currently be shipped in the original website.');
        }
        $orderItems = $this->items->from($order);
        $lines = $this->responseLines($purchase, $entries);
        $quantities = $remaining = [];
        foreach ($entries as $entry) {
            $line = $lines[$entry['line_id']];
            $item = $orderItems[$line['item_id']] ?? null;
            $qty = $entry['quantity'];
            if (
                !$item || $item['locked'] || $line['status'] !== 'accepted'
                || (!$item['decimal'] && floor($qty) !== $qty)
                || $qty > round($this->planner->open($line) - (float)$line['cancel_qty'], 4)
            ) {
                throw new \InvalidArgumentException('Ship only acknowledged, uncanceled quantities on the original shippable order item.');
            }
            $id = $item['shipment_item_id'];
            $quantities[$id] = round(($quantities[$id] ?? 0.0) + $qty, 4);
            $remaining[$id] = $item['open'];
        }
        foreach ($quantities as $id => $qty) {
            if ($qty > $remaining[$id]) {
                throw new \InvalidArgumentException('The supplier shipment exceeds Magento’s remaining shippable quantity.');
            }
        }
        $shipmentId = $this->shipments->create((int)$order->getEntityId(), $purchase['source_code'], $quantities, $tracks);
        $reportedAt = $this->storage->now();
        foreach ($entries as $entry) {
            $id = $entry['line_id'];
            $line = $lines[$id];
            $onTime = $line['due_at'] !== null && $reportedAt <= $line['due_at'] ? $entry['quantity'] : 0.0;
            $this->storage->update('line', [
                'shipped_qty' => round((float)$line['shipped_qty'] + $entry['quantity'], 4),
                'on_time_shipped_qty' => round((float)$line['on_time_shipped_qty'] + $onTime, 4),
            ], ['id = ?' => $id]);
        }
        return $shipmentId;
    }
}
