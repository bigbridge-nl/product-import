<?php

namespace BigBridge\ProductImport\Test\Unit;

use BigBridge\ProductImport\Api\Data\SimpleProduct;
use BigBridge\ProductImport\Api\ImportConfig;
use BigBridge\ProductImport\Model\Data\Image;
use BigBridge\ProductImport\Model\Persistence\HttpCache;
use BigBridge\ProductImport\Model\Persistence\Magento2DbConnection;
use BigBridge\ProductImport\Model\Resource\MetaData;
use BigBridge\ProductImport\Model\Resource\Storage\ImageStorage;

class ImageTest extends \PHPUnit\Framework\TestCase
{
    public static function setUpBeforeClass(): void
    {
        // include Magento auto-loading
        require_once __DIR__ . '/../../../../../app/autoload.php';
    }

    public function testStoragePath()
    {
        $tests = [
            ["https://cdn.dugros.nl/media/64/bb/22/1795119851/18249001_1_(1).jpg?ts=1795119851", "/1/8/18249001_1_(1).jpg"],
            ["https://cdn.dugros.nl/media/64/bb/22/1795119851/18249001_1_(1).jpg", "/1/8/18249001_1_(1).jpg"],
            ["https://example.com/images/duck1.jpg#front", "/d/u/duck1.jpg"],
            ["//example.com/images/duck1.jpg?w=200&h=200", "/d/u/duck1.jpg"],
            [" https://example.com/images/duck1.jpg?ts=1", "/d/u/duck1.jpg"],
            ["/var/import/images/duck1.jpg", "/d/u/duck1.jpg"],
            ["/var/import/images/what?.jpg", "/w/h/what?.jpg"],
            ["duck1.jpg", "/d/u/duck1.jpg"],
        ];

        foreach ($tests as $test) {
            $image = new Image($test[0]);
            $this->assertSame($test[1], $image->getDefaultStoragePath(), $test[0]);
        }
    }

    public function testPathPart()
    {
        $this->assertSame("/a/duck1.jpg", Image::getPathPart("https://example.com/a/duck1.jpg?ts=1#x"));
        $this->assertSame("/a/duck1.jpg", Image::getPathPart("https://example.com/a/duck1.jpg"));
        $this->assertSame("/a/duck1.jpg", Image::getPathPart("//example.com/a/duck1.jpg?w=1"));
        $this->assertSame("", Image::getPathPart("https://example.com?x=1"));
        $this->assertSame("http:///example.com/a.jpg", Image::getPathPart("http:///example.com/a.jpg"));
        $this->assertSame("/var/import/what?.jpg", Image::getPathPart("/var/import/what?.jpg"));
    }

    public function testTemporaryStorageOfUrlWithQuery()
    {
        $cacheDir = sys_get_temp_dir() . '/product-import-image-test-' . uniqid();
        $url = "https://cdn.dugros.nl/media/64/bb/22/1795119851/18249001_1_(1).jpg?ts=1795119851";

        $httpCache = $this->createMock(HttpCache::class);
        $httpCache->expects($this->once())
            ->method('fetchFromUrl')
            ->willReturnCallback(function ($imagePath, $temporaryStoragePath) use ($url) {
                // the download keeps the query
                $this->assertSame($url, $imagePath);
                copy(__DIR__ . '/../images/duck1.jpg', $temporaryStoragePath);
                return '';
            });

        $storage = new ImageStorage(
            $this->createStub(Magento2DbConnection::class),
            $this->createStub(MetaData::class),
            $httpCache
        );

        $config = new ImportConfig();
        $config->imageCacheDir = $cacheDir;

        $product = new SimpleProduct('image-test');
        $image = $product->addImage($url);

        try {
            $storage->moveImagesToTemporaryLocation([$product], $config);

            $this->assertSame([], $product->getErrors());
            $this->assertSame($cacheDir . '/' . md5($url) . '-18249001_1_(1).jpg', $image->getTemporaryStoragePath());
        } finally {
            array_map('unlink', glob($cacheDir . '/*'));
            rmdir($cacheDir);
        }
    }
}
