<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use InvalidArgumentException;

class Settlement
{
    public function __construct(private readonly Storage $storage)
    {
    }

    public function record(int $websiteId, string $supplier, string $purchaseRef, int $lineId, array $amounts, string $evidence): array
    {
        Files::validateScope($websiteId, $supplier);
        self::validateEvidence($evidence);
        $values = [];
        foreach (['revenue', 'cost', 'fees'] as $field) {
            $values[$field] = self::amount($amounts[$field] ?? null);
        }
        $purchase = $this->storage->find('purchase', ['reference' => $purchaseRef, 'website_id' => $websiteId, 'supplier_code' => $supplier]);
        if (!$purchase || $purchase['reference'] !== $purchaseRef) {
            throw new InvalidArgumentException('The purchase reference is unavailable in the selected supplier scope.');
        }
        return $this->storage->transaction(function () use ($purchase, $lineId, $values, $evidence): array {
            $this->storage->order((int)$purchase['order_id'], true);
            $line = $this->storage->find('line', ['id' => $lineId, 'purchase_id' => (int)$purchase['id']], true);
            if (!$line || (float)$line['shipped_qty'] <= 0.0) {
                throw new InvalidArgumentException('Record actual amounts for a shipped purchase line.');
            }
            $row = $this->storage->find('settlement', ['line_id' => $lineId, 'evidence' => $evidence], true);
            if ($row) {
                if ($row['evidence'] !== $evidence || array_diff_assoc($values, $row)) {
                    throw new InvalidArgumentException('Use a new evidence reference when actual amounts change.');
                }
                return ['status' => 'replayed', 'settlement_id' => (int)$row['id'], 'shipped_qty' => $row['shipped_qty']];
            }
            $id = $this->storage->insert('settlement', $values + [
                'line_id' => $lineId, 'evidence' => $evidence, 'shipped_qty' => $line['shipped_qty'],
                'created_at' => $this->storage->now(),
            ]);
            return ['status' => 'saved', 'settlement_id' => $id, 'shipped_qty' => $line['shipped_qty']];
        });
    }

    public static function validateEvidence(string $evidence): void
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_:\/. -]{0,127}$/D', $evidence)) {
            throw new InvalidArgumentException('Enter an evidence reference of up to 128 characters.');
        }
    }

    public static function amount(mixed $input): string
    {
        if (!is_string($input) || !preg_match('/^-?\d{1,14}(?:\.\d{1,4})?$/D', $input)) {
            throw new InvalidArgumentException('Enter actual base currency amounts with at most four decimal places.');
        }
        $negative = str_starts_with($input, '-');
        [$whole, $decimal] = array_pad(explode('.', ltrim($input, '-'), 2), 2, '');
        $normalized = (ltrim($whole, '0') ?: '0') . '.' . str_pad($decimal, 4, '0');
        return $negative && $normalized !== '0.0000' ? '-' . $normalized : $normalized;
    }
}
