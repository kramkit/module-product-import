<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Automation;

use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use Throwable;

class Storage
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function listing(): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll($db->select()->from($this->table(''), ['id','name','revision','enabled','next_run'])
            ->order('name ASC'));
    }

    public function workflow(int $id): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->table(''))->where('id = ?', $id));
        if (!$row) {
            throw new InvalidArgumentException('Select an existing workflow.');
        }
        $row['definition'] = self::decode($row['definition']);
        $row['watermarks'] = self::decode($row['watermarks']);
        return $row;
    }

    public function save(int $id, array $values, array $profileIds): int
    {
        return $this->transaction(function () use ($id, $values, $profileIds) {
            $db = $this->resource->getConnection();
            if ($id) {
                $db->update($this->table(''), $values, ['id = ?' => $id]);
                $db->delete($this->table('_profile'), ['workflow_id = ?' => $id]);
            } else {
                $db->insert($this->table(''), $values);
                $id = (int)$db->lastInsertId($this->table(''));
            }
            $db->insertMultiple($this->table('_profile'), array_map(
                static fn (int $profileId): array => ['workflow_id' => $id, 'profile_id' => $profileId],
                array_values(array_unique($profileIds))
            ));
            return $id;
        });
    }

    public function due(int $now, int $limit = 10): array
    {
        $db = $this->resource->getConnection();
        $active = $db->select()->from($this->table('_run'), 'workflow_id')->where('finished_at IS NULL');
        return $db->fetchCol($db->select()->from($this->table(''), 'id')->where('enabled = 1')
            ->where('next_run <= ?', self::date($now))->where('id NOT IN (?)', $active)
            ->order(['next_run ASC','id ASC'])->limit($limit));
    }

    public function ready(int $now, int $limit = 10): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll($db->select()->from($this->table('_run'), ['id','workflow_id'])
            ->where('next_check <= ?', self::date($now))->order(['next_check ASC','id ASC'])->limit($limit));
    }

    public function pending(int $id): int
    {
        $db = $this->resource->getConnection();
        return (int)$db->fetchOne($db->select()->from($this->table('_run'), 'id')->where('workflow_id = ?', $id)
            ->where('finished_at IS NULL')->limit(1));
    }

    public function receipt(int $profile, string $event): int
    {
        $db = $this->resource->getConnection();
        return (int)$db->fetchOne($db->select()->from($this->resource->getTableName('kramkit_import_event'), 'run_id')
            ->where('profile_id = ?', $profile)->where('event_key = ?', $event));
    }

    public function createRun(array $workflow, string $actor, int $now, bool $scheduled, ?array $state = null): int
    {
        return $this->transaction(function () use ($workflow, $actor, $now, $scheduled, $state) {
            $db = $this->resource->getConnection();
            if ($scheduled) {
                $next = (new Expression($workflow['expression']))->next($now);
                $db->update($this->table(''), ['next_run' => self::date($next)], ['id = ?' => $workflow['id']]);
            }
            $db->insert($this->table('_run'), [
                'workflow_id' => $workflow['id'],
                'revision' => $workflow['revision'],
                'status' => 'queued',
                'actor' => $actor,
                'created_at' => self::date($now),
                'next_check' => self::date($now),
                'state' => self::encode($state ?? (['step' => 0, 'links' => [], 'message' => '', 'deliveries' => []] + self::step())),
            ]);
            return (int)$db->lastInsertId($this->table('_run'));
        });
    }

    public function run(int $id): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->table('_run'))->where('id = ?', $id));
        if (!$row) {
            throw new InvalidArgumentException('Select an existing workflow run.');
        }
        return ['state' => self::decode($row['state'])] + $row;
    }

    public function recent(int $workflowId = 0): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->table('_run'))->order('id DESC')->limit(20);
        if ($workflowId) {
            $query->where('workflow_id = ?', $workflowId);
        }
        return array_map(static fn (array $row): array => ['state' => self::decode($row['state'])] + $row, $db->fetchAll($query));
    }

    public function advance(array $run, array $values, ?array $watermarks = null, bool $hold = false): void
    {
        $this->transaction(function () use ($run, $values, $watermarks, $hold): void {
            $db = $this->resource->getConnection();
            $fields = [];
            if ($watermarks !== null) {
                $fields['watermarks'] = self::encode($watermarks);
            }
            if ($hold) {
                $fields['next_run'] = null;
            }
            if ($fields) {
                $db->update($this->table(''), $fields, ['id = ?' => $run['workflow_id'], 'revision = ?' => $run['revision']]);
            }
            $db->update($this->table('_run'), ['state' => self::encode($run['state'])] + $values, ['id = ?' => $run['id']]);
        });
    }

    public static function step(): array
    {
        return ['files' => null, 'cursor' => 0, 'import_id' => 0, 'attempt' => 0, 'archive_attempt' => 0];
    }

    public static function date(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    public static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function prune(int $now): void
    {
        $db = $this->resource->getConnection();
        $ids = $db->fetchCol($db->select()->from($this->table('_run'), 'id')
            ->where('finished_at < ?', self::date($now - 30 * 86400))->order('id ASC')->limit(50));
        if ($ids) {
            $db->delete($this->table('_run'), ['id IN (?)' => $ids]);
        }
    }

    private static function decode(?string $data): array
    {
        return $data === null ? [] : json_decode($data, true, 32, JSON_THROW_ON_ERROR);
    }

    private function table(string $suffix): string
    {
        return $this->resource->getTableName('kramkit_import_automation' . $suffix);
    }

    private function transaction(callable $callback): mixed
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $result = $callback();
            $db->commit();
            return $result;
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }
}
