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

use Dialog\AskDialog\Service\Export\PricingContexts;
use PHPUnit\Framework\TestCase;

class PricingContextsTest extends TestCase
{
    public function testReadsShopsSharingACountry()
    {
        $this->assertSame(
            [['shopId' => 1, 'country' => 'FR'], ['shopId' => 12, 'country' => 'FR']],
            PricingContexts::fromQuery('1:FR,12:FR')
        );
    }

    /** @dataProvider malformedQueries */
    public function testRefusesAnythingElse(string $query)
    {
        $this->expectException(\InvalidArgumentException::class);
        PricingContexts::fromQuery($query);
    }

    public static function malformedQueries(): array
    {
        return [
            'empty' => [''],
            'no country' => ['1'],
            'lower case' => ['1:fr'],
            'three letters' => ['1:FRA'],
            'no shop' => ['0:FR'],
            'not a shop id' => ['a:FR'],
            'trailing comma' => ['1:FR,'],
            'trailing line' => ["1:FR\n"],
            'too many' => [implode(',', array_fill(0, PricingContexts::MAX_PAIRS + 1, '1:FR'))],
        ];
    }

    public function testReadsTheListOfTheBulkRequest()
    {
        $this->assertSame(
            [['shopId' => 1, 'country' => 'FR'], ['shopId' => 2, 'country' => 'FR']],
            PricingContexts::fromList([['shopId' => 1, 'country' => 'FR', 'extra' => true], ['shopId' => 2, 'country' => 'FR']])
        );
    }

    /**
     * @dataProvider malformedLists
     *
     * @param mixed $list
     */
    public function testRefusesAListThatWouldExportNoPrice($list)
    {
        $this->expectException(\InvalidArgumentException::class);
        PricingContexts::fromList($list);
    }

    public static function malformedLists(): array
    {
        return [
            'missing' => [null],
            'empty' => [[]],
            'not a list' => ['1:FR'],
            'one pair, not in a list' => [['shopId' => 1, 'country' => 'FR']],
            'an object keyed by name' => [['fr' => ['shopId' => 1, 'country' => 'FR']]],
            'a pair as text' => [['1:FR']],
            'no country' => [[['shopId' => 1]]],
            'shop id as text' => [[['shopId' => '1', 'country' => 'FR']]],
            'lower case' => [[['shopId' => 1, 'country' => 'fr']]],
            'two pairs in one' => [[['shopId' => 1, 'country' => 'FR,2:DE']]],
            'too many' => [array_fill(0, PricingContexts::MAX_PAIRS + 1, ['shopId' => 1, 'country' => 'FR'])],
        ];
    }
}
