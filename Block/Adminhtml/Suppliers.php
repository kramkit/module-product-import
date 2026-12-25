<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Block\Adminhtml;

class Suppliers extends Report
{
    public function definition(): string
    {
        $draft = $this->getData('draft');
        if (is_array($draft)) {
            return $draft['json'];
        }
        $policy = (array)$this->getData('policy');
        if (!$policy) {
            $policy = [
                'name' => '', 'website_id' => 1, 'source_code' => '',
                'source_routes' => [], 'suppliers' => [['code' => '', 'crosswalk' => []]],
            ];
        }
        unset($policy['id'], $policy['revision']);
        return json_encode($policy, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function revision(): int
    {
        return (int)($this->getData('draft')['revision'] ?? $this->getData('policy')['revision'] ?? 0);
    }
}
