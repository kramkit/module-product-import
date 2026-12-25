<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Governance;

use InvalidArgumentException;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Mutex;
use Magento\Framework\App\ResourceConnection;

class Approval
{
    public function __construct(
        private readonly Access $access,
        private readonly ResourceConnection $resource,
        private readonly History $history,
        private readonly Mutex $mutex
    ) {
    }

    public function required(array $run): bool
    {
        return $this->access->critical((int)$run['profile_id']);
    }

    public function reviewer(array $run): ?string
    {
        $db = $this->resource->getConnection();
        return $db->fetchOne($db->select()->from($this->table(), 'reviewer')
            ->where('preview_id = ?', (int)$run['id'])->where('witness = ?', $this->witness($run))) ?: null;
    }

    public function approve(int $id): void
    {
        $this->mutex->exclusive(function () use ($id): void {
            $run = $this->history->summary($id);
            $actor = $this->access->actor();
            if (!$this->required($run) || !preg_match('/^admin:[1-9][0-9]*$/D', $actor)
                || $run['status'] !== 'ready' || (int)$run['errors']
                || !in_array($run['kind'], ['preview','repair','undo'], true)
                || strtotime($run['created_at'] . ' UTC') + 1800 <= time() || $this->reviewer($run)
            ) {
                throw new InvalidArgumentException('Choose a fresh critical preview awaiting its first approval.');
            }
            $this->resource->getConnection()->insert($this->table(), [
                'preview_id' => $id, 'reviewer' => $actor, 'witness' => $this->witness($run),
                'approved_at' => gmdate('Y-m-d H:i:s')
            ]);
        });
    }

    public function authorize(int $profile, ?array $preview, string $actor): void
    {
        if (!$this->access->critical($profile)) {
            return;
        }
        $first = $preview ? $this->reviewer($preview) : null;
        if (!$first || $first === $actor || $actor !== $this->access->actor() || !preg_match('/^admin:[1-9][0-9]*$/D', $actor)) {
            throw new InvalidArgumentException('A critical import needs a reviewed preview and a different administrator to apply it.');
        }
    }

    public function verify(array $run, ?array $preview): void
    {
        if ($this->required($run) && (!$preview || !($first = $this->reviewer($preview))
            || $first === $run['actor'] || !preg_match('/^admin:[1-9][0-9]*$/D', $run['actor']))) {
            throw new InvalidArgumentException('Two administrative approvals are required. Start with a new preview.');
        }
    }

    private function witness(array $run): string
    {
        return hash('sha256', json_encode(array_map(static fn ($key) => (string)($run[$key] ?? ''),
            ['id','profile_id','revision','kind','created_at','file_hash','plan_hash','context']), JSON_THROW_ON_ERROR));
    }

    private function table(): string
    {
        return $this->resource->getTableName('kramkit_import_approval');
    }
}
