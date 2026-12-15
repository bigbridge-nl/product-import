<?php

namespace BigBridge\ProductImport\Test\Unit;

use BigBridge\ProductImport\Model\Data\UrlRewrite;
use BigBridge\ProductImport\Model\Persistence\Magento2DbConnection;
use BigBridge\ProductImport\Model\Resource\MetaData;
use BigBridge\ProductImport\Model\Resource\Resolver\CategoryImporter;
use BigBridge\ProductImport\Model\Resource\Serialize\SerializeValueSerializer;
use BigBridge\ProductImport\Model\Resource\Storage\UrlRewriteStorage;
use ReflectionMethod;

class UrlRewriteStorageTest extends \PHPUnit\Framework\TestCase
{
    /** @var array[] values passed to each REPLACE INTO url_rewrite */
    private $replaced = [];

    /** @var array[] values passed to each INSERT INTO catalog_url_rewrite_product_category */
    private $inserted = [];

    public static function setUpBeforeClass(): void
    {
        // include Magento auto-loading
        require_once __DIR__ . '/../../../../../app/autoload.php';
    }

    public function testLaterRewriteForSameRequestPathReplacesEarlierOne()
    {
        // product 1 still has an old 301 at the path that product 2 now uses as its live url
        $this->replace([], [
            $this->rewrite(1, 'boxes/one.html', 0, 5),
            $this->rewrite(1, 'boxes/taken.html', 301, 5),
            $this->rewrite(2, 'boxes/two.html', 0, 5),
            $this->rewrite(2, 'boxes/taken.html', 0, 5),
        ]);

        $this->assertSame([['boxes/one.html', '1'], ['boxes/two.html', '2'], ['boxes/taken.html', '2']], $this->replacedPathsAndProducts());
        $this->assertSame([[1001, 5, '1'], [1002, 5, '2'], [1003, 5, '2']], $this->insertedRows());
    }

    public function testRedirectDoesNotReplaceNonRedirectInSameChunk()
    {
        $this->replace([], [
            $this->rewrite(2, 'boxes/taken.html', 0, 5),
            $this->rewrite(1, 'boxes/taken.html', 301, 5),
        ]);

        $this->assertSame([['boxes/taken.html', '2']], $this->replacedPathsAndProducts());
        $this->assertSame([[1001, 5, '2']], $this->insertedRows());
    }

    public function testExistingRulesStillApply()
    {
        $this->replace([
            'cms.html' => ['request_path' => 'cms.html', 'entity_type' => 'cms-page', 'redirect_type' => '0'],
            'live.html' => ['request_path' => 'live.html', 'entity_type' => 'product', 'redirect_type' => '0'],
        ], [
            $this->rewrite(1, 'cms.html', 0, 0),
            $this->rewrite(1, 'live.html', 301, 0),
            $this->rewrite(1, 'new.html', 0, 0),
        ]);

        $this->assertSame([['new.html', '1']], $this->replacedPathsAndProducts());
    }

    public function testChunkWithOnlySkippedRewritesDoesNotStopLaterChunks()
    {
        $urlRewrites = [];
        for ($i = 0; $i < Magento2DbConnection::REQUEST_PATHS_PER_CHUNK; $i++) {
            $urlRewrites[] = $this->rewrite(1, 'cms.html', 0, 0);
        }
        $urlRewrites[] = $this->rewrite(1, 'product.html', 0, 0);

        $this->replace([
            'cms.html' => ['request_path' => 'cms.html', 'entity_type' => 'cms-page', 'redirect_type' => '0'],
        ], $urlRewrites);

        $this->assertSame([['product.html', '1']], $this->replacedPathsAndProducts());
    }

    private function rewrite(int $productId, string $requestPath, int $redirectType, int $categoryId): UrlRewrite
    {
        $targetPath = 'catalog/product/view/id/' . $productId . ($categoryId ? '/category/' . $categoryId : '');

        return new UrlRewrite(null, $productId, $requestPath, $targetPath, $redirectType, 1, $categoryId, $redirectType === 0, $categoryId !== 0);
    }

    /**
     * @param array $existingRows url_rewrite rows already in the database, by request_path
     * @param UrlRewrite[] $urlRewrites
     */
    private function replace(array $existingRows, array $urlRewrites)
    {
        $this->replaced = $this->inserted = [];
        $pathIds = [];

        $db = $this->createMock(Magento2DbConnection::class);
        $db->method('fetchGrouped')->willReturnCallback(function ($query, $params) use ($existingRows) {
            return array_intersect_key($existingRows, array_flip(array_slice($params, 1)));
        });
        // REPLACE INTO gives each request path its own url_rewrite_id
        $db->method('replaceMultiple')->willReturnCallback(function ($table, $columns, $values) use (&$pathIds) {
            $this->replaced[] = $values;
            foreach (array_chunk($values, count($columns)) as $row) {
                $pathIds[$row[3]] = 1001 + count($pathIds);
            }
        });
        $db->method('fetchMap')->willReturnCallback(function () use (&$pathIds) {
            return $pathIds;
        });
        $db->method('insertMultiple')->willReturnCallback(function ($table, $columns, $values) {
            $this->inserted[] = $values;
        });

        $metaData = $this->createMock(MetaData::class);
        $metaData->urlRewriteTable = 'url_rewrite';
        $metaData->urlRewriteProductCategoryTable = 'catalog_url_rewrite_product_category';
        $metaData->valueSerializer = new SerializeValueSerializer();

        $storage = new UrlRewriteStorage($db, $metaData, $this->createMock(CategoryImporter::class));

        (new ReflectionMethod($storage, 'replaceUrlRewrites'))->invoke($storage, 1, $urlRewrites);
    }

    private function replacedPathsAndProducts(): array
    {
        $result = [];
        foreach ($this->replaced as $values) {
            foreach (array_chunk($values, 9) as $row) {
                $result[] = [$row[3], $row[2]];
            }
        }
        return $result;
    }

    private function insertedRows(): array
    {
        $result = [];
        foreach ($this->inserted as $values) {
            foreach (array_chunk($values, 3) as $row) {
                $result[] = $row;
            }
        }
        return $result;
    }
}
