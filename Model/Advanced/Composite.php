<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use Closure;
use InvalidArgumentException;
use Magento\Bundle\Api\Data\LinkInterfaceFactory as BundleLinkFactory;
use Magento\Bundle\Api\Data\OptionInterfaceFactory as BundleOptionFactory;
use Magento\Bundle\Api\ProductLinkManagementInterface as BundleLinks;
use Magento\Bundle\Api\ProductOptionRepositoryInterface as BundleOptions;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Downloadable\Api\Data\LinkInterfaceFactory as DownloadLinkFactory;
use Magento\Downloadable\Api\Data\SampleInterfaceFactory;
use Magento\Downloadable\Api\LinkRepositoryInterface as DownloadLinks;
use Magento\Downloadable\Api\SampleRepositoryInterface;
use Magento\Downloadable\Model\Url\DomainValidator;

class Composite
{
    public const FIELDS = ['bundle_values', 'downloadable_links', 'downloadable_samples'];

    public function __construct(
        private readonly Relations $relations,
        private readonly ProductRepositoryInterface $products,
        private readonly BundleOptions $bundleOptions,
        private readonly BundleLinks $bundleLinks,
        private readonly BundleOptionFactory $bundleOptionFactory,
        private readonly BundleLinkFactory $bundleLinkFactory,
        private readonly DownloadLinks $downloads,
        private readonly SampleRepositoryInterface $samples,
        private readonly DownloadLinkFactory $downloadLinkFactory,
        private readonly SampleInterfaceFactory $sampleFactory,
        private readonly DomainValidator $domains
    ) {
    }

    public function inspect(array $row, Closure $lookup, array $profile, array &$changes): array
    {
        $fields = $row['fields'];
        if ($row['store'] && array_intersect_key($fields, array_flip(self::FIELDS))) {
            throw new InvalidArgumentException('Bundle selections and downloadable resources require an admin-scope row.');
        }
        if (isset($fields['bundle_values']) && $row['type'] !== 'bundle') {
            throw new InvalidArgumentException('The bundle_values column requires a bundle product.');
        }
        if ((isset($fields['downloadable_links']) || isset($fields['downloadable_samples'])) && $row['type'] !== 'downloadable') {
            throw new InvalidArgumentException('Downloadable resources require a downloadable product.');
        }
        return [
            'bundle' => $row['type'] === 'bundle' ? $this->bundle($row, $lookup, $changes) : [],
            'links' => $row['type'] === 'downloadable' ? $this->download($row, $profile, false, $changes) : [],
            'samples' => $row['type'] === 'downloadable' ? $this->download($row, $profile, true, $changes) : [],
        ];
    }

    public function titles(array $fields): array
    {
        $titles = [];
        foreach (['downloadable_links' => 'links_title', 'downloadable_samples' => 'samples_title'] as $field => $target) {
            foreach ($this->structures($fields[$field] ?? '', $field) as $entry) {
                if (isset($entry['group_title'])) {
                    $title = Values::text((string) $entry['group_title'], $target);
                    if ($title !== '' && isset($titles[$target]) && $titles[$target] !== $title) {
                        throw new InvalidArgumentException('Use the same downloadable group title throughout a row.');
                    }
                    if ($title !== '') {
                        $titles[$target] = $title;
                    }
                }
            }
        }
        return $titles;
    }

    public function apply(string $sku, array $plan): void
    {
        foreach ($plan['bundle'] as $title => $option) {
            $parent = $this->products->get($sku, true, 0, true);
            if (!$option['id']) {
                $data = $this->bundleOptionFactory->create()->setTitle((string) $title)->setSku($sku)
                    ->setType($option['type'])->setPosition($option['position'])->setRequired($option['required'])
                    ->setProductLinks(array_map($this->bundleLink(...), array_values($option['links'])));
                if (!$this->bundleOptions->save($parent, $data)) {
                    throw new InvalidArgumentException('Magento could not save the requested bundle option.');
                }
                continue;
            }
            foreach ($option['links'] as $link) {
                $item = $this->bundleLink($link)->setOptionId($option['id']);
                if ($link['id']) {
                    $saved = $this->bundleLinks->saveChild($sku, $item->setId($link['id']));
                } else {
                    $saved = $this->bundleLinks->addChild($parent, $option['id'], $item);
                }
                if (!$saved) {
                    throw new InvalidArgumentException('Magento could not save a bundle selection.');
                }
            }
        }
        foreach ($plan['links'] as $link) {
            $data = $this->downloadLinkFactory->create()->setLinkType('url')->setLinkUrl($link['url'])
                ->setTitle($link['title'])->setSortOrder($link['position'])->setPrice((float) $link['price'])
                ->setIsShareable($link['shareable'])->setNumberOfDownloads($link['downloads']);
            if ($link['sample']) {
                $data->setSampleType('url')->setSampleUrl($link['sample']);
            }
            if ($link['id']) {
                $data->setId($link['id']);
            }
            if (!$this->downloads->save($sku, $data, true)) {
                throw new InvalidArgumentException('Magento could not save a downloadable link.');
            }
        }
        foreach ($plan['samples'] as $sample) {
            $data = $this->sampleFactory->create()->setSampleType('url')->setSampleUrl($sample['url'])
                ->setTitle($sample['title'])->setSortOrder($sample['position']);
            if ($sample['id']) {
                $data->setId($sample['id']);
            }
            if (!$this->samples->save($sku, $data, true)) {
                throw new InvalidArgumentException('Magento could not save a downloadable sample.');
            }
        }
    }

    private function bundle(array $row, Closure $lookup, array &$changes): array
    {
        $input = $this->structures($row['fields']['bundle_values'] ?? '', 'bundle_values');
        if (!$input) {
            if (!$row['product'] && !$row['store']) {
                throw new InvalidArgumentException('A new bundle product requires bundle_values.');
            }
            return [];
        }
        $existing = [];
        foreach ($row['product'] ? $this->bundleOptions->getList($row['sku']) : [] as $option) {
            $title = (string) $option->getTitle();
            if (isset($existing[$title])) {
                throw new InvalidArgumentException('The bundle has duplicate option titles. Use unique titles before importing selections.');
            }
            $existing[$title] = $option;
        }
        $work = $old = $next = $seen = [];
        foreach ($input as $i => $entry) {
            $title = Values::text(trim((string) ($entry['name'] ?? '')), 'bundle option title');
            if ($title === '') {
                throw new InvalidArgumentException('Every bundle selection requires its option name.');
            }
            $current = $existing[$title] ?? null;
            $type = match (strtolower((string) ($entry['type'] ?? $current?->getType() ?? 'select'))) {
                'dropdown', 'select' => 'select',
                'radiobutton', 'radio' => 'radio',
                'checkbox' => 'checkbox',
                'multi', 'multiselect' => 'multi',
                default => throw new InvalidArgumentException('Supply a valid Magento bundle option type.'),
            };
            $position = isset($entry['option_position']) ? Values::integer((string) $entry['option_position'], 'bundle option position')
                : ($current ? (int) $current->getPosition() : ($work[$title]['position'] ?? $i + 1));
            $required = isset($entry['required']) ? Values::bool((string) $entry['required'], 'bundle required')
                : ($current ? (int) $current->getRequired() : 1);
            $header = ['id' => $current ? (int) $current->getOptionId() : 0, 'type' => $type, 'position' => $position, 'required' => $required];
            if (
                ($current && ($type !== $current->getType() || $required !== (int) $current->getRequired()
                    || $position !== (int) $current->getPosition()))
                || (isset($work[$title]) && array_diff_assoc($header, array_intersect_key($work[$title], $header)))
            ) {
                throw new InvalidArgumentException('Keep existing bundle option metadata and use consistent settings for every selection.');
            }
            $work[$title] ??= $header + ['links' => []];
            $sku = (string) ($entry['sku'] ?? '');
            $child = $this->relations->target($row, $sku, $lookup, ['simple', 'virtual']);
            if (($child['required_options'] ?? (bool) $child['product']?->getRequiredOptions()) || isset($seen[$title][$sku])) {
                throw new InvalidArgumentException('Bundle selections must be unique children without required custom options.');
            }
            $seen[$title][$sku] = true;
            $before = $this->bundleCurrent((array) $current?->getProductLinks(), $sku, $child['id']);
            $inputType = strtolower((string) ($entry['price_type'] ?? ($before && $before['price_type'] ? 'percent' : 'fixed')));
            $priceType = match ($inputType) {
                'fixed', '0' => 0,
                'percent', 'percentage', '1' => 1,
                default => throw new InvalidArgumentException('Use fixed or percent for the bundle selection price type.'),
            };
            $selection = [
                'id' => $before['id'] ?? 0, 'sku' => $sku, 'target_id' => $child['id'], 'price_type' => $priceType,
                'price' => Values::decimal((string) ($entry['price'] ?? $before['price'] ?? '0'), 'bundle selection price', 12, 6),
                'qty' => Values::decimal((string) ($entry['default_qty'] ?? $entry['qty'] ?? $before['qty'] ?? '1'), 'bundle selection quantity', 8),
                'position' => Values::integer((string) ($entry['position'] ?? $before['position'] ?? $i + 1), 'bundle selection position'),
                'default' => Values::bool((string) ($entry['default'] ?? $before['default'] ?? '0'), 'bundle default'),
                'change_qty' => Values::bool((string) ($entry['can_change_qty'] ?? $before['change_qty'] ?? '0'), 'bundle can_change_qty'),
            ];
            if ($selection['qty'] === '0' || ($priceType && (float) $selection['price'] > 100)) {
                throw new InvalidArgumentException('Check the bundle selection quantity and price.');
            }
            $old[$title][$sku] = $before;
            $next[$title][$sku] = $selection;
            if ($before !== $selection) {
                $work[$title]['links'][$sku] = $selection;
            }
        }
        Values::change($changes, 'bundle_values', $old, $next);
        return array_filter($work, static fn (array $option): bool => $option['links'] !== []);
    }

    private function bundleCurrent(array $links, string $sku, int $productId): ?array
    {
        foreach ($links as $link) {
            if ($link->getSku() === $sku) {
                return ['id' => (int) $link->getId(), 'sku' => $sku, 'target_id' => $productId,
                    'price_type' => (int) $link->getPriceType(),
                    'price' => Values::decimal((string) ($link->getPrice() ?? '0'), 'current bundle price', 12, 6),
                    'qty' => Values::decimal((string) $link->getQty(), 'current bundle qty', 8),
                    'position' => (int) $link->getPosition(), 'default' => (int) $link->getIsDefault(),
                    'change_qty' => (int) $link->getCanChangeQuantity()];
            }
        }
        return null;
    }

    private function bundleLink(array $link): object
    {
        return $this->bundleLinkFactory->create()->setSku($link['sku'])->setQty((float) $link['qty'])
            ->setPosition($link['position'])->setIsDefault($link['default'])->setPrice((float) $link['price'])
            ->setPriceType($link['price_type'])->setCanChangeQuantity($link['change_qty']);
    }

    private function download(array $row, array $profile, bool $sample, array &$changes): array
    {
        $field = $sample ? 'downloadable_samples' : 'downloadable_links';
        $input = $this->structures($row['fields'][$field] ?? '', $field);
        if (!$input) {
            if (!$sample && !$row['store'] && !$row['product']) {
                throw new InvalidArgumentException('A new downloadable product requires downloadable_links.');
            }
            return [];
        }
        $existing = [];
        if ($row['product']) {
            $resources = $sample ? $this->samples->getSamplesByProduct($row['product']) : $this->downloads->getLinksByProduct($row['product']);
            foreach ($resources as $resource) {
                $existing[(string) $resource->getTitle()][] = $resource;
            }
        }
        $work = $old = $next = $seen = [];
        foreach ($input as $i => $entry) {
            $title = Values::text(trim((string) ($entry['title'] ?? '')), 'downloadable title');
            $url = (string) ($entry['url'] ?? '');
            if ($title === '' || isset($seen[$title]) || count($existing[$title] ?? []) > 1 || array_key_exists('file', $entry)) {
                throw new InvalidArgumentException('Use unique downloadable resource titles and URLs.');
            }
            $this->url($url);
            $seen[$title] = true;
            $current = $existing[$title][0] ?? null;
            $beforeUrl = $current ? ($sample ? $current->getSampleUrl() : $current->getLinkUrl()) : null;
            $beforeType = $current ? ($sample ? $current->getSampleType() : $current->getLinkType()) : null;
            if ($current && ($beforeType !== 'url' || $beforeUrl !== $url)) {
                throw new InvalidArgumentException('An existing downloadable resource must retain its URL and resource type.');
            }
            $position = Values::integer((string) ($entry['sortorder'] ?? $entry['position'] ?? $current?->getSortOrder() ?? $i + 1), 'downloadable sort order');
            $target = ['id' => (int) $current?->getId(), 'title' => $title, 'url' => $url, 'position' => $position];
            $before = $current ? array_replace($target, ['position' => (int) $current->getSortOrder()]) : null;
            if (!$sample) {
                $price = Values::decimal((string) ($entry['price'] ?? $current?->getPrice() ?? '0'), 'downloadable link price');
                $shareable = strtolower((string) ($entry['shareable'] ?? $current?->getIsShareable() ?? '2'));
                $downloads = strtolower((string) ($entry['downloads'] ?? $current?->getNumberOfDownloads() ?? '0'));
                $sampleUrl = (string) ($entry['sample'] ?? $current?->getSampleUrl() ?? '');
                if ($sampleUrl !== '') {
                    $this->url($sampleUrl);
                }
                $shareable = $shareable === '2' || $shareable === 'use config' ? 2 : Values::bool($shareable, 'downloadable shareable');
                $downloads = $downloads === 'unlimited' ? 0 : Values::integer($downloads, 'download limit');
                $target += ['price' => $price, 'shareable' => $shareable, 'downloads' => $downloads, 'sample' => $sampleUrl];
                if ($current) {
                    $before += ['price' => Values::decimal((string) ($current->getPrice() ?? '0'), 'current link price'),
                        'shareable' => (int) $current->getIsShareable(), 'downloads' => (int) $current->getNumberOfDownloads(),
                        'sample' => (string) $current->getSampleUrl()];
                }
            }
            if ($before !== $target) {
                $work[] = $target;
            }
            $old[] = $before;
            $next[] = $target;
        }
        // Keep downloadable query parameters out of administrator reports.
        $report = static function (?array $entry): ?array {
            if ($entry === null) {
                return null;
            }
            $entry['url'] = (string) parse_url($entry['url'], PHP_URL_HOST);
            if (!empty($entry['sample'])) {
                $entry['sample'] = (string) parse_url($entry['sample'], PHP_URL_HOST);
            }
            return $entry;
        };
        Values::change($changes, $field, array_map($report, $old), array_map($report, $next));
        if ($work && !isset($changes[$field])) {
            Values::change($changes, $field, 'Existing downloadable resources', 'Updated downloadable resources');
        }
        return $work;
    }

    private function url(string $url): void
    {
        $parts = parse_url($url);
        if (
            !$parts || !filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user'], $parts['pass']) || isset($parts['user']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443) || strlen($url) > 2048 || !$this->domains->isValid($url)
        ) {
            throw new InvalidArgumentException('Use an HTTPS URL on a domain in the Magento downloadable whitelist.');
        }
    }

    private function structures(string $input, string $field): array
    {
        if ($input === '') {
            return [];
        }
        if (str_starts_with($input, '[')) {
            return Values::objects($input, $field);
        }
        $input = $field === 'bundle_values' ? str_replace(';', ',', $input) : $input;
        return array_map(static fn (string $entry): array => Values::pairs($entry), Values::list($input, '|'));
    }
}
