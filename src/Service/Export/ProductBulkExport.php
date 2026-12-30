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
 * The product bulk: every native product in one products.jsonl.gz, sent to S3 for Dialog.
 *
 * No host is sure to let PHP work in the background, so the requests carry the work: each call to
 * run() works for a bounded time, saves its progress after every batch and answers `interrupted`.
 * Dialog calls again to go on, for as long as it wants to, or cancels.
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

    /** Products per batch, fewer when they have many combinations */
    private const BATCH_SIZE = 25;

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

    /** @param mixed $value */
    public static function isExportId($value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $value) === 1;
    }

    /**
     * Starts the export, or takes it further
     *
     * @param int[] $shopIds shops whose products are exported
     * @param array<int, array{shopId: int, country: string}> $pricingContexts
     *
     * @return array{0: int, 1: array<string, mixed>} HTTP status and body of the answer
     */
    public function run(int $idShop, array $shopIds, string $exportId, array $pricingContexts): array
    {
        $startedAt = microtime(true);

        // Two requests that overlap must not both find the shop free
        $turn = FileLock::acquire($this->lockPath($idShop, 'start'), true);
        try {
            $this->repository->createMissingTable();
            $export = $this->repository->find($idShop, $exportId);
            if ($export === null) {
                $current = $this->repository->findInProgress($idShop);
                if ($current !== null) {
                    return [409, ['error' => 'Another export is in progress', 'exportId' => $current]];
                }
                $this->repository->create($idShop, $exportId, $pricingContexts, $this->productRepository->countInShops($shopIds));
                $export = $this->get($idShop, $exportId);
            }
        } finally {
            $turn->release();
        }
        // The same pairs, whatever their order
        $pairs = function (array $contexts): array {
            return array_fill_keys(array_map('json_encode', $contexts), true);
        };
        if ($pairs($export['pricing_contexts']) != $pairs($pricingContexts)) {
            return [400, ['error' => 'This export was started with other pricingContexts']];
        }
        if ($export['status'] !== ProductBulkRepository::STATUS_IN_PROGRESS) {
            return [200, $this->answer($export, false)];
        }

        $lock = FileLock::acquire($this->lockPath($idShop, 'work'));
        if ($lock === null) {
            return [200, $this->answer($export, true)];
        }
        try {
            // Read again: the call that held the lock may have moved it since
            $this->work($this->get($idShop, $exportId), $shopIds, $startedAt);

            $export = $this->get($idShop, $exportId);
            if ($export['status'] !== ProductBulkRepository::STATUS_IN_PROGRESS) {
                $this->deleteFile($this->filePath($export));
            }

            return [200, $this->answer($export, false)];
        } finally {
            $lock->release();
        }
    }

    /**
     * Where the export stands, without working on it
     *
     * @return array<string, mixed>|null null when the shop has no such export
     */
    public function status(int $idShop, string $exportId): ?array
    {
        $lock = FileLock::acquire($this->lockPath($idShop, 'work'));
        if ($lock !== null) {
            $lock->release();
        }
        $this->repository->createMissingTable();
        $export = $this->repository->find($idShop, $exportId);

        return $export === null ? null : $this->answer($export, $lock === null);
    }

    /**
     * Ends the export, unless it already did. A call that writes it stops at its next batch; one
     * that is sending the file to S3 is not stopped, and the export stays canceled.
     *
     * @return array<string, mixed>|null null when the shop has no such export
     */
    public function cancel(int $idShop, string $exportId): ?array
    {
        $this->repository->createMissingTable();
        $export = $this->repository->find($idShop, $exportId);
        if ($export === null) {
            return null;
        }
        $this->repository->save($export, ['status' => ProductBulkRepository::STATUS_CANCELED, 'message' => null]);
        $export = $this->get($idShop, $exportId);
        if ($export['status'] === ProductBulkRepository::STATUS_CANCELED) {
            $this->deleteFile($this->filePath($export));
        }

        return $this->answer($export, false);
    }

    /** Works on the export for one call. An error ends the call, not the export: Dialog decides what to do next. */
    private function work(array $export, array $shopIds, float $startedAt): void
    {
        try {
            // Dialog may give up on a call that is still useful
            ignore_user_abort(true);
            $this->allowSeconds(self::WRITING_TIME_LIMIT);
            PathHelper::cleanTmpFiles();

            if (!$this->repository->save($export, ['message' => null]) || !$this->hasEveryContext($export, $shopIds)) {
                return;
            }
            if (!$export['is_written'] && !$this->write($export, $shopIds, $startedAt)) {
                return;
            }
            if (microtime(true) - $startedAt <= self::LATEST_UPLOAD_START) {
                $this->upload($this->get($export['id_shop'], $export['export_id']));
            }
        } catch (\Throwable $e) {
            // Its text can hold a path of the server or a query: it stays in the shop
            Logger::log('[AskDialog] Product bulk ' . $export['export_id'] . ': ' . $e->getMessage(), 3);
            $this->repository->save($export, ['message' => 'The last call ended on an error, see the logs of the module']);
        }
    }

    /**
     * Without one of its contexts, the catalogue would tell Dialog to remove the offers of that context
     */
    private function hasEveryContext(array $export, array $shopIds): bool
    {
        $served = $this->shopRepository->findCountriesByShop();
        foreach ($export['pricing_contexts'] as $context) {
            $idShop = $context['shopId'];
            if (!in_array($idShop, $shopIds, true) || !in_array($context['country'], array_column($served[$idShop] ?? [], 'iso_code'), true)) {
                return $this->fail($export, 'Shop ' . $idShop . ' does not serve ' . $context['country']);
            }
        }

        return true;
    }

    /** @return bool whether the file is complete */
    private function write(array $export, array $shopIds, float $startedAt): bool
    {
        $path = $this->filePath($export);
        if ($this->sizeOf($path) < $export['bytes']) {
            return $this->fail($export, 'The products already written are gone');
        }

        $progress = $this->writer->write(
            $path,
            $shopIds,
            $export['pricing_contexts'],
            $export['last_id'],
            $export['bytes'],
            (int) ceil($startedAt + $this->writingSeconds() - microtime(true)),
            self::BATCH_SIZE,
            function (array $progress) use ($export, $shopIds): bool {
                // Before the save, so that no batch over the limit or short of a price is ever resumed from
                if ($progress['bytes'] > self::MAX_UPLOAD_BYTES) {
                    return $this->fail($export, 'The file is over the 500 MB Dialog accepts');
                }

                return $this->hasEveryContext($export, $shopIds) && $this->repository->save($export, [
                    'products' => $export['products'] + $progress['productsWritten'],
                    'last_id' => $progress['lastId'],
                    'bytes' => $progress['bytes'],
                ]);
            }
        );

        return $progress['isComplete'] && $this->repository->save($export, ['is_written' => 1]);
    }

    /**
     * Dialog takes the file as the whole catalogue, so it is read back first
     */
    private function upload(array $export): void
    {
        $path = $this->filePath($export);
        $this->allowSeconds(self::UPLOAD_TIME_LIMIT);
        $client = $this->client ?? new AskDialogClient();
        try {
            $isWhole = $export['products'] > 0
                && $this->sizeOf($path) === $export['bytes']
                && NativeProductJsonlWriter::countLines($path) === $export['products'];
            $response = $isWhole ? $client->requestProductsUploadForm($export['export_id']) : null;
        } finally {
            $this->repository->reconnect();
        }
        if ($response === null) {
            $this->fail($export, $export['products'] === 0 ? 'The shop has no product to export' : 'The file does not hold the products written');

            return;
        }

        $form = json_decode($response->getContent(), true)['productsUploadUrl'] ?? null;
        $isInProgress = $this->repository->save($export, [
            'message' => isset($form['url'], $form['fields']) ? null : 'Dialog gave no upload form: HTTP ' . $response->getStatusCode(),
        ]);
        if (!$isInProgress || !isset($form['url'], $form['fields'])) {
            return;
        }

        try {
            $status = $client->uploadProducts($form['url'], $form['fields'], $path)->getStatusCode();
        } finally {
            $this->repository->reconnect();
        }
        $this->repository->save($export, $status >= 200 && $status <= 299
            ? ['status' => ProductBulkRepository::STATUS_SUCCESS]
            : ['message' => 'S3 answered HTTP ' . $status . ' to the upload']);
    }

    /** @return bool always false, for the callers that stop there */
    private function fail(array $export, string $message): bool
    {
        $this->repository->save($export, ['status' => ProductBulkRepository::STATUS_FAILED, 'message' => $message]);

        return false;
    }

    private function get(int $idShop, string $exportId): array
    {
        $export = $this->repository->find($idShop, $exportId);
        if ($export === null) {
            throw new \RuntimeException('Product bulk ' . $exportId . ' disappeared');
        }

        return $export;
    }

    /**
     * @param bool $isWorkedOn whether a process holds the shop's lock
     */
    private function answer(array $export, bool $isWorkedOn): array
    {
        $status = $export['status'];
        if ($status === ProductBulkRepository::STATUS_IN_PROGRESS && !$isWorkedOn) {
            $status = 'interrupted';
        }

        return [
            'exportId' => $export['export_id'],
            'status' => $status,
            // 100 is for a file S3 accepted. Products added since the count would pass it.
            'progress' => $status === ProductBulkRepository::STATUS_SUCCESS
                ? 100
                : min(99, (int) (100 * $export['products'] / max(1, $export['total_products']))),
            'objectCount' => $export['products'],
            'totalCount' => $export['total_products'],
            'message' => $export['products'] . ' of ' . $export['total_products'] . ' products written'
                . ($export['message'] === null ? '' : '. ' . $export['message']),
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

    private function deleteFile(string $path): void
    {
        if (is_file($path)) {
            // Another request may delete it first
            @unlink($path);
        }
    }

    private function sizeOf(string $path): int
    {
        clearstatcache(true, $path);

        return is_file($path) ? (int) filesize($path) : 0;
    }

    private function filePath(array $export): string
    {
        return PathHelper::getTmpDir() . 'products_shop_' . $export['id_shop'] . '_' . $export['export_id'] . '.jsonl.gz';
    }

    /** A dot file, which cleanTmpFiles() skips: deleting a held lock would let a second process in */
    private function lockPath(int $idShop, string $purpose): string
    {
        return PathHelper::getTmpDir() . '.products_shop_' . $idShop . '.' . $purpose . '.lock';
    }
}
