<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use KramKit\ProductImport\Model\History;

class Reversal
{
    public function __construct(private readonly History $history)
    {
    }

    public function records(int $source, array $selection, array $profile): iterable
    {
        $run = $this->history->summary($source);
        if (
            (int)$run['profile_id'] !== $profile['id'] || (int)$run['revision'] !== $profile['revision']
            || !in_array($run['status'], ['completed','partial','cancelled','failed'], true)
            || $profile['mode'] === 'supplier'
        ) {
            throw new InvalidArgumentException('Select a finished product, catalog, price or inventory run with its original profile revision.');
        }
        $wanted = array_fill_keys($selection, true);
        ksort($wanted, SORT_NUMERIC);
        $cursor = 0;
        do {
            // Fetch sparse selections by primary key even when the last row is millions of positions away.
            $positions = array_keys(array_slice($wanted, 0, 200, true));
            $page = $this->history->slice($source, $cursor, 200, true, $positions);
            if ($positions && count($page) !== count($positions)) {
                throw new InvalidArgumentException('One or more selected report rows do not exist.');
            }
            foreach ($page as $row) {
                $cursor = $row['row'];
                if (!$row['applied'] && !$selection) {
                    continue;
                }
                unset($wanted[$cursor]);
                if ($profile['mode'] === 'catalog') {
                    if (!$row['applied'] || $row['action'] !== 'update' || empty($row['payload']['reversal'])) {
                        throw new InvalidArgumentException('Select only updates with reversible catalog snapshots. New products are retained.');
                    }
                    yield ['sku' => $row['sku'], 'snapshot' => $row['payload']['reversal'], 'original' => $cursor];
                    continue;
                }
                if (!$row['applied'] || $row['action'] !== 'update' || empty($row['payload']['product_id'])) {
                    throw new InvalidArgumentException('Select only applied updates with complete history. New products are never deleted.');
                }
                $fields = ['sku' => $row['sku']];
                $expected = [];
                foreach ($row['changes'] as $key => $values) {
                    if ($values['from'] === null || $values['from'] === '') {
                        throw new InvalidArgumentException('This selection would remove a value or source. Review it in Magento.');
                    }
                    $fields[$key] = $values['from'];
                    $expected[$key] = $values['to'];
                }
                if (isset($fields['qty']) || isset($fields['is_in_stock'])) {
                    $fields['source_code'] = $row['source_code'];
                    foreach (['qty','is_in_stock'] as $key) {
                        $fields[$key] ??= $row['payload']['stock'][$key];
                        $expected[$key] ??= $row['payload']['stock'][$key];
                    }
                }
                yield ['fields' => $fields,'expected' => $expected,'product_id' => $row['payload']['product_id'],'original' => $cursor];
            }
        } while ($selection ? $wanted : count($page) === 200);
    }

    public function check(array $task, array $plan): void
    {
        if ($plan['product_id'] !== $task['product_id']) {
            throw new InvalidArgumentException('The product identity changed after this import.');
        }
        foreach ($task['expected'] as $key => $value) {
            $current = $plan['changes'][$key]['from'] ?? null;
            if (!isset($plan['changes'][$key])) {
                $current = $task['fields'][$key];
            }
            if ($value !== $current) {
                throw new InvalidArgumentException('A later edit conflicts with this reversal. Check ' . $key . '.');
            }
        }
    }
}
