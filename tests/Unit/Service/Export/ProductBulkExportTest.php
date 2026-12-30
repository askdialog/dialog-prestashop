<?php
/**
 * 2026 Dialog
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 * versions in the future. If you wish to customize PrestaShop for your
 * needs please refer to http://www.prestashop.com for more information.
 *
 * @author    Axel Paillaud <contact@axelweb.fr>
 * @copyright 2026 Dialog
 * @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

namespace Dialog\AskDialog\Tests\Unit\Service\Export;

use Dialog\AskDialog\Helper\PathHelper;
use Dialog\AskDialog\Repository\ProductBulkRepository;
use Dialog\AskDialog\Repository\ProductRepository;
use Dialog\AskDialog\Repository\ShopRepository;
use Dialog\AskDialog\Service\AskDialogClient;
use Dialog\AskDialog\Service\Export\NativeProductJsonlWriter;
use Dialog\AskDialog\Service\Export\NativeProductReader;
use Dialog\AskDialog\Service\Export\ProductBulkExport;
use Dialog\AskDialog\Service\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

class ProductBulkExportTest extends TestCase
{
    private const ID = '11111111-1111-4111-8111-111111111111';
    private const OTHER_ID = '22222222-2222-4222-8222-222222222222';

    /** @var array<string, array<string, mixed>> the table */
    private $exports = [];

    /** @var int[] ids of the catalogue */
    private $catalogue = [2, 3, 7];

    /** @var string[] countries the shop serves */
    private $countries = ['FR', 'BE'];

    /** @var callable|null called with the id of each product read */
    private $onRead;

    /** @var string[] export ids a form was requested for */
    private $forms = [];

    /** @var string[] content of each file S3 received */
    private $uploads = [];

    /** @var HttpResponse */
    private $formResponse;

    /** @var int */
    private $s3Status = 204;

    protected function setUp(): void
    {
        array_map('unlink', $this->files());
        $this->formResponse = new HttpResponse(200, '{"productsUploadUrl":{"url":"https://s3.test","fields":{"key":"k"}}}');
    }

    public function testUploadsTheWholeCatalogueOnce()
    {
        list($status, $answer) = $this->post();

        $this->assertSame(200, $status);
        $this->assertSame([self::ID, 'success', 100], [$answer['exportId'], $answer['status'], $answer['progress']]);
        $this->assertSame([3, 3], [$answer['objectCount'], $answer['totalCount']]);
        $this->assertSame([self::ID], $this->forms);
        $this->assertSame(["{\"id_product\":2}\n{\"id_product\":3}\n{\"id_product\":7}\n"], $this->uploads);
        $this->assertSame([], $this->files());

        $this->assertSame([200, $answer], $this->post());
        $this->assertSame($answer, $this->export()->status(1, self::ID));
        $this->assertNull($this->export()->status(2, self::ID), 'an export of another shop');
        $this->assertCount(1, $this->uploads);
    }

    public function testResumesWithoutLosingOrRepeatingAProduct()
    {
        $this->catalogue = range(1, 60);
        $this->onRead = function (int $id): void {
            if ($id === 30) {
                throw new \RuntimeException('This product cannot be read');
            }
        };
        $this->assertSame('interrupted', $this->post()[1]['status']);

        $this->onRead = null;
        $this->assertSame('success', $this->post()[1]['status']);
        $this->assertSame([$this->lines(range(1, 60))], $this->uploads);
    }

    public function testReportsProgressWhileAnotherCallWorks()
    {
        $statuses = [];
        $this->onRead = function (int $id) use (&$statuses): void {
            if ($id === 3) {
                $statuses = [$this->post()[1]['status'], $this->export()->status(1, self::ID)['status']];
            }
        };

        $this->assertSame('success', $this->post()[1]['status']);
        $this->assertSame(['in_progress', 'in_progress'], $statuses);
        $this->assertSame([$this->lines([2, 3, 7])], $this->uploads);
    }

    public function testRefusesAnotherExportUntilTheFirstIsCanceled()
    {
        $this->s3Status = 503;
        $this->post();
        $this->s3Status = 204;

        list($status, $answer) = $this->post(self::OTHER_ID);
        $this->assertSame([409, self::ID], [$status, $answer['exportId']]);

        $this->assertSame('canceled', $this->export()->cancel(1, self::ID)['status']);
        $this->assertSame([], $this->files());
        $this->assertSame('success', $this->post(self::OTHER_ID)[1]['status']);
        $this->assertSame('canceled', $this->post()[1]['status'], 'a canceled export does not start again');
    }

    public function testAnExportCanceledWhileItIsWrittenIsNotUploaded()
    {
        $this->catalogue = range(1, 60);
        $this->onRead = function (int $id): void {
            if ($id === 10) {
                $this->export()->cancel(1, self::ID);
            }
        };

        $this->assertSame('canceled', $this->post()[1]['status']);
        $this->assertSame([], $this->forms);
        $this->assertSame([], $this->files());
    }

    public function testCancelingAnUnknownOrFinishedExportChangesNothing()
    {
        $this->assertNull($this->export()->cancel(1, self::ID));

        $answer = $this->post()[1];
        $this->assertSame($answer, $this->export()->cancel(1, self::ID));
    }

    public function testFailsBeforeAnyUploadWhenOneContextIsNotServed()
    {
        $this->countries = ['BE'];

        $this->assertSame('failed', $this->post()[1]['status']);
        $this->assertSame([], $this->forms);
    }

    /**
     * @dataProvider momentsOfARemoval
     */
    public function testFailsWhenAContextDisappears(bool $isFileWritten)
    {
        $this->catalogue = range(1, 60);
        if ($isFileWritten) {
            $this->s3Status = 503;
            $this->post();
            $this->countries = ['FR'];
        } else {
            $this->onRead = function (int $id): void {
                if ($id === 30) {
                    $this->countries = ['FR'];
                }
            };
        }
        $uploads = count($this->uploads);

        $this->assertSame('failed', $this->post()[1]['status']);
        $this->assertCount($uploads, $this->uploads);
        $this->assertSame([], $this->files());
    }

    public static function momentsOfARemoval(): array
    {
        return ['while products are written' => [false], 'before a resume that only has to upload' => [true]];
    }

    public function testRefusesTheSameExportWithOtherContexts()
    {
        $this->post();

        $this->assertSame(400, $this->export()->run(1, [1], self::ID, [['shopId' => 1, 'country' => 'FR']])[0]);
        $sameInAnotherOrder = [['shopId' => 1, 'country' => 'BE'], ['shopId' => 1, 'country' => 'FR']];
        $this->assertSame(200, $this->export()->run(1, [1], self::ID, $sameInAnotherOrder)[0]);
    }

    public function testUploadsAgainAfterARefusalOfDialogOrS3()
    {
        $form = $this->formResponse;
        $this->formResponse = new HttpResponse(409, '{}');
        $this->assertSame('interrupted', $this->post()[1]['status']);

        $this->formResponse = $form;
        $this->s3Status = 503;
        $this->assertSame('interrupted', $this->post()[1]['status']);

        $this->s3Status = 204;
        $this->assertSame('success', $this->post()[1]['status']);
        $this->assertSame([$this->lines([2, 3, 7]), $this->lines([2, 3, 7])], $this->uploads);
    }

    public function testNeverUploadsAnEmptyCatalogue()
    {
        $this->catalogue = [];

        $this->assertSame('failed', $this->post()[1]['status']);
        $this->assertSame([], $this->forms);
    }

    public function testNeverUploadsAFileThatLostProducts()
    {
        $this->s3Status = 503;
        $this->post();
        file_put_contents($this->files()[0], substr((string) file_get_contents($this->files()[0]), 0, -10));

        $this->assertSame('failed', $this->post()[1]['status']);
        $this->assertCount(1, $this->uploads);
    }

    public function testStopsWritingOnceTheFileIsOverWhatDialogAccepts()
    {
        $this->onRead = function (): void {
            throw new \RuntimeException('This product cannot be read');
        };
        $this->post();
        $this->onRead = null;
        // A sparse file: 500 MB long, nothing on the disk
        $file = fopen($this->files()[0], 'c');
        ftruncate($file, 500000000);
        fclose($file);
        $this->exports[self::ID]['bytes'] = 500000000;

        $answer = $this->post()[1];
        $this->assertSame(['failed', 0], [$answer['status'], $answer['objectCount']]);
        $this->assertSame([], $this->forms);
        $this->assertSame([], $this->files());
    }

    private function post(string $exportId = self::ID): array
    {
        return $this->export()->run(1, [1], $exportId, [['shopId' => 1, 'country' => 'FR'], ['shopId' => 1, 'country' => 'BE']]);
    }

    /** @param int[] $ids */
    private function lines(array $ids): string
    {
        return '{"id_product":' . implode("}\n{\"id_product\":", $ids) . "}\n";
    }

    /** @return string[] */
    private function files(): array
    {
        return glob(PathHelper::getTmpDir() . 'products_*') ?: [];
    }

    private function export(): ProductBulkExport
    {
        $products = $this->createMock(ProductRepository::class);
        $products->method('countInShops')->willReturn(count($this->catalogue));
        $shops = $this->createMock(ShopRepository::class);
        $shops->method('findCountriesByShop')->willReturnCallback(function (): array {
            return [1 => array_map(function (string $country): array {
                return ['iso_code' => $country];
            }, $this->countries)];
        });

        $reader = $this->createMock(NativeProductReader::class);
        $reader->method('nextIds')->willReturnCallback(function (array $shopIds, int $afterId, int $limit): array {
            return array_slice(array_values(array_filter($this->catalogue, function (int $id) use ($afterId): bool {
                return $id > $afterId;
            })), 0, $limit);
        });
        $reader->method('read')->willReturnCallback(function (array $ids): \Generator {
            foreach ($ids as $id) {
                if ($this->onRead !== null) {
                    ($this->onRead)($id);
                }
                yield $id => ['id_product' => $id];
            }
        });

        $client = $this->createMock(AskDialogClient::class);
        $client->method('requestProductsUploadForm')->willReturnCallback(function (string $exportId): HttpResponse {
            $this->forms[] = $exportId;

            return $this->formResponse;
        });
        $client->method('uploadProducts')->willReturnCallback(function (string $url, array $fields, string $path): HttpResponse {
            $this->uploads[] = implode('', (array) gzfile($path));

            return new HttpResponse($this->s3Status, '');
        });

        return new ProductBulkExport($this->repository(), $products, $shops, new NativeProductJsonlWriter($reader), $client);
    }

    private function repository(): ProductBulkRepository
    {
        $repository = $this->createMock(ProductBulkRepository::class);
        $repository->method('find')->willReturnCallback(function (int $idShop, string $exportId): ?array {
            $export = $this->exports[$exportId] ?? null;

            return $export !== null && $export['id_shop'] === $idShop ? $export : null;
        });
        $repository->method('findInProgress')->willReturnCallback(function (): ?string {
            return array_search('in_progress', array_column($this->exports, 'status', 'export_id'), true) ?: null;
        });
        $repository->method('create')->willReturnCallback(function (int $idShop, string $exportId, array $contexts, int $total): void {
            $this->exports[$exportId] = [
                'export_id' => $exportId, 'id_shop' => $idShop, 'pricing_contexts' => $contexts, 'total_products' => $total,
                'status' => 'in_progress', 'products' => 0, 'last_id' => 0, 'bytes' => 0, 'is_written' => 0, 'message' => null,
            ];
        });
        $repository->method('save')->willReturnCallback(function (array $export, array $fields): bool {
            $exportId = $export['export_id'];
            if ($this->exports[$exportId]['status'] === 'in_progress') {
                $this->exports[$exportId] = $fields + $this->exports[$exportId];
            }

            return $this->exports[$exportId]['status'] === 'in_progress';
        });

        return $repository;
    }
}
