<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Studio;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Definition;
use KramKit\ProductImport\Model\Profiles;

class Library
{
    private const DISCONNECT = ['connection' => '', 'media_connection' => '', 'schedule' => 0, 'feed_id' => 0,
        'webhook_id' => 0, 'export_id' => 0, 'after_profile_id' => 0, 'trigger_enabled' => 0];

    public function __construct(private readonly Definition $definition, private readonly Profiles $profiles)
    {
    }

    public function templates(): array
    {
        return json_decode((string)file_get_contents(__DIR__ . '/../../docs/examples/templates.json'), true, 64, JSON_THROW_ON_ERROR);
    }

    public function export(int $id, int $revision = 0): array
    {
        $data = $revision ? $this->profiles->versions($id, $revision) : $this->profiles->get($id);
        return ['format' => 'kramkit.import/1', 'profile' => self::DISCONNECT + $this->definition->normalize($data),
            'review' => array_values(array_intersect(
                array_keys(array_filter($data)),
                [...array_keys(self::DISCONNECT), 'website_id','store_id','policy_id','supplier','join']
            ))];
    }

    public function copy(int $id, string $filename, string $name, int $revision = 0): array
    {
        $profile = $this->export($id, $revision)['profile'];
        return $this->profiles->save(['filename' => $filename, 'name' => $name] + $profile, true);
    }

    public function restore(int $id, int $revision, int $current): array
    {
        $old = $this->profiles->get($id);
        $profile = $this->export($id, $revision)['profile'];
        return $this->profiles->save(['id' => $id, 'revision' => $current, 'filename' => $old['filename'],
            'shadow' => max($old['shadow'], $profile['shadow'])] + $profile, true);
    }

    public function cutover(int $id, int $run): array
    {
        return $this->profiles->save(['shadow' => 0, 'cutover_run' => $run] + $this->profiles->get($id), true);
    }

    /** Accept a portable object, plain profile, or a list of explicit source and target column pairs. */
    public function inspect(array $input): array
    {
        $problems = [];
        $review = [];
        if (isset($input['format'])) {
            if ($input['format'] !== 'kramkit.import/1' || !is_array($input['profile'] ?? null)) {
                throw new InvalidArgumentException('Use the supported portable profile format.');
            }
            foreach (array_diff(array_keys($input), ['format','profile','review']) as $key) {
                $problems[] = 'Unsupported envelope key ' . $key;
            }
            $input = $input['profile'];
        }
        if (isset($input['columns'])) {
            if (!is_array($input['columns']) || isset($input['mapping'])) {
                throw new InvalidArgumentException('Provide either columns or a target-to-source mapping.');
            }
            $input['mapping'] = [];
            foreach ($input['columns'] as $i => $pair) {
                if (
                    !is_array($pair) || array_diff(array_keys($pair), ['source','target'])
                    || !is_string($pair['source'] ?? null) || !is_string($pair['target'] ?? null)
                    || isset($input['mapping'][$pair['target']])
                ) {
                    $problems[] = 'Invalid, duplicate or unsupported column at position ' . $i;
                    continue;
                }
                $input['mapping'][$pair['target']] = $pair['source'];
            }
            unset($input['columns']);
        }
        $defaults = $this->definition->normalize(['name' => 'Template', 'filename' => 'template.csv']);
        foreach (array_diff_key($input, $defaults) as $key => $unused) {
            if (in_array($key, ['id','revision','next_run'], true)) {
                $review[] = $key;
            } else {
                $problems[] = 'Unsupported setting ' . $key;
            }
        }
        foreach (self::DISCONNECT as $key => $empty) {
            if (!empty($input[$key])) {
                $review[] = $key;
            }
        }
        $data = [];
        try {
            $data = $this->definition->normalize(['shadow' => 1] + self::DISCONNECT + $input);
            if (!empty($input['mapping']) && $data['mapping'] != $input['mapping']) {
                $problems[] = 'One or more requested fields would be omitted. Check the mode and exact mappings.';
            }
        } catch (InvalidArgumentException $e) {
            $problems[] = $e->getMessage();
        }
        return ['compatible' => !$problems, 'issues' => $problems, 'disconnected' => $review,
            'scope' => array_intersect_key($data, array_flip(['website_id','store_id','policy_id','join','supplier'])),
            'profile' => $data];
    }

    public function migrate(array $input): array
    {
        $report = $this->inspect($input);
        if (!$report['compatible']) {
            throw new InvalidArgumentException(implode(' ', $report['issues']));
        }
        return $this->profiles->save($report['profile'], true);
    }
}
