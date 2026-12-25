<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\Product\OptionFactory;

class Options
{
    private const CHOICE = ['drop_down', 'radio', 'checkbox', 'multiple'];
    private const TEXT = ['field', 'area'];
    private const DATE = ['date', 'date_time', 'time'];

    public function __construct(private readonly OptionFactory $factory)
    {
    }

    public function inspect(array $fields, ?Product $product, int $store, array &$changes): array
    {
        if (!isset($fields['custom_options'])) {
            return [];
        }
        if ($store) {
            throw new InvalidArgumentException('Custom options require an admin-scope row.');
        }
        $input = Values::objects($fields['custom_options'], 'custom_options');
        if (count($input) > 50) {
            throw new InvalidArgumentException('Supply up to 50 custom options per product row.');
        }
        $current = $product ? $this->byTitle($product) : [];
        $before = $after = [];
        $plan = [];
        foreach ($input as $index => $entry) {
            $this->keys($entry, ['title', 'type', 'required', 'sort_order', 'sku', 'price', 'price_type', 'max_characters', 'values']);
            $title = $this->title($entry['title'] ?? null);
            if (isset($plan[$title])) {
                throw new InvalidArgumentException('Supply unique custom option titles per product.');
            }
            $old = $current[$title] ?? null;
            $type = $this->value($entry, 'type', $old['type'] ?? '');
            $choice = in_array($type, self::CHOICE, true);
            $text = in_array($type, self::TEXT, true);
            if (!$choice && !$text && !in_array($type, self::DATE, true)) {
                throw new InvalidArgumentException('Supply a supported Magento custom option type.');
            }
            if ($old && $old['type'] !== $type) {
                throw new InvalidArgumentException('Retain the type of an existing custom option.');
            }
            if ((!$text && array_key_exists('max_characters', $entry)) || (!$choice && array_key_exists('values', $entry))
                || ($choice && array_intersect_key($entry, ['sku' => true, 'price' => true, 'price_type' => true]))) {
                throw new InvalidArgumentException('Supply fields that apply to the custom option type.');
            }
            $option = ['id' => $old['id'] ?? 0, 'title' => $title, 'type' => $type,
                'required' => Values::bool($this->value($entry, 'required', (string) ($old['required'] ?? 0)), 'option required'),
                'sort_order' => Values::integer($this->value($entry, 'sort_order', (string) ($old['sort_order'] ?? $index + 1)), 'option sort order'),
                'max_characters' => $text ? Values::integer($this->value($entry, 'max_characters', (string) ($old['max_characters'] ?? 0)), 'max_characters') : 0,
                'values' => $choice ? $this->choices($entry['values'] ?? [], $old['values'] ?? []) : []];
            $option += $choice ? ['sku' => '', 'price' => null, 'price_type' => null] : $this->price($entry, $old ?? []);
            $before[] = $old;
            $after[] = $option;
            $plan[$title] = ['before' => $old, 'after' => $option];
        }
        Values::change($changes, 'custom_options', $before, $after);
        return $plan;
    }

    public function byTitle(Product $product): array
    {
        $options = [];
        foreach ($product->getOptions() ?? [] as $option) {
            $title = (string) $option->getTitle();
            if (isset($options[$title])) {
                throw new InvalidArgumentException('Resolve duplicate Magento custom option titles before importing options.');
            }
            $choices = [];
            foreach ($option->getValues() ?? [] as $value) {
                $key = (string) $value->getTitle();
                if (isset($choices[$key])) {
                    throw new InvalidArgumentException('Resolve duplicate Magento custom option value titles before importing options.');
                }
                $choices[$key] = ['id' => (int) $value->getOptionTypeId(), 'title' => $key,
                    'sort_order' => (int) $value->getSortOrder()] + $this->readPrice($value);
            }
            ksort($choices, SORT_STRING);
            $options[$title] = ['id' => (int) $option->getOptionId(), 'title' => $title, 'type' => (string) $option->getType(),
                'required' => (int) $option->getIsRequire(), 'sort_order' => (int) $option->getSortOrder(),
                'max_characters' => (int) $option->getMaxCharacters(), 'values' => $choices] + $this->readPrice($option);
        }
        return $options;
    }

    public function apply(Product $product, array $changes): void
    {
        if (!$changes) {
            return;
        }
        $options = [];
        foreach ($product->getOptions() ?? [] as $option) {
            $options[(string) $option->getTitle()] = $option;
        }
        foreach ($changes as $title => $request) {
            if ($request['before'] === $request['after']) {
                continue;
            }
            if ($request['after'] === null) {
                unset($options[$title]);
                continue;
            }
            $options[$title] = $this->native($product, $request['after']);
        }
        $product->setOptions(array_values($options));
    }

    private function native(Product $product, array $row): Option
    {
        $option = $this->factory->create()->setProduct($product)->setProductSku($product->getSku())
            ->setTitle($row['title'])->setType($row['type'])->setIsRequire($row['required'])->setSortOrder($row['sort_order'])
            ->setMaxCharacters($row['max_characters'])->setSku($row['sku'])->setPrice($row['price'])->setPriceType($row['price_type']);
        if ($row['id']) {
            $option->setOptionId($row['id']);
        }
        if ($row['values']) {
            $values = [];
            foreach ($row['values'] as $value) {
                $data = ['title' => $value['title'], 'sku' => $value['sku'], 'sort_order' => $value['sort_order'],
                    'price' => $value['price'], 'price_type' => $value['price_type']];
                if ($value['id']) {
                    $data['option_type_id'] = $value['id'];
                }
                $values[] = $data;
            }
            $option->setData('values', $values);
        }
        return $option;
    }

    private function choices(mixed $input, array $existing): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > 100) {
            throw new InvalidArgumentException('Supply a JSON array of up to 100 custom option value objects.');
        }
        $choices = $existing;
        $seen = [];
        foreach ($input as $index => $value) {
            if (!is_array($value) || array_is_list($value)) {
                throw new InvalidArgumentException('Supply an object for each custom option value.');
            }
            $this->keys($value, ['title', 'sort_order', 'sku', 'price', 'price_type']);
            $title = $this->title($value['title'] ?? null);
            if (isset($seen[$title])) {
                throw new InvalidArgumentException('Supply unique custom option value titles.');
            }
            $seen[$title] = true;
            $old = $existing[$title] ?? [];
            $choices[$title] = ['id' => $old['id'] ?? 0, 'title' => $title,
                'sort_order' => Values::integer($this->value($value, 'sort_order', (string) ($old['sort_order'] ?? $index + 1)), 'option value sort order')]
                + $this->price($value, $old);
        }
        if (!$choices) {
            throw new InvalidArgumentException('Supply at least one value for a custom choice option.');
        }
        ksort($choices, SORT_STRING);
        return $choices;
    }

    private function title(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('Supply a nonblank custom option or value title.');
        }
        return Values::text(trim($value), 'custom option title');
    }

    private function price(array $input, array $old): array
    {
        $type = $this->value($input, 'price_type', $old['price_type'] ?? 'fixed');
        if (!in_array($type, ['fixed', 'percent'], true)) {
            throw new InvalidArgumentException('Use fixed or percent for the custom option price type.');
        }
        $price = isset($input['price']) ? Values::decimal($this->value($input, 'price', '0'), 'custom option price', 14, 6) : ($old['price'] ?? '0');
        return ['sku' => Values::text($this->value($input, 'sku', $old['sku'] ?? ''), 'custom option SKU', 64),
            'price' => $price, 'price_type' => $type];
    }

    private function readPrice(object $option): array
    {
        $price = $option->getPrice();
        return ['sku' => (string) $option->getSku(),
            'price' => $price === null ? null : (str_starts_with((string) $price, '-') ? '-' : '')
                . Values::decimal(ltrim((string) $price, '-'), 'Magento custom option price', 14, 6),
            'price_type' => $option->getPriceType() ?: null];
    }

    private function keys(array $object, array $known): void
    {
        if (array_diff_key($object, array_flip($known))) {
            throw new InvalidArgumentException('Remove unknown fields from custom_options.');
        }
    }

    private function value(array $object, string $key, string $fallback): string
    {
        if (!array_key_exists($key, $object)) {
            return $fallback;
        }
        $value = $object[$key];
        if (!is_scalar($value)) {
            throw new InvalidArgumentException('Supply a scalar custom option value for ' . $key . '.');
        }
        return is_bool($value) ? (string) (int) $value : (string) $value;
    }
}
