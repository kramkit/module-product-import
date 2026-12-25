<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use KramKit\ProductImport\Model\Supplier\EligibleOffers;
use Magento\Sales\Model\Order;

class Allocator
{
    private const FIRST_SEEN_WINDOW = 86400;
    private const RETRY_WINDOW = 30 * 86400;

    public function __construct(
        private readonly Storage $storage,
        private readonly Config $config,
        private readonly OrderItems $items,
        private readonly EligibleOffers $offers,
        private readonly Planner $planner
    ) {
    }

    public function schedule(Order $order): bool
    {
        $id = (int)$order->getEntityId();
        if ($this->storage->find('order', ['order_id' => $id])) {
            return true;
        }
        $websiteId = (int)$order->getStore()->getWebsiteId();
        $currency = (string)$order->getBaseCurrencyCode();
        $createdAt = (string)$order->getCreatedAt();
        $timestamp = strtotime($createdAt . ' UTC');
        if (
            !$this->config->isEnabled($websiteId) || !$this->items->canFulfill($order) || !preg_match('/^[A-Z]{3}$/D', $currency)
            || !$timestamp || $timestamp > time() || $timestamp < time() - self::FIRST_SEEN_WINDOW
        ) {
            return false;
        }
        return $this->storage->enroll($id, $websiteId, $currency, $createdAt);
    }

    public function allocate(int $orderId): array
    {
        if (!$this->schedule($this->storage->order($orderId))) {
            return ['order_id' => $orderId, 'status' => 'not_enrolled', 'created' => [], 'unallocated_qty' => 0.0];
        }
        return $this->storage->transaction(fn (): array => $this->refresh($this->storage->order($orderId, true)));
    }

    /** Refresh quantities inside an independent transaction that holds the Sales order lock. */
    public function refresh(Order $order): array
    {
        $id = (int)$order->getEntityId();
        $record = $this->storage->find('order', ['order_id' => $id], true);
        $websiteId = (int)$record['website_id'];
        $canAllocate = $websiteId === (int)$order->getStore()->getWebsiteId()
            && $this->config->isEnabled($websiteId) && $this->items->canFulfill($order)
            && strtotime($record['created_at'] . ' UTC') >= time() - self::RETRY_WINDOW;
        $address = $order->getShippingAddress();
        $country = strtoupper((string)($address ? $address->getCountryId() : ''));
        $country = preg_match('/^[A-Z]{2}$/D', $country) ? $country : '';
        $items = $this->items->from($order);
        $skuList = array_values(array_unique(array_column($items, 'sku')));
        $managed = $canAllocate && $skuList ? $this->offers->managedSkus($websiteId, $skuList) : [];
        $db = $this->storage->db();
        $known = array_map('intval', $db->fetchCol($db->select()->from($this->storage->table('demand'), 'item_id')->where('order_id = ?', $id)));
        $items = array_filter($items, static fn (array $item): bool =>
            in_array($item['sku'], $managed, true) || in_array($item['id'], $known, true));
        $eligible = $canAllocate && $managed
            ? $this->offers->forSkus($websiteId, $record['currency'], $managed, $country) : [];
        $lines = $this->storage->lines($id);
        $keys = array_column(array_merge([], ...array_values($eligible)), 'pool_key');
        $activeLines = array_filter($lines, fn (array $line): bool => $this->planner->open($line) > 0);
        $held = $this->storage->lockPools(array_merge($keys, array_column($activeLines, 'pool_key')));
        [$working, $excluded] = $this->trim($activeLines, $lines, $items, $eligible, $held, $canAllocate, $country);
        $groups = [];
        $shortage = $outstanding = 0.0;
        foreach ($items as $item) {
            $itemId = $item['id'];
            $needed = max(0.0, round($item['open'] - ($working[$itemId] ?? 0.0), 4));
            if ($needed > 0.0 && $canAllocate && !$item['locked']) {
                $parts = $this->planner->plan(
                    $needed,
                    $item['decimal'],
                    $this->profitable($item, $eligible),
                    $held,
                    $excluded[$itemId] ?? []
                );
                foreach ($parts as $part) {
                    $groups[$part['supplier_code'] . '|' . $part['source_code']][] = [$item, $part];
                    $needed = round($needed - $part['quantity'], 4);
                }
            }
            $db->insertOnDuplicate($this->storage->table('demand'), [
                'item_id' => $itemId, 'order_id' => $id, 'sku' => $item['sku'],
                'ordered_qty' => $item['ordered'], 'net_demand' => $item['demand'], 'unallocated_qty' => $needed,
            ], ['net_demand', 'unallocated_qty']);
            $shortage += $needed;
            $outstanding += $item['open'];
        }
        $created = [];
        foreach ($groups as $parts) {
            $created[] = $this->purchase($id, $websiteId, $country, $parts);
        }
        $retry = $canAllocate && $outstanding > 0;
        $this->storage->update('order', [
            'next_check' => $retry ? gmdate('Y-m-d H:i:s', time() + ($shortage > 0 ? 300 : 3600)) : null,
        ], ['order_id = ?' => $id]);
        return [
            'order_id' => $id, 'status' => $items ? ($shortage > 0 ? 'shortage' : 'covered') : 'no_supplier_items',
            'created' => $created, 'unallocated_qty' => round($shortage, 4),
        ];
    }

    private function trim(array $active, array $history, array $items, array $offers, array &$held, bool $validate, string $country): array
    {
        $working = $excluded = $cancellations = $queued = [];
        foreach ($history as $line) {
            if ((float)$line['rejected_qty'] > 0) {
                $excluded[$line['item_id']][$line['supplier_code']] = true;
            }
        }
        foreach ($active as $line) {
            $itemId = (int)$line['item_id'];
            $open = $this->planner->open($line) - (float)$line['cancel_qty'];
            $working[$itemId] = ($working[$itemId] ?? 0.0) + $open;
        }
        usort($active, static fn (array $a, array $b): int =>
            [($a['purchase_status'] !== 'queued'), -(int)$a['id']] <=> [($b['purchase_status'] !== 'queued'), -(int)$b['id']]);
        foreach ($active as $line) {
            $itemId = (int)$line['item_id'];
            $purchaseId = (int)$line['purchase_id'];
            $lineId = (int)$line['id'];
            $open = round($this->planner->open($line) - (float)$line['cancel_qty'], 4);
            $queuedLine = $line['purchase_status'] === 'queued';
            $trim = min($open, max(0.0, round($working[$itemId] - ($items[$itemId]['open'] ?? 0.0), 4)));
            if (
                $queuedLine && (!$validate || $line['purchase_country'] !== $country
                || !empty($items[$itemId]['locked'])
                || !$this->validOffer($line, $this->profitable($items[$itemId] ?? [], $offers), $held, $open - $trim))
            ) {
                $trim = $open;
            }
            if ($trim <= 0.0) {
                continue;
            }
            $working[$itemId] = round($working[$itemId] - $trim, 4);
            if ($queuedLine) {
                $this->storage->update('line', ['released_qty' => round((float)$line['released_qty'] + $trim, 4)], ['id = ?' => $lineId]);
                $this->storage->adjustPool($line['pool_key'], -$trim);
                $held[$line['pool_key']] = round($held[$line['pool_key']] - $trim, 4);
                $queued[$purchaseId] = true;
            } else {
                $this->storage->update('line', ['cancel_qty' => round((float)$line['cancel_qty'] + $trim, 4)], ['id = ?' => $lineId]);
                $cancellations[$purchaseId][] = ['line_id' => $lineId, 'quantity' => $trim];
            }
        }
        foreach (array_keys($queued) as $purchaseId) {
            $db = $this->storage->db();
            $open = $db->fetchOne($db->select()->from($this->storage->table('line'), 'SUM(allocated_qty - released_qty)')
                ->where('purchase_id = ?', $purchaseId));
            if ((float)$open === 0.0) {
                $this->storage->update('purchase', ['status' => 'void'], ['id = ?' => $purchaseId]);
                $this->storage->update('message', ['status' => 'void'], ['purchase_id = ?' => $purchaseId, 'kind = ?' => 'purchase']);
            }
        }
        foreach ($cancellations as $purchaseId => $lines) {
            $this->storage->queue($this->storage->find('purchase', ['id' => $purchaseId]), 'cancel', $lines);
        }
        return [$working, $excluded];
    }

    private function profitable(array $item, array $offers): array
    {
        return array_filter($offers[$item['sku'] ?? ''] ?? [], static function (array $offer) use ($item): bool {
            $revenue = $item['revenue'];
            $margin = (float)($offer['minimum_margin_percent'] ?? 0);
            return (float)$offer['landed_cost'] <= round($revenue * (1 - $margin / 100), 6);
        });
    }

    private function validOffer(array $line, array $offers, array $held, float $afterTrim): bool
    {
        foreach ($offers as $offer) {
            if (
                $line['supplier_code'] === $offer['supplier_code'] && $line['supplier_sku'] === $offer['supplier_sku']
                && $line['source_code'] === $offer['source_code'] && $line['pool_key'] === $offer['pool_key']
                && (float)$offer['available_qty'] >= $held[$line['pool_key']]
                && abs((float)$line['unit_cost'] - (float)$offer['landed_cost']) < 0.000001
                && round($afterTrim, 4) >= (float)($offer['minimum_qty'] ?? 0)
            ) {
                return true;
            }
        }
        return false;
    }

    private function purchase(int $orderId, int $websiteId, string $country, array $parts): string
    {
        $offer = $parts[0][1];
        $purchase = [
            'reference' => $this->storage->reference(), 'order_id' => $orderId, 'website_id' => $websiteId,
            'supplier_code' => $offer['supplier_code'], 'source_code' => $offer['source_code'],
            'country' => $country, 'status' => 'queued', 'created_at' => $this->storage->now(),
        ];
        $purchase['id'] = $this->storage->insert('purchase', $purchase);
        foreach ($parts as [$item, $offer]) {
            $this->storage->insert('line', [
                'purchase_id' => $purchase['id'], 'item_id' => $item['id'], 'supplier_sku' => $offer['supplier_sku'],
                'pool_key' => $offer['pool_key'], 'snapshot_token' => $offer['snapshot_token'] ?? '',
                'unit_cost' => $offer['landed_cost'], 'unit_revenue' => $item['revenue'],
                'allocated_qty' => $offer['quantity'], 'status' => 'pending',
                'lead_days' => $offer['lead_days'],
            ]);
            $this->storage->adjustPool($offer['pool_key'], $offer['quantity']);
        }
        $this->storage->queue($purchase, 'purchase');
        return $purchase['reference'];
    }
}
