<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Planner;
use KramKit\ProductImport\Model\Profiles;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;

class Partitions
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly History $history,
        private readonly Planner $planner,
        private readonly \KramKit\ProductImport\Model\Governance\Storefront $storefront,
        private readonly Profiles $profiles
    ) {
    }

    private function table(): string
    {
        return $this->resource->getTableName('kramkit_import_part');
    }

    public function prepare(int $run, int $total, int $workers): void
    {
        $db = $this->resource->getConnection();
        for ($i = 0; $i < $workers; ++$i) {
            $db->insert($this->table(), ['run_id' => $run, 'part' => $i,
                'cursor' => intdiv($i * $total, $workers), 'stop' => intdiv(($i + 1) * $total, $workers)]);
        }
    }

    /** The coordinator also drains every partition, so a stopped broker never strands a run. */
    public function drain(int $id, int $part): void
    {
        $run = $this->history->summary($id);
        if ($run['status'] !== 'running') {
            return;
        }
        $profile = $this->profiles->get((int)$run['profile_id']);
        if (
            $profile['workers'] < 2 || $profile['shadow'] || (int)$run['revision'] !== $profile['revision']
            || !in_array($profile['mode'], ['stock','prices'], true)
        ) {
            return;
        }
        $db = $this->resource->getConnection();
        $limit = $profile['batch_size'];
        $retries = 0;
        $query = $db->select()->from($this->table())->where('run_id = ?', $id)->where('part = ?', $part)->forUpdate(true);
        while (true) {
            $this->storefront->checkpoint();
            $started = microtime(true);
            $db->beginTransaction();
            try {
                $state = $db->fetchRow($query);
                if (!$state || $state['cursor'] >= $state['stop']) {
                    $db->commit();
                    return;
                }
                $this->running($id, false);
                $cursor = (int)$state['cursor'];
                $take = min($limit, (int)$state['stop'] - $cursor);
                $rows = $this->history->workPage($id, $cursor, $take);
                if (count($rows) !== $take || (int)end($rows)['row'] !== $cursor + $take) {
                    throw new InvalidArgumentException('Missing partition records. Check the staged delivery.');
                }
                $positions = $this->planner->write($rows, $profile);
                $this->history->markApplied($id, $positions);
                $db->update($this->table(), ['cursor' => $cursor + $take], ['run_id = ?' => $id,'part = ?' => $part]);
                $current = $this->running($id, true);
                $this->history->set($id, ['applied' => (int)$current['applied'] + count($positions),
                    'cursor' => (int)$current['cursor'] + $take]);
                $db->commit();
                $retries = 0;
            } catch (\Throwable $e) {
                if ($db->getTransactionLevel()) {
                    $db->rollBack();
                }
                if (($e instanceof DeadlockException || $e instanceof LockWaitException) && ++$retries <= 3) {
                    usleep(random_int(30000, 100000) * $retries);
                    continue;
                }
                throw $e;
            }
            $limit = self::adapt($profile, $limit, microtime(true) - $started);
        }
    }

    private function running(int $id, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $run = $db->fetchRow($db->select()->from(
            $this->resource->getTableName('kramkit_import_run'),
            ['status','command','cursor','applied']
        )->where('id = ?', $id)->forUpdate($lock));
        if ($run['status'] !== 'running' || $run['command']) {
            throw new Interrupted($run['command'] ?: 'pause');
        }
        return $run;
    }

    public static function adapt(array $profile, int $limit, float $elapsed): int
    {
        if (!$profile['adaptive']) {
            return $limit;
        }
        $load = function_exists('sys_getloadavg') ? (sys_getloadavg()[0] ?? 0.0) : 0.0;
        if ($elapsed > 1.5 || $load > 8.0 || memory_get_usage(true) > 110 * 1048576) {
            usleep(100000);
            return max(min(25, $profile['batch_size']), intdiv($limit, 2));
        }
        return $elapsed < 0.4 ? min($profile['batch_size'], $limit + max(1, intdiv($limit, 4))) : $limit;
    }
}
