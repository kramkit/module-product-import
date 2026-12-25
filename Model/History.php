<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model;

use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;

class History
{
    public const ACTIVE = ['running', 'queued', 'paused'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Workflow\Snapshots $snapshots,
        private readonly Governance\Access $access
    ) {
    }

    public function recent(int $profileId = 0): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->runs())->order('id DESC')->limit(100);
        if ($profileId) {
            $query->where('profile_id = ?', $profileId);
        }
        return array_values(array_filter($db->fetchAll($query), $this->access->visible(...)));
    }

    public function get(int $runId, int $page = 1, int $limit = 100): array
    {
        $run = $this->summary($runId);
        $run['rows'] = $this->slice($runId, max(0, $page - 1) * $limit, $limit);
        $run['next_page'] = (int)$run['total'] > $page * $limit ? $page + 1 : null;
        return $run;
    }

    public function slice(int $id, int $after, int $limit, bool $payload = false, array $positions = []): array
    {
        $db = $this->resource->getConnection();
        if ($this->access->scope() !== null) {
            $this->summary($id);
        }
        $columns = $payload ? ['report','applied','payload'] : ['report','applied'];
        $query = $db->select()->from($this->rows(), $columns)->where('run_id = ?', $id)
            ->where('position > ?', $after)->order('position ASC')->limit($limit);
        if ($positions) {
            $query->where('position IN (?)', $positions);
        }
        $result = [];
        foreach ($db->fetchAll($query) as $row) {
            $report = json_decode($row['report'], true, 64, JSON_THROW_ON_ERROR);
            foreach ($report['stock_rows'] ?? [$report] as $item) {
                if ($item['row'] <= $after) {
                    continue;
                }
                $entry = ['applied' => (bool)$row['applied']] + $item;
                if ($payload) {
                    $entry['payload'] = $row['payload'] ? json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR) : null;
                }
                $result[] = $entry;
                if (count($result) === $limit) {
                    return $result;
                }
            }
        }
        return $result;
    }

    /** Load only immutable work data. Full report JSON is needed for display and failed rows only. */
    public function workPage(int $id, int $after, int $limit): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->rows(), ['position', 'payload'])->where('run_id = ?', $id)
            ->where('position > ?', $after)->order('position ASC')->limit($limit);
        $rows = [];
        foreach ($db->fetchAll($query) as $row) {
            if ((int)$row['position'] !== ++$after) {
                throw new InvalidArgumentException('Missing partition records. Check the staged delivery.');
            }
            $rows[] = ['row' => $after, 'payload' => $row['payload'] !== null
                ? json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR) : null];
        }
        return $rows;
    }

    public function summary(int $runId): array
    {
        $db = $this->resource->getConnection();
        $run = $db->fetchRow($db->select()->from($this->runs())->where('id = ?', $runId));
        if (!$run || !$this->access->visible($run)) {
            throw new InvalidArgumentException('Import run not found.');
        }
        return $run;
    }

    public function active(int $profile): bool
    {
        $db = $this->resource->getConnection();
        return (bool)$db->fetchOne($db->select()->from($this->runs(), 'id')->where('profile_id = ?', $profile)
            ->where('status IN (?)', self::ACTIVE)->limit(1));
    }

    public function start(array $p, string $kind, string $actor, ?int $parent = null, array $context = []): int
    {
        if ($this->active($p['id'])) {
            throw new InvalidArgumentException('There is an unfinished job for this profile. Review its progress first.');
        }
        $db = $this->resource->getConnection();
        $db->insert($this->runs(), [
            'profile_id' => $p['id'], 'profile_name' => $p['name'], 'revision' => $p['revision'],
            'kind' => $kind, 'actor' => $actor, 'preview_id' => $parent, 'created_at' => gmdate('Y-m-d H:i:s'),
            'status' => 'queued', 'heartbeat' => gmdate('Y-m-d H:i:s'), 'context' => $this->encode($context), 'message' => '',
        ]);
        return (int)$db->lastInsertId($this->runs());
    }

    public function pending(int $limit = 10): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchCol($db->select()->from($this->runs(), 'id')
            ->where('status = ?', 'queued')
            ->orWhere("status = 'running' AND heartbeat < ?", gmdate('Y-m-d H:i:s', time() - 600))
            ->order('id ASC')->limit($limit));
    }

    public function set(int $id, array $values): void
    {
        if (isset($values['context']) && is_array($values['context'])) {
            $values['context'] = $this->encode($values['context']);
        }
        $values['heartbeat'] = gmdate('Y-m-d H:i:s');
        $this->resource->getConnection()->update($this->runs(), $values, ['id = ?' => $id]);
    }

    public function control(int $id, string $command): array
    {
        $db = $this->resource->getConnection();
        $status = $this->summary($id)['status'];
        $values = match (true) {
            $command === 'resume' && $status === 'paused' => ['status' => 'queued', 'command' => null],
            $command === 'pause' && $status === 'queued' => ['status' => 'paused'],
            $command === 'cancel' && in_array($status, ['paused','queued'], true)
                => ['status' => 'cancelled', 'finished_at' => gmdate('Y-m-d H:i:s'), 'message' => 'Cancelled. Review previously applied rows.'],
            $status === 'running' && in_array($command, ['pause','cancel'], true) => ['command' => $command],
            default => throw new InvalidArgumentException('This job cannot accept that operation in its current state.'),
        };
        if ($db->update($this->runs(), $values, ['id = ?' => $id, 'status = ?' => $status]) !== 1) {
            throw new InvalidArgumentException('The job state changed. Refresh its report.');
        }
        return $this->summary($id);
    }

    public function claim(int $id): bool
    {
        return $this->resource->getConnection()->update($this->runs(), [
            'status' => 'running', 'heartbeat' => gmdate('Y-m-d H:i:s'), 'message' => ''
        ], ['id = ?' => $id,'status = ?' => 'queued']) === 1;
    }

    public function reset(int $id): void
    {
        $this->resource->getConnection()->delete($this->rows(), ['run_id = ?' => $id]);
        $this->set($id, ['total' => 0,'created' => 0,'updated' => 0,'unchanged' => 0,'errors' => 0,'quarantined' => 0,'impact' => null,'cursor' => 0]);
    }

    public function trace(string $sku, int $before = 0, int $limit = 100): array
    {
        if ($sku === '' || mb_strlen($sku) > 64) {
            throw new InvalidArgumentException('Enter the SKU to inspect.');
        }
        $db = $this->resource->getConnection();
        $query = $db->select()->from(['i' => $this->rows()], ['run_id','position','report','applied'])
            ->join(['r' => $this->runs()], 'r.id=i.run_id', ['profile_id','revision','actor','kind','status','created_at','file_hash'])
            ->where('i.target_sku = ?', mb_strtolower($sku))
            ->order(['i.run_id DESC','i.position ASC'])->limit(max(1, min(500, $limit)));
        if ($before) {
            $query->where('i.run_id < ?', $before);
        }
        $rows = [];
        foreach ($db->fetchAll($query) as $row) {
            if (!$this->access->visible($row)) {
                continue;
            }
            $report = json_decode($row['report'], true, 64, JSON_THROW_ON_ERROR);
            foreach ($report['stock_rows'] ?? [$report] as $item) {
                if ($item['sku'] === $sku) {
                    $row['position'] = (string)$item['row'];
                    $row['report'] = $item;
                    $rows[] = $row;
                    if (count($rows) >= max(1, min(500, $limit))) {
                        return $rows;
                    }
                }
            }
        }
        return $rows;
    }

    public function previous(int $id, array $skus): array
    {
        if (!$skus) {
            return [];
        }
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->rows(), ['target_sku','target_source','report'])
            ->where('run_id = ?', $id)->where('target_sku IN (?)', array_values($skus)));
        $seen = [];
        foreach ($rows as $row) {
            if ($row['target_source'] === null) {
                $group = json_decode($row['report'], true, 64, JSON_THROW_ON_ERROR);
                foreach ($group['stock_rows'] as $item) {
                    $seen[$row['target_sku']][mb_strtolower($item['source_code'])] = true;
                }
            } else {
                $seen[$row['target_sku']][$row['target_source']] = true;
            }
        }
        return $seen;
    }

    /**
     * Only read-only stock previews may group adjacent warehouses of the same SKU.
     * The last logical position is the key, so a page starting inside a group still finds it.
     * Errors, quarantine and all write runs retain one physical record per position.
     */
    private function stockGroups(array $reports): iterable
    {
        $count = count($reports);
        for ($i = 0; $i < $count;) {
            $first = $reports[$i++];
            if (!isset($first['_sku']) || $first['error'] !== '' || isset($first['payload'])) {
                yield $first;
                continue;
            }
            $end = $i;
            while (
                $end < $count && $end - $i < 31 && $reports[$end]['sku'] === $first['sku']
                && isset($reports[$end]['_sku']) && $reports[$end]['error'] === '' && !isset($reports[$end]['payload'])
            ) {
                ++$end;
            }
            if ($end === $i) {
                yield $first;
                continue;
            }
            $group = [];
            for ($j = $i - 1; $j < $end; ++$j) {
                $entry = $reports[$j];
                unset($entry['_sku'], $entry['_source']);
                $group[] = $entry;
            }
            yield ['_sku' => $first['_sku'], 'row' => $entry['row'], 'stock_rows' => $group];
            $i = $end;
        }
    }

    public function record(int $id, array $reports, bool $stockPreview = false): void
    {
        $db = $this->resource->getConnection();
        $columns = ['run_id', 'position', 'report', 'payload', 'target_sku', 'target_source'];
        $values = [];
        $size = 0;
        foreach ($stockPreview ? $this->stockGroups($reports) : $reports as $report) {
            $payload = isset($report['payload']) ? $this->encode($report['payload']) : null;
            unset($report['payload']);
            $sku = $report['_sku'] ?? null;
            $source = $report['_source'] ?? null;
            unset($report['_sku'], $report['_source']);
            $json = $this->encode($report);
            $values[] = [$id, $report['row'], $json, $payload, $sku, $source];
            $size += strlen($json) + strlen((string)$payload);
            if ($size >= 1500000 || count($values) >= 2000) {
                $db->insertArray($this->rows(), $columns, $values);
                $values = [];
                $size = 0;
            }
        }
        if ($values) {
            $db->insertArray($this->rows(), $columns, $values);
        }
    }

    public function saveReversal(int $id, int $position, array $snapshot): void
    {
        $row = $this->slice($id, $position - 1, 1, true)[0] ?? null;
        if (!$row || $row['row'] !== $position || $row['action'] !== 'update') {
            throw new InvalidArgumentException('Missing catalog update in the staged report.');
        }
        $payload = $row['payload'];
        $payload['reversal'] = $snapshot;
        $this->resource->getConnection()->update($this->rows(), ['payload' => $this->encode($payload)], [
            'run_id = ?' => $id, 'position = ?' => $position,
        ]);
    }

    public function markApplied(int $id, array $positions): void
    {
        if (!$positions) {
            return;
        }
        $where = ['run_id = ?' => $id];
        $first = reset($positions);
        $last = end($positions);
        if ($last - $first + 1 === count($positions) && $positions === range($first, $last)) {
            $where += ['position >= ?' => $first, 'position <= ?' => $last];
        } else {
            $where['position IN (?)'] = $positions;
        }
        $this->resource->getConnection()->update($this->rows(), ['applied' => 1], $where);
    }

    public function progress(int $id, array $positions, int $cursor, int $applied): void
    {
        $this->markApplied($id, $positions);
        $this->set($id, ['cursor' => $cursor,'applied' => $applied]);
    }

    public function error(int $id, array $report, string $message): void
    {
        $report['error'] = $message;
        unset($report['payload'], $report['applied']);
        $this->resource->getConnection()->update($this->rows(), ['report' => $this->encode($report)], [
            'run_id = ?' => $id, 'position = ?' => $report['row'],
        ]);
        $this->set($id, ['errors' => 1]);
    }

    public function finish(int $id, string $status, string $message): array
    {
        $this->set($id, ['status' => $status,'command' => null,'message' => $message,
            'finished_at' => $status === 'paused' ? null : gmdate('Y-m-d H:i:s')]);
        return $this->get($id);
    }

    public function prune(): void
    {
        $db = $this->resource->getConnection();
        $protected = $db->select()->from($this->runs(), 'preview_id')->where('preview_id IS NOT NULL')
            ->where('status IN (?)', [...self::ACTIVE, 'ready']);
        $ids = $db->fetchCol($db->select()->from($this->runs(), 'id')
            ->where('id NOT IN (?)', $protected)
            ->where('finished_at < ?', gmdate('Y-m-d H:i:s', time() - 30 * 86400))
            ->where('status NOT IN (?)', self::ACTIVE)->order('id ASC')->limit(25));
        foreach ($ids as $id) {
            $this->snapshots->remove((int)$id);
            $db->delete($this->runs(), ['id = ?' => $id]);
        }
    }

    public function writeCsv(int $runId, $stream): void
    {
        $run = $this->summary($runId);
        $this->line($stream, ['run','status','record','sku','source_code','action','applied','changes','error','run_message','decision']);
        $after = 0;
        do {
            $rows = $this->slice($runId, $after, 250);
            foreach ($rows ?: ($after ? [] : [[]]) as $row) {
                $after = (int)($row['row'] ?? 0);
                $cells = [$runId, $run['status'], $row['row'] ?? '', $row['sku'] ?? '', $row['source_code'] ?? '',
                    $row['action'] ?? '', !empty($row['applied']) ? 'yes' : 'no', $this->encode($row['changes'] ?? []),
                    $row['error'] ?? '', $run['message'], $this->encode($row['decision'] ?? [])];
                $this->line($stream, array_map(static function ($cell): string {
                    $cell = (string)$cell;
                    return preg_match('/^[\s\p{Z}\p{Cf}]*[=+@\-]/u', $cell) ? "'" . $cell : $cell;
                }, $cells));
            }
        } while (count($rows) === 250);
    }

    private function line($stream, array $fields): void
    {
        if (fputcsv($stream, $fields, ',', '"', '') === false) {
            throw new \RuntimeException('The full import report could not be written.');
        }
    }

    public function csv(int $runId): string
    {
        $stream = fopen('php://temp', 'w+b');
        try {
            $this->writeCsv($runId, $stream);
            rewind($stream);
            return (string)stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    private function encode(array $row): string
    {
        return json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function runs(): string
    {
        return $this->resource->getTableName('kramkit_import_run');
    }

    private function rows(): string
    {
        return $this->resource->getTableName('kramkit_import_row');
    }
}
