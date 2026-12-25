<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Insight;

use KramKit\ProductImport\Model\History;
use Magento\Catalog\Model\Category;
use Magento\Framework\App\ResourceConnection;

class Review
{
    public function __construct(private readonly History $history, private readonly ResourceConnection $resource)
    {
    }

    public function sample(array $rows, array $attributes): array
    {
        $db = $this->resource->getConnection();
        $terms = [];
        foreach ($rows as $row) {
            foreach ($row as $value) {
                if (count($terms) < 1000 && strlen($value) <= 128 && trim($value) !== '') {
                    $terms[trim($value)] = true;
                }
            }
        }
        if (!$terms) {
            return [];
        }
        $values = array_map('strval', array_keys($terms));
        $known = [];
        $table = $this->resource->getTableName(...);
        $skus = $db->fetchCol($db->select()->from($table('catalog_product_entity'), 'sku')->where('sku IN (?)', $values));
        foreach ($skus as $sku) {
            $known[$sku][] = 'sku';
        }
        $labels = $db->select()->from(['v' => $table('eav_attribute_option_value')], 'value')
            ->join(['o' => $table('eav_attribute_option')], 'o.option_id=v.option_id', [])
            ->join(['a' => $table('eav_attribute')], 'a.attribute_id=o.attribute_id', 'attribute_code')
            ->join(['t' => $table('eav_entity_type')], 'a.entity_type_id=t.entity_type_id', [])
            ->where('t.entity_type_code = ?', 'catalog_product')->where('v.store_id = 0')
            ->where('v.value IN (?)', $values)->limit(2000);
        foreach ($db->fetchAll($labels) as $label) {
            if (isset($attributes[$label['attribute_code']])) {
                $known[$label['value']][] = $label['attribute_code'];
            }
        }
        $names = $db->select()->from(['v' => $table('catalog_category_entity_varchar')], 'value')
            ->join(['a' => $table('eav_attribute')], 'a.attribute_id=v.attribute_id', [])
            ->join(['t' => $table('eav_entity_type')], 'a.entity_type_id=t.entity_type_id', [])
            ->where('t.entity_type_code = ?', Category::ENTITY)->where('a.attribute_code = ?', 'name')
            ->where('v.store_id = 0')->where('v.value IN (?)', $values)->limit(1000);
        foreach ($db->fetchCol($names) as $name) {
            $known[$name][] = 'categories';
        }
        return Advice::columns($rows, $known);
    }

    public function drift(array $sample, array $profile): array
    {
        $mode = $profile['mode'] === 'update' && $profile['store_id'] ? 'store' : $profile['mode'];
        $lost = array_diff($profile['mapping'], $sample['columns']);
        $available = array_diff($sample['columns'], $profile['mapping']);
        $proposals = [];
        foreach ($lost as $field => $old) {
            $candidates = [];
            $match = $sample['suggestions'][$mode][$field] ?? null;
            if (in_array($match, $available, true)) {
                $candidates[] = $match;
            }
            foreach ($sample['insights'] as $hint) {
                if (isset($hint['matches'][$field]) && in_array($hint['source'], $available, true)) {
                    $candidates[] = $hint['source'];
                }
            }
            $proposals[] = ['field' => $field, 'missing' => $old, 'candidates' => array_values(array_unique($candidates))];
        }
        return $proposals;
    }

    public function annotate(array $run, array $rows): array
    {
        foreach ($rows as &$row) {
            if (!empty($row['error'])) {
                $row['warnings'][] = Advice::explain($row['error']);
                continue;
            }
            $targets = array_intersect_key($row['changes'] ?? [], ['price' => true, 'qty' => true]);
            if (!$targets || ($row['sku'] ?? '') === '') {
                continue;
            }
            $traces = $this->history->trace($row['sku'], (int)$run['id'], 100);
            foreach ($targets as $field => $change) {
                $values = [];
                foreach ($traces as $trace) {
                    $prior = $trace['report'];
                    if ($trace['applied'] && (int)$trace['profile_id'] === (int)$run['profile_id']
                        && ($field !== 'qty' || $prior['source_code'] === $row['source_code'])
                        && is_numeric($prior['changes'][$field]['to'] ?? null)) {
                        $values[] = (float)$prior['changes'][$field]['to'];
                        if (count($values) === 12) {
                            break;
                        }
                    }
                }
                if (is_numeric($change['to'] ?? null)) {
                    $median = Advice::unusual($values, (float)$change['to'], $field === 'price' ? 0.25 : 0.75);
                    if ($median !== null) {
                        $row['history_flags'][$field] = ['median' => $median, 'samples' => count($values)];
                    }
                }
            }
        }
        unset($row);
        return $rows;
    }
}
