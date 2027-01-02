<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Console;

use InvalidArgumentException;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Mutex;
use KramKit\ProductImport\Model\Supplier\Hub;
use KramKit\ProductImport\Model\Runner;
use KramKit\ProductImport\Model\Studio\Operations;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ImportCommand extends Command
{
    private const MAX_PROFILE_BYTES = 2_097_152;

    public function __construct(
        private readonly State $state,
        private readonly Profiles $profiles,
        private readonly History $history,
        private readonly Hub $hub,
        private readonly Mutex $mutex,
        private readonly Operations $operations,
        private readonly \KramKit\ProductImport\Model\Exchange\Delivery $delivery,
        private readonly Runner $runner
    ) {
        parent::__construct('kramkit:import');
    }

    protected function configure(): void
    {
        $this->setDescription('Manage product import profiles, preview changes and apply reviewed snapshots.')
            ->addArgument('operation', InputArgument::REQUIRED, 'list, save, show, preview, apply, undo, history, report, jobs, work, pause, resume, cancel, policies, policy-save, suppliers or forecast')
            ->addArgument('id', InputArgument::OPTIONAL, 'Profile ID, or a run ID for report')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Local profile JSON for save')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Migration or connector input format')
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Configured connector alias')
            ->addOption('options', null, InputOption::VALUE_REQUIRED, 'Local JSON file with conversion or pull options')
            ->addOption('feed', null, InputOption::VALUE_REQUIRED, 'Product Feed ID')
            ->addOption('feed-run', null, InputOption::VALUE_REQUIRED, 'Published Product Feed run')
            ->addOption('preview', null, InputOption::VALUE_REQUIRED, 'Approved preview run ID for apply')
            ->addOption('csv', null, InputOption::VALUE_NONE, 'Write the report as CSV')
            ->addOption('queue', null, InputOption::VALUE_NONE, 'Queue preview, apply or undo')
            ->addOption('rows', null, InputOption::VALUE_REQUIRED, 'Comma-separated positions for an undo preview')
            ->addOption('page', null, InputOption::VALUE_REQUIRED, 'Report page, starting at 1', '1')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED, 'Exact SKU for the forecast')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Inventory source', 'default')
            ->addOption('website', null, InputOption::VALUE_REQUIRED, 'Website ID', '1')
            ->addOption('qty', null, InputOption::VALUE_REQUIRED, 'Proposed physical quantity')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Profile revision')
            ->addOption('current', null, InputOption::VALUE_REQUIRED, 'Current revision for restore')
            ->addOption('reviewed', null, InputOption::VALUE_REQUIRED, 'Most recent shadow run')
            ->addOption('filename', null, InputOption::VALUE_REQUIRED, 'New inbox filename')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Cloned profile name')
            ->addOption('template', null, InputOption::VALUE_REQUIRED, 'Template code')
            ->addOption('before', null, InputOption::VALUE_REQUIRED, 'Earlier than this run or version')
            ->addOption('position', null, InputOption::VALUE_REQUIRED, 'Record position')
            ->addOption('supplier', null, InputOption::VALUE_REQUIRED, 'Supplier code')
            ->addOption('version-id', null, InputOption::VALUE_REQUIRED, 'Historical snapshot version')
            ->addOption('next-version', null, InputOption::VALUE_REQUIRED, 'Higher correction version')
            ->addOption('inbox', null, InputOption::VALUE_REQUIRED, 'Private response filename')
            ->addOption('purchase', null, InputOption::VALUE_REQUIRED, 'Purchase order reference')
            ->addOption('evidence', null, InputOption::VALUE_REQUIRED, 'Reconciliation reference')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Analytics period')
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'Delivery country code')
            ->setHelp('Exchange commands include convert, pull and feed. Additional commands include ' . implode(', ', [...Operations::PROFILE, ...Operations::FULFILLMENT])
                . '. Preview never writes products. Apply requires the profile ID and --preview=RUN_ID. See docs/Merchant.md.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $streamed = false;
        try {
            $action = $input->getArgument('operation');
            $id = (string)$input->getArgument('id');
            $file = $input->getOption('file');
            $preview = $input->getOption('preview');
            $csv = $input->getOption('csv');
            $queue = $input->getOption('queue');
            $rows = $input->getOption('rows');
            if (
                ($queue && !in_array($action, ['preview','apply','undo'], true)) || ($rows !== null && $action !== 'undo')
                || !$this->validId($input->getOption('page'))
                || ($action !== 'repair' && in_array($action, ['save','policy-save','inspect','migrate','convert'], true) !== ($file !== null)) || ($action === 'apply') !== ($preview !== null)
                || ($csv && $action !== 'report') || ($preview !== null && !$this->validId($preview))
                || ($id !== '' && !$this->validId($id))
            ) {
                throw new InvalidArgumentException('Check the command options with kramkit:import --help.');
            }
            $streamed = $action === 'correction';
            $result = $this->state->emulateAreaCode(Area::AREA_ADMINHTML, function () use ($action, $file, $id, $preview, $csv, $input, $rows, $queue) {
                if (in_array($action, ['convert','pull','feed'], true)) {
                    $revision = (string)$input->getOption('revision');
                    if (!$this->validId($id) || !$this->validId($revision)) {
                        throw new InvalidArgumentException('Specify the profile ID and its current --revision.');
                    }
                    $options = $input->getOption('options');
                    $config = $options === null ? [] : $this->definition($options);
                    return match ($action) {
                        'convert' => $this->delivery->convert((int)$id, (int)$revision, (string)$input->getOption('format'), $file, $config),
                        'pull' => $this->delivery->pull((int)$id, (int)$revision, (string)$input->getOption('connection'), $config),
                        'feed' => $this->delivery->feed((int)$id, (int)$revision, (int)$input->getOption('feed'), (int)$input->getOption('feed-run'))
                    };
                }
                if ($action === 'correction') {
                    $delimiter = '[';
                    foreach (
                        $this->hub->correctionRecords(
                            (int)$id,
                            (string)$input->getOption('supplier'),
                            (int)$input->getOption('version-id'),
                            (int)$input->getOption('next-version')
                        ) as $row
                    ) {
                        fwrite(STDOUT, $delimiter . json_encode($row, JSON_THROW_ON_ERROR));
                        $delimiter = ',';
                    }
                    fwrite(STDOUT, ($delimiter === '[' ? '[' : '') . "]\n");
                    return [];
                }
                if (in_array($action, [...Operations::PROFILE, ...Operations::FULFILLMENT], true)) {
                    if ($action === 'repair' && $file) {
                        $handle = \KramKit\ProductImport\Model\Feed\LocalFile::open($file, 4194304);
                        try {
                            $patches = (new \KramKit\ProductImport\Model\Feed\Reader())->read(stream_get_contents($handle), 'csv');
                        } finally {
                            fclose($handle);
                        }
                        if (!$patches) {
                            throw new InvalidArgumentException('Provide corrections with a _row column.');
                        }
                        return $this->runner->repair((int)$id, 'cli', $patches);
                    }
                    return $this->operations->execute($action, (int)$id, $input->getOptions(), $file ? $this->definition($file) : []);
                }
                return match (true) {
                    $action === 'list' && $id === '' => $this->profiles->all(),
                    $action === 'save' && $id === '' => $this->profiles->save($this->definition($file), true),
                    $action === 'history' => $this->history->recent((int)$id),
                    $action === 'jobs' && $id === '' => $this->history->pending(100),
                    $action === 'policies' && $id === '' => $this->hub->all(),
                    $action === 'suppliers' && $id === '' => $this->hub->overview(),
                    $action === 'policy-save' && $id === '' => $this->savePolicy($this->definition($file)),
                    $action === 'forecast' && $id === '' => $this->forecast($input),
                    $id === '' => throw new InvalidArgumentException('Provide a profile or run ID.'),
                    $action === 'show' => $this->profiles->get((int)$id),
                    $action === 'preview' => $this->runner->preview((int)$id, 'cli', $queue),
                    $action === 'apply' => $this->runner->apply((int)$id, (int)$preview, 'cli', $queue),
                    $action === 'work' => $this->runner->work((int)$id),
                    in_array($action, ['pause','cancel','resume'], true) => $this->runner->control((int)$id, $action),
                    $action === 'undo' => $this->runner->undo((int)$id, $rows === null ? [] : explode(',', $rows), 'cli', $queue),
                    $action === 'report' => $csv ? $this->streamCsv((int)$id)
                        : $this->history->get((int)$id, (int)$input->getOption('page')),
                    default => throw new InvalidArgumentException('Unknown operation. See kramkit:import --help.'),
                };
            });
            if (!$csv && !$streamed) {
                $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
                    | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
            }
            return in_array($action, ['preview', 'apply', 'undo', 'work', 'repair'], true)
                && !in_array($result['status'], ['ready', 'compared', 'completed', 'running', 'skipped', 'queued'], true) ? 2 : 0;
        } catch (InvalidArgumentException | \JsonException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return 1;
        }
    }

    private function savePolicy(array $policy): array
    {
        return $this->mutex->exclusive(fn () => $this->mutex->exclusive(
            fn () => $this->hub->save($policy),
            'policy_' . (int)($policy['id'] ?? 0)
        ));
    }

    private function forecast(InputInterface $input): array
    {
        if (
            !$this->validId($input->getOption('website')) || !preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D', (string)$input->getOption('qty'))
            || trim((string)$input->getOption('sku')) === ''
        ) {
            throw new InvalidArgumentException('Provide --sku, --qty, --source and a valid --website.');
        }
        return $this->hub->forecast(
            $input->getOption('sku'),
            $input->getOption('source'),
            (float)$input->getOption('qty'),
            (int)$input->getOption('website')
        );
    }

    private function streamCsv(int $id): void
    {
        $this->history->writeCsv($id, STDOUT);
    }

    private function validId(string $value): bool
    {
        return (bool)preg_match('/^[1-9]\d{0,9}$/D', $value);
    }

    private function definition(string $path): array
    {
        if (!stream_is_local($path) || !is_file($path) || !is_readable($path)
            || filesize($path) > self::MAX_PROFILE_BYTES) {
            throw new InvalidArgumentException('Use a readable local JSON profile of up to 2 MiB.');
        }
        $json = @file_get_contents($path, false, null, 0, self::MAX_PROFILE_BYTES + 1);
        if ($json === false || strlen($json) > self::MAX_PROFILE_BYTES) {
            throw new InvalidArgumentException('Use a readable local JSON profile of up to 2 MiB.');
        }
        $profile = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($profile) || array_is_list($profile)) {
            throw new InvalidArgumentException('Provide a JSON object with the profile settings.');
        }
        return $profile;
    }
}
