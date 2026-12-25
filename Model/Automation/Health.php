<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Automation;

use KramKit\ProductImport\Model\Governance\Access;
use KramKit\ProductImport\Model\Inbox;
use KramKit\ProductImport\Model\Integration\Companions;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Supplier\Hub;
use KramKit\ProductImport\Model\Transport\ConnectionConfig;
use KramKit\ProductImport\Model\Transport\ManagedConnections;
use Magento\Framework\App\ResourceConnection;
use Throwable;

class Health
{
    private const TYPES = ['https','sftp','s3','google_sheets','google_drive','dropbox','onedrive','rest','graphql','soap'];
    private const BINDINGS = ['feed_id' => 'ProductFeed', 'webhook_id' => 'Webhooks', 'export_id' => 'OrderExport',
        'seo_check' => 'SeoSuite'];

    public function __construct(
        private readonly Access $access,
        private readonly Profiles $profiles,
        private readonly Inbox $inbox,
        private readonly Hub $suppliers,
        private readonly ManagedConnections $management,
        private readonly ConnectionConfig $connections,
        private readonly Companions $companions,
        private readonly ResourceConnection $resource
    ) {
    }

    public function inspect(): array
    {
        $this->access->global();
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_import_run');
        $aliases = [];
        foreach ($this->management->listing() as $connection) {
            $alias = $connection['alias'];
            $aliases[$alias] = $this->connection($alias);
        }
        $profiles = [];
        foreach ($this->profiles->all() as $profile) {
            $run = $db->fetchRow($db->select()->from($table, ['id','status','heartbeat','quarantined'])
                ->where('profile_id = ?', $profile['id'])->where('revision = ?', $profile['revision'])
                ->where('kind IN (?)', ['cron','trigger','chain','automation','apply','restore'])->order('id DESC')->limit(1));
            $bindings = [];
            foreach (self::BINDINGS as $field => $module) {
                if (!empty($profile[$field])) {
                    $bindings[] = ['module' => $module, 'status' => $this->companions->enabled($module) ? 'enabled' : 'missing'];
                }
            }
            $alias = $profile['connection'] ?: null;
            $media = $profile['media_connection'] ?: null;
            foreach (array_filter([$alias, $media]) as $connection) {
                $aliases[$connection] ??= $this->connection($connection);
            }
            $profiles[] = [
                'id' => $profile['id'],
                'name' => $profile['name'],
                'alias' => $alias,
                'media' => $media,
                'local' => $alias === null ? $this->inbox->info($profile) : null,
                'trigger' => (bool)$profile['trigger_enabled'],
                'next_run' => $profile['next_run'],
                'run' => $run ?: null,
                'bindings' => $bindings,
            ];
        }
        return ['profiles' => $profiles, 'connections' => $aliases, 'suppliers' => $this->suppliers->overview()];
    }

    private function connection(string $alias): array
    {
        try {
            $settings = $this->connections->get($alias);
            $type = $settings['type'] ?? '';
            if (in_array($type, self::TYPES, true)) {
                return ['type' => $type, 'status' => 'configured'];
            }
        } catch (Throwable) {
            // Health findings expose the alias and outcome only.
        }
        return ['type' => '', 'status' => 'unavailable'];
    }
}
