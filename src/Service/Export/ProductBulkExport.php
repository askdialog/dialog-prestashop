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

namespace Dialog\AskDialog\Service\Export;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Dialog\AskDialog\Helper\FileLock;
use Dialog\AskDialog\Helper\Logger;
use Dialog\AskDialog\Helper\PathHelper;
use Dialog\AskDialog\Repository\ProductBulkRepository;
use Dialog\AskDialog\Repository\ProductRepository;
use Dialog\AskDialog\Repository\ShopRepository;
use Dialog\AskDialog\Service\AskDialogClient;

/**
 * The product bulk Dialog asks for: every native product in one products.jsonl.gz, sent to S3.
 *
 * No host is sure to let PHP work in the background, so the requests carry the work: each call to
 * run() works for a bounded time, saves its progress after every batch and answers `interrupted`,
 * and Dialog calls again. One process per shop works at a time, under a file lock; a call that
 * finds it held answers `in_progress` and does nothing.
 */
class ProductBulkExport
{
    /** Seconds a call writes products: Dialog gives up after 75, many proxies after 60 */
    private const WRITING_SECONDS = 45;

    /** Past this many seconds, a call leaves the upload to the next one, which has all its time for it */
    private const LATEST_UPLOAD_START = 15;

    /** PHP limits asked for: a call that writes, which may end on a long product, and one that uploads */
    private const WRITING_TIME_LIMIT = 120;
    private const UPLOAD_TIME_LIMIT = AskDialogClient::PRODUCTS_UPLOAD_SECONDS + 60;

    /**
     * Products per batch, by the number of calls in a row that ended without saving anything, most
     * often killed for the memory or the time a batch took. After the last one the export fails.
     */
    private const BATCH_SIZES = [25, 5, 1, 1];

    /** What Dialog's upload form accepts */
    private const MAX_UPLOAD_BYTES = 500000000;

    private $repository;
    private $productRepository;
    private $shopRepository;
    private $writer;

    /** @var AskDialogClient|null */
    private $client;

    public function __construct(?ProductBulkRepository $repository = null, ?ProductRepository $productRepository = null, ?ShopRepository $shopRepository = null, ?NativeProductJsonlWriter $writer = null, ?AskDialogClient $client = null)
    {
        $this->repository = $repository ?? new ProductBulkRepository();
        $this->productRepository = $productRepository ?? new ProductRepository();
        $this->shopRepository = $shopRepository ?? new ShopRepository();
        $this->writer = $writer ?? new NativeProductJsonlWriter();
        $this->client = $client;
    }

    /**
     * Starts the operation, or takes it further. The same values always name the same operation;
     * any other ones replace it.
     *
     * @param int $idShop shop the operation belongs to
     * @param int[] $shopIds shops whose products are exported
     * @param array<int, array{shopId: int, country: string}> $pricingContexts
     *
     * @return array{operationId: string, status: string, progress: int, message: string}
     */
    public function run(int $idShop, array $shopIds, string $runId, string $attemptId, array $pricingContexts): array
    {
        $startedAt = microtime(true);
        $operationId = substr(hash('sha256', json_encode([$idShop, $runId, $attemptId, $pricingContexts])), 0, 32);

        // One request at a time decides which operation is the shop's: two that overlap could end each other
        $turn = FileLock::acquire($this->lockPath($idShop, 'start'), true);
        try {
            $this->repository->createMissingTable();
            $operation = $this->repository->find($idShop, $operationId);
            if ($operation === null) {
                $total = $this->productRepository->countInShops($shopIds);
                $this->repository->create($idShop, $operationId, $runId, $attemptId, $pricingContexts, $total);
                $operation = $this->get($idShop, $operationId);
            }
            if ($operation['status'] !== ProductBulkRepository::STATUS_IN_PROGRESS) {
                return $this->answer($operation, false);
            }
            $this->repository->replaceOthers($idShop, $operationId);
        } finally {
            $turn->release();
        }

        $lock = FileLock::acquire($this->lockPath($idShop));
        if ($lock === null) {
            return $this->answer($operation, true);
        }

        try {
            // Read again: the call that held the lock may have moved it since
            $operation = $this->get($idShop, $operationId);
            if ($operation['status'] === ProductBulkRepository::STATUS_IN_PROGRESS) {
                $this->advance($operation, $shopIds, $startedAt);
            }

            return $this->answer($this->get($idShop, $operationId), false);
        } finally {
            $lock->release();
        }
    }

    /**
     * Where the operation stands, without working on it
     *
     * @return array{operationId: string, status: string, progress: int|null, message: string}
     */
    public function status(int $idShop, string $operationId): array
    {
        $lock = FileLock::acquire($this->lockPath($idShop));
        if ($lock !== null) {
            $lock->release();
        }

        $operation = $this->repository->find($idShop, $operationId);
        if ($operation === null) {
            return [
                'operationId' => $operationId,
                'status' => ProductBulkRepository::STATUS_FAILED,
                'progress' => null,
                'message' => 'This shop has no such operation',
            ];
        }

        return $this->answer($operation, $lock === null);
    }

    /**
     * Works on the operation for one call. Any error is a failure of this call, which the next one
     * tries again with a smaller batch, until BATCH_SIZES runs out.
     */
    private function advance(array $operation, array $shopIds, float $startedAt): void
    {
        $operationId = $operation['operation_id'];
        try {
            // Dialog may give up on a call that is still useful
            ignore_user_abort(true);
            $this->allowSeconds(self::WRITING_TIME_LIMIT);
            $this->cleanFiles($operation);

            if (!$operation['is_written']) {
                $this->beginTry($operation);
                $this->writeProducts($operation, $shopIds, $startedAt);
                $operation = $this->get($operation['id_shop'], $operationId);
            }
            if ($operation['is_written'] && microtime(true) - $startedAt <= self::LATEST_UPLOAD_START) {
                $this->beginTry($operation);
                $this->upload($operation);
            }
        } catch (ProductBulkRefusedException $e) {
            $this->fail($operation, $e->getMessage());
        } catch (\Throwable $e) {
            Logger::log('[AskDialog] Product bulk ' . $operationId . ': ' . $e->getMessage(), 3);
            $operation = $this->get($operation['id_shop'], $operationId);
            $message = $this->publicMessage($e, $operation);
            if ($operation['failures'] >= count(self::BATCH_SIZES)) {
                $this->fail($operation, $message);
            } else {
                $this->repository->save($operationId, ['message' => $message]);
            }
        }

        $operation = $this->get($operation['id_shop'], $operationId);
        if ($operation['status'] !== ProductBulkRepository::STATUS_IN_PROGRESS) {
            $this->deleteFile($this->filePath($operation));
        }
    }

    /**
     * What Dialog may read of an error: the others can hold a path of the server or a query
     */
    private function publicMessage(\Throwable $error, array $operation): string
    {
        if ($error instanceof ProductBulkUploadException) {
            return $error->getMessage();
        }

        return ($operation['is_written'] ? 'The upload failed' : 'The products after ' . $operation['last_id'] . ' could not be written')
            . ', see the logs of the module';
    }

    /**
     * Counts the try before it starts, since a call that runs out of memory or time cannot say so
     */
    private function beginTry(array $operation): void
    {
        if ($operation['failures'] >= count(self::BATCH_SIZES)) {
            throw new ProductBulkRefusedException($operation['message'] ?? ($operation['is_written']
                ? 'The server stopped every call before its upload ended'
                : 'The server stopped every call on the products after ' . $operation['last_id'] . ', at their memory or time limit'));
        }
        $this->repository->save($operation['operation_id'], ['failures' => $operation['failures'] + 1]);
    }

    private function writeProducts(array $operation, array $shopIds, float $startedAt): void
    {
        // Priced nowhere, every product would read as "remove the offers" on Dialog's side
        if (!(new NativePriceCalculator($operation['pricing_contexts'], $shopIds, $this->shopRepository))->hasContexts()) {
            throw new ProductBulkRefusedException('No requested pricing context is a shop of this install and a country it serves');
        }

        $progress = $this->writer->write(
            $this->filePath($operation),
            $shopIds,
            $operation['pricing_contexts'],
            $operation['last_id'],
            $operation['bytes'],
            (int) ceil($startedAt + $this->writingSeconds() - microtime(true)),
            self::BATCH_SIZES[$operation['failures']],
            function (array $progress) use ($operation): bool {
                // Before the save: a call killed in between would leave a file nothing checks again
                if ($progress['bytes'] > self::MAX_UPLOAD_BYTES) {
                    throw new ProductBulkRefusedException('The file is over the 500 MB Dialog accepts');
                }

                return $this->repository->save($operation['operation_id'], [
                    'products' => $operation['products'] + $progress['productsWritten'],
                    'last_id' => $progress['lastId'],
                    'bytes' => $progress['bytes'],
                    'failures' => 0,
                    'message' => null,
                ]);
            }
        );
        if ($progress['isComplete']) {
            $this->repository->save($operation['operation_id'], ['is_written' => 1, 'failures' => 0]);
        }
    }

    /**
     * Dialog takes any file at the key as the whole catalogue, so this one is read back first
     */
    private function upload(array $operation): void
    {
        $path = $this->filePath($operation);
        $this->allowSeconds(self::UPLOAD_TIME_LIMIT);
        $client = $this->client ?? new AskDialogClient();
        try {
            $this->checkFile($path, $operation);
            $form = $client->requestProductsUploadForm($operation['run_id'], $operation['attempt_id']);
        } finally {
            $this->repository->reconnect();
        }
        // Both take a while on a large catalogue or a slow network: another attempt may have come since
        if ($this->get($operation['id_shop'], $operation['operation_id'])['status'] !== ProductBulkRepository::STATUS_IN_PROGRESS) {
            return;
        }
        try {
            $status = $client->uploadProducts($form['url'], $form['fields'], $path)->getStatusCode();
        } finally {
            $this->repository->reconnect();
        }
        if ($status < 200 || $status > 299) {
            throw new ProductBulkUploadException('S3 answered HTTP ' . $status . ' to the upload');
        }

        $this->repository->save($operation['operation_id'], ['status' => ProductBulkRepository::STATUS_SUCCESS, 'message' => null]);
    }

    private function checkFile(string $path, array $operation): void
    {
        if ($operation['products'] === 0) {
            throw new ProductBulkRefusedException('The shop has no product to export');
        }

        clearstatcache(true, $path);
        $size = is_file($path) ? filesize($path) : 0;
        $lines = $size === $operation['bytes'] ? NativeProductJsonlWriter::countLines($path) : 0;
        if ($lines !== $operation['products']) {
            throw new ProductBulkRefusedException('The file does not hold the ' . $operation['products'] . ' products written');
        }
    }

    private function fail(array $operation, string $message): void
    {
        $this->repository->save($operation['operation_id'], ['status' => ProductBulkRepository::STATUS_FAILED, 'message' => $message]);
    }

    private function get(int $idShop, string $operationId): array
    {
        $operation = $this->repository->find($idShop, $operationId);
        if ($operation === null) {
            throw new \RuntimeException('Product bulk operation ' . $operationId . ' disappeared');
        }

        return $operation;
    }

    /**
     * @param bool $isWorkedOn whether a process holds the shop's lock
     */
    private function answer(array $operation, bool $isWorkedOn): array
    {
        $status = $operation['status'];
        if ($status === ProductBulkRepository::STATUS_IN_PROGRESS && !$isWorkedOn) {
            $status = 'interrupted';
        }

        // 100 is for a file S3 accepted. Products added since the count would pass it.
        $progress = $status === ProductBulkRepository::STATUS_SUCCESS
            ? 100
            : min(99, (int) (100 * $operation['products'] / max(1, $operation['total_products'])));
        $message = $operation['message'] ?? $operation['products'] . ' of ' . $operation['total_products'] . ' products written';

        return [
            'operationId' => $operation['operation_id'],
            'status' => $status,
            'progress' => $progress,
            'message' => mb_substr($message, 0, 300),
        ];
    }

    /** Seconds this call may write, within the limit PHP really applies to it */
    private function writingSeconds(): int
    {
        $limit = (int) ini_get('max_execution_time');

        return $limit > 0 ? min(self::WRITING_SECONDS, max(5, $limit - 10)) : self::WRITING_SECONDS;
    }

    /** Hosts may disable set_time_limit(): the limit then stays theirs */
    private function allowSeconds(int $seconds): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit($seconds);
        }
    }

    /**
     * Leaves this operation's file as the only one of the shop, then drops what any export
     * abandoned a day ago. The archives of the historical export live elsewhere.
     */
    private function cleanFiles(array $operation): void
    {
        foreach (glob(PathHelper::getTmpDir() . $this->filePrefix($operation['id_shop']) . '*') ?: [] as $path) {
            if ($path !== $this->filePath($operation)) {
                $this->deleteFile($path);
            }
        }
        PathHelper::cleanTmpFiles();
    }

    private function deleteFile(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }

    private function filePath(array $operation): string
    {
        return PathHelper::getTmpDir() . $this->filePrefix($operation['id_shop']) . $operation['operation_id'] . '.jsonl.gz';
    }

    private function filePrefix(int $idShop): string
    {
        return 'products_shop_' . $idShop . '_';
    }

    /** A dot file, which cleanTmpFiles() skips: deleting a held lock would let a second process in */
    private function lockPath(int $idShop, string $purpose = 'work'): string
    {
        return PathHelper::getTmpDir() . '.products_shop_' . $idShop . '.' . $purpose . '.lock';
    }
}
