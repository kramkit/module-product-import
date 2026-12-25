<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use KramKit\ProductImport\Model\Mutex;

class Outbox
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Config $config,
        private readonly Files $files,
        private readonly Allocator $allocator,
        private readonly OrderItems $items,
        private readonly Planner $planner,
        private readonly Mutex $mutex,
        private readonly Channels $channels,
        private readonly AutomaticTransport $transport
    ) {
    }

    public function dispatch(int $websiteId, string $supplierCode, int $limit = 100): array
    {
        Files::validateScope($websiteId, $supplierCode);
        if (!$this->config->canDispatch($websiteId)) {
            throw new \InvalidArgumentException('Enable supplier fulfillment and private outbox dispatch for the selected website first.');
        }
        if ($limit < 1 || $limit > 500) {
            throw new \InvalidArgumentException('The dispatch limit must be between 1 and 500.');
        }
        return $this->mutex->exclusive(function () use ($websiteId, $supplierCode, $limit): array {
            $route = $this->channels->get($websiteId, $supplierCode);
            if ($route && $route['channel'] !== 'manual') {
                throw new \InvalidArgumentException('Use automatic delivery for this supplier, or pause the channel before manual dispatch.');
            }
            return $this->flush($websiteId, $supplierCode, $limit);
        }, Channels::lockName($websiteId, $supplierCode));
    }

    private function flush(int $websiteId, string $supplierCode, int $limit): array
    {
        $db = $this->storage->db();
        $messages = $db->fetchAll($db->select()->from(['m' => $this->storage->table('message')])
            ->join(['p' => $this->storage->table('purchase')], 'm.purchase_id = p.id', ['order_id'])
            ->joinLeft(['d' => $this->storage->table('delivery')], 'd.message_id = m.id', [])
            ->where('m.website_id = ?', $websiteId)->where('m.supplier_code = ?', $supplierCode)
            ->where('d.message_id IS NULL')
            ->where('m.status IN (?)', ['queued', 'exporting'])->order('m.id ASC')->limit($limit));
        $dispatched = $skipped = [];
        foreach ($messages as $message) {
            $prepared = $this->storage->transaction(fn (): array => $this->prepare($message));
            if (!$prepared) {
                $skipped[] = $message['reference'];
                continue;
            }
            if (!$this->config->canDispatch($websiteId)) {
                throw new \InvalidArgumentException('The website outbox has been paused. Resume dispatch to finish the frozen message.');
            }
            $file = $this->storage->transaction(function () use ($prepared, $message, $websiteId, $supplierCode): string {
                $order = $this->storage->order((int)$message['order_id'], true);
                $recover = !empty($prepared['recover']);
                if (!$recover && $prepared['kind'] === 'purchase' && !$this->items->canFulfill($order)) {
                    throw new \InvalidArgumentException('Order state changed. Reconcile the frozen message before dispatch.');
                }
                $file = $this->files->publish($websiteId, $supplierCode, $prepared['reference'], $prepared['payload'], $recover);
                $this->markSent($prepared);
                return $file;
            });
            $dispatched[] = $file;
        }
        return ['website_id' => $websiteId, 'supplier_code' => $supplierCode, 'files' => $dispatched, 'skipped' => $skipped];
    }

    public function automatic(int $website, string $supplier, int $limit = 5): array
    {
        Files::validateScope($website, $supplier);
        if ($limit < 1 || $limit > 20) {
            throw new \InvalidArgumentException('The automatic dispatch limit must be between 1 and 20.');
        }
        return $this->mutex->exclusive(function () use ($website, $supplier, $limit): array {
            $route = $this->channels->get($website, $supplier);
            if (!$route || $route['channel'] === 'manual' || !$this->config->canDispatch($website)) {
                return ['sent' => [], 'uncertain' => []];
            }
            return $this->sendPending($route, $limit);
        }, Channels::lockName($website, $supplier));
    }

    private function sendPending(array $route, int $limit): array
    {
        $db = $this->storage->db();
        $scope = $db->select()->from(['m' => $this->storage->table('message')])
            ->join(['p' => $this->storage->table('purchase')], 'm.purchase_id = p.id', ['order_id'])
            ->joinLeft(['d' => $this->storage->table('delivery')], 'd.message_id = m.id', [])
            ->where('m.website_id = ?', (int)$route['website_id'])->where('m.supplier_code = ?', $route['supplier_code']);
        if ($db->fetchOne((clone $scope)->reset(\Magento\Framework\DB\Select::COLUMNS)
            ->columns('m.id')->where('d.state = ?', 'uncertain')->limit(1))
        ) {
            return ['sent' => [], 'uncertain' => []];
        }
        $messages = $db->fetchAll($scope
            ->where("(m.status = 'queued' AND d.message_id IS NULL) OR (m.status = 'exporting' AND d.state = 'ready')")
            ->order('m.id ASC')->limit($limit));
        $sent = $uncertain = [];
        if ($messages) {
            $destination = $this->channels->destination($route);
        }
        foreach ($messages as $message) {
            if (!$this->config->canDispatch((int)$route['website_id'])) {
                break;
            }
            $prepared = $this->storage->transaction(fn (): array => $this->startAttempt($message, $route['channel'], $destination['key']));
            if (!$prepared) {
                continue;
            }
            try {
                $this->transport->deliver($route['channel'], $destination, $prepared['reference'], $prepared['payload']);
                $this->storage->transaction(function () use ($message, $prepared): void {
                    $this->storage->order((int)$message['order_id'], true);
                    $this->markSent($prepared);
                    $this->storage->update('delivery', ['state' => 'sent'], ['message_id = ?' => (int)$prepared['id']]);
                });
            } catch (\Throwable) {
                // The attempt was persisted before I/O. A supplier or mail relay may already have received it.
                $uncertain[] = $prepared['reference'];
                break;
            }
            $sent[] = $prepared['reference'];
        }
        return ['sent' => $sent, 'uncertain' => $uncertain];
    }

    private function startAttempt(array $message, string $channel, string $destinationKey): array
    {
        $prepared = $this->prepare($message);
        if (!$prepared) {
            return [];
        }
        $id = (int)$prepared['id'];
        $delivery = $this->storage->find('delivery', ['message_id' => $id], true);
        $attempt = ['state' => 'uncertain', 'attempted_at' => $this->storage->now(), 'attempts' => (int)($delivery['attempts'] ?? 0) + 1];
        if ($delivery) {
            if ($delivery['state'] !== 'ready' || $delivery['channel'] !== $channel
                || !hash_equals($delivery['destination_key'], $destinationKey)
                || ($prepared['kind'] === 'purchase' && !$this->items->canFulfill($this->storage->order((int)$message['order_id'])))
            ) {
                return [];
            }
            $this->storage->update('delivery', $attempt, ['message_id = ?' => $id]);
        } elseif (empty($prepared['recover'])) {
            $this->storage->insert('delivery', $attempt + ['message_id' => $id, 'channel' => $channel, 'destination_key' => $destinationKey]);
        } else {
            return [];
        }
        return $prepared;
    }

    public function reconcileDelivery(int $website, string $supplier, string $reference, string $decision, string $evidence): void
    {
        Files::validateScope($website, $supplier);
        if (!preg_match('/^kk-[a-f0-9]{32}$/D', $reference) || !in_array($decision, ['received', 'retry', 'void'], true)) {
            throw new \InvalidArgumentException('Choose an uncertain fulfillment message and a delivery decision.');
        }
        Settlement::validateEvidence($evidence);
        $this->mutex->exclusive(function () use ($website, $supplier, $reference, $decision, $evidence): void {
            $this->storage->transaction(function () use ($website, $supplier, $reference, $decision, $evidence): void {
                $message = $this->storage->find('message', ['website_id' => $website, 'supplier_code' => $supplier, 'reference' => $reference]);
                $purchase = $message ? $this->storage->find('purchase', ['id' => (int)$message['purchase_id']]) : [];
                if (!$purchase) {
                    throw new \InvalidArgumentException('The selected fulfillment message is unavailable.');
                }
                $order = $this->storage->order((int)$purchase['order_id'], true);
                $delivery = $this->storage->find('delivery', ['message_id' => (int)$message['id']], true);
                if (!$delivery || !in_array($delivery['state'], ['uncertain', 'ready'], true) || $message['status'] !== 'exporting') {
                    throw new \InvalidArgumentException('The message does not require automatic delivery reconciliation.');
                }
                if ($decision === 'received') {
                    $this->markSent($message);
                } elseif ($decision === 'void') {
                    if ($message['kind'] !== 'purchase' || $this->items->canFulfill($order)) {
                        throw new \InvalidArgumentException('Void only an undelivered purchase whose Magento order can no longer ship.');
                    }
                    $this->voidUndelivered($message);
                }
                $this->storage->update('delivery', [
                    'state' => match ($decision) { 'received' => 'sent', 'void' => 'void', default => 'ready' },
                    'evidence' => $evidence,
                ], ['message_id = ?' => (int)$message['id']]);
            });
        }, Channels::lockName($website, $supplier));
    }

    private function voidUndelivered(array $message): void
    {
        $purchaseId = (int)$message['purchase_id'];
        $db = $this->storage->db();
        $lines = $db->fetchAll($db->select()->from($this->storage->table('line'))->where('purchase_id = ?', $purchaseId));
        $this->storage->lockPools(array_column($lines, 'pool_key'));
        foreach ($lines as $line) {
            $this->storage->adjustPool($line['pool_key'], -$this->planner->open($line));
            $this->storage->update('line', ['released_qty' => $line['allocated_qty'], 'cancel_qty' => 0], ['id = ?' => (int)$line['id']]);
        }
        $this->storage->update('purchase', ['status' => 'void'], ['id = ?' => $purchaseId]);
        $this->storage->update('message', ['status' => 'void'], ['purchase_id = ?' => $purchaseId]);
    }

    private function markSent(array $message): void
    {
        $now = $this->storage->now();
        $this->storage->update('message', ['status' => 'sent', 'dispatched_at' => $now], [
            'id = ?' => (int)$message['id'], 'status = ?' => 'exporting',
        ]);
        if ($message['kind'] === 'purchase') {
            $this->storage->update('purchase', ['status' => 'sent', 'dispatched_at' => $now], [
                'id = ?' => (int)$message['purchase_id'], 'status = ?' => 'exporting',
            ]);
        }
    }

    private function prepare(array $message): array
    {
        $order = $this->storage->order((int)$message['order_id'], true);
        $message = $this->storage->find('message', ['id' => (int)$message['id']], true);
        if ($message['status'] === 'exporting') {
            return ['recover' => true] + $message;
        }
        if ($message['status'] !== 'queued') {
            return [];
        }
        $id = (int)$message['purchase_id'];
        $purchase = $this->storage->find('purchase', ['id' => $id], true);
        $record = $this->storage->find('order', ['order_id' => (int)$order->getEntityId()]);
        $payload = [
            'schema' => 1, 'type' => $message['kind'], 'message_ref' => $message['reference'],
            'purchase_ref' => $purchase['reference'], 'supplier_code' => $purchase['supplier_code'],
        ];
        if ($message['kind'] === 'purchase') {
            if ((int)$order->getStore()->getWebsiteId() !== (int)$purchase['website_id'] || !$this->items->canFulfill($order)) {
                return [];
            }
            $this->allocator->refresh($order);
            $purchase = $this->storage->find('purchase', ['id' => $id], true);
            if ($purchase['status'] !== 'queued') {
                return [];
            }
            $db = $this->storage->db();
            $lines = $db->fetchAll($db->select()->from($this->storage->table('line'))->where('purchase_id = ?', $id)->order('id ASC'));
            $payload['currency'] = $record['currency'];
            $payload['destination_country'] = $purchase['country'];
            $payload['lines'] = [];
            $frozenAt = time();
            foreach ($lines as $line) {
                $open = $this->planner->open($line);
                if ($open > 0.0) {
                    $payload['lines'][] = [
                        'line_id' => (int)$line['id'], 'supplier_sku' => $line['supplier_sku'],
                        'quantity' => $open, 'estimated_unit_landed_cost' => (float)$line['unit_cost'],
                    ];
                    if ($line['lead_days'] !== null) {
                        $due = gmdate('Y-m-d H:i:s', $frozenAt + (int)$line['lead_days'] * 86400);
                        $payload['lines'][array_key_last($payload['lines'])]['ship_by'] = str_replace(' ', 'T', $due) . 'Z';
                        $this->storage->update('line', ['due_at' => $due], ['id = ?' => (int)$line['id']]);
                    }
                }
            }
            if (!$payload['lines']) {
                return [];
            }
            $this->storage->update('purchase', ['status' => 'exporting'], ['id = ?' => $id]);
        } else {
            if ($purchase['status'] !== 'sent') {
                return [];
            }
            $payload['lines'] = json_decode($message['payload'], true, 8, JSON_THROW_ON_ERROR);
        }
        $message['payload'] = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        $message['status'] = 'exporting';
        $this->storage->update('message', [
            'payload' => $message['payload'], 'status' => $message['status'],
        ], ['id = ?' => (int)$message['id']]);
        return $message;
    }
}
