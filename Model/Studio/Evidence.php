<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Studio;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\Reader;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Mapper;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Workflow\Join;
use KramKit\ProductImport\Model\Workflow\Snapshots;
use Magento\Framework\App\ResourceConnection;

class Evidence
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly History $history,
        private readonly Reader $reader,
        private readonly Mapper $mapper,
        private readonly Snapshots $snapshots,
        private readonly Join $join,
        private readonly ResourceConnection $resource
    ) {
    }

    public function compare(int $profileId): array
    {
        $profile = $this->profiles->get($profileId);
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from(
            $this->resource->getTableName('kramkit_import_run'),
            ['id','finished_at','status','created','updated','unchanged','quarantined','errors','impact','message']
        )
            ->where('profile_id = ?', $profileId)->where('revision = ?', $profile['revision'])
            ->where('finished_at >= ?', gmdate('Y-m-d 00:00:00', time() - ($profile['shadow_days'] - 1) * 86400))
            ->order('id DESC')->limit(3000));
        $days = [];
        foreach ($rows as $row) {
            $date = substr($row['finished_at'], 0, 10);
            if (!isset($days[$date])) {
                $row['impact'] = json_decode($row['impact'] ?: '{}', true, 32, JSON_THROW_ON_ERROR);
                $days[$date] = $row;
            }
        }
        return ['shadow' => (bool)$profile['shadow'], 'revision' => $profile['revision'],
            'required_days' => $profile['shadow_days'], 'daily' => $days];
    }

    public function rejected(int $id, int $page = 1): array
    {
        $run = $this->history->summary($id);
        $db = $this->resource->getConnection();
        $records = $db->fetchCol($db->select()->from($this->resource->getTableName('kramkit_import_row'), 'report')
            ->where('run_id = ?', $id)->where("JSON_UNQUOTE(JSON_EXTRACT(report, '$.action')) = 'quarantine'")
            ->order('position')->limitPage(max(1, $page), 100));
        $profile = $this->profiles->versions((int)$run['profile_id'], (int)$run['revision']);
        $results = [];
        foreach ($records as $encoded) {
            $record = json_decode($encoded, true, 64, JSON_THROW_ON_ERROR);
            $record['suggestions'] = \KramKit\ProductImport\Model\Insight\Advice::corrections($record['rejected'] ?? [], $profile);
            $results[] = $record;
        }
        return ['total' => (int)$run['quarantined'], 'page' => $page, 'records' => $results];
    }

    public function explain(int $runId, int $position): array
    {
        $run = $this->history->summary($runId);
        $row = $this->history->slice($runId, $position - 1, 1)[0] ?? null;
        if (!$row || $position < 1) {
            throw new InvalidArgumentException('Choose an existing report record.');
        }
        $profile = $this->profiles->versions((int)$run['profile_id'], (int)$run['revision']);
        $evidence = ['report' => $row, 'profile_id' => $run['profile_id'], 'revision' => $run['revision'],
            'digest' => $run['file_hash'], 'mapping' => $profile['mapping'], 'rules' => $profile['transforms']];
        if (isset($row['decision']) || in_array($run['kind'], ['undo','restore'], true)) {
            return $evidence;
        }
        $input = $this->reader->stream($this->snapshots->path($runId), $profile);
        if ($profile['join']) {
            $meta = json_decode($run['context'], true, 32, JSON_THROW_ON_ERROR);
            $source = $this->profiles->versions($profile['join']['profile_id'], (int)$meta['join_revision']);
            $input = $this->join->combine(
                $input,
                ['path' => $this->snapshots->path($runId, 'join'), 'source' => $source],
                $profile['join'],
                static fn () => null
            );
        }
        $i = 0;
        foreach ($input as $record) {
            if (++$i === ($row['input_position'] ?? $position)) {
                $patches = json_decode($run['context'] ?: '{}', true, 32, JSON_THROW_ON_ERROR)['patches'] ?? [];
                $evidence['trace'] = $this->mapper->trace($patches[$i] ?? $record, $profile);
                $evidence['corrected'] = isset($patches[$i]);
                break;
            }
        }
        return $evidence;
    }
}
