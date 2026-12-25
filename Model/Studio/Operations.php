<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Studio;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Fulfillment\Allocator;
use KramKit\ProductImport\Model\Fulfillment\Analytics;
use KramKit\ProductImport\Model\Fulfillment\Outbox;
use KramKit\ProductImport\Model\Fulfillment\Responses;
use KramKit\ProductImport\Model\History;
use KramKit\ProductImport\Model\Profiles;
use KramKit\ProductImport\Model\Supplier\Hub;

class Operations
{
    public const FULFILLMENT = ['allocate','dispatch','responses','reconcile','profit'];
    public const PROFILE = ['sample-file','repair','templates','template','versions','export','clone','restore-profile','inspect','migrate',
        'compare','cutover','trace','explain','rejected','reevaluate','cost-history','offers','correction'];

    public function __construct(
        private readonly \KramKit\ProductImport\Model\Runner $runner,
        private readonly Library $library,
        private readonly Evidence $evidence,
        private readonly Profiles $profiles,
        private readonly History $history,
        private readonly Hub $hub,
        private readonly Allocator $allocator,
        private readonly Analytics $analytics,
        private readonly Responses $responses,
        private readonly Outbox $outbox
    ) {
    }

    public function execute(string $action, int $id, array $options, array $input = []): array
    {
        $supplier = (string)($options['supplier'] ?? '');
        $website = (int)($options['website'] ?? 1);
        $page = max(1, (int)($options['page'] ?? 1));
        $version = (int)($options['version-id'] ?? 0);
        $revision = (int)($options['revision'] ?? 0);
        $filename = (string)($options['filename'] ?? '');
        if ($id <= 0 && !in_array($action, ['templates','template','inspect','migrate','trace','dispatch','responses','profit'], true)) {
            throw new InvalidArgumentException('Provide a positive ID.');
        }
        if ($action === 'reconcile' && !preg_match('/^\d{1,8}(?:\.\d{1,4})?$/D', (string)($options['qty'] ?? ''))) {
            throw new InvalidArgumentException('Enter an exact cumulative reconciled quantity.');
        }
        return match ($action) {
            'sample-file' => (new \KramKit\ProductImport\Model\Onboarding\ProfileSample())->generate(
                $revision ? (new \KramKit\ProductImport\Model\Definition())->normalize($this->profiles->versions($id, $revision))
                    : $this->profiles->get($id)
            ),
            'templates' => array_map(static fn ($entry) => $entry['profile']['name'], $this->library->templates()),
            'template' => $this->library->templates()[$options['template'] ?? '']
                ?? throw new InvalidArgumentException('Choose a listed template code.'),
            'versions' => $this->profiles->versions($id, $revision),
            'export' => $this->library->export($id, $revision),
            'clone' => $this->library->copy($id, $filename, (string)($options['name'] ?? ''), $revision),
            'restore-profile' => $this->library->restore($id, $revision, (int)($options['current'] ?? 0)),
            'inspect' => $this->library->inspect($input),
            'migrate' => $this->library->migrate($input),
            'compare' => $this->evidence->compare($id),
            'cutover' => $this->library->cutover($id, (int)($options['reviewed'] ?? 0)),
            'trace' => $this->history->trace((string)($options['sku'] ?? ''), (int)($options['before'] ?? 0)),
            'explain' => $this->evidence->explain($id, (int)($options['position'] ?? 0)),
            'repair' => $this->runner->repair($id, (string)($options['actor'] ?? 'cli'), $input),
            'rejected' => $this->evidence->rejected($id, $page),
            'reevaluate' => $this->hub->reevaluate($id),
            'cost-history' => $this->hub->history($id, $supplier, 50, isset($options['before']) ? (int)$options['before'] : null),
            'offers' => $this->hub->historicalOffers($id, $supplier, $version, ($page - 1) * 500),
            'correction' => $this->correctionPage($id, $supplier, $version, (int)($options['next-version'] ?? 0), $page),
            'allocate' => $this->allocator->allocate($id),
            'dispatch' => $this->outbox->dispatch($website, $supplier),
            'responses' => $this->responses->import($website, $supplier, (string)($options['inbox'] ?? '')),
            'reconcile' => $this->responses->reconcile($website, $supplier, (string)($options['purchase'] ?? ''), $id,
                (float)$options['qty'], (string)($options['evidence'] ?? '')),
            'profit' => $this->analytics->report($website, (int)($options['days'] ?? 30), (string)($options['country'] ?? '')),
            default => throw new InvalidArgumentException('Unknown operation.'),
        };
    }

    private function correctionPage(int $id, string $supplier, int $version, int $next, int $page): array
    {
        $rows = [];
        $start = ($page - 1) * 500;
        foreach ($this->hub->correctionRecords($id, $supplier, $version, $next, $start) as $row) {
            if (count($rows) === 500) {
                return ['records' => $rows, 'next_page' => $page + 1];
            }
            $rows[] = $row;
        }
        return ['records' => $rows, 'next_page' => null];
    }
}
