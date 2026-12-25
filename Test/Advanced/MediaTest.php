<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Test\Advanced;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Advanced\Gallery;
use KramKit\ProductImport\Model\Advanced\RemoteImage;
use KramKit\ProductImport\Model\Transport\ConnectionConfig;
use KramKit\ProductImport\Model\Transport\HttpClient;
use KramKit\ProductImport\Model\Transport\NetworkPolicy;
use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterface;
use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterfaceFactory;
use Magento\Catalog\Model\Product;
use Magento\Framework\Api\Data\ImageContentInterfaceFactory;
use Magento\Framework\Api\ImageContent;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\Framework\Filesystem\File\ReadInterface as FileReadInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaTest extends TestCase
{
    private const FIRST = 'https://images.supplier.com/catalog/front.png';
    private const SECOND = 'https://images.supplier.com/catalog/sub/side.png';
    private const PROFILE = ['media_connection' => 'catalog_media'];
    private const LIMIT = 10485760;
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAABgAAAAYCAIAAABvFaqvAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAIklEQVQ4jWP07ElnoAZgooopowaNGjRq0KhBowaNGkQRAAAbqQFs6SS5GAAAAABJRU5ErkJggg==';

    #[DataProvider('rejectedUrls')]
    public function testRejectsUnapprovedUrlBeforeRequest(string $url): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('request');
        $this->expectException(InvalidArgumentException::class);
        $this->remote($http)->fetch($url, 'catalog_media', self::LIMIT);
    }

    public static function rejectedUrls(): iterable
    {
        yield ['http://images.supplier.com/catalog/image.png'];
        yield ['https://images.supplier.com:8443/catalog/image.png'];
        yield ['https://images.supplier.com.evil.com/catalog/image.png'];
        yield ['https://images.supplier.com@evil.com/catalog/image.png'];
        yield ['https://127.0.0.1/catalog/image.png'];
        yield ['https://images.supplier.com/catalogue/image.png'];
        yield ['https://images.supplier.com/catalog/../image.png'];
        yield ['https://images.supplier.com/catalog/%2e%2e/image.png'];
        yield ['https://images.supplier.com/catalog/sub%2fimage.png'];
        yield ['https://images.supplier.com/catalog//image.png'];
        yield ['https://images.supplier.com/catalog/image.png?token=secret'];
        yield ['https://images.supplier.com/catalog/image.png#fragment'];
    }

    public function testRejectsMissingMediaAliasBeforeRequest(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('request');
        $this->expectExceptionMessage('Select a media connection alias');
        $this->remote($http)->fetch(self::FIRST, '', self::LIMIT);
    }

    public function testStagingIsPrivateBoundedAndRemovedOnFailure(): void
    {
        $path = null;
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('request')->willReturnCallback(
            static function (string $url, array $headers, $file, ?string $body, int $limit, bool $retry) use (&$path): void {
                self::assertSame(self::FIRST, $url);
                self::assertSame(['Accept: image/jpeg, image/png, image/gif'], $headers);
                self::assertNull($body);
                self::assertSame(4, $limit);
                self::assertFalse($retry);
                self::assertSame(0600, fstat($file)['mode'] & 0777);
                $path = stream_get_meta_data($file)['uri'];
                fwrite($file, '12345');
            }
        );
        try {
            $this->expectExceptionMessage('exceeds its size limit');
            $this->remote($http)->fetch(self::FIRST, 'catalog_media', 4);
        } finally {
            self::assertNotNull($path);
            self::assertFileDoesNotExist($path);
        }
    }

    public function testCoalescesIdenticalSourcesAndChecksAllOfThemAgainAtApply(): void
    {
        $body = base64_decode(self::PNG, true);
        $responses = [$body, $body, $body, $body . 'updated'];
        $this->expectExceptionMessage('An image changed after preview.');
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(4))->method('request')->willReturnCallback(
            static function (string $url, array $headers, $destination) use (&$responses): void {
                fwrite($destination, array_shift($responses));
            }
        );
        $gallery = $this->gallery($http);
        $changes = [];
        $plan = $gallery->inspect([
            'image' => self::FIRST, 'image_label' => 'Café', 'thumbnail' => self::SECOND,
            'hide_from_product_page' => self::SECOND,
        ], null, 0, $changes, self::PROFILE);

        self::assertSame([self::FIRST], array_keys($plan));
        self::assertSame([self::FIRST, self::SECOND], $plan[self::FIRST]['sources']);
        self::assertSame(['image', 'thumbnail'], $plan[self::FIRST]['roles']);
        self::assertSame('Café', $plan[self::FIRST]['label']);
        self::assertTrue($plan[self::FIRST]['disabled']);
        self::assertSame(hash('sha256', $body), $plan[self::FIRST]['digest']);
        self::assertSame(['image:' . self::FIRST], array_keys($changes));

        $product = $this->createMock(Product::class);
        $product->expects(self::never())->method('setMediaGalleryEntries');
        $gallery->apply($product, $plan, self::PROFILE);
    }

    public function testAppliesTheVerifiedBytesWithOneEntryAndBothRoles(): void
    {
        $body = base64_decode(self::PNG, true);
        $paths = [];
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::exactly(4))->method('request')->willReturnCallback(
            static function (string $url, array $headers, $destination) use ($body, &$paths): void {
                fwrite($destination, $body);
                $paths[] = stream_get_meta_data($destination)['uri'];
            }
        );
        $entry = $this->createMock(ProductAttributeMediaGalleryEntryInterface::class);
        foreach (['setMediaType', 'setPosition', 'setLabel', 'setDisabled'] as $method) {
            $entry->method($method)->willReturnSelf();
        }
        $entry->expects(self::once())->method('setContent')->with(self::callback(
            static fn (ImageContent $content): bool => $content->getBase64EncodedData() === self::PNG
                && $content->getType() === 'image/png'
                && $content->getName() === 'kramkit-' . hash('sha256', $body) . '.png'
        ))->willReturnSelf();
        $assigned = [];
        $entry->expects(self::exactly(2))->method('setTypes')->willReturnCallback(
            static function (array $roles) use ($entry, &$assigned): ProductAttributeMediaGalleryEntryInterface {
                $assigned[] = $roles;
                return $entry;
            }
        );
        $entries = $this->createMock(ProductAttributeMediaGalleryEntryInterfaceFactory::class);
        $entries->expects(self::once())->method('create')->willReturn($entry);
        $contents = $this->createStub(ImageContentInterfaceFactory::class);
        $contents->method('create')->willReturn(new ImageContent());
        $gallery = new Gallery($this->createStub(Filesystem::class), $contents, $entries, $this->remote($http));
        $changes = [];
        $plan = $gallery->inspect(['image' => self::FIRST, 'thumbnail' => self::SECOND], null, 0, $changes, self::PROFILE);

        $product = $this->createMock(Product::class);
        $product->expects(self::once())->method('setMediaGalleryEntries')->with([$entry]);
        $gallery->apply($product, $plan, self::PROFILE);
        self::assertSame([[], ['image', 'thumbnail']], $assigned);
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
    }

    public function testReusesAnExistingImageByBytesWithADifferentFilename(): void
    {
        $body = base64_decode(self::PNG, true);
        $file = $this->createStub(FileReadInterface::class);
        $file->method('read')->willReturn($body);
        $directory = $this->createMock(ReadInterface::class);
        $directory->expects(self::once())->method('isFile')->with('catalog/product/m/e/merchant.png')->willReturn(true);
        $directory->method('stat')->willReturn(['size' => strlen($body)]);
        $directory->method('openFile')->willReturn($file);

        $entry = $this->createStub(ProductAttributeMediaGalleryEntryInterface::class);
        $entry->method('getId')->willReturn(51);
        $entry->method('getMediaType')->willReturn('image');
        $entry->method('getFile')->willReturn('/m/e/merchant.png');
        $entry->method('getTypes')->willReturn(['image']);
        $product = $this->createStub(Product::class);
        $product->method('getMediaGalleryEntries')->willReturn([$entry]);

        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('request')->willReturnCallback(
            static function (string $url, array $headers, $destination) use ($body): void {
                fwrite($destination, $body);
            }
        );
        $changes = [];
        $plan = $this->gallery($http, $directory)->inspect(['image' => self::FIRST], $product, 0, $changes, self::PROFILE);
        self::assertSame(51, $plan[self::FIRST]['id']);
        self::assertSame([], $changes);
    }

    private function gallery(HttpClient $http, ?ReadInterface $media = null): Gallery
    {
        $filesystem = $this->createStub(Filesystem::class);
        if ($media !== null) {
            $filesystem->method('getDirectoryRead')->willReturn($media);
        }
        return new Gallery(
            $filesystem,
            $this->createStub(ImageContentInterfaceFactory::class),
            $this->createStub(ProductAttributeMediaGalleryEntryInterfaceFactory::class),
            $this->remote($http)
        );
    }

    private function remote(HttpClient $http): RemoteImage
    {
        $connections = $this->createStub(ConnectionConfig::class);
        $connections->method('get')->willReturn(['type' => 'media', 'host' => 'images.supplier.com', 'path_prefix' => '/catalog/']);
        return new RemoteImage($connections, new NetworkPolicy(), $http);
    }
}
