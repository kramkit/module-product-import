<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Governance;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;

class Journal
{
    public function __construct(
        private readonly Access $access,
        private readonly ResourceConnection $resource,
        private readonly RequestInterface $request
    ) {
    }

    public function integration(): string
    {
        $actor = $this->access->actor();
        return $actor === 'system' ? 'integration' : $actor;
    }

    public function exchange(string $operation, callable $work): mixed
    {
        $actor = $this->access->actor();
        if ($actor === 'system') {
            return $work();
        }
        $targets = [];
        foreach (['websiteId','profileId','runId','previewId','catalogId','revision'] as $field) {
            $value = $this->request->getParam($field);
            if (is_scalar($value) && preg_match('/^[0-9]{1,18}$/D', (string)$value)) {
                $targets[$field] = (int)$value;
            }
        }
        $id = $this->begin($actor, 'API', 'exchange/' . $operation, $targets);
        $outcome = 'error';
        try {
            $result = $work();
            $outcome = 'returned';
            return $result;
        } finally {
            $this->finish($id, $outcome);
        }
    }

    public function begin(string $actor, string $method, string $action, array $targets): int
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_import_audit');
        $db->insert($table, [
            'actor' => $actor, 'action' => substr($action, 0, 100), 'method' => $method,
            'targets' => json_encode($targets, JSON_THROW_ON_ERROR),
            'occurred_at' => gmdate('Y-m-d H:i:s'), 'outcome' => 'started'
        ]);
        return (int)$db->lastInsertId($table);
    }

    public function finish(int $id, string $outcome): void
    {
        $this->resource->getConnection()->update($this->resource->getTableName('kramkit_import_audit'),
            ['outcome' => $outcome], ['id = ?' => $id]);
    }
}
