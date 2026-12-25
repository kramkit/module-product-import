<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Test\Advanced;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Advanced\DescriptionHtml;
use KramKit\ProductImport\Model\Advanced\Options;
use Magento\Catalog\Model\Product\OptionFactory;
use PHPUnit\Framework\TestCase;

final class CatalogInputTest extends TestCase
{
    public function testSanitizesDescriptionsAndKeepsFormatting(): void
    {
        $markup = '<p style="color:red">Café &amp; thé <em>☕</em><a href="/catalog?q=tea&amp;type=green" target="_blank">Browse</a>'
            . '<a href="java&#x73;cript:alert(1)" onclick="alert(2)">Unsafe</a><svg><text>hidden</text></svg></p>';
        $expected = '<p>Café &amp; thé <em>☕</em><a href="/catalog?q=tea&amp;type=green">Browse</a><a>Unsafe</a></p>';
        self::assertSame($expected, DescriptionHtml::sanitize($markup, 'description'));
        self::assertSame($expected, DescriptionHtml::sanitize($expected, 'description'));
    }

    public function testRejectsEncodedMagentoDirectives(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DescriptionHtml::sanitize('<p>&lbrace;&#123;block class="OtherClass"}}</p>', 'description');
    }

    public function testParsesCustomChoiceValues(): void
    {
        $options = new Options($this->createStub(OptionFactory::class));
        $changes = [];
        $plan = $options->inspect(['custom_options' => '[{"title":"Finish","type":"drop_down","required":true,'
            . '"values":[{"title":"Gloss","price":10.25,"price_type":"percent","sku":"gloss"}]}]'], null, 0, $changes);
        $choice = $plan['Finish']['after']['values']['Gloss'];
        self::assertSame(1, $plan['Finish']['after']['required']);
        self::assertSame(['id' => 0, 'title' => 'Gloss', 'sort_order' => 1, 'sku' => 'gloss',
            'price' => '10.25', 'price_type' => 'percent'], $choice);
        self::assertArrayHasKey('custom_options', $changes);
    }

    public function testRejectsDuplicateCustomChoices(): void
    {
        $options = new Options($this->createStub(OptionFactory::class));
        $changes = [];
        $this->expectException(InvalidArgumentException::class);
        $options->inspect(['custom_options' => '[{"title":"Finish","type":"radio","values":[{"title":"Gloss"},{"title":"Gloss"}]}]'],
            null, 0, $changes);
    }
}
