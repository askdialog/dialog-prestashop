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

use Dialog\AskDialog\Service\Export\NativeProductRecordBuilder;
use PHPUnit\Framework\TestCase;

class NativeProductRecordBuilderTest extends TestCase
{
    private const NO_ROWS = [
        'shops' => [],
        'categories' => [],
        'translations' => [],
        'features' => [],
        'tags' => [],
        'options' => [],
        'combinations' => [],
        'images' => [],
        'stock' => [],
        'prices' => [],
    ];

    /** The line the ticket's contract shares with dialog-ecom, with its `locale` as PrestaShop stores it */
    public function testKeepsTheNamesAndValuesOfTheContract()
    {
        $record = $this->build(['id_product' => '42', 'id_category_default' => '5'], [
            'shops' => [['id_shop' => '1', 'active' => '1', 'id_category_default' => '5']],
            'categories' => [['id_category' => '5']],
            'translations' => [$this->translation(['name' => 'Vélo', 'url' => 'https://shop.example/velo'])],
            'combinations' => [$this->combination(['id_product_attribute' => '7', 'reference' => 'V7'])],
        ]);

        $this->assertSame(42, $record['id_product']);
        $this->assertSame([1], $record['shopIds']);
        $this->assertSame(5, $record['id_category_default']);
        $this->assertSame([5], $record['categoryIds']);
        $this->assertSame(
            ['id_shop' => 1, 'locale' => 'fr-FR', 'name' => 'Vélo', 'url' => 'https://shop.example/velo'],
            array_slice($record['translations'][0], 0, 4)
        );
        $this->assertSame(7, $record['combinations'][0]['id_product_attribute']);
        $this->assertSame('V7', $record['combinations'][0]['reference']);
        $this->assertSame([], $record['combinations'][0]['attributes']);
        $this->assertSame([], $record['combinations'][0]['prices']);
        $this->assertSame([], $record['images']);
        $this->assertSame([], $record['stock_available']);
    }

    public function testPricesAProductOnlyWhenItHasNoCombination()
    {
        $simple = $this->build([], []);
        $this->assertSame([], $simple['combinations']);
        $this->assertSame([], $simple['prices']);

        $this->assertArrayNotHasKey('prices', $this->build([], ['combinations' => [$this->combination([])]]));
    }

    /** The amounts of the contract, for two shops sharing a country, and those of a currency without decimals */
    public function testWritesPricesAsDecimalStrings()
    {
        $euros = ['country' => 'FR', 'currency' => 'EUR', 'precision' => 2];
        $record = $this->build([], ['prices' => [
            $euros + ['shopId' => 1, 'price' => 89.0, 'regularPrice' => 99.0],
            $euros + ['shopId' => 2, 'price' => 1105.0, 'regularPrice' => null],
            $euros + ['shopId' => 3, 'price' => 0.0, 'regularPrice' => 12.5],
            ['shopId' => 4, 'country' => 'JP', 'currency' => 'JPY', 'precision' => 0, 'price' => 1200.0, 'regularPrice' => null],
        ]]);

        $this->assertSame([
            ['shopId' => 1, 'country' => 'FR', 'currency' => 'EUR', 'price' => '89.00', 'regularPrice' => '99.00'],
            ['shopId' => 2, 'country' => 'FR', 'currency' => 'EUR', 'price' => '1105.00', 'regularPrice' => null],
            ['shopId' => 3, 'country' => 'FR', 'currency' => 'EUR', 'price' => '0.00', 'regularPrice' => '12.50'],
            ['shopId' => 4, 'country' => 'JP', 'currency' => 'JPY', 'price' => '1200', 'regularPrice' => null],
        ], $record['prices']);
    }

    public function testKeepsZerosAndMissingValuesApart()
    {
        // No `mpn` column before PrestaShop 1.7.7
        $record = $this->build(['ean13' => null, 'upc' => '', 'reference' => '0'], ['stock' => [
            $this->stock(['quantity' => '0', 'physical_quantity' => null]),
        ]]);

        $this->assertSame(
            ['reference' => '0', 'ean13' => null, 'upc' => '', 'isbn' => null, 'mpn' => null],
            array_intersect_key($record, array_flip(['reference', 'ean13', 'upc', 'isbn', 'mpn']))
        );
        $this->assertNull($record['manufacturer']);
        $this->assertSame(0, $record['stock_available'][0]['quantity']);
        $this->assertNull($record['stock_available'][0]['physical_quantity']);
    }

    public function testGroupsOptionsAndFeaturesByIdWithTheirTexts()
    {
        $option = ['id_attribute_group' => '1', 'group_position' => '0'];
        $feature = ['id_feature' => '3', 'id_feature_value' => '8'];
        $record = $this->build([], [
            'options' => [
                $option + ['id_attribute' => '2', 'attribute_position' => '1', 'id_lang' => '1', 'group_name' => 'Taille', 'attribute_name' => 'M'],
                $option + ['id_attribute' => '2', 'attribute_position' => '1', 'id_lang' => '2', 'group_name' => 'Size', 'attribute_name' => null],
                $option + ['id_attribute' => '4', 'attribute_position' => '2', 'id_lang' => '1', 'group_name' => 'Taille', 'attribute_name' => 'L'],
            ],
            'features' => [
                $feature + ['id_lang' => '1', 'feature_name' => 'Matière', 'feature_value' => 'Coton'],
                $feature + ['id_lang' => '2', 'feature_name' => null, 'feature_value' => null],
            ],
        ]);

        $this->assertSame([[
            'id_attribute_group' => 1,
            'position' => 0,
            'translations' => [['locale' => 'fr-FR', 'name' => 'Taille'], ['locale' => 'en-GB', 'name' => 'Size']],
            'values' => [
                ['id_attribute' => 2, 'position' => 1, 'translations' => [['locale' => 'fr-FR', 'name' => 'M']]],
                ['id_attribute' => 4, 'position' => 2, 'translations' => [['locale' => 'fr-FR', 'name' => 'L']]],
            ],
        ]], $record['options']);
        $this->assertSame([[
            'id_feature' => 3,
            'id_feature_value' => 8,
            'translations' => [['locale' => 'fr-FR', 'name' => 'Matière', 'value' => 'Coton']],
        ]], $record['features']);
    }

    public function testKeepsTheCoverOfEachShop()
    {
        $image = ['id_image' => '9', 'position' => '1', 'cover' => '1', 'url' => 'https://shop.example/9/velo.jpg'];
        $record = $this->build([], ['images' => [
            $image + ['id_shop' => '1', 'shop_cover' => '1'],
            $image + ['id_shop' => '2', 'shop_cover' => null],
            ['id_image' => '10', 'cover' => null, 'id_shop' => null, 'shop_cover' => null] + $image,
        ]]);

        $this->assertSame([
            ['id_image' => 9, 'position' => 1, 'cover' => true, 'shopIds' => [1, 2], 'coverShopIds' => [1], 'url' => 'https://shop.example/9/velo.jpg'],
            ['id_image' => 10, 'position' => 1, 'cover' => false, 'shopIds' => [], 'coverShopIds' => [], 'url' => 'https://shop.example/9/velo.jpg'],
        ], $record['images']);
    }

    private function build(array $product, array $rows): array
    {
        return (new NativeProductRecordBuilder([1 => 'fr-FR', 2 => 'en-GB']))->build($product + [
            'id_product' => '1',
            'id_category_default' => '2',
            'active' => '1',
            'date_add' => '2026-12-01 10:00:00',
            'manufacturer_name' => null,
        ], $rows + self::NO_ROWS);
    }

    private function translation(array $values): array
    {
        return $values + ['id_shop' => '1', 'id_lang' => '1', 'description' => null, 'description_short' => null, 'link_rewrite' => 'velo'];
    }

    private function combination(array $values): array
    {
        return $values + ['id_product_attribute' => '1', 'shops' => [], 'attributes' => [], 'images' => [], 'prices' => []];
    }

    private function stock(array $values): array
    {
        return $values + [
            'id_product_attribute' => '0',
            'id_shop' => 1,
            'id_shop_group' => '0',
            'reserved_quantity' => '0',
            'out_of_stock' => '2',
            'allows_orders' => false,
        ];
    }
}
