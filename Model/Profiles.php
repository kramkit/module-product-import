<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model;

use InvalidArgumentException;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;

class Profiles
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly Definition $definition,
        private readonly Mutex $mutex,
        private readonly Governance\Access $access
    ) {
    }

    public function all(): array
    {
        $db = $this->resource->getConnection();
        $profiles = array_map($this->unpack(...), $db->fetchAll($db->select()->from($this->table())->order('id DESC')));
        return array_values(array_filter($profiles, $this->access->allows(...)));
    }

    public function get(int $id): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->table())->where('id = ?', $id));
        if (!$row) {
            throw new InvalidArgumentException('Import profile not found.');
        }
        $profile = $this->unpack($row);
        $this->access->profile($profile);
        return $profile;
    }

    public function save(array $data, bool $canSchedule): array
    {
        $this->access->global();
        return $this->mutex->exclusive(function () use ($data, $canSchedule) {
            $profile = $this->definition->normalize($data);
            $id = (int)($data['id'] ?? 0);
            $old = $id ? $this->get($id) : null;
            if (!$canSchedule && ($profile['schedule'] || !empty($old['schedule']))) {
                throw new InvalidArgumentException('You need permission to apply imports to manage a scheduled profile.');
            }
            foreach (['connection', 'media_connection', 'after_profile_id', 'trigger_enabled', 'join', 'policy_id', 'supplier', 'feed_id', 'webhook_id', 'export_id'] as $protected) {
                if (!$canSchedule && (!empty($old[$protected]) || !empty($profile[$protected]))) {
                    throw new InvalidArgumentException('Apply permission is required to manage connected profiles.');
                }
            }
            if (
                $id && $this->resource->getConnection()->fetchOne(
                    $this->resource->getConnection()->select()->from($this->resource->getTableName('kramkit_import_run'), 'id')
                    ->where('profile_id = ?', $id)->where('status IN (?)', History::ACTIVE)->limit(1)
                )
            ) {
                throw new InvalidArgumentException('Finish or cancel the current job before editing this profile.');
            }
            $this->dependencies($id, $profile, $canSchedule);
            if (!empty($old['shadow']) && !$profile['shadow']) {
                $this->approveCutover($old, $profile, $canSchedule, (int)($data['cutover_run'] ?? 0));
            }
            $revision = (int)($data['revision'] ?? 0);
            if (($old['revision'] ?? 0) !== $revision) {
                throw new InvalidArgumentException('Another operator saved this profile. Reload it before editing.');
            }
            if (!isset($this->stores->getWebsites()[$profile['website_id']])) {
                throw new InvalidArgumentException('Choose an existing website.');
            }
            if ($profile['store_id']) {
                $store = $this->stores->getStores()[$profile['store_id']] ?? null;
                if (!$store || !$store->isActive() || (int)$store->getWebsiteId() !== $profile['website_id']) {
                    throw new InvalidArgumentException('Choose an active store view on the selected website.');
                }
            }
            $db = $this->resource->getConnection();
            if (
                $db->fetchOne($db->select()->from($this->table(), 'id')
                ->where('filename = ?', $profile['filename'])->where('id != ?', $id))
            ) {
                throw new InvalidArgumentException('That inbox filename belongs to another profile.');
            }
            $values = [
                'revision' => $revision + 1,
                'filename' => $profile['filename'],
                'definition' => json_encode($profile, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'next_run' => $this->nextRun($profile),
            ];
            $db->beginTransaction();
            try {
                if ($old) {
                    $this->remember($old);
                }
                if ($id) {
                    // A schedule edit must never replay a previously consumed inventory snapshot.
                    if ($db->update($this->table(), $values, ['id = ?' => $id, 'revision = ?' => $revision]) !== 1) {
                        throw new InvalidArgumentException('This profile was changed. Refresh it and try again.');
                    }
                } else {
                    $db->insert($this->table(), $values);
                    $id = (int)$db->lastInsertId($this->table());
                }
                $saved = $this->get($id);
                $this->remember($saved);
                $db->commit();
                return $saved;
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        });
    }

    public function referenced(int $id): bool
    {
        $db = $this->resource->getConnection();
        if ($db->fetchOne($db->select()->from($this->resource->getTableName('kramkit_import_automation_profile'), 'profile_id')
            ->where('profile_id = ?', $id)->limit(1))) {
            return true;
        }
        foreach ($this->all() as $profile) {
            if (($profile['join']['profile_id'] ?? 0) === $id || $profile['after_profile_id'] === $id) {
                return true;
            }
        }
        return false;
    }

    private function dependencies(int $id, array $profile, bool $canSchedule): void
    {
        if ($id && !$canSchedule && $this->referenced($id)) {
            throw new InvalidArgumentException('Apply permission is required to edit a dependent profile.');
        }
        if ($profile['join']) {
            $other = $this->get($profile['join']['profile_id']);
            if ($other['id'] === $id || $other['connection'] || $other['website_id'] !== $profile['website_id']) {
                throw new InvalidArgumentException('Join a different local inbox on the same website.');
            }
        }
        $visited = [$id => true];
        $next = $profile['after_profile_id'];
        while ($next) {
            if (isset($visited[$next]) || count($visited) >= 12) {
                throw new InvalidArgumentException('Remove the job cycle or shorten the chain to twelve profiles.');
            }
            $visited[$next] = true;
            $child = $this->get($next);
            if (!$child['schedule'] || $child['website_id'] !== $profile['website_id']) {
                throw new InvalidArgumentException('Chain only scheduled profiles on the same website.');
            }
            $next = $child['after_profile_id'];
        }
    }

    private function remember(array $profile): void
    {
        $this->resource->getConnection()->insertOnDuplicate($this->resource->getTableName('kramkit_import_revision'), [
            'profile_id' => $profile['id'], 'revision' => $profile['revision'],
            'created_at' => gmdate('Y-m-d H:i:s'),
            'definition' => json_encode($this->definition->normalize($profile), JSON_THROW_ON_ERROR),
        ], ['revision']);
    }

    public function versions(int $id, int $revision = 0): array
    {
        if ($this->access->scope() !== null) {
            $this->get($id);
        }
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName('kramkit_import_revision'),
            $revision ? ['revision','definition','created_at'] : ['revision','created_at']
        )
            ->where('profile_id = ?', $id)->order('revision DESC')->limit(100);
        if (!$revision) {
            return $db->fetchAll($query);
        }
        $value = $db->fetchRow($query->where('revision = ?', $revision));
        if (!$value) {
            $current = $this->get($id);
            if ($current['revision'] !== $revision) {
                throw new InvalidArgumentException('Profile revision unavailable.');
            }
            return $this->definition->normalize($current);
        }
        $definition = json_decode($value['definition'], true, 64, JSON_THROW_ON_ERROR);
        $this->access->profile(['id' => $id] + $definition);
        return $definition;
    }

    private function approveCutover(array $old, array $profile, bool $allowed, int $reviewed): void
    {
        $check = $this->definition->normalize($old);
        $check['shadow'] = 0;
        if (!$allowed || !$reviewed || $check !== $profile) {
            throw new InvalidArgumentException('Use the cutover action for the reviewed shadow revision without other edits.');
        }
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from(
            $this->resource->getTableName('kramkit_import_run'),
            ['id','status','finished_at','quarantined']
        )->where('profile_id = ?', $old['id'])
            ->where('revision = ?', $old['revision'])->where('finished_at >= ?', gmdate(
                'Y-m-d 00:00:00',
                time() - ($old['shadow_days'] - 1) * 86400
            ))->order('id DESC'));
        if (
            (int)($rows[0]['id'] ?? 0) !== $reviewed || $rows[0]['status'] !== 'compared'
            || strtotime($rows[0]['finished_at'] . ' UTC') < time() - 1800
        ) {
            throw new InvalidArgumentException('Review the most recent successful comparison within 30 minutes of cutover.');
        }
        $days = [];
        foreach ($rows as $row) {
            $days[substr($row['finished_at'], 0, 10)] ??= $row['status'] === 'compared' && !$row['quarantined'];
        }
        if (count(array_filter($days)) < $old['shadow_days']) {
            throw new InvalidArgumentException('Finish one clean comparison per UTC day throughout the shadow period.');
        }
    }

    public function due(int $limit = 5): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchCol($db->select()->from($this->table(), 'id')
            ->where('next_run <= ?', gmdate('Y-m-d H:i:s'))->order(['next_run ASC', 'id ASC'])->limit($limit));
    }

    /** Called with the import mutex held. */
    public function advance(array $profile): bool
    {
        return $profile['schedule'] && $this->resource->getConnection()->update(
            $this->table(),
            ['next_run' => $this->nextRun($profile)],
            ['id = ?' => $profile['id'], 'revision = ?' => $profile['revision'], 'next_run <= ?' => gmdate('Y-m-d H:i:s')]
        ) === 1;
    }

    public function consumed(int $id, string $hash): bool
    {
        $db = $this->resource->getConnection();
        return $db->fetchOne($db->select()->from($this->table(), 'processed_hash')->where('id = ?', $id)) === $hash;
    }

    public function baseline(int $id): array
    {
        $db = $this->resource->getConnection();
        $data = $db->fetchOne($db->select()->from($this->table(), 'baseline')->where('id = ?', $id));
        return $data ? json_decode($data, true, 16, JSON_THROW_ON_ERROR) : [];
    }

    public function watermark(array $profile): int
    {
        $baseline = $this->baseline($profile['id']);
        if (($baseline['revision'] ?? null) !== $profile['revision'] || empty($baseline['run_id'])) {
            return 0;
        }
        $db = $this->resource->getConnection();
        $start = $db->fetchOne($db->select()->from($this->resource->getTableName('kramkit_import_run'), 'created_at')
            ->where('id = ?', (int)$baseline['run_id'])->where('profile_id = ?', $profile['id'])
            ->where('status = ?', 'completed')->where('quarantined = 0'));
        return $start ? min((int)$baseline['mtime'], (int)strtotime($start . ' UTC')) : 0;
    }

    public function seen(int $id, string $digest): bool
    {
        $db = $this->resource->getConnection();
        return (bool)$db->fetchOne($db->select()->from($this->resource->getTableName('kramkit_import_receipt'), 'run_id')
            ->where('profile_id = ?', $id)->where('digest = ?', $digest));
    }

    public function accept(int $id, int $run, string $hash, array $meta): void
    {
        $db = $this->resource->getConnection();
        $db->insertOnDuplicate($this->resource->getTableName('kramkit_import_receipt'), [
            'profile_id' => $id, 'digest' => $meta['digest'], 'run_id' => $run, 'accepted_at' => gmdate('Y-m-d H:i:s')
        ], ['run_id', 'accepted_at']);
        $db->update($this->table(), ['processed_hash' => $hash, 'baseline' => json_encode(
            $meta + ['accepted_at' => gmdate('Y-m-d H:i:s'), 'run_id' => $run],
            JSON_THROW_ON_ERROR
        )], ['id = ?' => $id]);
    }

    private function nextRun(array $profile): ?string
    {
        return $profile['schedule'] ? gmdate('Y-m-d H:i:s', time() + 60 * $profile['schedule']) : null;
    }

    private function unpack(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'revision' => (int)$row['revision'],
            'next_run' => $row['next_run'],
        ] + $this->definition->normalize(json_decode($row['definition'], true, 64, JSON_THROW_ON_ERROR));
    }

    private function table(): string
    {
        return $this->resource->getTableName('kramkit_import_profile');
    }
}
