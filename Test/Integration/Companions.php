<?php

declare(strict_types=1);

namespace Magento\Framework {
    interface ObjectManagerInterface
    {
        public function get(string $class): object;
    }

    interface AuthorizationInterface
    {
        public function isAllowed(string $resource): bool;
    }
}

namespace Magento\Framework\App {
    class State
    {
        public function isAreaCodeEmulated(): bool
        {
            return false;
        }
    }

    class ResourceConnection
    {
        public function __construct(private readonly object $connection)
        {
        }

        public function getConnection(): object
        {
            return $this->connection;
        }

        public function getTableName(string $table): string
        {
            return $table;
        }
    }
}

namespace Magento\Framework\DB\Adapter {
    class DuplicateException extends \RuntimeException
    {
    }
}

namespace Magento\Framework\Event {
    interface ObserverInterface
    {
        public function execute(Observer $observer): void;
    }

    class Observer
    {
        public function __construct(private readonly array $data)
        {
        }

        public function getEvent(): self
        {
            return $this;
        }

        public function getData(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }
    }
}

namespace Magento\Framework\Exception {
    class AuthorizationException extends \RuntimeException
    {
    }
}

namespace Magento\Framework\Module {
    class Manager
    {
        public array $enabled = [];

        public function isEnabled(string $module): bool
        {
            return in_array($module, $this->enabled, true);
        }
    }
}

namespace Magento\Store\Model {
    interface StoreManagerInterface
    {
        public function getStore(int $id): object;

        public function getStores(): array;

        public function getWebsite(int $id): object;
    }
}

namespace Psr\Log {
    interface LoggerInterface
    {
        public function warning(string $message, array $context): void;

        public function info(string $message, array $context): void;
    }
}

namespace KramKit\ProductImport\Model {
    class Profiles
    {
        public array $data = [];

        public function all(): array
        {
            return $this->data;
        }
    }
}

namespace KramKit\ProductImport\Model\Supplier {
    class Hub
    {
        public array $policy = [];

        public function get(int $id): array
        {
            return $this->policy;
        }
    }
}

namespace KramKit\StoreHealth\Model {
    class Finding
    {
        public function __construct(
            string $key,
            string $group,
            public readonly string $status,
            string $title,
            string $evidence,
            string $action
        ) {
        }
    }
}

namespace KramKit\Webhooks\Model {
    class Settings
    {
        public static function read(array $endpoint): array
        {
            return json_decode($endpoint['policy'], true, 8, JSON_THROW_ON_ERROR) + ['website_id' => 0];
        }
    }
}

namespace KramKit\Webhooks\Model\Event {
    class Catalog
    {
        public function __construct(private readonly array $topics)
        {
        }

        public function validateCustomData(string $topic, array $data): void
        {
            $sample = $this->topics[$topic]['sample'] ?? [];
            foreach ($data as $key => $value) {
                if (!array_key_exists($key, $sample) || get_debug_type($value) !== get_debug_type($sample[$key])) {
                    throw new \InvalidArgumentException('The payload field is missing in the topic or has the wrong type.');
                }
            }
        }
    }
}

namespace {
    use KramKit\ProductImport\Model\Integration\BindingAccess;
    use KramKit\ProductImport\Model\Integration\Companions;
    use KramKit\ProductImport\Model\Integration\Completed;
    use KramKit\ProductImport\Model\Integration\HealthProbe;
    use KramKit\ProductImport\Model\Integration\ImportGuidance;
    use KramKit\ProductImport\Model\Integration\OrderRoute;
    use KramKit\ProductImport\Model\Integration\RouteLedger;
    use KramKit\ProductImport\Model\Profiles;
    use KramKit\ProductImport\Model\Supplier\Hub;
    use KramKit\Webhooks\Model\Event\Catalog;
    use Magento\Framework\App\ResourceConnection;
    use Magento\Framework\App\State;
    use Magento\Framework\AuthorizationInterface;
    use Magento\Framework\DB\Adapter\DuplicateException;
    use Magento\Framework\Event\Observer;
    use Magento\Framework\Exception\AuthorizationException;
    use Magento\Framework\Module\Manager;
    use Magento\Framework\ObjectManagerInterface;
    use Magento\Store\Model\StoreManagerInterface;
    use Psr\Log\LoggerInterface;

    foreach (glob(__DIR__ . '/../../Model/Integration/*.php') as $class) {
        require_once $class;
    }
    function __(string $message, mixed ...$values): string
    {
        foreach ($values as $at => $value) {
            $message = str_replace('%' . ($at + 1), (string)$value, $message);
        }
        return $message;
    }

    function check(bool $pass, string $message): void
    {
        if (!$pass) {
            throw new RuntimeException($message);
        }
    }

    $modulesEnabled = new Manager();
    $container = new class () implements ObjectManagerInterface {
        public array $services = [];

        public function get(string $class): object
        {
            return $this->services[$class] ?? throw new RuntimeException('Companion service unavailable.');
        }
    };
    $logger = new class () implements LoggerInterface {
        public array $warnings = [];
        public array $infos = [];

        public function warning(string $message, array $context): void
        {
            $this->warnings[] = $context;
        }

        public function info(string $message, array $context): void
        {
            $this->infos[] = $context;
        }
    };
    $stores = new class () implements StoreManagerInterface {
        public function getStore(int $id): object
        {
            return new class ($id) {
                public function __construct(private readonly int $id)
                {
                }
                public function getId(): int
                {
                    return $this->id;
                }
                public function isActive(): bool
                {
                    return $this->id !== 3;
                }
                public function getWebsiteId(): int
                {
                    return $this->id === 2 ? 2 : 1;
                }
            };
        }

        public function getStores(): array
        {
            return array_map($this->getStore(...), [1, 2, 3]);
        }

        public function getWebsite(int $id): object
        {
            return (object)['id' => $id];
        }
    };
    $companions = new Companions($modulesEnabled, $container, $logger);
    $completed = new Completed($companions, $stores, $logger);
    $profile = ['id' => 3, 'website_id' => 1, 'store_id' => 0, 'feed_id' => 8, 'webhook_id' => 9, 'seo_check' => 1];
    $run = ['id' => 4, 'status' => 'completed', 'kind' => 'apply', 'applied' => 2, 'errors' => 0, 'total' => 2,
        'message' => 'example password', 'rows' => [['sku' => 'private sku']]];
    $dispatch = static function (array $run, array $profile) use ($completed): void {
        $completed->execute(new Observer(['run' => $run, 'profile' => $profile]));
    };

    $dispatch($run, $profile);
    check(!$logger->warnings && !$logger->infos, 'A standalone import attempted to use a companion.');

    $modulesEnabled->enabled = ['KramKit_ProductFeed', 'KramKit_Webhooks', 'KramKit_SeoSuite', 'KramKit_OrderExport'];
    $feed = new class () {
        public int $store = 1;
        public array $tasks = [];

        public function get(int $id): array
        {
            return ['definition' => ['store_id' => $this->store], 'revision' => 7, 'queued' => null];
        }

        public function task(int $id, int $revision, string $mode): void
        {
            $this->tasks[] = [$id, $revision, $mode];
        }
    };
    $webhookStorage = new class () {
        public array $endpoint = ['enabled' => true, 'store_id' => 0, 'topics' => Completed::TOPIC, 'policy' => '{"website_id":1}'];

        public function atomic(callable $operation): void
        {
            $operation();
        }

        public function endpoint(int $id, bool $lock): array
        {
            check($lock && $id === 9, 'Webhook did not lock the selected endpoint.');
            return $this->endpoint;
        }
    };
    $webhookPublisher = new class () {
        public array $events = [];
        public bool $match = true;

        public function write(string $topic, int $store, array $data, int $endpoint): int
        {
            if (!$this->match) {
                return 0;
            }
            $this->events[] = [$topic, $store, $data, $endpoint];
            return 1;
        }
    };
    $audit = new class () {
        public array $storeIds = [];

        public function forStore(object $store): array
        {
            $this->storeIds[] = $store->getId();
            return ['count' => 25, 'affected' => 3];
        }
    };
    $container->services = [
        'KramKit\ProductFeed\Model\Profiles' => $feed,
        'KramKit\Webhooks\Model\Storage' => $webhookStorage,
        'KramKit\Webhooks\Model\Publisher' => $webhookPublisher,
        'KramKit\Webhooks\Model\Event\Catalog' => new Catalog([Completed::TOPIC => [
            'label' => 'Product Import result',
            'sample' => ['entity_id' => '42', 'profile_id' => '5', 'website_id' => '1', 'kind' => 'apply',
                'status' => 'completed', 'applied' => '2', 'total' => '2', 'errors' => '0'],
        ]]),
        'KramKit\SeoSuite\Model\Audit\Snapshot' => $audit,
    ];
    $dispatch($run, $profile);
    check($feed->tasks === [[8, 7, 'generate']] && $audit->storeIds === [1], 'A successful write missed its scoped feed or SEO task.');
    $event = $webhookPublisher->events[0];
    check($event[0] === Completed::TOPIC && $event[1] === 0 && $event[3] === 9, 'The ERP result was not targeted.');
    check($event[2] === [['entity_id' => '4', 'profile_id' => '3', 'website_id' => '1', 'kind' => 'apply',
        'status' => 'completed', 'total' => '2', 'applied' => '2', 'errors' => '0']], 'Webhook carried non-allowlisted run data.');
    $dispatch(array_replace($run, ['kind' => 'preview']), $profile);
    check(count($webhookPublisher->events) === 1 && count($feed->tasks) === 1, 'A preview ran companion actions.');
    $dispatch(array_replace($run, ['status' => 'partial']), $profile);
    check(count($webhookPublisher->events) === 2 && count($feed->tasks) === 1 && $audit->storeIds === [1], 'A partial result triggered an unsafe write follow-up.');
    $feed->store = 2;
    $webhookStorage->endpoint['policy'] = '{"website_id":2}';
    $dispatch($run, $profile);
    check(
        count($webhookPublisher->events) === 2 && count($feed->tasks) === 1 && $audit->storeIds === [1, 1],
        'A mismatched target leaked data or blocked another companion.'
    );
    $webhookStorage->endpoint['enabled'] = false;
    $dispatch($run, array_replace($profile, ['seo_check' => 0, 'feed_id' => 0]));
    check(count($webhookPublisher->events) === 2 && count($logger->warnings) === 3, 'A paused endpoint queued a result.');
    $webhookStorage->endpoint['enabled'] = true;
    $webhookStorage->endpoint['policy'] = '{}';
    $webhookPublisher->match = false;
    $dispatch($run, array_replace($profile, ['seo_check' => 0, 'feed_id' => 0]));
    check(count($webhookPublisher->events) === 2 && count($logger->warnings) === 4, 'A native rule rejection was not logged.');

    $acl = new class () implements AuthorizationInterface {
        public array $allow = ['KramKit_ProductImport::view'];
        public function isAllowed(string $resource): bool
        {
            return in_array($resource, $this->allow, true);
        }
    };
    $guidance = new ImportGuidance($acl);
    $items = $guidance->afterSearch(new stdClass(), [], 'Map my columns after an error. Secret file: encoded', 'KramKit_ProductImport');
    check(count($items) === 2 && !str_contains(json_encode($items), 'Secret file'), 'Local guidance leaked the input or missed common questions.');
    $acl->allow = [];
    check($guidance->afterSearch(new stdClass(), [], 'mapping', 'KramKit_ProductImport') === [], 'Guidance bypassed the import ACL.');
    $profiles = new Profiles();
    $binding = new BindingAccess(new State(), $acl);
    try {
        $binding->beforeSave($profiles, ['webhook_id' => '9'], true);
        throw new RuntimeException('An unauthorized user bound a webhook endpoint.');
    } catch (AuthorizationException) {
        $acl->allow[] = 'KramKit_Webhooks::manage';
        $binding->beforeSave($profiles, ['webhook_id' => '9'], true);
    }

    require __DIR__ . '/CompanionsRouting.php';
    echo "Companion integrations passed.\n";
}
