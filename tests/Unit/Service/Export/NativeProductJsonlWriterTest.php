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

use Dialog\AskDialog\Service\Export\NativeProductJsonlWriter;
use Dialog\AskDialog\Service\Export\NativeProductReader;
use PHPUnit\Framework\TestCase;

class NativeProductJsonlWriterTest extends TestCase
{
    private const LINES = "{\"id_product\":2}\n{\"id_product\":3}\n{\"id_product\":7}\n";

    private $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'jsonl');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testWritesOneLinePerProductAcrossBatches()
    {
        $progress = $this->writer()->write($this->path, [1], [], 0, 0, 60, 2);

        $this->assertSame(self::LINES, $this->unzipped());
        $this->assertSame(['lastId' => 7, 'bytes' => filesize($this->path), 'productsWritten' => 3, 'isComplete' => true], $progress);
        $this->assertSame(3, NativeProductJsonlWriter::countLines($this->path));
    }

    public function testResumesOutOfTimeWithoutRepeatingTheLinesOfACallThatDied()
    {
        $first = $this->writer()->write($this->path, [1], [], 0, 0, 0, 2);
        $this->assertSame(['lastId' => 2, 'bytes' => filesize($this->path), 'productsWritten' => 1, 'isComplete' => false], $first);

        // Written by a call that died before its progress was saved
        file_put_contents($this->path, substr((string) gzencode("{\"id_product\":3}\n"), 0, 20), FILE_APPEND);
        $this->writer()->write($this->path, [1], [], $first['lastId'], $first['bytes'], 60, 2);

        $this->assertSame(self::LINES, $this->unzipped());
    }

    public function testRefusesToResumeAFileThatLostLines()
    {
        $this->expectException(\RuntimeException::class);
        $this->writer()->write($this->path, [1], [], 2, 17, 60);
    }

    public function testHandsOverEachBatchAndStopsWhenTheCallerSaysSo()
    {
        $saved = [];
        $progress = $this->writer()->write($this->path, [1], [], 0, 0, 60, 2, function (array $progress) use (&$saved): bool {
            $saved[] = $progress;

            return false;
        });

        $this->assertSame([['lastId' => 3, 'bytes' => filesize($this->path), 'productsWritten' => 2, 'isComplete' => false]], $saved);
        $this->assertSame($saved[0], $progress);
    }

    public function testReplacesABrokenCharacterInsteadOfStoppingAtItsProduct()
    {
        $reader = $this->createMock(NativeProductReader::class);
        $reader->method('nextIds')->willReturnOnConsecutiveCalls([1], []);
        $reader->method('read')->willReturnCallback(function (): \Generator {
            yield 1 => ['name' => "caf\xE9"];
        });
        (new NativeProductJsonlWriter($reader))->write($this->path, [1], [], 0, 0, 60);

        $this->assertSame("{\"name\":\"caf\u{FFFD}\"}\n", $this->unzipped());
    }

    public function testCountsNoLineInAFileCutInTheMiddleOfOne()
    {
        file_put_contents($this->path, gzencode("{\"id_product\":2}\n{\"id_pro"));

        $this->assertSame(0, NativeProductJsonlWriter::countLines($this->path));
    }

    /** gzdecode() stops after the first member */
    private function unzipped(): string
    {
        return implode('', (array) gzfile($this->path));
    }

    /** Products 2, 3 and 7, and 5 deleted between the read of the ids and that of the products */
    private function writer(): NativeProductJsonlWriter
    {
        $reader = $this->createMock(NativeProductReader::class);
        $reader->method('nextIds')->willReturnCallback(function (array $shopIds, int $afterId, int $limit): array {
            return array_slice(array_values(array_filter([2, 3, 5, 7], function (int $id) use ($afterId): bool {
                return $id > $afterId;
            })), 0, $limit);
        });
        $reader->method('read')->willReturnCallback(function (array $ids): \Generator {
            foreach (array_diff($ids, [5]) as $id) {
                yield $id => ['id_product' => $id];
            }
        });

        return new NativeProductJsonlWriter($reader);
    }
}
