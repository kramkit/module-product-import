<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Automation;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Governance\Access;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Mutex;
use KramKit\ProductImport\Model\Runner;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Psr\Log\LoggerInterface;
use Throwable;

class Engine
{
    public function __construct(
        private readonly Storage $storage,
        private readonly Files $files,
        private readonly Mutex $mutex,
        private readonly Runner $runner,
        private readonly History $history,
        private readonly Notifications $notifications,
        private readonly Workflows $workflows,
        private readonly Access $access,
        private readonly LoggerInterface $logger
    ) {
    }

    public function enqueue(int $id, string $actor, int $now, bool $scheduled = false, int $revision = 0): int
    {
        $this->access->global();
        return $this->mutex->exclusive(function () use ($id, $actor, $now, $scheduled, $revision): int {
            $workflow = $this->storage->workflow($id);
            if ($scheduled && (!$workflow['enabled'] || !$workflow['next_run'] || $workflow['next_run'] > Storage::date($now))) {
                return 0;
            }
            if (!$scheduled && $revision !== (int)$workflow['revision']) {
                throw new InvalidArgumentException('The workflow changed. Reload it before starting another run.');
            }
            if ($this->storage->pending($id)) {
                if ($scheduled) {
                    return 0;
                }
                throw new InvalidArgumentException('This workflow already has an active run.');
            }
            return $this->storage->createRun($workflow, $actor, $now, $scheduled);
        }, Workflows::lock($id));
    }

    public function tick(int $id, int $workflowId, int $now): void
    {
        $this->mutex->exclusive(function () use ($id, $workflowId, $now): void {
            $run = $this->storage->run($id);
            if ((int)$run['workflow_id'] !== $workflowId || !$run['next_check'] || $run['next_check'] > Storage::date($now)) {
                return;
            }
            $workflow = $this->storage->workflow($workflowId);
            if ($run['status'] === 'notifying') {
                $this->notify($workflow, $run, $now);
                return;
            }
            if ((int)$run['revision'] !== (int)$workflow['revision']) {
                $this->finish($workflow, $run, 'failed', 'The workflow changed during this run.', $now, false);
                return;
            }
            try {
                $this->execute($workflow, $run, $now);
            } catch (InvalidArgumentException $error) {
                $this->finish($workflow, $run, 'failed', $error->getMessage(), $now);
            }
        }, Workflows::lock($workflowId));
    }

    public function stop(int $workflowId, int $runId, int $now): void
    {
        $this->access->global();
        $this->mutex->exclusive(function () use ($workflowId, $runId, $now): void {
            $run = $this->storage->run($runId);
            if ((int)$run['workflow_id'] !== $workflowId || $run['finished_at'] || $run['status'] === 'notifying') {
                throw new InvalidArgumentException('Choose an active workflow run.');
            }
            $workflow = $this->storage->workflow($workflowId);
            $step = $workflow['definition']['steps'][$run['state']['step']] ?? null;
            if (!$run['state']['import_id'] && $step) {
                $run['state']['import_id'] = $this->storage->receipt($step['profile_id'], $this->event($run));
                if ($run['state']['import_id']) {
                    $run['state']['links'][(string)$run['state']['import_id']] = $run['state']['step'] + 1;
                }
            }
            $import = $this->activeImport($run['state']);
            if ($import && in_array($import['status'], History::ACTIVE, true)) {
                $this->runner->control((int)$import['id'], 'cancel');
                $run['state']['stopping'] = true;
                $this->storage->advance($run, ['status' => 'running', 'next_check' => Storage::date($now)], null, true);
                return;
            }
            $this->finish($workflow, $run, 'cancelled', 'The workflow was stopped by an operator.', $now);
        }, Workflows::lock($workflowId));
    }

    public function resume(int $workflowId, int $runId, string $actor, int $now): int
    {
        $this->access->global();
        return $this->mutex->exclusive(function () use ($workflowId, $runId, $actor, $now): int {
            $run = $this->storage->run($runId);
            $workflow = $this->storage->workflow($workflowId);
            if ((int)$run['workflow_id'] !== $workflowId || (int)$run['revision'] !== (int)$workflow['revision']
                || $run['status'] !== 'waiting_file' || $this->storage->pending($workflowId)
                || (int)$this->storage->recent($workflowId)[0]['id'] !== $runId
            ) {
                throw new InvalidArgumentException('Only the latest waiting run of the current workflow revision can resume.');
            }
            $state = array_replace($run['state'], Storage::step(), ['message' => '', 'deliveries' => [], 'checked' => false]);
            unset($state['outcome']);
            return $this->storage->createRun($workflow, $actor, $now, false, $state);
        }, Workflows::lock($workflowId));
    }

    private function execute(array $workflow, array $run, int $now): void
    {
        $state = &$run['state'];
        $index = $state['step'];
        $step = $workflow['definition']['steps'][$index] ?? null;
        if ($step === null) {
            $this->finish($workflow, $run, 'completed', 'All workflow steps finished.', $now);
            return;
        }
        if (empty($state['checked'])) {
            foreach (array_slice($workflow['definition']['steps'], $index) as $remaining) {
                $this->workflows->verifyStep($remaining);
            }
            $state['checked'] = true;
        }
        if ($state['files'] === null) {
            $state['files'] = $step['source'] === 'profile' ? [null] : $this->files->select(
                (int)$workflow['id'], $index + 1, $step['mask'], $step['source'] === 'latest', $workflow['watermarks'][$index] ?? null
            );
            if (!$state['files']) {
                $state['files'] = null;
                $this->retry($workflow, $run, 'No new files match this step.', $now, $index ? 'waiting_file' : 'no_input');
                return;
            }
            $state['attempt'] = 0;
            $this->storage->advance($run, ['status' => 'running', 'next_check' => Storage::date($now)]);
        }
        $file = $state['files'][$state['cursor']];
        if (!$state['import_id']) {
            try {
                $state['import_id'] = $this->runner->automate(
                    $step['profile_id'],
                    $step['revision'],
                    $step['join_revision'],
                    $this->event($run),
                    $file
                );
            } catch (Retryable | DeadlockException | LockWaitException $error) {
                $this->retry($workflow, $run, 'The import is temporarily busy.', $now);
                return;
            } catch (InvalidArgumentException $error) {
                if ($error->getMessage() !== 'This import resource is busy. Try again shortly.') {
                    throw $error;
                }
                $this->retry($workflow, $run, 'The import is temporarily busy.', $now);
                return;
            }
            $state['links'][(string)$state['import_id']] = $index + 1;
            $state['message'] = '';
            $this->storage->advance($run, ['status' => 'running', 'next_check' => Storage::date($now + 30)]);
            return;
        }
        $import = $this->history->summary($state['import_id']);
        if (in_array($import['status'], History::ACTIVE, true)) {
            $state['message'] = $import['status'] === 'paused' ? 'Resume or cancel the paused import in its report.' : '';
            $this->storage->advance($run, ['status' => 'running', 'next_check' => Storage::date($now + 45)]);
            return;
        }
        if (!empty($state['stopping'])) {
            $this->finish($workflow, $run, 'cancelled', 'The workflow was stopped by an operator.', $now);
            return;
        }
        if ($import['status'] === 'retryable') {
            $state['import_id'] = 0;
            $state['key_attempt'] = ($state['key_attempt'] ?? 0) + 1;
            $this->retry($workflow, $run, 'The supplier connection is temporarily unavailable.', $now);
            return;
        }
        if (!in_array($import['status'], ['completed','skipped','compared'], true) || (int)$import['quarantined']) {
            $outcome = (int)$import['applied'] || $import['status'] === 'partial' ? 'partial' : 'failed';
            $this->finish($workflow, $run, $outcome, 'Review the import report before resuming the schedule.', $now);
            return;
        }
        if ($import['status'] === 'skipped' && !$this->cleanBaseline($import)) {
            $this->finish($workflow, $run, 'failed', 'The previous delivery needs review before the workflow can continue.', $now);
            return;
        }
        if ($file !== null && $step['archive'] && $import['status'] !== 'compared') {
            try {
                $this->files->archive($file, (int)$run['id'], $state['cursor'] + 1);
            } catch (Retryable $error) {
                $this->retry($workflow, $run, $error->getMessage(), $now, 'partial', 'archive_attempt');
                return;
            } catch (InvalidArgumentException $error) {
                $this->finish($workflow, $run, 'partial', $error->getMessage(), $now);
                return;
            }
        }
        $watermarks = $workflow['watermarks'];
        if ($file !== null) {
            $watermarks[$index] = ['mtime' => $file['mtime'], 'name' => $file['name']];
        }
        $state['import_id'] = 0;
        $state['attempt'] = 0;
        $state['archive_attempt'] = 0;
        $state['key_attempt'] = 0;
        if (++$state['cursor'] === count($state['files'])) {
            $state = array_replace($state, Storage::step(), ['step' => $index + 1]);
        }
        $state['message'] = '';
        $this->storage->advance($run, ['status' => 'running', 'next_check' => Storage::date($now)], $watermarks);
    }

    private function retry(
        array $workflow,
        array $run,
        string $message,
        int $now,
        string $outcome = 'failed',
        string $counter = 'attempt'
    ): void {
        if ($run['state'][$counter] >= $workflow['definition']['retries']) {
            $this->finish($workflow, $run, $outcome, $message, $now);
            return;
        }
        $delay = 60 * (1 << $run['state'][$counter]++);
        $run['state']['message'] = $message;
        $this->storage->advance($run, ['status' => 'backoff', 'next_check' => Storage::date($now + $delay)]);
    }

    private function finish(array $workflow, array $run, string $status, string $message, int $now, bool $hold = true): void
    {
        $run['state']['message'] = $message;
        $definition = $workflow['definition'];
        $notify = $definition['channels'] && $status !== 'no_input' && ($status !== 'completed' || $definition['notify']);
        $fields = ['status' => $status, 'finished_at' => Storage::date($now), 'next_check' => null];
        if ($notify) {
            $run['state']['outcome'] = $status;
            $run['state']['deliveries'] = array_fill_keys($definition['channels'], 'queued');
            $fields = ['status' => 'notifying', 'next_check' => Storage::date($now)];
        }
        $this->storage->advance($run, $fields, null, $hold && in_array($status, ['failed','partial','cancelled','waiting_file'], true));
    }

    private function notify(array $workflow, array $run, int $now): void
    {
        foreach ($run['state']['deliveries'] as $channel => $status) {
            if ($status === 'sending') {
                $run['state']['deliveries'][$channel] = 'unknown';
                continue;
            }
            if ($status !== 'queued') {
                continue;
            }
            $run['state']['deliveries'][$channel] = 'sending';
            $this->storage->advance($run, ['next_check' => Storage::date($now)]);
            try {
                $this->notifications->send($channel, $workflow['credentials'], (int)$workflow['id'], (int)$run['id'], $run['state']['outcome']);
                $run['state']['deliveries'][$channel] = 'delivered';
            } catch (Throwable $error) {
                $run['state']['deliveries'][$channel] = 'failed';
                $this->logger->warning('Workflow notification failed for run {id}, channel {channel} ({type}).', [
                    'id' => $run['id'], 'channel' => $channel, 'type' => $error::class,
                ]);
            }
            $this->storage->advance($run, ['next_check' => Storage::date($now)]);
            return;
        }
        $this->storage->advance($run, [
            'status' => $run['state']['outcome'], 'finished_at' => Storage::date($now), 'next_check' => null,
        ]);
    }

    private function event(array $run): string
    {
        $state = $run['state'];
        return implode(':', ['automation', $run['id'], $state['step'], $state['cursor'], $state['key_attempt'] ?? 0]);
    }

    private function activeImport(array $state): array
    {
        return $state['import_id'] ? $this->history->summary($state['import_id']) : [];
    }

    private function cleanBaseline(array $import): bool
    {
        $context = json_decode($import['context'] ?? '', true, 32);
        if (empty($context['baseline_run'])) {
            return false;
        }
        try {
            $prior = $this->history->summary((int)$context['baseline_run']);
            return $prior['status'] === 'completed' && !(int)$prior['quarantined']
                && (int)$prior['profile_id'] === (int)$import['profile_id'];
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
