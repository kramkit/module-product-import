<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

use KramKit\ProductImport\Model\Integration\Companions;

class PurchasePdf
{
    public function __construct(private readonly Companions $companions)
    {
    }

    public function render(array $document): string
    {
        $data = $this->data($document);
        if ($this->companions->enabled('PdfStudio')) {
            $schema = $this->companions->service(\KramKit\PdfStudio\Model\Profile\Schema::class);
            $renderer = $this->companions->service(\KramKit\PdfStudio\Model\Layout\Renderer::class);
            $profile = array_replace($schema->defaults('order'), [
                'title' => (string)__('Supplier purchase order'),
                'columns' => ['name', 'sku', 'qty', 'price'],
                'intro' => $data['intro'],
                'show_billing' => false, 'show_delivery' => false, 'show_options' => false, 'show_logo' => false,
                'show_shipping' => false, 'show_payment' => false, 'show_totals' => false,
            ]);
            $sheets = array_map(static fn (array $items): array =>
                [$profile, array_replace($data, ['items' => $items])], array_chunk($data['items'], 500));
            return $renderer->render($sheets);
        }
        return $this->native($data);
    }

    private function data(array $document): array
    {
        $payload = $document['payload'];
        $currency = $payload['currency'];
        return [
            'number' => $payload['purchase_ref'], 'store' => (string)__('Supplier fulfillment'), 'type' => 'order',
            'currency' => $currency, 'date' => $document['date'] . ' UTC', 'order_number' => '', 'totals' => [],
            'notes' => '', 'tracking' => '', 'has_tax' => false, 'has_discount' => false, 'is_virtual' => false,
            'intro' => (string)__('Supplier %1. Destination country %2. Unit prices are estimated landed costs.',
                $payload['supplier_code'], $payload['destination_country'] ?: '—'),
            'items' => array_map(static fn (array $line): array => [
                'name' => (string)__('Line %1', $line['line_id']) . (isset($line['ship_by']) ? ' — ' . $line['ship_by'] : ''),
                'sku' => $line['supplier_sku'], 'qty' => (string)$line['quantity'],
                'price' => $currency . ' ' . number_format((float)$line['estimated_unit_landed_cost'], 6, '.', ''),
                'options' => '', 'image' => '',
            ], $payload['lines']),
        ];
    }

    private function native(array $data): string
    {
        $pdf = new \Zend_Pdf();
        $fontPath = BP . '/lib/internal/GnuFreeFont/FreeSerif.ttf';
        $font = is_readable($fontPath)
            ? \Zend_Pdf_Font::fontWithPath($fontPath) : \Zend_Pdf_Font::fontWithName(\Zend_Pdf_Font::FONT_HELVETICA);
        $header = [(string)__('Supplier purchase order'), $data['number'], $data['date']];
        $rows = array_merge($header, ['', $data['intro'], '']);
        foreach ($data['items'] as $item) {
            $rows[] = $item['name'];
            $rows[] = $item['sku'];
            $rows[] = $item['qty'] . ' × ' . $item['price'];
            $rows[] = '';
        }
        $page = null;
        $y = 0;
        foreach ($rows as $row) {
            for ($offset = 0, $length = max(1, mb_strlen($row)); $offset < $length; $offset += 72) {
                if ($y < 65) {
                    $page = $pdf->newPage(\Zend_Pdf_Page::SIZE_A4);
                    $pdf->pages[] = $page;
                    $page->setFont($font, 11);
                    $y = 798;
                }
                $page->drawText(mb_substr($row, $offset, 72), 45, $y, 'UTF-8');
                $y -= 14;
            }
        }
        return $pdf->render();
    }
}
