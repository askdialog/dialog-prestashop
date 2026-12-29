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

use Dialog\AskDialog\Helper\FileLock;
use Dialog\AskDialog\Helper\PathHelper;
use Dialog\AskDialog\Repository\ProductBulkRepository;
use Dialog\AskDialog\Repository\ProductRepository;
use Dialog\AskDialog\Repository\ShopRepository;
use Dialog\AskDialog\Service\AskDialogClient;
use Dialog\AskDialog\Service\Export\NativeProductJsonlWriter;
use Dialog\AskDialog\Service\Export\NativeProductReader;
use Dialog\AskDialog\Service\Export\ProductBulkExport;
use Dialog\AskDialog\Service\Export\ProductBulkRefusedException;
use Dialog\AskDialog\Service\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

class ProductBulkExportTest extends TestCase
{
    private const RUN = '11111111-1111-4111-8111-111111111111';
    private const CONTEXTS = [['shopId' => 1, 'country' => 'FR']];

    /** @var array<string, array<string, mixed>> the table */
    private $operations = [];

    /** @var int[] ids of the catalogue */
    private $catalogue = [2, 3, 7];

    /** @var int|null product whose extraction throws */
    private $brokenProduct;

    /** @var array<int, int[]> ids of each batch read */
    private $batches = [];

    /** @var string[] content of each file S3 received */
    private $uploads = [];

    /** @var int */
    private $s3Status = 204;

    /** @var \Exception|null */
    private $formError;

    /** @var bool */
    private $hasTable = true;

    /** @var bool false once the database closed a connection left idle */
    private $isConnected = true;

    /** @var bool whether another attempt comes while the form is requested */
    private $isReplacedAtForm = false;

    protected function setUp(): void
    {
        array_map('unlink', $this->files());
    }

    public function testUploadsTheWholeCatalogueThenAnswersSuccessWithoutDoingItAgain()
    {
        $answer = $this->post('a1');

        $this->assertSame('success', $answer['status']);
        $this->assertSame(100, $answer['progress']);
        $this->assertSame(["{\"id_product\":2}\n{\"id_product\":3}\n{\"id_product\":7}\n"], $this->uploads);
        $this->assertSame([], $this->files());

        $this->assertSame($answer, $this->post('a1'));
        $this->assertSame($answer, $this->export()->status(1, $answer['operationId']));
        $this->assertCount(1, $this->uploads);
    }

    public function testStartsNothingWhileAnotherProcessWorks()
    {
        $lock = FileLock::acquire(PathHelper::getTmpDir() . '.products_shop_1.work.lock');
        $first = $this->post('a1');
        $again = $this->post('a1');
        $lock->release();

        $this->assertSame('in_progress', $first['status']);
        $this->assertSame($first, $again);
        $this->assertSame([], $this->batches);
        $this->assertSame('interrupted', $this->export()->status(1, $first['operationId'])['status']);
    }

    public function testAnotherAttemptReplacesTheFormerForGood()
    {
        $this->s3Status = 503;
        $former = $this->post('a1');
        $this->s3Status = 204;
        $next = $this->post('a2');

        $this->assertSame('interrupted', $former['status']);
        $this->assertSame('success', $next['status']);
        $this->assertNotSame($former['operationId'], $next['operationId']);

        $late = $this->post('a1');
        $this->assertSame([$former['operationId'], 'failed'], [$late['operationId'], $late['status']]);
        $this->assertCount(2, $this->uploads);
    }

    public function testAReplacedOperationStopsAtItsNextBatchAndIsNotUploaded()
    {
        $this->catalogue = range(1, 60);
        $answer = $this->post('a1', function () {
            $operation = &$this->operations[key($this->operations)];
            $operation['status'] = 'failed';
        });

        $this->assertSame('failed', $answer['status']);
        $this->assertCount(1, $this->batches);
        $this->assertSame([], $this->uploads);
        $this->assertSame([], $this->files());
    }

    public function testAnOperationReplacedJustBeforeItsUploadIsNotUploaded()
    {
        $this->isReplacedAtForm = true;

        $this->assertSame('failed', $this->post('a1')['status']);
        $this->assertSame([], $this->uploads);
        $this->assertSame([], $this->files());
    }

    public function testRetriesAFailingBatchWithFewerProductsThenFails()
    {
        $this->catalogue = range(1, 40);
        $this->brokenProduct = 30;

        $statuses = [];
        do {
            $answer = $this->post('a1');
            $statuses[] = $answer['status'];
        } while ($answer['status'] === 'interrupted' && count($statuses) < 20);

        $this->assertSame('failed', $answer['status']);
        $this->assertSame('The products after 29 could not be written, see the logs of the module', $answer['message']);
        $this->assertSame([30], end($this->batches));
        $this->assertLessThan(10, count($statuses));
        $this->assertSame([], $this->uploads);
    }

    public function testFailsACallKilledEveryTimeBeforeItCouldSayWhy()
    {
        $this->s3Status = 503;
        $operationId = $this->post('a1')['operationId'];
        $this->operations[$operationId] = ['failures' => 4, 'message' => null, 'is_written' => 0] + $this->operations[$operationId];

        $answer = $this->post('a1');

        $this->assertSame('failed', $answer['status']);
        $this->assertStringContainsString('products after 7', $answer['message']);
    }

    public function testUploadsAgainAfterAnErrorOfS3ButNotForever()
    {
        $this->s3Status = 503;
        $statuses = [];
        for ($call = 0; $call < 4; ++$call) {
            $statuses[] = $this->post('a1')['status'];
        }

        $this->assertSame(['interrupted', 'interrupted', 'interrupted', 'failed'], $statuses);
        $this->assertCount(1, $this->batches);
    }

    public function testStopsWhenDialogRefusesTheForm()
    {
        $this->formError = new ProductBulkRefusedException('Dialog refused the upload: HTTP 409');

        $answer = $this->post('a1');

        $this->assertSame(['failed', 'Dialog refused the upload: HTTP 409'], [$answer['status'], $answer['message']]);
        $this->assertSame([], $this->files());
    }

    public function testNeverUploadsAnEmptyCatalogue()
    {
        $this->catalogue = [];

        $this->assertSame('failed', $this->post('a1')['status']);
        $this->assertSame([], $this->uploads);
    }

    public function testNeverUploadsAFileThatLostProducts()
    {
        $this->s3Status = 503;
        $this->post('a1');
        file_put_contents($this->files()[0], substr((string) file_get_contents($this->files()[0]), 0, -10));

        $this->assertSame('failed', $this->post('a1')['status']);
        $this->assertCount(1, $this->uploads);
    }

    public function testStopsWritingAsSoonAsTheFileIsOverWhatDialogAccepts()
    {
        $this->catalogue = range(1, 60);
        $lock = FileLock::acquire(PathHelper::getTmpDir() . '.products_shop_1.work.lock');
        $operationId = $this->post('a1')['operationId'];
        $lock->release();
        // A sparse file: 500 MB long, nothing on the disk
        $file = fopen(PathHelper::getTmpDir() . 'products_shop_1_' . $operationId . '.jsonl.gz', 'c');
        ftruncate($file, 500000000);
        fclose($file);
        $this->operations[$operationId]['bytes'] = 500000000;

        $answer = $this->post('a1');

        $this->assertSame(['failed', 'The file is over the 500 MB Dialog accepts'], [$answer['status'], $answer['message']]);
        $this->assertSame(500000000, $this->operations[$operationId]['bytes'], 'a batch over the limit is never saved');
        $this->assertCount(1, $this->batches);
        $this->assertSame([], $this->files());
    }

    public function testCreatesTheTableAnUpgradeCouldNotCreate()
    {
        $this->hasTable = false;

        $this->assertSame('success', $this->post('a1')['status']);
    }

    public function testKeepsThePathsOfTheServerOutOfTheMessage()
    {
        $this->s3Status = 503;
        $operationId = $this->post('a1')['operationId'];
        $this->assertSame('S3 answered HTTP 503 to the upload', $this->operations[$operationId]['message']);

        // Products saved whose file is gone: the writer's error names its path
        $this->operations[$operationId]['is_written'] = 0;
        array_map('unlink', $this->files());

        $this->assertSame('The products after 7 could not be written, see the logs of the module', $this->post('a1')['message']);
    }

    public function testRefusesContextsThatWouldPriceNothing()
    {
        $answer = $this->export()->run(1, [1], self::RUN, 'a1', [['shopId' => 1, 'country' => 'DE'], ['shopId' => 9, 'country' => 'FR']]);

        $this->assertSame('failed', $answer['status']);
        $this->assertSame([], $this->batches);
    }

    public function testDoesNotKnowTheOperationOfAnotherShop()
    {
        $operationId = $this->post('a1')['operationId'];

        $answer = $this->export()->status(2, $operationId);

        $this->assertSame([$operationId, 'failed'], [$answer['operationId'], $answer['status']]);
    }

    private function post(string $attemptId, ?callable $onBatch = null): array
    {
        return $this->export($onBatch)->run(1, [1], self::RUN, $attemptId, self::CONTEXTS);
    }

    /** @return string[] */
    private function files(): array
    {
        return glob(PathHelper::getTmpDir() . 'products_*') ?: [];
    }

    private function export(?callable $onBatch = null): ProductBulkExport
    {
        $products = $this->createMock(ProductRepository::class);
        $products->method('countInShops')->willReturn(count($this->catalogue));
        $shops = $this->createMock(ShopRepository::class);
        $shops->method('findCountriesByShop')->willReturn([1 => [['iso_code' => 'FR']]]);

        $reader = $this->createMock(NativeProductReader::class);
        $reader->method('nextIds')->willReturnCallback(function (array $shopIds, int $afterId, int $limit): array {
            return array_slice(array_values(array_filter($this->catalogue, function (int $id) use ($afterId): bool {
                return $id > $afterId;
            })), 0, $limit);
        });
        $reader->method('read')->willReturnCallback(function (array $ids) use ($onBatch): \Generator {
            $this->batches[] = $ids;
            foreach ($ids as $id) {
                if ($id === $this->brokenProduct) {
                    throw new \RuntimeException('Product ' . $id . ' is broken');
                }
                yield $id => ['id_product' => $id];
            }
            if ($onBatch !== null) {
                $onBatch();
            }
        });

        $client = $this->createMock(AskDialogClient::class);
        $client->method('requestProductsUploadForm')->willReturnCallback(function (): array {
            $this->isConnected = false;
            if ($this->formError !== null) {
                throw $this->formError;
            }
            if ($this->isReplacedAtForm) {
                $this->operations[key($this->operations)]['status'] = 'failed';
            }

            return ['url' => 'https://s3.test', 'fields' => []];
        });
        $client->method('uploadProducts')->willReturnCallback(function (string $url, array $fields, string $path): HttpResponse {
            $this->isConnected = false;
            $this->uploads[] = implode('', (array) gzfile($path));

            return new HttpResponse($this->s3Status, '');
        });

        return new ProductBulkExport($this->repository(), $products, $shops, new NativeProductJsonlWriter($reader), $client);
    }

    private function repository(): ProductBulkRepository
    {
        $repository = $this->createMock(ProductBulkRepository::class);
        $repository->method('createMissingTable')->willReturnCallback(function (): void {
            $this->hasTable = true;
        });
        $repository->method('reconnect')->willReturnCallback(function (): void {
            $this->isConnected = true;
        });
        $repository->method('find')->willReturnCallback(function (int $idShop, string $operationId): ?array {
            if (!$this->hasTable || !$this->isConnected) {
                throw new \RuntimeException('Query failed');
            }
            $operation = $this->operations[$operationId] ?? null;

            return $operation !== null && $operation['id_shop'] === $idShop ? $operation : null;
        });
        $repository->method('create')->willReturnCallback(function (int $idShop, string $operationId, string $runId, string $attemptId, array $contexts, int $total): void {
            $this->operations[$operationId] = [
                'operation_id' => $operationId, 'id_shop' => $idShop, 'run_id' => $runId, 'attempt_id' => $attemptId,
                'pricing_contexts' => $contexts, 'total_products' => $total, 'status' => 'in_progress',
                'products' => 0, 'last_id' => 0, 'bytes' => 0, 'is_written' => 0, 'failures' => 0, 'message' => null,
            ];
        });
        $repository->method('replaceOthers')->willReturnCallback(function (int $idShop, string $operationId): void {
            foreach ($this->operations as $id => $operation) {
                if ($id !== $operationId && $operation['id_shop'] === $idShop && $operation['status'] === 'in_progress') {
                    $this->operations[$id]['status'] = 'failed';
                }
            }
        });
        $repository->method('save')->willReturnCallback(function (string $operationId, array $fields): bool {
            if ($this->operations[$operationId]['status'] === 'in_progress') {
                $this->operations[$operationId] = $fields + $this->operations[$operationId];
            }

            return $this->operations[$operationId]['status'] === 'in_progress';
        });

        return $repository;
    }
}
