<?php

declare(strict_types=1);

// Loaded by Companions.php to exercise routing with the same test doubles.

use KramKit\ProductImport\Model\Integration\HealthProbe;
use KramKit\ProductImport\Model\Integration\OrderRoute;
use KramKit\ProductImport\Model\Integration\RouteLedger;
use KramKit\ProductImport\Model\Supplier\Hub;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Event\Observer;

class CompanionSelect
{
    public string $table;
    public array $filters = [];

    public function from(array|string $table, array|string $columns = []): self
    {
        $this->table = is_array($table) ? reset($table) : $table;
        return $this;
    }

    public function where(string $key, mixed $value): self
    {
        $this->filters[$key] = $value;
        return $this;
    }

    public function joinInner(array $table, string $join, array $columns): self
    {
        return $this;
    }
    public function order(string $sort): self
    {
        return $this;
    }
    public function limit(int $limit): self
    {
        return $this;
    }
    public function forUpdate(bool $lock): self
    {
        return $this;
    }
}

$db = new class () {
    public int $transactions = 0;
    public array $receipts = [];
    public array $routes = [];
    public array $snapshots = [];
    public array $run = [];
    public int $revision = 2;

    public function select(): CompanionSelect
    {
        return new CompanionSelect();
    }

    public function fetchAll(CompanionSelect $query): array
    {
        return match ($query->table) {
            'kramkit_import_supplier_snapshot' => $this->snapshots,
            'kramkit_import_supplier_route' => array_values(array_filter(
                $this->routes,
                fn (array $route): bool => $route['policy_revision'] === $this->revision
                    && $route['website_id'] === $query->filters['route.website_id = ?']
                    && in_array($route['sku_key'], $query->filters['route.sku_key IN (?)'], true)
                    && $route['valid_until'] > $query->filters['route.valid_until > ?']
            )),
        };
    }

    public function fetchOne(CompanionSelect $query): int
    {
        return $query->table === 'kramkit_import_fulfillment_order' ? 0 : $this->revision;
    }

    public function fetchRow(CompanionSelect $query): array|false
    {
        return $this->run ?: false;
    }

    public function getTransactionLevel(): int
    {
        return $this->transactions;
    }

    public function beginTransaction(): void
    {
        ++$this->transactions;
    }

    public function commit(): void
    {
        --$this->transactions;
    }

    public function rollBack(): void
    {
        --$this->transactions;
        if (isset($this->pendingOrder)) {
            unset($this->receipts[$this->pendingOrder]);
            $this->pendingOrder = null;
        }
    }

    public ?int $pendingOrder = null;

    public function insert(string $table, array $record): void
    {
        $id = $record['order_id'];
        $this->pendingOrder = null;
        if (isset($this->receipts[$id])) {
            throw new DuplicateException();
        }
        $this->receipts[$id] = $record;
        $this->pendingOrder = $id;
    }

    public function delete(string $table, array $where): void
    {
        check($table === 'kramkit_import_supplier_route', 'Unexpected route delete.');
        $this->routes = [];
    }

    public function insertMultiple(string $table, array $records): void
    {
        check($table === 'kramkit_import_supplier_route', 'Unexpected route write.');
        array_push($this->routes, ...$records);
    }
};
$resources = new ResourceConnection($db);
$profiles->data = [[
    'id' => 5, 'revision' => 2, 'mode' => 'supplier', 'store_id' => 0, 'website_id' => 1, 'policy_id' => 11,
    'supplier' => 'north', 'export_id' => 17, 'next_run' => null, 'schedule' => 0
]];
$db->run = ['id' => 15, 'status' => 'stale', 'heartbeat' => null, 'created_at' => gmdate('Y-m-d H:i:s')];
$health = new HealthProbe($profiles, $resources);
check($health->inspect((object)['storeId' => 0])[0]->status === 'warning', 'A stale import did not produce a health finding.');
check($health->inspect((object)['storeId' => 2]) === [], 'A health finding leaked into another store.');
$db->run['status'] = 'failed';
check($health->inspect((object)['storeId' => 0])[0]->status === 'critical', 'A failed import did not produce a health finding.');
$db->run = [];
$profiles->data[0]['schedule'] = 15;
$profiles->data[0]['next_run'] = gmdate('Y-m-d H:i:s', time() - 601);
check($health->inspect((object)['storeId' => 0])[0]->status === 'warning', 'An overdue scheduled import was not flagged.');

$now = time();
$db->snapshots = [['supplier_code' => 'north', 'version' => '1', 'content_hash' => str_repeat('0', 64),
    'received_at' => gmdate('Y-m-d H:i:s', $now)]];
$hub = new Hub();
$hub->policy = ['revision' => 2, 'website_id' => 1, 'suppliers' => [[
    'code' => 'north', 'enabled' => true, 'version_clock' => 'sequence', 'max_age_minutes' => 15, 'outage_until' => '',
]]];
$ledger = new RouteLedger($resources, $logger);
$proposal = [
    'state' => ['policy_id' => 11, 'revision' => 2, 'incoming' => ['received' => $now]],
    'decisions' => [
        ['sku' => 'demo', 'selected_supplier' => 'north', 'qty' => '2',
            'pools' => [['supplier' => 'north', 'selected' => true]]],
        ['sku' => 'other', 'selected_supplier' => 'north', 'qty' => '4',
            'pools' => [['supplier' => 'north', 'selected' => true], ['supplier' => 'south', 'selected' => true]]],
    ],
];
$db->beginTransaction();
$ledger->afterCommit($hub, null, $proposal);
$db->commit();
check(
    count($db->routes) === 1 && $ledger->route(1, ['demo'], $now) === ['policy_id' => 11, 'supplier' => 'north'],
    'The committed single-supplier decision did not produce a route.'
);
check(
    $ledger->route(1, ['demo', 'other'], $now) === null && $ledger->route(2, ['demo'], $now) === null,
    'An ambiguous or foreign route was accepted.'
);
check($ledger->route(1, ['demo'], $now + 900) === null, 'An expired route was accepted.');
$db->snapshots[0]['version'] = '2';
check($ledger->route(1, ['demo'], $now) === null, 'A route survived a newer unrecorded snapshot.');
$db->snapshots[0]['version'] = '1';
$db->revision = 3;
check($ledger->route(1, ['demo'], $now) === null, 'A route survived a new policy revision.');
$db->revision = 2;

$export = new class ($db) {
    public array $stores = [1];
    public function __construct(private readonly object $db)
    {
    }
    public function db(): object
    {
        return $this->db;
    }
    public function head(int $profile, bool $lock): array
    {
        return ['enabled' => true, 'revision' => 5];
    }
    public function profile(int $profile, int $revision): array
    {
        return ['store_ids' => $this->stores, 'entity' => 'order'];
    }
};
$queue = new class () {
    public array $jobs = [];
    public function enqueue(int $profile, string $actor, array $orders, int $revision): void
    {
        $this->jobs[] = [$profile, $actor, $orders, $revision];
    }
};
$container->services['KramKit\OrderExport\Model\Storage'] = $export;
$container->services['KramKit\OrderExport\Model\Queue'] = $queue;
$sale = new class () {
    public int $id = 27;
    public array $items = ['demo'];
    public function getEntityId(): int
    {
        return $this->id;
    }
    public function getStoreId(): int
    {
        return 1;
    }
    public function getCreatedAt(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
    public function getState(): string
    {
        return 'new';
    }
    public function getAllVisibleItems(): array
    {
        return array_map(
            static fn (string $sku): object => new class ($sku) {
                public function __construct(private readonly string $sku)
                {
                }
                public function getSku(): string
                {
            return $this->sku;
                }
                public function getProductType(): string
                {
            return 'simple';
                }
            },
            $this->items
        );
    }
};
require_once __DIR__ . '/../../Model/Fulfillment/Config.php';
$permissions = new class extends \KramKit\ProductImport\Model\Fulfillment\Config {
    public bool $enabled = false;
    public function __construct()
    {
    }

    public function isEnabled(int $websiteId): bool
    {
        return $this->enabled;
    }
};
$orders = new OrderRoute($companions, $profiles, $ledger, $resources, $stores, $permissions);
$event = new Observer(['order' => $sale]);
$export->stores = [2];
$orders->execute($event);
check($queue->jobs === [] && $db->receipts === [], 'An out-of-scope order export was queued or burned its receipt.');
$export->stores = [1];
$permissions->enabled = true;
$orders->execute($event);
check($queue->jobs === [] && $db->receipts === [], 'Legacy export was active during supplier allocation.');
$permissions->enabled = false;
$orders->execute($event);
$orders->execute($event);
check($queue->jobs === [[17, 'supplier/import', [27], 5]], 'A committed order was missed or enqueued twice.');
$sale->id = 28;
$sale->items = ['demo', 'other'];
$orders->execute($event);
$sale->id = 29;
$sale->items = ['demo'];
$profiles->data[0]['export_id'] = 0;
$orders->execute($event);
check(count($queue->jobs) === 1 && count($db->receipts) === 1, 'An ineligible or opted-out sale was queued.');
