<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Integration;

use DOMDocument;
use DOMXPath;
use InvalidArgumentException;
use KramKit\ProductImport\Model\Exchange\Access;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\Dir\Reader;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;

class SharedCatalog
{
    private const MODULE = 'Magento_SharedCatalog';
    private const API = 'Magento\SharedCatalog\Api\ProductManagementInterface';

    public function __construct(
        private readonly Access $access,
        private readonly Manager $modules,
        private readonly Reader $modulesDir,
        private readonly ScopeConfigInterface $config,
        private readonly ResourceConnection $resource,
        private readonly ProductRepositoryInterface $products,
        private readonly Companions $companions
    ) {
    }

    public function assign(array $run, array $profile, int $catalogId, array $skus): bool
    {
        $this->access->global();
        $website = (int) $profile['website_id'];
        if (!$this->modules->isEnabled(self::MODULE) || !interface_exists(self::API)
            || !$this->config->isSetFlag('btob/website_configuration/sharedcatalog_active', ScopeInterface::SCOPE_WEBSITE, $website)) {
            throw new InvalidArgumentException('Adobe Commerce Shared Catalog is unavailable.');
        }
        $this->authorizeNativeAssignment();
        if ($catalogId < 1 || !$skus || count($skus) > 100 || $run['status'] !== 'completed' || !(int) $run['applied']
            || $profile['mode'] === 'supplier' || !in_array($run['kind'], ['apply', 'cron', 'trigger', 'chain', 'automation'], true)) {
            throw new InvalidArgumentException('Select a shared catalog and up to 100 SKUs from a completed catalog write.');
        }
        foreach ($skus as $sku) {
            if (!is_string($sku) || $sku === '' || trim($sku) !== $sku || mb_strlen($sku) > 64 || preg_match('/[\x00-\x1f\x7f]/', $sku)) {
                throw new InvalidArgumentException('Supply exact product SKUs from the selected run.');
            }
        }
        $skus = array_values(array_unique($skus, SORT_STRING));
        $this->assertApplied((int)$run['id'], $skus);
        $products = [];
        foreach ($skus as $sku) {
            $product = $this->products->get($sku, false, 0);
            if ($product->getSku() !== $sku || !in_array($website, array_map('intval', $product->getWebsiteIds()), true)) {
                throw new InvalidArgumentException('Supply exact product SKUs currently assigned to the import website.');
            }
            $products[] = $product;
        }
        return $this->companions->service(self::API)->assignProducts($catalogId, $products);
    }

    public function assertApplied(int $runId, array $skus): void
    {
        $db = $this->resource->getConnection();
        $wanted = array_fill_keys($skus, true);
        // The lookup index is folded, but the applied report preserves Magento's exact SKU.
        $query = $db->select()->from($this->resource->getTableName('kramkit_import_row'), 'report')
            ->where('run_id = ?', $runId)->where('applied = ?', 1)
            ->where('target_sku IN (?)', array_map('mb_strtolower', $skus));
        $statement = $db->query($query);
        while ($wanted && ($record = $statement->fetch())) {
            $row = json_decode($record['report'], true, 64, JSON_THROW_ON_ERROR);
            unset($wanted[$row['sku']]);
        }
        if ($wanted) {
            throw new InvalidArgumentException('Every selected SKU must have an applied row in the selected run.');
        }
    }

    private function authorizeNativeAssignment(): void
    {
        $document = new DOMDocument();
        $path = $this->modulesDir->getModuleDir(Dir::MODULE_ETC_DIR, self::MODULE) . '/webapi.xml';
        if (!$document->load($path, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype !== null) {
            throw new InvalidArgumentException('The native Shared Catalog route configuration could not be verified.');
        }
        $resources = (new DOMXPath($document))->query(
            '/routes/route[@url="/V1/sharedCatalog/:id/assignProducts" and @method="POST"]/resources/resource/@ref'
        );
        if (!$resources || !$resources->length) {
            throw new InvalidArgumentException('The native Shared Catalog assignment permission could not be verified.');
        }
        foreach ($resources as $resource) {
            $this->access->assertAllowed($resource->nodeValue);
        }
    }
}
