<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Integration;

use KramKit\ProductImport\Model\Profiles;
use Magento\Framework\App\ResourceConnection;

class HealthProbe
{
    public function __construct(private readonly Profiles $profiles, private readonly ResourceConnection $resources)
    {
    }

    public function inspect(object $scope): array
    {
        $finding = 'KramKit\StoreHealth\Model\Finding';
        $checks = [];
        $now = time();
        $db = $this->resources->getConnection();
        $runs = $this->resources->getTableName('kramkit_import_run');
        foreach ($this->profiles->all() as $profile) {
            if ((int)$profile['store_id'] !== $scope->storeId) {
                continue;
            }
            $run = $db->fetchRow($db->select()->from($runs, ['id', 'status', 'heartbeat', 'created_at'])
                ->where('profile_id = ?', (int)$profile['id'])->where('revision = ?', (int)$profile['revision'])
                ->where('kind IN (?)', ['apply', 'cron', 'restore', 'chain', 'trigger', 'automation'])->order('id DESC')->limit(1));
            $next = $this->timestamp($profile['next_run']);
            $heartbeat = $this->timestamp($run['heartbeat'] ?? $run['created_at'] ?? null);
            $status = $run['status'] ?? '';
            $paused = $status === 'paused';
            $overdue = !$paused && $profile['schedule'] && $next !== false && $next < $now - 600;
            $stalled = in_array($status, ['queued', 'running'], true) && $heartbeat !== false && $heartbeat < $now - 600;
            [$level, $evidence] = match (true) {
                in_array($status, ['failed', 'partial'], true) =>
                    ['critical', __('The latest import write job #%1 ended with an error.', $run['id'])],
                in_array($status, ['blocked', 'stale'], true) =>
                    ['warning', __('The latest import write job #%1 was blocked or stale.', $run['id'])],
                $overdue => ['warning', __('The scheduled import is more than ten minutes overdue.')],
                $stalled => ['warning', __('Import job #%1 has had no progress for more than ten minutes.', $run['id'])],
                in_array($status, ['completed', 'skipped', 'compared'], true) =>
                    ['pass', __('The latest import write job #%1 finished normally.', $run['id'])],
                !$run && !$profile['schedule'] => [null, null],
                default => ['unknown', __('There is no current, completed import write job for this profile.')],
            };
            if ($level === null) {
                continue;
            }
            $checks[] = new $finding(
                'product_import_' . (int)$profile['id'],
                'catalog',
                $level,
                (string)__('Product import profile #%1', $profile['id']),
                (string)$evidence,
                (string)__('Review the current profile, run history and cron worker in Product Import.')
            );
        }
        return $checks;
    }

    private function timestamp(?string $value): int|false
    {
        return $value ? strtotime($value . ' UTC') : false;
    }
}
