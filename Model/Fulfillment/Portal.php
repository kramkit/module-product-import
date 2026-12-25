<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use InvalidArgumentException;

class Portal
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Config $config,
        private readonly Planner $planner,
        private readonly Responses $responses
    ) {
    }

    public function issue(int $website, string $supplier, string $reference, int $days = 7): array
    {
        Files::validateScope($website, $supplier);
        if ($days < 1 || $days > 30 || !$this->config->isEnabled($website)) {
            throw new InvalidArgumentException('Enable fulfillment and choose a portal access period of 1 to 30 days.');
        }
        $purchase = $this->purchase($website, $reference);
        if ($purchase['supplier_code'] !== $supplier) {
            throw new InvalidArgumentException('The purchase order is unavailable in the selected supplier scope.');
        }
        $token = bin2hex(random_bytes(32));
        $expires = gmdate('Y-m-d H:i:s', time() + $days * 86400);
        $this->storage->transaction(function () use ($purchase, $token, $expires): void {
            $this->storage->order((int)$purchase['order_id'], true);
            $this->storage->db()->insertOnDuplicate($this->storage->table('portal'), [
                'purchase_id' => (int)$purchase['id'], 'token_hash' => hash('sha256', $token), 'expires_at' => $expires,
            ], ['token_hash', 'expires_at']);
        });
        return ['token' => $token, 'expires_at' => $expires];
    }

    public function revoke(int $website, string $supplier, string $reference): void
    {
        Files::validateScope($website, $supplier);
        $purchase = $this->purchase($website, $reference);
        if ($purchase['supplier_code'] !== $supplier) {
            throw new InvalidArgumentException('The purchase order is unavailable in the selected supplier scope.');
        }
        $this->storage->transaction(function () use ($purchase): void {
            $this->storage->order((int)$purchase['order_id'], true);
            $this->storage->db()->delete($this->storage->table('portal'), ['purchase_id = ?' => (int)$purchase['id']]);
        });
    }

    public function login(int $website, string $reference, #[\SensitiveParameter] string $token): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new InvalidArgumentException('The purchase reference or access code is unavailable.');
        }
        $digest = hash('sha256', $token);
        $this->authorized($website, $reference, $digest);
        return ['reference' => $reference, 'digest' => $digest, 'until' => time() + 1800];
    }

    public function details(int $website, array $grant): array
    {
        $purchase = $this->fromGrant($website, $grant);
        $payload = $this->purchasePayload($purchase);
        $rows = [];
        foreach ($payload['lines'] as $line) {
            $rows[$line['line_id']] = $line;
        }
        $db = $this->storage->db();
        $lines = $db->fetchAll($db->select()->from($this->storage->table('line'), [
            'id', 'allocated_qty', 'released_qty', 'shipped_qty', 'cancel_qty', 'status',
        ])->where('purchase_id = ?', (int)$purchase['id'])->order('id ASC'));
        foreach ($lines as $line) {
            if (isset($rows[$line['id']])) {
                $rows[$line['id']]['open'] = max(0, round($this->planner->open($line) - (float)$line['cancel_qty'], 4));
                $rows[$line['id']]['cancellation_pending'] = (float)$line['cancel_qty'];
                $rows[$line['id']]['status'] = $line['status'];
            }
        }
        $cancellations = $db->fetchAll($db->select()->from($this->storage->table('message'), ['reference', 'payload'])
            ->where('purchase_id = ?', (int)$purchase['id'])->where('kind = ?', 'cancel')->where('status = ?', 'sent'));
        return ['purchase' => $payload, 'lines' => $rows, 'cancellations' => array_map(static fn (array $row): array =>
            json_decode($row['payload'], true, 12, JSON_THROW_ON_ERROR), $cancellations)];
    }

    public function response(int $website, array $grant, string $json): array
    {
        $data = json_decode($json, true, 12);
        if (!is_array($data) || ($data['purchase_ref'] ?? null) !== ($grant['reference'] ?? null)) {
            throw new InvalidArgumentException('Use the purchase order in the current supplier portal session.');
        }
        $purchase = $this->fromGrant($website, $grant);
        return $this->responses->apply($website, $purchase['supplier_code'], $json, fn (): array => $this->fromGrant($website, $grant));
    }

    public function document(int $website, array $grant): array
    {
        $purchase = $this->fromGrant($website, $grant);
        return ['payload' => $this->purchasePayload($purchase), 'date' => $purchase['dispatched_at']];
    }

    public function documentForAdmin(int $website, string $supplier, string $reference): array
    {
        $purchase = $this->purchase($website, $reference);
        if ($purchase['supplier_code'] !== $supplier) {
            throw new InvalidArgumentException('The purchase order is unavailable in the selected supplier scope.');
        }
        return ['payload' => $this->purchasePayload($purchase), 'date' => $purchase['dispatched_at']];
    }

    private function fromGrant(int $website, array $grant): array
    {
        if (($grant['until'] ?? 0) < time() || !is_string($grant['reference'] ?? null) || !is_string($grant['digest'] ?? null)) {
            throw new InvalidArgumentException('Sign in to the supplier portal first.');
        }
        return $this->authorized($website, $grant['reference'], $grant['digest']);
    }

    private function authorized(int $website, string $reference, #[\SensitiveParameter] string $digest): array
    {
        if (!$this->config->isEnabled($website)) {
            throw new InvalidArgumentException('The purchase reference or access code is unavailable.');
        }
        $purchase = $this->purchase($website, $reference);
        $credential = $this->storage->find('portal', ['purchase_id' => (int)$purchase['id']]);
        if (!$credential || $credential['expires_at'] <= $this->storage->now() || !hash_equals($credential['token_hash'], $digest)) {
            throw new InvalidArgumentException('The purchase reference or access code is unavailable.');
        }
        return $purchase;
    }

    private function purchase(int $website, string $reference): array
    {
        if (!preg_match('/^kk-[a-f0-9]{32}$/D', $reference)) {
            throw new InvalidArgumentException('The purchase reference or access code is unavailable.');
        }
        $purchase = $this->storage->find('purchase', ['website_id' => $website, 'reference' => $reference, 'status' => 'sent']);
        if (!$purchase || $purchase['reference'] !== $reference) {
            throw new InvalidArgumentException('The purchase reference or access code is unavailable.');
        }
        return $purchase;
    }

    private function purchasePayload(array $purchase): array
    {
        $message = $this->storage->find('message', ['purchase_id' => (int)$purchase['id'], 'kind' => 'purchase', 'status' => 'sent']);
        if (!$message || strlen($message['payload']) > 1048576) {
            throw new InvalidArgumentException('The original purchase document is unavailable.');
        }
        return json_decode($message['payload'], true, 12, JSON_THROW_ON_ERROR);
    }
}
