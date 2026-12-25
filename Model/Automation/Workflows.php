<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Automation;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Governance\Access;
use KramKit\ProductImport\Model\Mutex;
use KramKit\ProductImport\Model\Profiles;

class Workflows
{
    public const MAX_STEPS = 12;

    public function __construct(
        private readonly Storage $storage,
        private readonly Profiles $profiles,
        private readonly Mutex $mutex,
        private readonly Notifications $notifications,
        private readonly Access $access
    ) {
    }

    public function save(int $id, int $revision, #[\SensitiveParameter] array $input): int
    {
        $this->access->global();
        return $this->mutex->exclusive(function () use ($id, $revision, $input): int {
            return $this->mutex->exclusive(function () use ($id, $revision, $input): int {
                $old = $id ? $this->storage->workflow($id) : [];
                if ($revision !== (int)($old['revision'] ?? 0)) {
                    throw new InvalidArgumentException('The workflow changed. Reload it before saving.');
                }
                if ($id && $this->storage->pending($id)) {
                    throw new InvalidArgumentException('Finish or stop the active workflow run before editing it.');
                }
                $name = self::string($input['name'] ?? null, 120);
                if ($name === '') {
                    throw new InvalidArgumentException('Enter a workflow name.');
                }
                $enabled = self::number($input['enabled'] ?? 0, 0, 1);
                $cron = self::string($input['expression'] ?? '', 128);
                $expression = ($cron !== '' || $enabled) ? new Expression($cron) : null;
                $next = $expression ? $expression->next(time()) : null;
                $definition = $this->steps($input['steps'] ?? null);
                $channels = $input['channels'] ?? [];
                $credentials = $this->notifications->save($channels, $old['credentials'] ?? null);
                $profileIds = [];
                foreach ($definition as $step) {
                    $profileIds[] = $step['profile_id'];
                    if ($step['join_id']) {
                        $profileIds[] = $step['join_id'];
                    }
                }
                $oldSteps = $old['definition']['steps'] ?? [];
                $watermarks = [];
                foreach ($definition as $i => $step) {
                    $previous = $oldSteps[$i] ?? [];
                    if (
                        isset($old['watermarks'][$i]) && $previous['profile_id'] === $step['profile_id']
                        && $previous['mask'] === $step['mask'] && $previous['source'] === $step['source']
                    ) {
                        $watermarks[$i] = $old['watermarks'][$i];
                    }
                }
                $values = [
                    'revision' => $revision + 1,
                    'name' => $name,
                    'expression' => $expression?->normalized() ?? '',
                    'next_run' => $enabled && $next !== null ? Storage::date($next) : null,
                    'enabled' => $enabled,
                    'definition' => Storage::encode([
                        'steps' => $definition,
                        'retries' => self::number($input['retries'] ?? 3, 0, 5),
                        'channels' => array_keys($channels),
                        'notify' => self::number($input['notify'] ?? 0, 0, 1),
                    ]),
                    'credentials' => $credentials,
                    'watermarks' => Storage::encode($watermarks),
                ];
                $profileIds = array_values(array_unique($profileIds));
                sort($profileIds, SORT_NUMERIC);
                return $this->withProfiles($profileIds, fn (): int => $this->storage->save($id, $values, $profileIds));
            });
        }, self::lock($id));
    }

    public static function lock(int $workflow): string
    {
        return 'automation_' . $workflow;
    }

    public function verifyStep(array $step): void
    {
        $profile = $this->profiles->get($step['profile_id']);
        $this->allowUnattended($profile);
        if ($profile['revision'] !== $step['revision']) {
            throw new InvalidArgumentException('Review the changed profile and save the workflow again.');
        }
        if ($step['join_id'] && $this->profiles->get($step['join_id'])['revision'] !== $step['join_revision']) {
            throw new InvalidArgumentException('Review the changed secondary profile and save the workflow again.');
        }
    }

    private function steps(mixed $input): array
    {
        if (!is_array($input) || !$input || !array_is_list($input) || count($input) > self::MAX_STEPS) {
            throw new InvalidArgumentException('Add between one and twelve import steps.');
        }
        $steps = [];
        $website = null;
        foreach ($input as $data) {
            if (!is_array($data)) {
                throw new InvalidArgumentException('Choose a profile for each import step.');
            }
            $profile = $this->profiles->get(self::number($data['profile_id'] ?? 0, 1, 4294967295));
            $this->allowUnattended($profile);
            $website ??= $profile['website_id'];
            if ($website !== $profile['website_id']) {
                throw new InvalidArgumentException('Use profiles on the same website in one workflow.');
            }
            $source = $data['source'] ?? '';
            if (!in_array($source, ['profile','all','latest'], true)) {
                throw new InvalidArgumentException('Choose a configured source or local file mask.');
            }
            if ($source !== 'profile' && $profile['connection'] !== '') {
                throw new InvalidArgumentException('Use a local inbox profile for masked file selection.');
            }
            $join = $profile['join'] ? $this->profiles->get($profile['join']['profile_id']) : null;
            $steps[] = [
                'profile_id' => $profile['id'],
                'revision' => $profile['revision'],
                'join_id' => $join['id'] ?? 0,
                'join_revision' => $join['revision'] ?? 0,
                'source' => $source,
                'mask' => $source === 'profile' ? '' : Files::mask(self::string($data['mask'] ?? null, 128), $profile['filename']),
                'archive' => $source !== 'profile' ? self::number($data['archive'] ?? 0, 0, 1) : 0,
            ];
        }
        return $steps;
    }

    private function allowUnattended(array $profile): void
    {
        if (!$profile['shadow'] && $this->access->critical($profile['id'])) {
            throw new InvalidArgumentException('A profile requiring dual approval cannot be used for unattended writes.');
        }
    }

    private function withProfiles(array $ids, callable $save): int
    {
        if (!$ids) {
            return $save();
        }
        $id = array_shift($ids);
        return $this->mutex->exclusive(fn (): int => $this->withProfiles($ids, $save), 'profile_' . $id);
    }

    private static function string(mixed $value, int $length): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $length
            || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value)
        ) {
            throw new InvalidArgumentException('Enter valid workflow names, schedules and file masks within their length limits.');
        }
        return trim($value);
    }

    private static function number(mixed $value, int $min, int $max): int
    {
        $number = is_int($value) || is_string($value) ? filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $min, 'max_range' => $max]]
        ) : false;
        if ($number === false) {
            throw new InvalidArgumentException('Use values within the workflow field limits.');
        }
        return $number;
    }
}
