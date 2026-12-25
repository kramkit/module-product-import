<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Automation\Retryable;
use KramKit\ProductImport\Model\Transport\TemporaryFailure;
use KramKit\ProductImport\Model\Workflow\Guard;
use KramKit\ProductImport\Model\Workflow\Interrupted;
use Magento\AdminNotification\Model\Inbox as Notices;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\MessageQueue\PublisherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class Runner implements \KramKit\ProductImport\Api\TriggerInterface
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly Inbox $inbox,
        private readonly Planner $planner,
        private readonly History $history,
        private readonly Mutex $mutex,
        private readonly ResourceConnection $resource,
        private readonly LoggerInterface $logger,
        private readonly Guard $guard,
        private readonly Notices $notices,
        private readonly ManagerInterface $events,
        private readonly Workflow\Snapshots $snapshots,
        private readonly Workflow\Partitions $partitions,
        private readonly Governance\Journal $journal,
        private readonly Governance\Approval $approval,
        private readonly Governance\Storefront $storefront,
        private readonly PublisherInterface $publisher
    ) {
    }

    public function preview(int $profileId, string $actor, bool $queue = false, ?int $revision = null): array
    {
        return $this->submit($profileId, 'preview', $actor, $queue, null, $revision === null ? [] : ['exchange_revision' => $revision]);
    }

    public function apply(int $profileId, int $previewId, string $actor, bool $queue = false, ?int $revision = null): array
    {
        return $this->submit($profileId, 'apply', $actor, $queue, $previewId, $revision === null ? [] : ['exchange_revision' => $revision]);
    }

    public function undo(int $runId, array $rows, string $actor, bool $queue = false): array
    {
        $run = $this->history->summary($runId);
        if (count($rows) > 5000 || array_filter($rows, static fn ($n) => !is_scalar($n) || !preg_match('/^[1-9]\d{0,6}$/D', (string)$n))) {
            throw new InvalidArgumentException('Select up to 5,000 report positions or omit the selection for all applied rows.');
        }
        return $this->submit(
            (int)$run['profile_id'],
            'undo',
            $actor,
            $queue,
            $runId,
            ['source' => $runId,'rows' => array_values(array_unique(array_map('intval', $rows)))]
        );
    }

    public function repair(int $sourceRunId, string $actor, array $corrections = []): array
    {
        $source = $this->history->summary($sourceRunId);
        if ($source['status'] !== 'completed' || !(int)$source['quarantined']) {
            throw new InvalidArgumentException('Select a completed import with quarantined rows.');
        }
        $context = ['repair' => $sourceRunId];
        if ($corrections) {
            $profile = $this->profiles->get((int)$source['profile_id']);
            $context['patches'] = Workflow\Corrections::build($this->history, $source, $profile, $corrections);
            $context['base_hash'] = $source['file_hash'];
        }
        return $this->submit((int)$source['profile_id'], 'repair', $actor, false, $sourceRunId, $context);
    }

    public function scheduled(int $profileId, bool $queue = false): ?array
    {
        return $this->submit($profileId, 'cron', 'cron', $queue);
    }

    public function trigger(int $profileId, string $eventId): int
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,119}$/D', $eventId)) {
            throw new InvalidArgumentException('Provide a unique delivery identifier.');
        }
        return $this->journal->exchange('trigger', fn () => (int)$this->submit(
            $profileId, 'trigger', $this->journal->integration(), true, null, ['event' => $eventId]
        )['id']);
    }

    /** Submit an internal workflow step using its exact reviewed profile revision and durable receipt. */
    public function automate(int $profileId, int $revision, int $joinRevision, string $event, ?array $source): int
    {
        if (!preg_match('/^automation:\d+:\d+:\d+:\d+$/D', $event)) {
            throw new InvalidArgumentException('Invalid workflow delivery identifier.');
        }
        return (int)$this->submit($profileId, 'automation', 'automation', true, null, [
            'event' => $event,
            'automation_revision' => $revision,
            'automation_join_revision' => $joinRevision,
            'automation_source' => $source,
        ])['id'];
    }

    private function submit(int $profileId, string $kind, string $actor, bool $queue, ?int $parent = null, array $context = []): ?array
    {
        $id = $this->mutex->exclusive(function () use ($profileId, $kind, $actor, $parent, $context) {
            $profile = $this->profiles->get($profileId);
            if (isset($context['exchange_revision']) && $profile['revision'] !== $context['exchange_revision']) {
                throw new InvalidArgumentException('The exchange profile changed. Reload the current revision.');
            }
            if ($profile['shadow'] && in_array($kind, ['apply','undo'], true)) {
                throw new InvalidArgumentException('A shadow profile cannot write catalog or supplier data.');
            }
            if ($kind === 'automation') {
                $prior = $this->eventRun($profileId, $context['event']);
                if ($prior) {
                    return -$prior;
                }
                if ($profile['revision'] !== $context['automation_revision']) {
                    throw new InvalidArgumentException('Review the changed profile and save the workflow again.');
                }
                if ($this->history->active($profileId)) {
                    throw new Retryable('Another import is active for this profile.');
                }
            }
            if ($kind === 'trigger') {
                if (!$profile['trigger_enabled']) {
                    throw new InvalidArgumentException('Incoming triggers are disabled on this profile.');
                }
                $prior = $this->eventRun($profileId, $context['event']);
                if ($prior) {
                    return -(int)$prior;
                }
                if (!$profile['schedule']) {
                    $kind = 'preview';
                }
            }
            if (
                $kind === 'chain' && (!$profile['schedule'] || $profile['website_id'] !== $context['website']
                || in_array($profileId, $context['chain'], true) || count($context['chain']) >= 12)
            ) {
                throw new InvalidArgumentException('Review the chained profile, website, schedule and dependencies.');
            }
            if ($kind === 'cron' && ($this->history->active($profileId) || !$this->profiles->advance($profile))) {
                return null;
            }
            if ($kind === 'apply') {
                $preview = $this->history->summary($parent);
                if (
                    (int)$preview['profile_id'] !== $profileId || !in_array($preview['kind'], ['preview','undo','repair'], true)
                    || $preview['status'] !== 'ready' || (int)$preview['errors']
                ) {
                    throw new InvalidArgumentException('Select a clean, unused preview for this profile.');
                }
                if ($preview['kind'] === 'repair') {
                    $context = $this->context($preview);
                }
                if ($preview['kind'] === 'undo') {
                    $kind = 'restore';
                    $context = $this->context($preview);
                }
            }
            if (!$profile['shadow'] && !in_array($kind, ['preview','undo','repair'], true)) {
                $this->approval->authorize($profileId, $preview ?? null, $actor);
            }
            return $this->transaction(function () use ($profile, $kind, $actor, $parent, $context) {
                if (in_array($kind, ['apply','restore'], true)) {
                    $this->history->set($parent, ['status' => 'used','message' => 'This approval has been submitted.']);
                }
                $run = $this->history->start($profile, $kind, $actor, $parent, $context);
                if (isset($context['event'])) {
                    $this->resource->getConnection()->insert(
                        $this->resource->getTableName('kramkit_import_event'),
                        ['profile_id' => $profile['id'], 'event_key' => $context['event'], 'run_id' => $run]
                    );
                }
                return $run;
            });
        });
        if ($id < 0) {
            return ['id' => -$id];
        }
        if (!$id) {
            return null;
        }
        if ($queue) {
            $this->notify($id);
            return $this->history->get($id);
        }
        return $this->work($id);
    }

    private function eventRun(int $profileId, string $event): int
    {
        $db = $this->resource->getConnection();
        return (int)$db->fetchOne($db->select()->from($this->resource->getTableName('kramkit_import_event'), 'run_id')
            ->where('profile_id = ?', $profileId)->where('event_key = ?', $event));
    }

    public function control(int $id, string $command): array
    {
        $result = $this->history->control($id, $command);
        if ($command === 'resume') {
            $this->notify($id);
        }
        return $result;
    }

    private function notify(int $id, int $part = 0): void
    {
        try {
            $this->publisher->publish('kramkit.import.run', $part ? $id . '.' . $part : (string)$id);
        } catch (Throwable $error) {
            $this->logger->warning('Import {run} awaits the scheduled worker. Broker returned {type}.', [
                'run' => $id, 'type' => $error::class
            ]);
        }
    }

    public function work(int $id): array
    {
        $profileId = (int)$this->history->summary($id)['profile_id'];
        return $this->mutex->exclusive(function () use ($id, $profileId) {
            $run = $this->history->summary($id);
            if (!in_array($run['status'], ['running','queued'], true)) {
                return $this->history->get($id);
            }
            $profile = $this->profiles->get($profileId);
            $operation = function () use ($id, $profile, $run) {
                if ($run['status'] === 'queued' && !$this->history->claim($id)) {
                    return $this->history->get($id);
                }
                try {
                    $result = $this->execute($run, $profile);
                } catch (Interrupted $e) {
                    $paused = in_array($e->getMessage(), ['pause','latency'], true);
                    return $this->history->finish(
                        $id,
                        $paused ? 'paused' : 'cancelled',
                        $e->getMessage() === 'latency' ? 'Storefront response time exceeded its budget. Review traffic before resuming.'
                            : ($paused ? 'Paused at a checkpoint.' : 'Cancelled. Check previously applied rows.')
                    );
                } catch (Throwable $e) {
                    $this->log($id, $e);
                    $this->history->set($id, ['errors' => 1]);
                    $written = (int)$this->history->summary($id)['applied'];
                    $status = $written ? 'partial' : ($e instanceof InvalidArgumentException ? 'blocked' : 'failed');
                    $result = $this->history->finish($id, $status, $e instanceof InvalidArgumentException
                        ? $e->getMessage() : 'Import interrupted. Review the applied rows and Magento logs.');
                }
                $this->report($result, $profile);
                return $result;
            };
            return match ($profile['mode']) {
                'supplier'=>$this->mutex->exclusive($operation, 'policy_' . $profile['policy_id']),
                'catalog'=>$this->mutex->exclusive($operation, 'catalog'),
                default=>$operation(),
            };
        }, 'profile_' . $profileId);
    }

    private function execute(array $run, array $profile): array
    {
        $id = (int)$run['id'];
        $kind = $run['kind'];
        $context = $this->context($run);
        $automatic = in_array($kind, ['cron','trigger','chain','automation'], true);
        $profile['unattended'] = $automatic;
        $profile['_run'] = $id;
        // Each approval creates a separate run that reconstructs and verifies its own write payload.
        $profile['_report_only'] = $profile['shadow'] || in_array($kind, ['preview','undo','repair'], true);
        $undo = in_array($kind, ['undo','restore'], true);
        $approval = in_array($kind, ['apply','restore'], true) ? $this->history->summary((int)$run['preview_id']) : null;
        if (!$profile['_report_only']) {
            $this->approval->verify($run, $approval);
        }
        if ((int)$run['revision'] !== $profile['revision']) {
            return $this->history->finish($id, 'stale', 'Profile revision changed. Start a new preview.');
        }
        if ($kind === 'automation') {
            $profile['_automation_source'] = $context['automation_source'];
            if ($profile['join']) {
                $joinProfile = $this->profiles->get($profile['join']['profile_id']);
                if ($joinProfile['revision'] !== $context['automation_join_revision']) {
                    return $this->history->finish($id, 'stale', 'Secondary profile changed. Review and save the workflow.');
                }
                $profile['_automation_join_revision'] = $context['automation_join_revision'];
            }
        }
        $this->checkpoint($id);
        if (($context['phase'] ?? '') === 'write') {
            if (!$undo && !$this->snapshots->verifyResume($id, $run['file_hash'], $profile, $context)) {
                return $this->history->finish($id, $run['applied'] ? 'partial' : 'stale', 'The source file changed before continuation.');
            }
            return $this->write($id, $profile);
        }
        if (
            $approval && ((int)$approval['revision'] !== $profile['revision']
            || min(strtotime($approval['created_at'] . ' UTC'), strtotime($approval['finished_at'] . ' UTC')) + 1800 <= time())
        ) {
            return $this->history->finish($id, 'stale', 'The profile changed or the preview expired. Run a new preview.');
        }
        $this->history->reset($id);
        $path = null;
        $hash = '';
        if (!$undo) {
            if (!isset($context['patches']) && !isset($profile['_automation_source'])
                && ($automatic || in_array($kind, ['preview','repair'], true))
            ) {
                try {
                    $this->inbox->refresh($profile);
                } catch (TemporaryFailure $error) {
                    if ($kind !== 'automation') {
                        throw $error;
                    }
                    return $this->history->finish($id, 'retryable', 'The supplier connection is temporarily unavailable.');
                }
            }
            $files = $this->snapshots->freeze($id, $profile);
            $path = $files['main']['path'];
            $hash = $files['hash'];
            if (isset($files['join'])) {
                $context['join_revision'] = $files['join']['source']['revision'];
            }
            $this->history->set($id, ['file_hash' => $hash, 'context' => $context]);
            if (isset($context['base_hash']) && !hash_equals($context['base_hash'], $hash)) {
                return $this->history->finish($id, 'stale', 'The inbox changed since the rejected delivery. Review a fresh import.');
            }
            if ($approval && !hash_equals($approval['file_hash'], $hash)) {
                return $this->history->finish($id, 'stale', 'The supplier file changed after preview.');
            }
            if ($automatic && !$profile['shadow'] && $this->profiles->consumed($profile['id'], $hash)) {
                return $this->skip($run, $context, $this->profiles->baseline($profile['id']), 'Already processed. Check the previous run.');
            }
        } else {
            $profile['version_column'] = '';
            $profile['min_rows'] = 1;
        }
        $stage = $this->planner->inspect($id, $profile, $path, $context + ['join' => $files['join'] ?? null], fn () => $this->checkpoint($id));
        $this->checkpoint($id);
        $baseline = $undo ? [] : $this->profiles->baseline($profile['id']);
        $stage->stats['mtime'] = $path ? filemtime($path) : 0;
        if ($path) {
            $this->snapshots->verify($files, true);
        }
        $guardBaseline = $baseline;
        if (isset($context['patches']) && $stage->stats['version'] === ($baseline['version'] ?? null)) {
            // Only a frozen correction to this exact delivery may retain the original operation version.
            $guardBaseline['digest'] = $stage->stats['digest'];
        }
        $block = $stage->block ?: $this->guard->inspect($stage->summary, $stage->stats, $profile, $guardBaseline, $automatic, $undo);
        if ($block === '' && isset($context['repair'])) {
            $this->checkRepair((int)$context['repair'], $id, $profile, $baseline, $stage->summary);
        }
        if ($block !== '') {
            return $this->history->finish($id, 'blocked', $block);
        }
        if ($profile['shadow']) {
            return $this->history->finish($id, 'compared', 'Compared with current Magento values. Shadow mode made no changes.');
        }
        if ($automatic && ($baseline['digest'] ?? '') === $stage->stats['digest']) {
            return $this->skip($run, $context, $baseline, 'Same records as the latest accepted snapshot.');
        }
        if ($profile['_report_only']) {
            return $this->history->finish($id, 'ready', 'Review the proposed changes. No catalog values were written.');
        }
        if ($approval && !hash_equals($approval['plan_hash'], $stage->summary['plan_hash'])) {
            return $this->history->finish($id, 'stale', 'Catalog or sourcing values changed after preview.');
        }
        $group = $profile['mode'] === 'supplier';
        $this->transaction(function () use ($profile, $hash, $stage, $id, $context, $undo, $group) {
            if (!$undo) {
                $this->profiles->accept($profile['id'], $id, $hash, $stage->stats);
            }
            if ($group) {
                $applied = $this->planner->applyGroup($stage);
                $this->history->progress($id, $applied, $stage->summary['total'], count($applied));
            }
            if ($profile['workers'] > 1) {
                $this->partitions->prepare($id, $stage->summary['total'], $profile['workers']);
            }
            $this->history->set($id, ['context' => ['phase' => 'write'] + $context]);
        });
        return $this->write($id, $profile);
    }

    private function skip(array $run, array $context, array $baseline, string $message): array
    {
        $id = (int)$run['id'];
        if ($run['kind'] === 'automation') {
            $context['baseline_run'] = (int)($baseline['run_id'] ?? 0);
            $this->history->set($id, ['context' => $context]);
        }
        return $this->history->finish($id, 'skipped', $message);
    }

    private function checkRepair(int $source, int $id, array $profile, array $baseline, array $summary): void
    {
        $old = $this->history->summary($source);
        if (
            (int)($baseline['run_id'] ?? 0) !== $source || (int)$old['revision'] !== $profile['revision']
            || (int)$old['total'] !== $summary['total'] || $summary['quarantined'] >= (int)$old['quarantined']
        ) {
            throw new InvalidArgumentException('Correct the latest delivery in place with the same layout and fewer rejected records.');
        }
        for ($cursor = 0; $cursor < $summary['total']; $cursor += 250) {
            $before = $this->history->slice($source, $cursor, 250);
            foreach ($this->history->slice($id, $cursor, 250) as $key => $row) {
                $original = $before[$key];
                if (
                    $original['sku'] !== $row['sku'] || ($original['action'] !== 'quarantine'
                    && ($row['action'] !== 'unchanged' || $row['source_code'] !== $original['source_code']))
                ) {
                    throw new InvalidArgumentException('The corrected file changes other records. Use a full preview instead.');
                }
            }
        }
    }

    private function write(int $id, array $profile): array
    {
        $run = $this->history->summary($id);
        if ($profile['workers'] > 1) {
            for ($i = 1; $i < $profile['workers']; ++$i) {
                $this->notify($id, $i);
            }
            for ($i = 0; $i < $profile['workers']; ++$i) {
                $this->partitions->drain($id, $i);
            }
            $run = $this->history->summary($id);
            if ((int)$run['cursor'] !== (int)$run['total']) {
                throw new InvalidArgumentException('Incomplete write partitions.');
            }
        }
        $cursor = (int)$run['cursor'];
        $applied = (int)$run['applied'];
        $bulk = in_array($profile['mode'], ['prices','stock'], true);
        $limit = $bulk ? $profile['batch_size'] : 1;
        $attempts = 0;
        while ($cursor < (int)$run['total']) {
            $started = microtime(true);
            $this->checkpoint($id);
            $rows = $bulk ? $this->history->workPage($id, $cursor, $limit)
                : $this->history->slice($id, $cursor, $limit, true);
            if (!$rows) {
                throw new InvalidArgumentException('Incomplete staged report. Stop and review the catalog.');
            }
            $start = $cursor;
            try {
                $applied = $this->transaction(function () use ($rows, $id, &$cursor, $applied, $profile) {
                    if ($profile['mode'] === 'catalog') {
                        [$cursor, $positions] = $this->planner->writeCatalog($id, $cursor, $profile);
                    } else {
                        $cursor = end($rows)['row'];
                        $positions = $this->planner->write($rows, $profile);
                    }
                    $next = $applied + count($positions);
                    $this->history->progress($id, $positions, $cursor, $next);
                    return $next;
                });
                $attempts = 0;
                if (in_array($profile['mode'], ['prices','stock'], true)) {
                    $limit = Workflow\Partitions::adapt($profile, $limit, microtime(true) - $started);
                }
            } catch (Throwable $e) {
                if (
                    in_array($profile['mode'], ['prices','stock'], true)
                    && ($e instanceof \Magento\Framework\DB\Adapter\DeadlockException
                    || $e instanceof \Magento\Framework\DB\Adapter\LockWaitException)
                    && ++$attempts <= 3 && (int)$this->history->summary($id)['cursor'] === $start
                ) {
                    $cursor = $start;
                    usleep(random_int(30000, 100000) * $attempts);
                    continue;
                }
                $cursor = max($start + 1, $cursor);
                $this->log($id, $e);
                $reason = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Magento could not save this batch.';
                $failed = $bulk ? $this->history->slice($id, $start, 1)[0] : $rows[0];
                $this->history->error($id, $failed, $reason);
                return $this->history->finish(
                    $id,
                    $applied ? 'partial' : 'failed',
                    sprintf('Stopped in rows %d to %d. %s', $rows[0]['row'], $cursor, $reason)
                );
            }
        }
        return $this->history->finish($id, 'completed', $applied ? 'Import completed.' : 'All catalog values were already current.');
    }

    private function context(array $run): array
    {
        return json_decode($run['context'] ?: '{}', true, 32, JSON_THROW_ON_ERROR);
    }

    private function checkpoint(int $id): void
    {
        $command = $this->history->summary($id)['command'];
        if ($command) {
            throw new Interrupted($command);
        }
        $this->storefront->checkpoint();
    }

    private function transaction(callable $callback): mixed
    {
        $db = $this->resource->getConnection();
        $level = $db->getTransactionLevel();
        $db->beginTransaction();
        try {
            $result = $callback();
            $db->commit();
            return $result;
        } catch (Throwable $e) {
            while ($db->getTransactionLevel() > $level) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private function report(array $result, array $profile): void
    {
        try {
            if (
                in_array($result['status'], ['partial','failed','stale'], true)
                || (in_array($result['kind'], ['trigger','cron','chain','automation'], true)
                    && ($result['status'] === 'blocked' || $result['quarantined']))
            ) {
                $this->notices->addCritical(
                    (string)__('Product import #%1 needs attention', $result['id']),
                    (string)__('Review the run history and applied records for profile #%1.', $profile['id'])
                );
            }
            if (
                $result['status'] === 'completed' && $profile['after_profile_id']
                && !in_array($result['kind'], ['restore','automation'], true)
                && !$result['quarantined']
            ) {
                $chain = $this->context($result)['chain'] ?? [];
                $chain[] = $profile['id'];
                try {
                    $this->submit(
                        $profile['after_profile_id'],
                        'chain',
                        'chain',
                        true,
                        (int)$result['id'],
                        ['chain' => $chain, 'website' => $profile['website_id']]
                    );
                } catch (Throwable $error) {
                    $this->log((int)$result['id'], $error);
                    $this->notices->addCritical(
                        (string)__('Import chain stopped'),
                        (string)__('Review the next profile after run #%1.', $result['id'])
                    );
                }
            }
            $this->events->dispatch('kramkit_import_finished', ['run' => $result,'profile' => $profile]);
        } catch (Throwable $e) {
            $this->log((int)$result['id'], $e);
        }
    }

    private function log(int $id, Throwable $error): void
    {
        $this->logger->error('Product import run {run} stopped in {class} at {file}:{line}.', [
            'run' => $id, 'class' => $error::class, 'file' => basename($error->getFile()), 'line' => $error->getLine(),
        ]);
    }
}
