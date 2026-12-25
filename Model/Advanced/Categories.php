<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

class Categories
{
    public function __construct(
        private readonly CategoryRepositoryInterface $categories,
        private readonly CategoryFactory $categoryFactory,
        private readonly CollectionFactory $collections,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function inspect(
        string $input,
        array $websites,
        int $preferredWebsite,
        bool $create,
        array $existing,
        array &$changes,
        ?string $explicitAction = null
    ): array {
        if ($input === '') {
            return [];
        }
        if ($explicitAction === 'unassign' && $create) {
            throw new InvalidArgumentException('Category unassignment cannot create categories.');
        }
        $roots = [];
        foreach ($websites as $websiteId) {
            $root = (int) $this->stores->getWebsite($websiteId)->getDefaultGroup()->getRootCategoryId();
            $roots[$websiteId] = [$root, (string) $this->categories->get($root, 0)->getName()];
        }
        $plans = [];
        $before = $after = $requested = [];
        foreach (Values::list($input) as $path) {
            $parts = Values::list($path, '/');
            if (count($parts) > 12) {
                throw new InvalidArgumentException('Category paths can contain up to 12 levels.');
            }
            $named = [];
            foreach ($roots as $candidate) {
                if ($parts[0] === $candidate[1]) {
                    $named[$candidate[0]] = $candidate;
                }
            }
            if (count($named) > 1) {
                throw new InvalidArgumentException('Category root names must identify one storefront root. Use a relative path for the selected website.');
            }
            $root = $roots[$preferredWebsite] ?? reset($roots);
            if ($named) {
                $root = reset($named);
                array_shift($parts);
            }
            if (!$root || !$parts) {
                throw new InvalidArgumentException('Supply a category below an assigned website root.');
            }
            $parent = $root[0];
            $nodes = [];
            foreach ($parts as $part) {
                Values::text($part, 'category name');
                if ($part === '.' || $part === '..') {
                    throw new InvalidArgumentException('Supply exact category names separated by slashes.');
                }
                $node = $parent ? $this->child($parent, $part) : 0;
                if (!$node && !$create) {
                    throw new InvalidArgumentException($explicitAction === 'unassign' ? 'A category path to unassign could not be found.'
                        : 'A category path is missing. Set create_categories=1 to create it.');
                }
                if (!$node && !preg_match('/[\pL\pN]/u', $part)) {
                    throw new InvalidArgumentException('A new category name must contain letters or digits.');
                }
                $nodes[] = ['name' => $part, 'id' => $node];
                $parent = $node;
            }
            $key = $root[1] . '/' . implode('/', $parts);
            if (isset($plans[$key])) {
                throw new InvalidArgumentException('Category paths must be unique.');
            }
            if ($parent && isset($requested[$parent])) {
                throw new InvalidArgumentException('Category paths must resolve to distinct categories.');
            }
            $plans[$key] = ['root' => $root[0], 'nodes' => $nodes];
            $requested[$parent ?: $key] = $parent ?: $key;
            if ($parent && in_array($parent, $existing, true)) {
                $before[] = $key;
            }
            $after[] = $key;
        }
        $action = $explicitAction ?? 'append';
        $current = $existing ? array_combine($existing, $existing) : [];
        $desired = Assignments::update($action, $current, $requested);
        if ($explicitAction !== null) {
            ksort($current, SORT_NATURAL);
            ksort($desired, SORT_NATURAL);
            $before = array_values($current);
            $after = array_values($desired);
        }
        Values::change($changes, 'categories', $before, $after);
        return ['action' => $action, 'paths' => $action === 'unassign' ? [] : $plans,
            'remove' => array_keys(array_diff_key($current, $desired))];
    }

    public function provision(array $paths): array
    {
        $ids = [];
        foreach ($paths as $path) {
            $parent = $path['root'];
            foreach ($path['nodes'] as $node) {
                $id = $this->child($parent, $node['name']);
                if ($node['id'] && $node['id'] !== $id) {
                    throw new InvalidArgumentException('A category changed after preview.');
                }
                if (!$id) {
                    $category = $this->categoryFactory->create();
                    $category->setStoreId(0)->setName($node['name'])->setParentId($parent)
                        ->setIsActive(true)->setIncludeInMenu(true);
                    $id = (int) $this->categories->save($category)->getId();
                }
                if (!$id) {
                    throw new InvalidArgumentException('Magento did not persist the requested category.');
                }
                $parent = $id;
            }
            $ids[] = $parent;
        }
        return $ids;
    }

    private function child(int $parent, string $name): int
    {
        $collection = $this->collections->create();
        $collection->setStoreId(0)->addFieldToFilter('parent_id', $parent)
            ->addAttributeToSelect('name')->addAttributeToFilter('name', ['eq' => $name])->setPageSize(2);
        $children = array_values($collection->getItems());
        if (count($children) > 1 || ($children && $children[0]->getName() !== $name)) {
            throw new InvalidArgumentException('Match an unambiguous category name exactly, including case.');
        }
        return $children ? (int) $children[0]->getId() : 0;
    }
}
