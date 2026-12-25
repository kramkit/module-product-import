<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Advanced\Catalog;
use KramKit\ProductImport\Model\Batch\Bulk;
use KramKit\ProductImport\Model\Catalog\Gateway;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\Supplier\Hub;
use KramKit\ProductImport\Model\Workflow\Guard;
use KramKit\ProductImport\Model\Workflow\Reversal;
use KramKit\ProductImport\Model\Workflow\Stage;

class Planner
{
    public function __construct(
        private readonly Reader $reader,
        private readonly Mapper $mapper,
        private readonly Gateway $catalog,
        private readonly Catalog $advanced,
        private readonly Hub $suppliers,
        private readonly History $history,
        private readonly Bulk $bulk,
        private readonly Guard $guard,
        private readonly Workflow\Identity $identity,
        private readonly Workflow\Join $join,
        private readonly Workflow\Inventory $inventory,
        private readonly Workflow\ManagedProducts $managed,
        private readonly Workflow\Groups $groups,
        private readonly Reversal $reversal
    ) {
    }

    public function inspect(int $id, array $profile, ?string $path, array $context, callable $checkpoint): Stage
    {
        $profile['_undo'] = $path === null;
        $stage = new Stage($id, $profile, $this->history, $this->mapper, $this->guard);
        $input = $path !== null ? $this->reader->stream($path, $profile)
            : $this->reversal->records($context['source'], $context['rows'], $profile);
        if ($path && $profile['join']) {
            $input = $this->join->combine($input, $context['join'], $profile['join'], $checkpoint);
        }
        if ($profile['mode'] === 'supplier') {
            $this->supplier($stage, $this->mapped($input, $stage, $checkpoint), $checkpoint);
            $stage->finish();
            return $stage;
        }
        $catalog = $profile['mode'] === 'catalog';
        if ($path && $profile['group_related']) {
            foreach ($this->groups->pages($this->mapped($input, $stage, $checkpoint), $stage, $checkpoint) as [$page, $positions]) {
                $this->catalogPage($stage, $page, $positions);
            }
            $stage->finish();
            return $stage;
        }
        $pool = $path && $profile['workers'] > 1 && PHP_SAPI === 'cli' && function_exists('proc_open')
            && in_array($profile['mode'], ['stock','prices'], true)
            ? new Workflow\ValidationPool($profile['workers'], $profile) : null;
        $consume = fn (array $rows) => $this->batch($stage, $rows);
        $buffer = $positions = [];
        $bytes = 0;
        foreach ($input as $record) {
            if (isset($context['patches'])) {
                $record = $context['patches'][$stage->stats['count'] + 1] ?? $record;
            }
            $bytes += $stage->read($path !== null ? $record : ($catalog ? ['sku' => $record['sku']] : $record['fields']));
            if ($path && $profile['filters'] && !Workflow\Filters::accepts($profile['filters'], $record)) {
                if (++$stage->stats['filtered'] % 500 === 0) {
                    $checkpoint();
                }
                continue;
            }
            if ($catalog) {
                $positions[] = $stage->stats['count'];
                $buffer[] = $path === null ? $record : $this->mapper->translate($record, $profile);
                if ($path === null) {
                    $bytes += strlen(json_encode($record, JSON_THROW_ON_ERROR));
                }
            } elseif ($path === null) {
                $buffer[] = $record;
            } elseif ($pool) {
                $buffer[$stage->stats['count']] = $record;
            } else {
                $buffer[] = Workflow\ValidationPool::map($this->mapper, $profile, $record);
                if ($profile['filters']) {
                    $buffer[array_key_last($buffer)]['input_position'] = $stage->stats['count'];
                }
            }
            if (count($buffer) >= $profile['batch_size'] || $bytes >= 2097152) {
                if ($pool) {
                    $pool->submit($buffer, $consume);
                } else {
                    $catalog ? $this->catalogPage($stage, $buffer, $positions) : $this->batch($stage, $buffer);
                }
                $buffer = $positions = [];
                $bytes = 0;
                $checkpoint();
            }
        }
        if ($pool) {
            if ($buffer) {
                $pool->submit($buffer, $consume);
            }
            $pool->drain($consume);
            $pool->close();
        } elseif ($buffer) {
            $catalog ? $this->catalogPage($stage, $buffer, $positions) : $this->batch($stage, $buffer);
        }
        if ($path && $profile['manifest_column'] !== '') {
            if (($stage->stats['declared'] ?? 0) !== $stage->stats['count']) {
                throw new InvalidArgumentException('The file does not match its declared full delivery count. No products were disabled.');
            }
            if (!$stage->summary['errors'] && $stage->stats['count']) {
                $buffer = [];
                foreach ($this->managed->missing($id, $profile) as $task) {
                    $buffer[] = $task;
                    if (count($buffer) >= $profile['batch_size']) {
                        $this->batch($stage, $buffer);
                        $buffer = [];
                        $checkpoint();
                    }
                }
                if ($buffer) {
                    $this->batch($stage, $buffer);
                }
            }
        }
        $stage->finish();
        return $stage;
    }

    private function mapped(iterable $input, Stage $stage, callable $checkpoint): iterable
    {
        foreach ($input as $record) {
            $stage->read($record);
            if ($stage->profile['filters'] && !Workflow\Filters::accepts($stage->profile['filters'], $record)) {
                ++$stage->stats['filtered'];
            } else {
                yield $stage->stats['count'] => $this->mapper->translate($record, $stage->profile);
            }
            if ($stage->stats['count'] % 500 === 0) {
                $checkpoint();
            }
        }
    }

    private function catalogPage(Stage $stage, array $records, array $positions): void
    {
        $profile = $stage->profile;
        $parents = array_flip(array_column($records, 'sku'));
        if ($profile['_undo']) {
            $input = $records;
            $batch = $this->advanced->inspectReversal($records, $profile);
        } else {
            $input = $this->advanced->expand($records);
            if ($profile['identity_create']) {
                foreach ($input as $record) {
                    $stage->claim($record);
                }
            }
            $records = $this->identity->resolve($input, $profile['identifier'], false, (bool)$profile['identity_create']);
            $batch = $this->advanced->inspect($records, $profile);
        }
        $stage->block = $stage->block ?: $batch['block'];
        $hash = $batch['summary']['plan_hash'];
        $stage->bind($hash);
        $seen = $stage->previous(array_map('mb_strtolower', array_column($batch['rows'], 'sku')));
        foreach ($batch['rows'] as $i => $row) {
            $sku = mb_strtolower($row['sku']);
            if (isset($seen[$sku])) {
                throw new InvalidArgumentException('Keep all scopes of a catalog SKU in the same batch. Check repeated SKUs.');
            }
            $row['input_position'] = $positions[isset($input[$i - 1]['generated_variant'])
                ? $parents[$input[$i - 1]['parent_sku']] : $i - 1];
            $row['_sku'] = $sku;
            $row['_source'] = $records[$i - 1]['store_view_code'] ?? 'admin';
            if (empty($profile['_report_only'])) {
                $row['payload'] = ['record' => $input[$i - 1], 'undo' => $profile['_undo'], 'hash' => $hash, 'size' => count($records)];
            }
            $stage->add($row);
        }
        $stage->flush();
    }

    public function writeCatalog(int $id, int $cursor, array $profile): array
    {
        $first = $this->history->slice($id, $cursor, 1, true)[0]['payload'] ?? [];
        $size = (int)($first['size'] ?? 0);
        if (!$size) {
            throw new InvalidArgumentException('Incomplete catalog batch.');
        }
        $page = $this->history->slice($id, $cursor, $size, true);
        $records = array_column(array_column($page, 'payload'), 'record');
        if (count($records) !== $size) {
            throw new InvalidArgumentException('Incomplete catalog record set.');
        }
        if (empty($first['undo'])) {
            $records = $this->identity->resolve($records, $profile['identifier'], true, (bool)$profile['identity_create']);
        }
        $batch = ['work' => ['records' => $records], 'summary' => ['plan_hash' => $first['hash']], 'block' => '', 'rows' => $page];
        $positions = !empty($first['undo']) ? $this->advanced->applyReversal($batch, $profile)
            : $this->advanced->apply($batch, $profile, function (array $snapshots) use ($id, $cursor): void {
                foreach ($snapshots as $index => $snapshot) {
                    $this->history->saveReversal($id, $cursor + $index, $snapshot);
                }
            });
        return [$cursor + $size, array_map(static fn ($i) => $i + $cursor, $positions)];
    }

    private function supplier(Stage $stage, iterable $records, callable $checkpoint): void
    {
        $profile = $stage->profile;
        $consume = function (array $fields, array $decisions) use ($profile, $stage, $checkpoint): void {
            $buffer = [];
            foreach ($fields as $i => $row) {
                $buffer[] = ['fields' => $row, 'decision' => $decisions[$i]];
                if (count($buffer) >= $profile['batch_size']) {
                    $this->batch($stage, $buffer);
                    $buffer = [];
                    $checkpoint();
                }
            }
            if ($buffer) {
                $this->batch($stage, $buffer);
                $checkpoint();
            }
        };
        $proposal = $this->suppliers->propose($records, $profile, $consume);
        $stage->stats['incremental'] = isset($proposal['state']['incoming']['base_version']);
        $consume($proposal['records'], $proposal['decisions']);
        $stage->bind($proposal['digest']);
        $stage->group = $proposal;
    }

    private function batch(Stage $stage, array $records): void
    {
        $profile = $stage->profile;
        $bulk = in_array($profile['mode'], ['stock','prices','supplier'], true);
        if (!$profile['_undo'] && $profile['identifier'] !== 'sku') {
            $valid = array_filter($records, static fn ($item) => isset($item['fields']));
            $resolved = $this->identity->resolve(array_column($valid, 'fields'), $profile['identifier']);
            foreach (array_keys($valid) as $i => $index) {
                $records[$index]['identifier'] = $records[$index]['fields']['sku'];
                $records[$index]['fields'] = $resolved[$i];
            }
        }
        $all = array_column($records, 'fields');
        $data = $bulk ? $this->bulk->load($all) : [];
        if (isset($profile['mapping']['snapshot_at']) && $profile['mode'] === 'stock') {
            $data['activity'] = $this->inventory->activity($all, $data);
        }
        $keys = array_map('mb_strtolower', array_column($all, 'sku'));
        $seen = $stage->previous($keys);
        $validIndex = 0;
        foreach ($records as $task) {
            $fields = $task['fields'] ?? [];
            $row = ['sku' => $fields['sku'] ?? $task['sku'], 'source_code' => $fields['source_code'] ?? '',
                'action' => 'error','changes' => [],'error' => $task['error'] ?? ''];
            if (isset($task['input_position'])) {
                $row['input_position'] = $task['input_position'];
            }
            if (isset($task['raw']) && $profile['skip_invalid']) {
                $row['action'] = 'quarantine';
                $row['rejected'] = $task['raw'];
                $stage->bind($this->fingerprint($row));
            }
            if (isset($task['identifier'])) {
                $row['matched_by'] = [$profile['identifier'] => $task['identifier']];
            }
            if (isset($task['decision'])) {
                $row['decision'] = $task['decision'];
            }
            if (isset($task['original'])) {
                $row['original'] = $task['original'];
            }
            if ($fields) {
                try {
                    $sku = $keys[$validIndex++];
                    $source = match ($profile['mode']) {
                        'prices' => '',
                        'stock' => $profile['forecast'] || $this->hasSettings($fields)
                            ? '' : mb_strtolower($row['source_code']),
                        default => $profile['manifest_column'] !== '' || array_intersect(array_keys($fields), Definition::PRODUCT)
                            ? '' : mb_strtolower($row['source_code'])
                    };
                    if (isset($seen[$sku]) && ($source === '' || isset($seen[$sku]['']) || isset($seen[$sku][$source]))) {
                        throw new InvalidArgumentException('Duplicate SKU. Only stock-only records for distinct sources may repeat a SKU.');
                    }
                    $seen[$sku][$source] = true;
                    $row['_sku'] = $sku;
                    $row['_source'] = $source;
                    if (!$profile['_undo'] && $profile['stock_operation'] === 'adjust') {
                        $row['adjustment'] = $fields['qty'];
                        $fields = $this->inventory->absolute($fields, $data);
                    }
                    $reversingStatus = $profile['_undo'] && $profile['manifest_column'] !== '' && isset($fields['status']);
                    $track = $reversingStatus || (!$profile['_undo'] && ($profile['preserve_edits'] || $profile['manifest_column'] !== ''));
                    $missing = $reversingStatus ? $fields['status'] === '2' : !empty($task['missing']);
                    $plan = $this->plan($fields, $data, $profile, $bulk, $track, $missing, false);
                    if ($track) {
                        if ($missing) {
                            $row['lifecycle'] = 'withdrawn';
                            ++$stage->stats['withdrawn'];
                        } elseif ($profile['manifest_column'] !== '' && ($plan['changes']['status']['to'] ?? '') === '1') {
                            $row['lifecycle'] = 'returned';
                            ++$stage->stats['returned'];
                        }
                        if ($plan['managed']['preserved']) {
                            $row['preserved'] = $plan['managed']['preserved'];
                            $row['warnings'][] = 'Preserved manual edits in ' . implode(', ', $row['preserved']) . '.';
                            ++$stage->stats['preserved'];
                        }
                    }
                    if ($profile['mode'] === 'stock') {
                        if (isset($plan['changes']['qty']) && $profile['stock_operation'] === 'absolute') {
                            ++$stage->stats['stock_drift'];
                        }
                        if ($profile['forecast'] && isset($fields['qty']) && !$profile['_undo']) {
                            $row['forecast'] = $this->inventory->projection($plan, $profile['website_id']);
                        }
                    }
                    if ($profile['mode'] === 'supplier') {
                        Supplier\StockState::assertObserved($row['decision']['forecast'], $plan['before']);
                    }
                    if ($plan['action'] === 'create') {
                        $this->advanced->checkSimpleUrl($fields, $profile['website_id'], $stage->urlClaims);
                    }
                    if (isset($task['expected'])) {
                        $this->reversal->check($task, $plan);
                    }
                    $row['changes'] = $plan['changes'];
                    $row['action'] = $plan['action'];
                    $digest = $this->fingerprint($plan);
                    $stage->bind($digest);
                    if (empty($profile['_report_only']) && ($track || $row['action'] !== 'unchanged' || $profile['mode'] === 'supplier')) {
                        $row['payload'] = ($track ? ['track' => true, 'missing' => $missing] : []) + ['fields' => $fields, 'identifier' => $task['identifier'] ?? null, 'fingerprint' => $digest,'product_id' => $plan['product_id'],
                            'stock' => array_intersect_key($plan['after'] ?? $plan['inventory'] ?? [], ['qty' => true,'is_in_stock' => true])];
                    }
                } catch (InvalidArgumentException $error) {
                    $row['error'] = $error->getMessage();
                }
            }
            $stage->add($row);
        }
        $stage->flush();
    }

    private function plan(array $fields, array $data, array $profile, bool $bulk, bool $track, bool $missing, bool $lock): array
    {
        if ($track) {
            $state = $this->managed->read($profile, $fields['sku'], $lock);
            if (!$missing && !isset($fields['status']) && $state['disabled'] && $profile['manifest_column'] !== '') {
                $fields['status'] = '1';
            }
        }
        $plan = $bulk ? $this->bulk->plan($fields, $data) : $this->catalog->plan($fields, $profile);
        if ($track) {
            $plan = $this->managed->protect($plan, $fields, $profile, $state, $missing);
        }
        return $profile['mode'] === 'stock' && (isset($fields['expected_qty']) || isset($fields['snapshot_at'])
            || $this->hasSettings($fields))
            ? $this->inventory->review($plan, $fields, $lock, $data['activity'] ?? []) : $plan;
    }

    private function hasSettings(array $fields): bool
    {
        foreach (Definition::CONFIG as $key) {
            if (isset($fields[$key])) {
                return true;
            }
        }
        return false;
    }

    /** Re-read the affected products and physical inventory inside the checkpoint transaction. */
    public function write(array $rows, array $profile): array
    {
        $tasks = array_filter(array_column($rows, 'payload', 'row'));
        if (!$tasks) {
            return [];
        }
        $bulk = in_array($profile['mode'], ['stock','prices','supplier'], true);
        if (array_filter(array_column($tasks, 'identifier'), static fn ($v) => $v !== null)) {
            $resolved = $this->identity->resolve(array_map(static fn ($t) => ['sku' => $t['identifier']], $tasks), $profile['identifier'], true);
            if (array_column($resolved, 'sku') !== array_column(array_column($tasks, 'fields'), 'sku')) {
                throw new InvalidArgumentException('A product identifier changed after preview.');
            }
        }
        $records = array_column($tasks, 'fields');
        $data = $this->bulk->load($records, true);
        if (isset($profile['mapping']['snapshot_at']) && $profile['mode'] === 'stock') {
            $data['activity'] = $this->inventory->activity($records, $data);
        }
        $plans = $positions = $tracked = [];
        foreach ($tasks as $position => $task) {
            $fields = $task['fields'];
            $plan = $this->plan($fields, $data, $profile, $bulk, !empty($task['track']), !empty($task['missing']), true);
            if (isset($plan['managed'])) {
                $tracked[] = $plan;
            }
            if ($plan['action'] === 'create') {
                $claims = [];
                $this->advanced->checkSimpleUrl($fields, $profile['website_id'], $claims);
            }
            if (!hash_equals($task['fingerprint'], $this->fingerprint($plan))) {
                throw new InvalidArgumentException(sprintf('Catalog values changed at record %d. Preview the remaining changes.', $position));
            }
            if ($plan['action'] !== 'unchanged') {
                $plans[] = $plan;
                $positions[] = $position;
            }
        }
        if ($bulk) {
            if ($profile['mode'] === 'stock' && $this->hasSettings($profile['mapping'])) {
                foreach ($plans as $plan) {
                    $this->inventory->save($plan);
                }
            }
            $this->bulk->write($plans, in_array($profile['mode'], ['prices','stock'], true) ? $data : []);
        } else {
            foreach ($plans as $plan) {
                $this->catalog->apply($plan);
            }
        }
        foreach ($tracked as $plan) {
            $this->managed->remember($profile, $plan);
        }
        return $positions;
    }

    public function applyGroup(Stage $stage): array
    {
        $positions = [];
        $cursor = 0;
        while ($page = $this->history->slice($stage->id, $cursor, $stage->profile['batch_size'], true)) {
            array_push($positions, ...$this->write($page, $stage->profile));
            $cursor = end($page)['row'];
        }
        if (($stage->group['expires'] ?? PHP_INT_MAX) <= time()) {
            throw new InvalidArgumentException('A selected offer expired during processing. Review fresh supplier data.');
        }
        foreach ($stage->group['decisions'] as $decision) {
            foreach ($decision['offers'] as $offer) {
                if ($offer['reason'] === 'pool_representative' && strtotime($offer['valid_until'] . ' UTC') <= time()) {
                    throw new InvalidArgumentException('A selected offer expired during processing. Review fresh supplier data.');
                }
            }
        }
        $this->suppliers->commit($stage->group);
        return $positions;
    }

    private function fingerprint(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
