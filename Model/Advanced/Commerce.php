<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;
use Magento\Catalog\Api\Data\TierPriceInterfaceFactory;
use Magento\Catalog\Api\TierPriceStorageInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory;
use Magento\InventoryApi\Api\GetSourceItemsBySkuInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryApi\Api\SourceRepositoryInterface;
use Magento\Store\Api\WebsiteRepositoryInterface;

class Commerce
{
    public const FIELDS = ['qty', 'is_in_stock', 'source_code', 'tier_prices', 'tier_price_website',
        'tier_price_customer_group', 'tier_price_qty', 'tier_price', 'tier_price_value', 'tier_price_value_type'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly WebsiteRepositoryInterface $websites,
        private readonly SourceRepositoryInterface $sources,
        private readonly GetSourceItemsBySkuInterface $sourceItems,
        private readonly SourceItemInterfaceFactory $sourceItemFactory,
        private readonly SourceItemsSaveInterface $saveSourceItems,
        private readonly TierPriceStorageInterface $tiers,
        private readonly TierPriceInterfaceFactory $tierFactory
    ) {
    }

    public function inspect(array $fields, array $row, array $profile, array &$changes): array
    {
        $inventory = $this->inventory($fields, $row, $profile, $changes);
        $tiers = $this->tierPrices($fields, $row, $profile, $changes);
        return ['inventory' => $inventory, 'tiers' => $tiers];
    }

    public function save(string $sku, array $plan): void
    {
        if ($plan['inventory']) {
            $stock = $plan['inventory'];
            $item = $this->sourceItemFactory->create();
            $item->setSku($sku);
            $item->setSourceCode($stock['source']);
            $item->setQuantity((float) $stock['qty']);
            $item->setStatus($stock['status']);
            $this->saveSourceItems->execute([$item]);
        }
        if ($plan['tiers']) {
            $prices = [];
            foreach ($plan['tiers'] as $tier) {
                $prices[] = $this->tierFactory->create()->setSku($sku)->setWebsiteId($tier['website'])
                    ->setCustomerGroup($tier['group'])->setQuantity((float) $tier['qty'])
                    ->setPriceType($tier['type'])->setPrice((float) $tier['price']);
            }
            if ($this->tiers->update($prices) !== []) {
                throw new InvalidArgumentException('Magento rejected a tier price.');
            }
        }
    }

    public function checkPrice(?string $old, string $new, array $profile, string $field): void
    {
        $percent = (int) ($profile['max_price_change'] ?? 0);
        if ($percent && $old !== null && abs((float) $new - (float) $old) * 100 > abs((float) $old) * $percent + 0.0000001) {
            throw new InvalidArgumentException('The ' . $field . ' change exceeds the profile percentage limit.');
        }
    }

    private function inventory(array $fields, array $row, array $profile, array &$changes): array
    {
        if (!isset($fields['qty'])) {
            if (isset($fields['source_code']) || isset($fields['is_in_stock'])) {
                throw new InvalidArgumentException('Supply qty with the inventory source or stock status.');
            }
            return [];
        }
        if ($row['store'] || !in_array($row['type'], ['simple', 'virtual', 'downloadable'], true)) {
            throw new InvalidArgumentException('Inventory quantities require an admin-scope simple, virtual or downloadable product.');
        }
        $sourceCode = $fields['source_code'] ?? ($profile['default_source'] ?? 'default');
        try {
            $source = $this->sources->get($sourceCode);
            if ($source->getSourceCode() !== $sourceCode || !$source->isEnabled()) {
                throw new InvalidArgumentException('Use the exact code of an enabled inventory source.');
            }
        } catch (NoSuchEntityException $exception) {
            throw new InvalidArgumentException('Use the exact code of an enabled inventory source.', 0, $exception);
        }
        $qty = Values::decimal($fields['qty'], 'qty', 8);
        $status = isset($fields['is_in_stock']) ? Values::bool($fields['is_in_stock'], 'is_in_stock') : (int) ($qty !== '0');
        $beforeQty = $beforeStatus = null;
        foreach ($row['product'] ? $this->sourceItems->execute($row['sku']) : [] as $item) {
            if ($item->getSourceCode() === $sourceCode) {
                $beforeQty = (float) $item->getQuantity() < 0 ? (string) $item->getQuantity()
                    : Values::decimal(number_format((float) $item->getQuantity(), 4, '.', ''), 'current qty', 8);
                $beforeStatus = (int) $item->getStatus();
                break;
            }
        }
        Values::change($changes, 'qty', $beforeQty, $qty);
        Values::change($changes, 'is_in_stock', $beforeStatus, $status);
        return isset($changes['qty']) || isset($changes['is_in_stock']) ? ['source' => $sourceCode, 'qty' => $qty, 'status' => $status] : [];
    }

    private function tierPrices(array $fields, array $row, array $profile, array &$changes): array
    {
        $input = isset($fields['tier_prices']) ? Values::objects($fields['tier_prices'], 'tier_prices') : [];
        $standard = array_intersect_key($fields, array_flip(['tier_price_website', 'tier_price_customer_group',
            'tier_price_qty', 'tier_price', 'tier_price_value', 'tier_price_value_type']));
        if ($standard) {
            $input[] = ['website' => $fields['tier_price_website'] ?? 'all',
                'group' => $fields['tier_price_customer_group'] ?? 'ALL GROUPS', 'qty' => $fields['tier_price_qty'] ?? '',
                'price' => $fields['tier_price'] ?? $fields['tier_price_value'] ?? '', 'type' => $fields['tier_price_value_type'] ?? 'fixed'];
        }
        if (!$input) {
            return [];
        }
        if ($row['store'] || !in_array($row['type'], ['simple', 'virtual', 'downloadable', 'bundle'], true)) {
            throw new InvalidArgumentException('Tier prices require admin scope and a compatible product type.');
        }
        $current = [];
        foreach ($row['product'] ? $this->tiers->get([$row['sku']]) : [] as $entry) {
            $entryRow = ['website' => (int) $entry->getWebsiteId(), 'group' => $this->customerGroup((string) $entry->getCustomerGroup()),
                'qty' => Values::decimal((string) $entry->getQuantity(), 'tier quantity', 8), 'type' => $entry->getPriceType(),
                'price' => Values::decimal((string) $entry->getPrice(), 'tier price', 12, 6)];
            $current[$this->tierKey($entryRow)] = $entryRow;
        }
        $seen = $from = $to = $write = [];
        foreach ($input as $entry) {
            $site = (string) ($entry['website'] ?? 'all');
            $website = $this->tierWebsite($site, $row['websites']);
            $group = $this->customerGroup((string) ($entry['group'] ?? 'ALL GROUPS'));
            $qty = Values::decimal((string) ($entry['qty'] ?? ''), 'tier quantity', 8);
            $price = Values::decimal((string) ($entry['price'] ?? ''), 'tier price', 12, 6);
            $type = match (strtolower((string) ($entry['type'] ?? 'fixed'))) {
                'fixed' => 'fixed',
                'discount', 'percent', 'percentage' => 'discount',
                default => throw new InvalidArgumentException('Use fixed or discount for the tier price type.'),
            };
            $percent = $type === 'discount';
            if (
                $qty === '0' || ($row['type'] === 'bundle' && !$percent) || ($percent && (float) $price > 100)
                || (!$percent && $price === '0' && empty($profile['allow_zero_price']))
            ) {
                throw new InvalidArgumentException('Check the tier price, quantity and product type limits.');
            }
            $target = ['website' => $website, 'group' => $group, 'qty' => $qty, 'type' => $type, 'price' => $price];
            $key = $this->tierKey($target);
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Tier prices must have unique website, customer group and quantity combinations.');
            }
            $seen[$key] = true;
            $before = $current[$key] ?? null;
            if ($before !== null && $before['type'] === $type) {
                $this->checkPrice($before['price'], $price, $profile, 'tier price');
            } elseif ($before !== null) {
                throw new InvalidArgumentException('An existing tier price must retain its price type.');
            }
            $from[] = $before;
            $to[] = $target;
            if ($before !== $target) {
                $write[] = $target;
            }
        }
        Values::change($changes, 'tier_prices', $from, $to);
        return $write;
    }

    private function tierKey(array $tier): string
    {
        return Values::json([$tier['website'], strtolower($tier['group']), $tier['qty']]);
    }

    private function tierWebsite(string $value, array $assigned): int
    {
        if (in_array(strtolower($value), ['all', 'all websites', '0'], true)) {
            return 0;
        }
        if (!(bool) $this->config->getValue('catalog/price/scope')) {
            throw new InvalidArgumentException('Website-specific tier prices require website price scope.');
        }
        try {
            $website = $this->websites->get($value);
        } catch (NoSuchEntityException $exception) {
            throw new InvalidArgumentException('Use an assigned website code for tier pricing.', 0, $exception);
        }
        if ($website->getCode() !== $value || !in_array((int) $website->getId(), $assigned, true)) {
            throw new InvalidArgumentException('Use the exact code of an assigned website for tier pricing.');
        }
        return (int) $website->getId();
    }

    private function customerGroup(string $group): string
    {
        if (in_array(strtolower($group), ['all', 'all groups'], true)) {
            return 'ALL GROUPS';
        }
        $db = $this->resource->getConnection();
        $code = $db->fetchOne($db->select()->from($this->resource->getTableName('customer_group'), 'customer_group_code')
            ->where('customer_group_code = ?', $group));
        if ($code !== $group) {
            throw new InvalidArgumentException('Use an exact Magento customer group name for the tier price.');
        }
        return $group;
    }
}
