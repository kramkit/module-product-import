<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\ResourceConnection;

class Identity
{
    public function __construct(private readonly ResourceConnection $resource, private readonly Product $products)
    {
    }

    public function resolve(array $records, string $code, bool $lock = false, bool $create = false): array
    {
        if ($code === 'sku' || !$records) {
            return $records;
        }
        $db = $this->resource->getConnection();
        $link = $this->products->getLinkField();
        $query = $db->select()->from(['p' => $this->products->getEntityTable()], ['sku'])->forUpdate($lock);
        $keys = explode('+', $code);
        $explicit = $create || count($keys) > 1;
        $tuples = [];
        foreach ($records as $n => $record) {
            foreach ($keys as $key) {
                $value = $record[$explicit ? $key : 'sku'] ?? '';
                if ($value === '' || $value === '__EMPTY__VALUE__' || mb_strlen($value) > 255
                    || ($code === 'entity_id' && !preg_match('/^[1-9][0-9]{0,9}$/D', $value))) {
                    throw new InvalidArgumentException('Supply every exact identity value. Check ' . $key . '.');
                }
                $tuples[$n][] = $value;
            }
        }
        if ($code === 'entity_id') {
            $query->columns(['key0' => 'p.entity_id'])->where('p.entity_id IN (?)', array_column($tuples, 0));
        } else {
            foreach ($keys as $n => $key) {
                $attribute = $this->products->getAttribute($key);
                if (!$attribute || !$attribute->isScopeGlobal() || $attribute->getBackendType() !== 'varchar'
                    || $attribute->getFrontendInput() !== 'text' || ($create && !$attribute->getIsUserDefined())) {
                    throw new InvalidArgumentException('Choose global product text attributes. Creation requires custom attributes.');
                }
                $alias = 'v' . $n;
                $query->join([$alias => $attribute->getBackendTable()], "p.$link = $alias.$link",
                    ['key' . $n => 'value'])->where("$alias.attribute_id = ?", (int)$attribute->getId())
                    ->where("$alias.store_id = 0")->where("$alias.value IN (?)", array_unique(array_column($tuples, $n)));
            }
        }
        $found = [];
        foreach ($db->fetchAll($query) as $row) {
            $sku = $row['sku'];
            unset($row['sku']);
            $found[json_encode(array_map('strval', array_values($row)), JSON_THROW_ON_ERROR)][] = $sku;
        }
        foreach ($records as $n => &$record) {
            $matches = $found[json_encode($tuples[$n], JSON_THROW_ON_ERROR)] ?? [];
            if ($explicit && ($record['sku'] ?? '') !== ($matches[0] ?? null)) {
                // Resolve collisions using the Magento column collation, including case and accent variants.
                if (empty($record['sku']) || $db->fetchOne($db->select()->from($this->products->getEntityTable(), 'entity_id')
                    ->where('sku = ?', $record['sku'])->limit(1)->forUpdate($lock))) {
                    throw new InvalidArgumentException('A different product already owns the proposed SKU.');
                }
                if ($create && !$matches) {
                    $collision = clone $query;
                    foreach ($tuples[$n] as $index => $value) {
                        $collision->where('v' . $index . '.value = ?', $value);
                    }
                    if ($db->fetchRow($collision->limit(1))) {
                        throw new InvalidArgumentException('Check identifier case and accents against the existing product.');
                    }
                    continue;
                }
            }
            if (count($matches) !== 1) {
                throw new InvalidArgumentException('Every identifier must match exactly one product without a conflicting SKU. Check ' . $code . '.');
            }
            $record['sku'] = $matches[0];
            if ($explicit) {
                foreach ($keys as $key) {
                    unset($record[$key]);
                }
            }
        }
        return $records;
    }
}
