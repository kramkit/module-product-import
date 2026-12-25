<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Integration;

use Magento\Framework\AuthorizationInterface;

/** Local knowledge for Assistant's existing search and explicitly requested chat. */
class ImportGuidance
{
    public function __construct(private readonly AuthorizationInterface $authorization)
    {
    }

    public function afterSearch(object $subject, array $results, string $query, string $module): array
    {
        if (
            $module !== 'KramKit_ProductImport'
            || !$this->authorization->isAllowed('KramKit_ProductImport::view')
        ) {
            return $results;
        }
        $guides = [];
        if (preg_match('/\b(mapping|map|column|columns|header|headers|sku|transform|transformation)\b/i', $query)) {
            $guides[] = $this->guide(
                (string)__('Product Import field mapping'),
                (string)__('Map each Magento target field to a different source column. Use the supported SKU field and map quantity when mapping stock status or inventory source. Supplier profiles need supplier SKU or EAN, cost, quantity and snapshot version. Run a preview to check the mapping and transformations before applying.')
            );
        }
        if (preg_match('/\b(error|errors|failed|failure|blocked|partial|stale|preview|import)\b/i', $query)) {
            $guides[] = $this->guide(
                (string)__('Diagnose a Product Import run'),
                (string)__('Open the run report and review the validation result and applied row count. For a blocked run, check its guard thresholds and source format. For a stale run, upload the current delivery and preview it again. After a partial run, review the applied records before making another preview.')
            );
        }
        return array_slice(array_merge($guides, $results), 0, 4);
    }

    private function guide(string $title, string $text): array
    {
        return ['kind' => 'guide', 'title' => $title, 'text' => $text, 'url' => null, 'score' => 10];
    }
}
