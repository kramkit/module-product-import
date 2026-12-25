<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Advanced\Catalog;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Downloadable\Api\DomainManagerInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlFinderInterface;

if (PHP_SAPI !== 'cli' || getenv('KRAMKIT_IMPORT_DISPOSABLE') !== '1' || !is_file('app/bootstrap.php')) {
    fwrite(STDERR, "Run from a disposable Magento root with KRAMKIT_IMPORT_DISPOSABLE=1.\n");
    exit(2);
}

require getcwd() . '/app/bootstrap.php';
$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$objectManager->get(State::class)->setAreaCode('adminhtml');
$stores = $objectManager->get(StoreManagerInterface::class);
$stores->setCurrentStore(0);
$catalog = $objectManager->get(Catalog::class);
$products = $objectManager->get(ProductRepositoryInterface::class);
$website = array_values($stores->getWebsites())[0];
$store = $website->getDefaultStore();
$domains = $objectManager->get(DomainManagerInterface::class);
$domain = 'example.com';
$addDomain = !in_array($domain, $domains->getDomains(), true);
$token = bin2hex(random_bytes(4));
$prefix = 'kramkit-smoke-' . $token;
$attribute = 'kk_size_' . $token;
$set = 'KramKit Smoke ' . $token;
$folder = BP . '/pub/media/import/kramkit-product-import';
if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) {
    throw new RuntimeException('Could not create the sample image folder.');
}
$image = $prefix . '.png';
file_put_contents($folder . '/' . $image, base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAABgAAAAYCAIAAABvFaqvAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAIklEQVQ4jWP07ElnoAZgooopowaNGjRq0KhBowaNGkQRAAAbqQFs6SS5GAAAAABJRU5ErkJggg==',
    true
));

$profile = ['mode' => 'catalog', 'website_id' => (int) $website->getId(), 'store_id' => 0,
    'max_changes' => 100, 'max_zero_stock' => 100, 'max_disabled' => 100, 'max_price_change' => 0, 'allow_zero_price' => false];
$definition = json_encode([['code' => $attribute, 'label' => 'Smoke Size ' . $token,
    'type' => 'select', 'scope' => 'global', 'options' => ['Small', 'Large']]], JSON_THROW_ON_ERROR);
$common = ['attribute_set_code' => $set, 'create_attribute_set' => '1', 'attribute_definitions' => $definition];
$small = $prefix . '-small';
$large = $prefix . '-large';
$parent = $prefix . '-configurable';
$virtual = $prefix . '-virtual';
$bundle = $prefix . '-bundle';
$grouped = $prefix . '-grouped';
$download = $prefix . '-download';
$rows = [
    ['sku' => $parent, 'product_type' => 'configurable', 'name' => 'Smoke Parent ' . $token,
        'url_key' => $parent, 'product_websites' => (string) $website->getCode(), 'configurable_attributes' => $attribute] + $common,
    ['sku' => $small, 'product_type' => 'simple', 'name' => 'Smoke Small ' . $token,
        'url_key' => $small, 'weight' => '1.5', 'price' => '10.25', 'parent_sku' => $parent, $attribute => 'Small',
        'description' => 'A small item', 'meta_title' => 'One title', 'meta_keywords' => 'sample, size',
        'special_price' => '9', 'special_price_from_date' => '2026-01-02', 'special_price_to_date' => '2030-01-02',
        'cost' => '3.75', 'qty' => '15', 'is_in_stock' => '1', 'base_image' => $image, 'base_image_label' => 'Sample image',
        'additional_images' => $image, 'categories' => 'Import Smoke ' . $token . '/Supplies', 'create_categories' => '1',
        'related_skus' => $virtual, 'upsell_skus' => $large, 'crosssell_skus' => $large,
        'tier_prices' => '[{"group":"ALL GROUPS","qty":3,"price":8}]'] + $common,
    ['sku' => $large, 'product_type' => 'simple', 'name' => 'Smoke Large ' . $token,
        'url_key' => $large, 'weight' => '2', 'price' => '11', 'parent_sku' => $parent, $attribute => 'Large'] + $common,
    ['sku' => $virtual, 'product_type' => 'virtual', 'name' => 'Smoke Virtual ' . $token, 'url_key' => $virtual, 'price' => '12',
        'description' => 'Original product description',
        'custom_options' => '[{"title":"Engraving","type":"field","max_characters":30,"price":2}]'],
    ['sku' => $bundle, 'product_type' => 'bundle', 'name' => 'Smoke Bundle ' . $token, 'url_key' => $bundle,
        'bundle_values' => "name=Kit,type=dropdown,required=1,sku={$small},default_qty=1,default=1"],
    ['sku' => $grouped, 'product_type' => 'grouped', 'name' => 'Smoke Grouped ' . $token, 'url_key' => $grouped,
        'associated_skus' => $small . '=2,' . $virtual . '=1'],
    ['sku' => $download, 'product_type' => 'downloadable', 'name' => 'Smoke Download ' . $token, 'url_key' => $download,
        'price' => '15', 'downloadable_links' => 'title=Guide,url=https://example.com/guide.pdf,downloads=2',
        'downloadable_samples' => 'title=Preview,url=https://example.com/preview.pdf'],
    ['sku' => $small, 'store_view_code' => (string) $store->getCode(), 'name' => 'Café de prueba ' . $token,
        'meta_title' => 'Café bilingüe ' . $token],
];

try {
    if ($addDomain) {
        $domains->addDomains([$domain]);
    }

    $assert = static function (bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    };
    $assertBatch = static function (array $batch, int $created, int $updated, int $unchanged) use ($assert): void {
        $summary = $batch['summary'];
        $assert(
            $batch['block'] === '' && $summary['created'] === $created && $summary['updated'] === $updated
            && $summary['unchanged'] === $unchanged && $summary['errors'] === 0,
            json_encode(['summary' => $summary, 'block' => $batch['block'], 'rows' => $batch['rows']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
        );
    };

    $bad = $rows;
    $bad[1]['base_image'] = '../outside.png';
    $assert($catalog->inspect($bad, $profile)['block'] !== '', 'The media traversal was accepted.');
    $badImage = $prefix . '-broken.png';
    file_put_contents($folder . '/' . $badImage, substr(file_get_contents($folder . '/' . $image), 0, 50));
    try {
        $bad = $rows;
        $bad[1]['base_image'] = $badImage;
        $assert($catalog->inspect($bad, $profile)['block'] !== '', 'A corrupt image was accepted.');
    } finally {
        unlink($folder . '/' . $badImage);
    }
    $bad = $rows;
    $bad[6]['downloadable_links'] = 'title=Unsafe,url=https://127.0.0.1/test';
    $assert($catalog->inspect($bad, $profile)['block'] !== '', 'A non-allowlisted download was accepted.');
    $batch = $catalog->inspect($rows, $profile);
    $assertBatch($batch, 7, 1, 0);
    try {
        $products->get($small, false, 0, true);
        throw new RuntimeException('Preview wrote a product.');
    } catch (NoSuchEntityException) {
        // Preview is read-only.
    }
    $assert($catalog->apply($batch, $profile) === range(1, 8), 'Unexpected applied positions.');
    $assertBatch($catalog->inspect($rows, $profile), 0, 0, 8);
    $product = $products->get($small, true, 0, true);
    $assert((float) $product->getSpecialPrice() === 9.0 && (float) $product->getCost() === 3.75, 'Prices did not persist.');
    $assert(
        count($product->getMediaGalleryEntries()) === 1 && count($product->getCategoryIds()) === 1,
        'Gallery or category did not persist.'
    );
    $localized = $products->get($small, true, (int) $store->getId(), true);
    $assert(
        $localized->getName() === 'Café de prueba ' . $token && $product->getName() === 'Smoke Small ' . $token,
        'Scoped translation did not persist independently.'
    );
    try {
        $catalog->apply($batch, $profile);
        throw new RuntimeException('A stale plan was allowed to apply.');
    } catch (InvalidArgumentException $exception) {
        $assert(str_contains($exception->getMessage(), 'preview'), 'The stale plan failed for an unexpected reason.');
    }

    $rename = [['sku' => $small, 'url_key' => $small . '-new', 'save_rewrites_history' => '1']];
    $assert($catalog->apply($catalog->inspect($rename, $profile), $profile) === [1], 'URL key update did not apply.');
    $suffix = $objectManager->get(\Magento\Framework\App\Config\ScopeConfigInterface::class)
        ->getValue('catalog/seo/product_url_suffix', 'store', (int) $store->getId());
    $rewrite = $objectManager->get(UrlFinderInterface::class)
        ->findOneByData(['request_path' => $small . $suffix, 'store_id' => (int) $store->getId()]);
    $assert($rewrite && (int) $rewrite->getRedirectType() === 301, 'The old URL key did not retain a 301 redirect.');

    $extension = [
        ['sku' => $virtual, 'description' => '<p onclick="ignore()">Café <strong>premium</strong><script>ignore()</script></p>',
            'categories' => 'Import Smoke ' . $token . '/Supplies', 'related_skus' => $large, 'related_position' => '4',
            'additional_images' => $image, 'additional_image_labels' => 'Optional detail',
            'custom_options' => '[{"title":"Engraving","price":3},{"title":"Finish","type":"drop_down",'
                . '"values":[{"title":"Matt"},{"title":"Glossy","price":5}]}]'],
        ['sku' => $large, 'store_view_code' => (string) $store->getCode(), 'name' => 'Café de temporada ' . $token],
    ];
    $assert($catalog->inspect($extension, $profile)['block'] !== '', 'HTML was accepted without profile permission.');
    $htmlProfile = $profile + ['html' => true];
    $extensionPlan = $catalog->inspect($extension, $htmlProfile);
    $assertBatch($extensionPlan, 0, 2, 0);
    $reversal = [];
    $positions = $catalog->apply($extensionPlan, $htmlProfile, static function (array $snapshots) use (&$reversal): void {
        $reversal = $snapshots;
    });
    $assert($positions === [1, 2] && count($reversal) === 2, 'Catalog did not persist all selective reversal snapshots.');
    $loaded = $products->get($virtual, true, 0, true);
    $assert($loaded->getDescription() === '<p>Café <strong>premium</strong></p>', 'Sanitized HTML did not persist.');
    $options = array_column(array_map(static fn ($option) => $option->getData(), $loaded->getOptions()), null, 'title');
    $assert((float) $options['Engraving']['price'] === 3.0 && isset($options['Finish']), 'Custom options did not persist.');
    $galleryFile = BP . '/pub/media/catalog/product/' . ltrim($loaded->getMediaGalleryEntries()[0]->getFile(), '/');
    $assertBatch($catalog->inspect($extension, $htmlProfile), 0, 0, 2);
    $tasks = [
        ['sku' => $virtual, 'snapshot' => $reversal[1], 'original' => 1],
        ['sku' => $large, 'snapshot' => $reversal[2], 'original' => 2],
    ];
    $undo = $catalog->inspectReversal($tasks, $htmlProfile);
    $assertBatch($undo, 0, 2, 0);
    $mediaBytes = file_get_contents($galleryFile);
    $assert($mediaBytes !== false, 'The imported gallery file is missing.');
    try {
        file_put_contents($galleryFile, $mediaBytes . 'changed');
        $assert($catalog->inspectReversal($tasks, $htmlProfile)['block'] !== '', 'A change to the stored gallery image did not conflict.');
    } finally {
        file_put_contents($galleryFile, $mediaBytes);
        clearstatcache(true, $galleryFile);
    }
    $intervening = [['sku' => $virtual, 'related_skus' => $large, 'related_position' => '9']];
    $catalog->apply($catalog->inspect($intervening, $htmlProfile), $htmlProfile);
    $assert($catalog->inspectReversal($tasks, $htmlProfile)['block'] !== '', 'A later relationship edit did not conflict.');
    try {
        $catalog->applyReversal($undo, $htmlProfile);
        throw new RuntimeException('A stale catalog reversal was allowed to apply.');
    } catch (InvalidArgumentException $exception) {
        $assert(str_contains($exception->getMessage(), 'conflict'), 'The stale reversal failed for an unexpected reason.');
    }
    $intervening[0]['related_position'] = '4';
    $catalog->apply($catalog->inspect($intervening, $htmlProfile), $htmlProfile);
    $assert($catalog->applyReversal($catalog->inspectReversal($tasks, $htmlProfile), $htmlProfile) === [1, 2],
        'Catalog did not apply the approved reversal.');
    $loaded = $products->get($virtual, true, 0, true);
    $assert($loaded->getDescription() === 'Original product description' && !$loaded->getCategoryIds()
        && !$loaded->getMediaGalleryEntries() && !$loaded->getRelatedProductIds(), 'The reversal did not restore the exact affected state.');
    $assert(count($loaded->getOptions()) === 1 && (float) $loaded->getOptions()[0]->getPrice() === 2.0,
        'The reversal did not restore existing options and remove the imported option.');
    $assert(is_file($galleryFile), 'Reversal deleted the catalog image file.');
    $localized = $products->get($large, true, (int) $store->getId(), true);
    $assert($localized->getName() === 'Smoke Large ' . $token, 'Reversal did not restore the inherited store name.');
    $assert($catalog->inspectReversal($tasks, $htmlProfile)['block'] !== '', 'An applied reversal could be repeated.');

    $categoryStem = 'Import Smoke ' . $token;
    $originalCategory = (int) $products->get($small, true, 0, true)->getCategoryIds()[0];
    $categoryLinks = $objectManager->get(\Magento\Catalog\Api\CategoryLinkRepositoryInterface::class);
    $categoryLink = $objectManager->get(\Magento\Catalog\Api\Data\CategoryProductLinkInterfaceFactory::class)->create();
    $categoryLinks->save($categoryLink->setSku($small)->setCategoryId($originalCategory)->setPosition(17));
    $replaceCategory = [['sku' => $small, 'category_action' => 'replace', 'categories' => $categoryStem . '/Replacement',
        'create_categories' => '1']];
    $categoryPlan = $catalog->inspect($replaceCategory, $profile);
    $assertBatch($categoryPlan, 0, 1, 0);
    $assert(json_decode($categoryPlan['rows'][1]['changes']['categories']['from'], true) === [$originalCategory],
        'The category preview omitted the original assignment.');
    $categorySnapshots = [];
    $catalog->apply($categoryPlan, $profile, static function (array $snapshots) use (&$categorySnapshots): void {
        $categorySnapshots = $snapshots;
    });
    $newCategories = $products->get($small, true, 0, true)->getCategoryIds();
    $assert(count($newCategories) === 1 && (int) $newCategories[0] !== $originalCategory, 'Category replacement did not detach the original assignment.');
    $assertBatch($catalog->inspect($replaceCategory, $profile), 0, 0, 1);
    $appendCategory = [['sku' => $small, 'category_action' => 'append', 'categories' => $categoryStem . '/Independent',
        'create_categories' => '1']];
    $catalog->apply($catalog->inspect($appendCategory, $profile), $profile);
    $undoCategory = [['sku' => $small, 'snapshot' => $categorySnapshots[1], 'original' => 1]];
    $catalog->applyReversal($catalog->inspectReversal($undoCategory, $profile), $profile);
    $current = array_map('intval', $products->get($small, true, 0, true)->getCategoryIds());
    $assert(count($current) === 2 && in_array($originalCategory, $current, true) && !in_array((int) $newCategories[0], $current, true),
        'Category reversal did not preserve the independent assignment.');
    $categoryState = $objectManager->get(\KramKit\ProductImport\Model\Advanced\Reversal::class)
        ->categoryState($products->get($small, true, 0, true));
    $assert($categoryState[$originalCategory]['position'] === 17, 'Category reversal did not restore the original position.');
    $unassignCategory = [['sku' => $small, 'category_action' => 'unassign', 'categories' => $categoryStem . '/Independent']];
    $catalog->apply($catalog->inspect($unassignCategory, $profile), $profile);
    $assert(array_map('intval', $products->get($small, true, 0, true)->getCategoryIds()) === [$originalCategory],
        'Category unassignment did not preserve the unrelated assignment.');

    $relations = $objectManager->get(\KramKit\ProductImport\Model\Advanced\Relations::class);
    $children = static fn (): array => array_keys($relations->configurableState($products->get($parent, true, 0, true))['children']);
    $replaceChildren = [['sku' => $parent, 'configurable_children_action' => 'replace', 'configurable_children' => $small]];
    $childrenPlan = $catalog->inspect($replaceChildren, $profile);
    $assertBatch($childrenPlan, 0, 1, 0);
    $assert(array_keys(json_decode($childrenPlan['rows'][1]['changes']['configurable_children']['from'], true)) === [$large, $small],
        'The configurable preview omitted an existing child.');
    $childSnapshots = [];
    $catalog->apply($childrenPlan, $profile, static function (array $snapshots) use (&$childSnapshots): void {
        $childSnapshots = $snapshots;
    });
    $assert($children() === [$small] && $products->get($large, true, 0, true)->getSku() === $large,
        'Replacing children did not detach the removed child while preserving its product.');
    $assertBatch($catalog->inspect($replaceChildren, $profile), 0, 0, 1);
    $emptyChildren = [['sku' => $parent, 'configurable_children_action' => 'unassign', 'configurable_children' => $small]];
    $assert($catalog->inspect($emptyChildren, $profile)['block'] !== '', 'Removing the last child was allowed.');
    $undoChildren = [['sku' => $parent, 'snapshot' => $childSnapshots[1], 'original' => 1]];
    $catalog->applyReversal($catalog->inspectReversal($undoChildren, $profile), $profile);
    $assert($children() === [$large, $small], 'Reversal did not restore the original configurable children.');
    $unassignLarge = [['sku' => $parent, 'configurable_children_action' => 'unassign', 'configurable_children' => $large]];
    $catalog->apply($catalog->inspect($unassignLarge, $profile), $profile);
    $assert($children() === [$small], 'Configurable unassignment changed an unrelated child.');
    $appendLarge = [['sku' => $parent, 'configurable_children_action' => 'append', 'configurable_children' => $large]];
    $catalog->apply($catalog->inspect($appendLarge, $profile), $profile);
    $assert($children() === [$large, $small], 'Configurable append did not retain an existing child.');

    $clearFields = [['sku' => $small, 'store_view_code' => (string) $store->getCode(), 'meta_title' => '__EMPTY__VALUE__']];
    $clearSnapshots = [];
    $catalog->apply($catalog->inspect($clearFields, $profile), $profile, static function (array $snapshots) use (&$clearSnapshots): void {
        $clearSnapshots = $snapshots;
    });
    $assert($products->get($small, true, (int) $store->getId(), true)->getMetaTitle() === 'One title',
        'Clearing the translated override did not restore inheritance.');
    $undoClear = [['sku' => $small, 'snapshot' => $clearSnapshots[1], 'original' => 1]];
    $catalog->applyReversal($catalog->inspectReversal($undoClear, $profile), $profile);
    $assert($products->get($small, true, (int) $store->getId(), true)->getMetaTitle() === 'Café bilingüe ' . $token,
        'Reversal did not restore the previously cleared localized attribute.');

    $generatedParent = $prefix . '-generated';
    $generatedLarge = $prefix . '-generated-custom';
    $generatedInput = ['sku_pattern' => '{parent}-{' . $attribute . '}', 'defaults' => ['price' => '19.50', 'weight' => '0.75'],
        'variants' => [
            ['attributes' => [$attribute => 'Small']],
            ['sku' => $generatedLarge, 'attributes' => [$attribute => 'Large'], 'fields' => ['price' => '21.25']],
        ]];
    $generatedRows = [['sku' => $generatedParent, 'product_type' => 'configurable', 'name' => 'Generated Kit ' . $token,
        'attribute_set_code' => $set, 'generate_variations' => json_encode($generatedInput, JSON_THROW_ON_ERROR)]];
    $expanded = $catalog->expand($generatedRows);
    $assert(count($expanded) === 3 && $expanded[1]['sku'] === $generatedParent . '-small'
        && $expanded[2]['sku'] === $generatedLarge, 'Variant SKU generation or expansion failed.');
    $collision = $generatedRows;
    $collision[] = ['sku' => strtoupper($generatedLarge)];
    try {
        $catalog->expand($collision);
        throw new RuntimeException('A generated SKU collision in the feed was accepted.');
    } catch (InvalidArgumentException $exception) {
        $assert(str_contains($exception->getMessage(), 'conflicts'), 'The collision failed for an unexpected reason.');
    }
    $collision = $generatedInput;
    $collision['variants'][1]['sku'] = $large;
    $external = [array_replace($generatedRows[0], ['generate_variations' => json_encode($collision, JSON_THROW_ON_ERROR)])];
    $assert($catalog->inspect($catalog->expand($external), $profile)['block'] !== '', 'A generated SKU reused an unrelated product.');
    $generated = $catalog->inspect($expanded, $profile);
    $assertBatch($generated, 3, 0, 0);
    $assert($catalog->apply($generated, $profile) === [1, 2, 3], 'Generated variants did not apply.');
    $assertBatch($catalog->inspect($catalog->expand($generatedRows), $profile), 0, 0, 3);
    $generatedProduct = $products->get($generatedLarge, true, 0, true);
    $assert(
        (float) $generatedProduct->getPrice() === 21.25 && (float) $generatedProduct->getWeight() === 0.75,
        'Generated variant defaults and overrides did not persist.'
    );
    $detail = $prefix . '-detail.png';
    $tile = imagecreatetruecolor(12, 12);
    imagepng($tile, $folder . '/' . $detail);
    try {
        $extra = $catalog->inspect([['sku' => $small, 'additional_images' => $detail]], $profile);
        $assertBatch($extra, 0, 1, 0);
        $catalog->apply($extra, $profile);
        $sync = [['sku' => $small, 'gallery_action' => 'sync', 'base_image' => $image]];
        $syncBatch = $catalog->inspect($sync, $profile);
        $assertBatch($syncBatch, 0, 1, 0);
        $catalog->apply($syncBatch, $profile);
        $entries = $products->get($small, true, 0, true)->getMediaGalleryEntries();
        $assert(count($entries) === 2 && count(array_filter($entries, static fn ($e) => $e->isDisabled())) === 1,
            'A gallery sync must hide omitted images and retain their media entries.');
        $assertBatch($catalog->inspect($sync, $profile), 0, 0, 1);
        $sync[0]['additional_images'] = $detail;
        $catalog->apply($catalog->inspect($sync, $profile), $profile);
        $entries = $products->get($small, true, 0, true)->getMediaGalleryEntries();
        $assert(!array_filter($entries, static fn ($e) => $e->isDisabled()), 'A supplied image remained hidden.');
    } finally {
        unlink($folder . '/' . $detail);
    }
    fwrite(STDOUT, "Catalog advanced smoke passed for {$prefix}.\n");
} finally {
    unlink($folder . '/' . $image);
    if ($addDomain) {
        $domains->removeDomains([$domain]);
    }
}
