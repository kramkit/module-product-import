<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Mapper;

/** Keeps counters, digests and URL claims for new products. A report page is released after each flush. */
final class Stage
{
    public array $summary = ['total' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0, 'quarantined' => 0];
    public array $stats = ['count' => 0,'zero' => 0,'disabled' => 0,'unavailable' => 0,'version' => 0,'headers' => [],
        'price_up' => 0, 'price_down' => 0, 'price_anomalies' => 0, 'stock_anomalies' => 0,
        'supplier_changes' => 0, 'margin_at_risk' => 0, 'filtered' => 0, 'stock_drift' => 0, 'preserved' => 0,
        'withdrawn' => 0, 'returned' => 0, 'shortages' => 0, 'margin_declines' => 0, 'projected_unavailable' => 0];
    public array $group = [];
    public array $urlClaims = [];
    public string $block = '';
    private \HashContext $input;
    private \HashContext $plan;
    private readonly int $pageSize;
    private array $reports = [];
    private array $identifiers = [];

    public function claim(array $record): void
    {
        $key = [];
        foreach (explode('+', $this->profile['identifier']) as $code) {
            $key[] = mb_strtolower($record[$code] ?? '');
        }
        $digest = hash('sha256', json_encode($key, JSON_THROW_ON_ERROR), true);
        if (isset($this->identifiers[$digest]) && $this->identifiers[$digest] !== ($record['sku'] ?? '')) {
            throw new InvalidArgumentException('Two proposed SKUs use the same alternate identity.');
        }
        $this->identifiers[$digest] = $record['sku'] ?? '';
    }

    private string $skuBits = '';
    public function __construct(
        public readonly int $id,
        public readonly array $profile,
        private readonly History $history,
        private readonly Mapper $mapper,
        private readonly Guard $guard
    ) {
        $this->pageSize = in_array($profile['mode'], ['prices','stock'], true) ? 2000 : 500;
        $this->input = hash_init('sha256');
        $this->plan = hash_init('sha256');
        $this->stats['revision'] = $profile['revision'];
    }

    public function read(array $record): int
    {
        if (empty($this->profile['_undo']) && !empty($this->profile['manifest_column'])) {
            $declared = $record[$this->profile['manifest_column']] ?? '';
            if (!preg_match('/^[1-9][0-9]{0,6}$/D', $declared)
                || (isset($this->stats['declared']) && $this->stats['declared'] !== (int)$declared)) {
                throw new InvalidArgumentException('Supply the same positive full delivery count on every row.');
            }
            $this->stats['declared'] = (int)$declared;
        }
        $this->guard->version($record, $this->profile['version_column'], $this->stats['version']);
        $before = count($this->stats['headers']);
        $this->stats['headers'] += array_fill_keys(array_keys($record), true);
        if ($before !== count($this->stats['headers']) && empty($this->profile['_undo'])) {
            \KramKit\ProductImport\Model\Onboarding\Columns::assertUnambiguous($this->stats['headers'], $this->profile);
        }
        if (count($this->stats['headers']) > 1024) {
            throw new InvalidArgumentException('Too many distinct fields across the delivery.');
        }
        ksort($record);
        $encoded = json_encode(array_map('trim', $record), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        hash_update($this->input, $encoded . "\n");
        ++$this->stats['count'];
        return strlen($encoded);
    }

    /**
     * A clear bit proves the SKU has never occurred in a prior batch of this inspection.
     * Every hit, including a collision, is resolved against the actual staged keys.
     */
    public function previous(array $skus): array
    {
        if (!$skus) {
            return [];
        }
        if ($this->skuBits === '') {
            $this->skuBits = str_repeat("\0", 1048576);
        }
        $possible = [];
        foreach (array_unique($skus) as $sku) {
            $bit = crc32($sku) & 0x7fffff;
            $byte = $bit >> 3;
            $mask = 1 << ($bit & 7);
            $value = ord($this->skuBits[$byte]);
            if ($value & $mask) {
                $possible[] = $sku;
            } else {
                $this->skuBits[$byte] = chr($value | $mask);
            }
        }
        return $possible ? $this->history->previous($this->id, $possible) : [];
    }

    public function bind(string $digest): void
    {
        hash_update($this->plan, $digest);
    }

    public function add(array $row): void
    {
        $changes = $row['changes'];
        if (isset($row['decision'])) {
            $this->stats['supplier_changes'] += (int)!empty($row['decision']['supplier_changed']);
            $this->stats['margin_at_risk'] += (int)!empty($row['decision']['margin_at_risk']);
        }
        $forecast = $row['decision']['forecast'] ?? $row['forecast'] ?? [];
        $this->stats['shortages'] += (int)!empty($forecast['stockout_before_next_delivery']);
        $this->stats['projected_unavailable'] += (int)(isset($forecast['projected_salable_qty'])
            && (float)$forecast['projected_salable_qty'] <= 0);
        $profit = $row['decision']['profit'] ?? [];
        if (isset($profit['current_margin_percent'], $profit['gross_margin_percent'])
            && $profit['gross_margin_percent'] < $profit['current_margin_percent']) {
            ++$this->stats['margin_declines'];
        }
        if (isset($changes['price']['from'])) {
            $old = (float)$changes['price']['from'];
            $new = (float)$changes['price']['to'];
            ++$this->stats[$new > $old ? 'price_up' : 'price_down'];
            if ($old > 0 && abs($new - $old) >= $old * 0.5) {
                ++$this->stats['price_anomalies'];
                $row['warnings'][] = 'Price changed by at least 50 percent.';
            }
        }
        if (isset($changes['qty']['from'])) {
            $old = (float)$changes['qty']['from'];
            $new = (float)$changes['qty']['to'];
            if ($old > 0 && ($new === 0.0 || $new >= $old * 5)) {
                ++$this->stats['stock_anomalies'];
                $row['warnings'][] = 'Stock fell to zero or grew at least fivefold.';
            }
        }
        if (in_array($row['action'], ['update','create'], true)) {
            try {
                $this->mapper->checkPrice($changes, $this->profile['max_price_change']);
                if (isset($changes['price']) && (float)$changes['price']['to'] === 0.0 && !$this->profile['allow_zero_price']) {
                    throw new InvalidArgumentException('Zero prices are disabled for this profile.');
                }
                if (isset($changes['qty'])) {
                    $delta = abs((float)$changes['qty']['to'] - (float)$changes['qty']['from']);
                    if ($this->profile['max_qty_change'] && $delta > $this->profile['max_qty_change']) {
                        throw new InvalidArgumentException('Quantity change exceeds the maximum units per item.');
                    }
                    $this->stats['zero'] += (int)((float)$changes['qty']['to'] === 0.0);
                }
                $this->stats['unavailable'] += (int)(($changes['is_in_stock']['to'] ?? '') === '0');
                $this->stats['disabled'] += (int)($row['action'] === 'update' && ($changes['status']['to'] ?? '') === '2');
            } catch (InvalidArgumentException $e) {
                $row['error'] = $e->getMessage();
                $row['action'] = 'error';
                unset($row['payload']);
            }
        }
        $key = match ($row['action']) {
            'create'=>'created','update'=>'updated','unchanged'=>'unchanged','error'=>'errors','quarantine'=>'quarantined'
        };
        ++$this->summary[$key];
        $row['row'] = ++$this->summary['total'];
        $this->reports[] = $row;
        if (count($this->reports) >= $this->pageSize) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->reports) {
            $this->history->record(
                $this->id,
                $this->reports,
                $this->profile['mode'] === 'stock' && !empty($this->profile['_report_only'])
            );
            $this->reports = [];
            $this->history->set($this->id, $this->summary);
        }
    }

    public function finish(): void
    {
        $this->flush();
        $this->summary['plan_hash'] = hash_final($this->plan);
        $this->stats['digest'] = hash_final($this->input);
        $this->stats['headers'] = array_keys($this->stats['headers']);
        sort($this->stats['headers'], SORT_STRING);
        $this->summary['impact'] = json_encode($this->stats, JSON_THROW_ON_ERROR);
        $this->history->set($this->id, $this->summary);
    }
}
