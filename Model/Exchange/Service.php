<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Exchange;

use InvalidArgumentException;
use JsonException;
use KramKit\ProductImport\Api\ExchangeInterface;
use KramKit\ProductImport\Model\Definition;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Integration\SharedCatalog;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Runner;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Webapi\Exception as WebapiException;
use Psr\Log\LoggerInterface;
use Throwable;

class Service implements ExchangeInterface
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly History $history,
        private readonly Runner $runner,
        private readonly Definition $definition,
        private readonly Delivery $delivery,
        private readonly SharedCatalog $sharedCatalog,
        private readonly \KramKit\ProductImport\Model\Governance\Journal $journal,
        private readonly Access $access,
        private readonly LoggerInterface $logger
    ) {
    }

    public function profiles(int $websiteId): array
    {
        return $this->request(__FUNCTION__, function () use ($websiteId): array {
            if ($websiteId < 1) {
                throw new InvalidArgumentException('Choose a destination website.');
            }
            $this->access->assertWebsite($websiteId);
            $profiles = array_filter($this->profiles->all(), static fn (array $profile): bool => (int) $profile['website_id'] === $websiteId);
            return array_values(array_map(static fn (array $profile): Result\Profile => new Result\Profile($profile), $profiles));
        });
    }

    public function profile(int $profileId): Result\Profile
    {
        return $this->request(__FUNCTION__, fn () => new Result\Profile($this->profileData($profileId)));
    }

    public function save(#[\SensitiveParameter] string $definition): Result\Profile
    {
        return $this->request(__FUNCTION__, function () use ($definition): Result\Profile {
            $this->access->global();
            $data = $this->object($definition, 65536);
            foreach (['id', 'revision', 'cutover_run'] as $key) {
                if (array_key_exists($key, $data) && (!is_int($data[$key]) || $data[$key] < 0 || $data[$key] > 4294967295)) {
                    throw new InvalidArgumentException('Use nonnegative integer profile identifiers and revisions.');
                }
            }
            $id = $data['id'] ?? 0;
            $requested = array_keys($data);
            if ($id) {
                $old = $this->profileData($id);
                if (($data['revision'] ?? 0) !== (int) $old['revision']) {
                    throw new InvalidArgumentException('Use the current revision to update this profile.');
                }
                if ($old['connection'] !== '' || $old['media_connection'] !== '') {
                    throw new InvalidArgumentException('Edit remote supplier and media profiles through the Admin workflow.');
                }
                $data += $old;
            }
            $normalized = $this->definition->normalize($data);
            if (array_diff($requested, [...array_keys($normalized), 'id', 'revision', 'cutover_run'])) {
                throw new InvalidArgumentException('The definition includes an unknown profile field.');
            }
            $this->access->assertWebsite($normalized['website_id']);
            if ($normalized['connection'] !== '' || $normalized['media_connection'] !== '') {
                throw new InvalidArgumentException('Configure remote supplier and media connections through the corresponding Admin workflow.');
            }
            return new Result\Profile($this->profiles->save($data, $this->access->canApply()));
        });
    }

    public function stage(int $profileId, int $revision, string $format, #[\SensitiveParameter] string $contents, string $options = '{}'): Result\Delivery
    {
        return $this->request(__FUNCTION__, fn () => new Result\Delivery($this->delivery->upload($profileId, $revision, $format, $contents, $this->object($options))));
    }

    public function pull(int $profileId, int $revision, string $alias, string $options = '{}'): Result\Delivery
    {
        return $this->request(__FUNCTION__, fn () => new Result\Delivery($this->delivery->pull($profileId, $revision, $alias, $this->object($options))));
    }

    public function stageFeed(int $profileId, int $revision, int $feedId, int $runId = 0): Result\Delivery
    {
        return $this->request(__FUNCTION__, fn () => new Result\Delivery($this->delivery->feed($profileId, $revision, $feedId, $runId)));
    }

    public function preview(int $profileId, int $revision): Result\Run
    {
        return $this->request(__FUNCTION__, function () use ($profileId, $revision): Result\Run {
            $profile = $this->profileData($profileId);
            if ($revision !== (int) $profile['revision']) {
                throw new InvalidArgumentException('Reload the import profile before requesting a preview.');
            }
            if ($profile['connection'] !== '' || $profile['media_connection'] !== '') {
                $this->access->assertAllowed('KramKit_ProductImport::connections');
            }
            return new Result\Run($this->runner->preview($profileId, $this->access->actor(), true, $revision));
        });
    }

    public function apply(int $profileId, int $previewId): Result\Run
    {
        return $this->request(__FUNCTION__, function () use ($profileId, $previewId): Result\Run {
            $profile = $this->profileData($profileId);
            $preview = $this->runData($previewId);
            if ((int) $preview['profile_id'] !== $profileId || (int) $preview['revision'] !== (int) $profile['revision']) {
                throw new InvalidArgumentException('Use a preview for the current revision of this import profile.');
            }
            return new Result\Run($this->runner->apply($profileId, $previewId, $this->access->actor(), true, (int) $profile['revision']));
        });
    }

    public function control(int $runId, string $command): Result\Run
    {
        return $this->request(__FUNCTION__, function () use ($runId, $command): Result\Run {
            $this->runData($runId);
            return new Result\Run($this->runner->control($runId, $command));
        });
    }

    public function runs(int $profileId): array
    {
        return $this->request(__FUNCTION__, function () use ($profileId): array {
            $this->profileData($profileId);
            return array_map(static fn (array $run): Result\Run => new Result\Run($run), $this->history->recent($profileId));
        });
    }

    public function run(int $runId): Result\Run
    {
        return $this->request(__FUNCTION__, fn () => new Result\Run($this->runData($runId)));
    }

    public function report(int $runId, int $after = 0, int $limit = 100): Result\Report
    {
        return $this->request(__FUNCTION__, function () use ($runId, $after, $limit): Result\Report {
            if ($after < 0 || $after > 4294967295 || $limit < 1 || $limit > 250) {
                throw new InvalidArgumentException('Use a nonnegative report cursor and a limit from 1 to 250.');
            }
            $run = $this->runData($runId);
            $rows = $this->history->slice($runId, $after, $limit + 1);
            $more = count($rows) > $limit;
            if ($more) {
                array_pop($rows);
            }
            $cursor = $more ? (int) end($rows)['row'] : 0;
            return new Result\Report(new Result\Run($run), array_map(static fn (array $row): Result\Row => new Result\Row($row), $rows), $cursor);
        });
    }

    public function assignSharedCatalog(int $runId, int $catalogId, array $skus): bool
    {
        return $this->request(__FUNCTION__, function () use ($runId, $catalogId, $skus): bool {
            $run = $this->runData($runId);
            $profile = $this->profiles->versions((int) $run['profile_id'], (int) $run['revision']);
            return $this->sharedCatalog->assign($run, $profile, $catalogId, $skus);
        });
    }

    private function profileData(int $id): array
    {
        $profile = $this->profiles->get($id);
        $this->access->profile($profile);
        return $profile;
    }

    private function runData(int $id): array
    {
        $run = $this->history->summary($id);
        $this->profileData((int) $run['profile_id']);
        return $run;
    }

    private function object(#[\SensitiveParameter] string $json, int $limit = 16384): array
    {
        if (strlen($json) > $limit || !str_starts_with(ltrim($json), '{')) {
            throw new InvalidArgumentException('Supply a JSON object within the configuration size limit.');
        }
        try {
            return json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Supply a valid JSON configuration object.');
        }
    }

    private function request(string $operation, callable $work): mixed
    {
        try {
            return $this->journal->exchange($operation, $work);
        } catch (AuthorizationException $failure) {
            throw $failure;
        } catch (NoSuchEntityException) {
            throw new WebapiException(__('The requested exchange resource was not found.'), 0, 404);
        } catch (InvalidArgumentException $failure) {
            if (in_array($failure->getMessage(), ['Import profile not found.', 'Import run not found.'], true)) {
                throw new WebapiException(__('The requested exchange resource was not found.'), 0, 404);
            }
            if (in_array($failure->getMessage(), ['Website outside your import scope.',
                'Profile, website or inventory source outside your import scope.',
                'This operation requires access to all import profiles.'], true)) {
                throw new WebapiException(__('The requested exchange resource is outside your access scope.'), 0, 403);
            }
            throw new WebapiException(__('%1', $failure->getMessage()), 0, 400);
        } catch (Throwable $failure) {
            $this->logger->warning('Exchange operation could not complete ({type}).', ['type' => $failure::class]);
            throw new WebapiException(__('The exchange operation could not complete. Check Magento logs.'), 0, 500);
        }
    }
}
