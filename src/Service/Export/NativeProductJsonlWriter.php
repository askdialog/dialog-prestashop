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

/**
 * Writes the native product records to a file, one JSON object per line, in batches a caller
 * can resume.
 *
 * The caller keeps `lastId` and `bytes` between calls and hands them back. A call that died
 * after writing but before the caller saved them leaves lines past `bytes`: the next call cuts
 * them off first, so no product is written twice.
 */
class NativeProductJsonlWriter
{
    /** Products held in memory at once */
    public const DEFAULT_BATCH_SIZE = 500;

    private $reader;

    public function __construct(?NativeProductReader $reader = null)
    {
        $this->reader = $reader ?? new NativeProductReader();
    }

    /**
     * Appends the products after `$afterId` until the catalogue ends or the time is up; at least
     * one product is written per call, so a resumed run always moves forward
     *
     * @param string $path file to write, created when missing
     * @param int[] $shopIds
     * @param array<int, array{shopId: int, country: string}> $pricingContexts the same pairs on every call of a run
     * @param int $afterId `lastId` of the previous call, 0 to start
     * @param int $bytes `bytes` of the previous call, 0 to start
     * @param int $timeLimit seconds
     *
     * @return array{lastId: int, bytes: int, productsWritten: int, isComplete: bool}
     *
     * @throws \InvalidArgumentException for a batch of no product, which would pass for an empty catalogue
     * @throws \RuntimeException when the file cannot be written, or is shorter than `$bytes`
     */
    public function write(string $path, array $shopIds, array $pricingContexts, int $afterId, int $bytes, int $timeLimit, int $batchSize = self::DEFAULT_BATCH_SIZE): array
    {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('A batch holds at least one product, got ' . $batchSize);
        }

        $deadline = microtime(true) + $timeLimit;
        $file = $this->openAt($path, $bytes);
        $written = 0;

        try {
            while ($ids = $this->reader->nextIds($shopIds, $afterId, $batchSize)) {
                foreach ($this->reader->read($ids, $shopIds, $pricingContexts) as $idProduct => $record) {
                    $bytes += $this->writeLine($file, $idProduct, $record);
                    $afterId = $idProduct;
                    ++$written;
                    if (microtime(true) >= $deadline) {
                        return $this->progress($afterId, $bytes, $written, false);
                    }
                }
                // A product deleted since the ids were read has no record: go past it
                $afterId = max($ids);
            }

            return $this->progress($afterId, $bytes, $written, true);
        } finally {
            fclose($file);
        }
    }

    /** @return resource */
    private function openAt(string $path, int $bytes)
    {
        $file = fopen($path, 'c');
        if ($file === false) {
            throw new \RuntimeException('Cannot open ' . $path);
        }
        if (fstat($file)['size'] < $bytes) {
            fclose($file);
            throw new \RuntimeException('Cannot resume ' . $path . ': lines already written are missing');
        }
        ftruncate($file, $bytes);
        fseek($file, $bytes);

        return $file;
    }

    /** @param resource $file */
    private function writeLine($file, int $idProduct, array $record): int
    {
        $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Product ' . $idProduct . ' cannot be encoded: ' . json_last_error_msg());
        }

        $line = $json . "\n";
        if (fwrite($file, $line) !== strlen($line)) {
            throw new \RuntimeException('Cannot write product ' . $idProduct . ', disk full?');
        }

        return strlen($line);
    }

    private function progress(int $lastId, int $bytes, int $written, bool $isComplete): array
    {
        return ['lastId' => $lastId, 'bytes' => $bytes, 'productsWritten' => $written, 'isComplete' => $isComplete];
    }
}
