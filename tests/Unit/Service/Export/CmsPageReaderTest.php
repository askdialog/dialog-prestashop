<?php

namespace Dialog\AskDialog\Tests\Unit\Service\Export;

use Dialog\AskDialog\Repository\CmsRepository;
use Dialog\AskDialog\Service\Export\CmsPageReader;
use PHPUnit\Framework\TestCase;

class CmsPageReaderTest extends TestCase
{
    public function testGivesTheLastIdAsCursorWhileAnotherPageFollows()
    {
        $page = $this->reader([3, 7, 12])->readAfter(0, 2);

        $this->assertSame([3, 7], array_column($page['items'], 'id_cms'));
        $this->assertSame(7, $page['nextCursor']);
    }

    public function testEndsWithANullCursorWhenTheLastPageIsExactlyFull()
    {
        $page = $this->reader([3, 7, 12, 15])->readAfter(7, 2);

        $this->assertSame([12, 15], array_column($page['items'], 'id_cms'));
        $this->assertNull($page['nextCursor']);
    }

    public function testEndsWithANullCursorPastTheLastId()
    {
        $this->assertSame(['items' => [], 'nextCursor' => null], $this->reader([3])->readAfter(3, 2));
    }

    public function testGivesOneRecordEqualToItsItemInThePage()
    {
        $reader = $this->reader([3, 7]);

        $this->assertSame($reader->readAfter(3, 1)['items'][0], $reader->readOne(7));
        $this->assertNull($reader->readOne(4));
    }

    /**
     * @param int[] $storedIds pages of shops 1 and 2, without texts: their URLs need PrestaShop's \Link
     */
    private function reader(array $storedIds): CmsPageReader
    {
        $repository = $this->createStub(CmsRepository::class);
        $repository->method('findIdsAfter')->willReturnCallback(function (array $idShops, int $afterId, int $limit) use ($storedIds) {
            return array_slice(array_values(array_filter($storedIds, function (int $id) use ($afterId) {
                return $id > $afterId;
            })), 0, $limit);
        });
        $repository->method('findShopLinks')->willReturnCallback(function (array $ids, array $idShops) use ($storedIds) {
            $rows = [];
            foreach (array_intersect($storedIds, $ids) as $id) {
                foreach ($idShops as $idShop) {
                    $rows[] = ['id_cms' => (string) $id, 'active' => '1', 'id_shop' => (string) $idShop];
                }
            }

            return $rows;
        });
        $repository->method('findTranslations')->willReturn([]);

        return new CmsPageReader([1, 2], $repository);
    }
}
