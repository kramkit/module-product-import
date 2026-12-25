<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Definition;
use Magento\Framework\App\ResourceConnection;

class ManagedProducts
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function missing(int $run, array $profile): iterable
    {
        $db = $this->resource->getConnection();
        $cursor = '';
        do {
            $query = $db->select()->from(['m' => $this->table()], 'sku')
                ->joinLeft(['r' => $this->resource->getTableName('kramkit_import_row')],
                    'r.run_id = ' . $run . ' AND r.target_sku = m.sku', [])
                ->where('m.profile_id = ?', $profile['id'])->where('m.store_id = 0')
                ->where('m.present = 1')->where('r.run_id IS NULL')->where('m.sku > ?', $cursor)
                ->order('m.sku ASC')->limit(500);
            $page = $db->fetchCol($query);
            foreach ($page as $sku) {
                $cursor = $sku;
                yield ['fields' => ['sku' => $sku, 'status' => '2'], 'missing' => true];
            }
        } while (count($page) === 500);
    }

    public function read(array $profile, string $sku, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from($this->table())->where('profile_id = ?', $profile['id'])
            ->where('store_id = ?', $profile['store_id'])->where('sku = ?', $sku)->forUpdate($lock));
        if ($row && $row['sku'] !== $sku) {
            throw new InvalidArgumentException('A managed SKU changed case or spelling. Check ownership before continuing.');
        }
        return $row ? ['id' => (int)$row['product_id']] + json_decode($row['state'], true, 8, JSON_THROW_ON_ERROR)
            : ['values' => [], 'disabled' => false];
    }

    public function protect(array $plan, array $fields, array $profile, array $state, bool $missing): array
    {
        if (isset($state['id']) && $state['id'] !== $plan['product_id']) {
            throw new InvalidArgumentException('A managed SKU was removed or reassigned. Review the product identity.');
        }
        $preserved = [];
        $lifecycle = $profile['manifest_column'] !== '';
        if ($profile['preserve_edits']) {
            foreach (array_intersect_key($fields, array_flip(Definition::PRODUCT)) as $key => $value) {
                if ($key === 'status' && $lifecycle) {
                    continue;
                }
                $change = $plan['changes'][$key] ?? null;
                $new = $change['to'] ?? $plan['after'][$key] ?? $value;
                if (in_array($key, ['price','weight'], true)) {
                    $new = rtrim(rtrim(number_format((float)$new, 6, '.', ''), '0'), '.');
                }
                $current = $change ? $change['from'] : $new;
                $last = $state['values'][$key] ?? null;
                if ($last !== null && $current !== $last && $current !== $new) {
                    unset($plan['changes'][$key]);
                    $preserved[] = $key;
                } else {
                    $state['values'][$key] = $new;
                }
            }
        }
        if ($lifecycle) {
            $state['disabled'] = $missing && isset($plan['changes']['status'])
                && $plan['changes']['status']['from'] === '1';
        }
        if ($plan['action'] === 'update' && !$plan['changes']) {
            $plan['action'] = 'unchanged';
        }
        $plan['managed'] = ['state' => $state, 'preserved' => $preserved, 'present' => $lifecycle && !$missing];
        return $plan;
    }

    public function remember(array $profile, array $plan): void
    {
        $db = $this->resource->getConnection();
        $state = $plan['managed']['state'];
        unset($state['id']);
        $id = $plan['product_id'] ?? $db->fetchOne($db->select()
            ->from($this->resource->getTableName('catalog_product_entity'), 'entity_id')->where('sku = ?', $plan['sku']));
        if (!$id) {
            throw new InvalidArgumentException('The new managed product was not saved.');
        }
        $db->insertOnDuplicate($this->table(), [
            'profile_id' => $profile['id'], 'store_id' => $profile['store_id'], 'sku' => $plan['sku'],
            'product_id' => $id, 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'present' => (int)$plan['managed']['present'],
        ], ['state','present','product_id']);
    }

    private function table(): string
    {
        return $this->resource->getTableName('kramkit_import_managed');
    }
}
