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
 * Shapes the native rows of one product into its record: a line of products.jsonl.gz and the
 * answer of the products controller.
 *
 * Keeps PrestaShop's names and values. A missing value is null and never a default, so a zero
 * always comes from the store; what to sell, how to title it and which variant a product
 * without combinations gets are Dialog's decisions.
 */
class NativeProductRecordBuilder
{
    private const CODES = ['reference', 'ean13', 'upc', 'isbn', 'mpn'];

    /** @var array<int, string> id_lang => locale */
    private $locales;

    /**
     * @param array<int, string> $locales id_lang => locale of every language the rows hold
     */
    public function __construct(array $locales)
    {
        $this->locales = $locales;
    }

    /**
     * @param array<string, mixed> $product native row, with `manufacturer_name`
     * @param array<string, array<int, array<string, mixed>>> $rows the product's rows by kind: `shops`,
     *                                                              `categories`, `translations` and `images` (both with their `url`), `features`, `tags`,
     *                                                              `options`, `combinations` (each with its `shops`, `attributes`, `images` and `prices`
     *                                                              rows), `stock` (each with its `id_shop` and `allows_orders`) and `prices`, those of
     *                                                              a product without combinations
     *
     * @return array<string, mixed>
     */
    public function build(array $product, array $rows): array
    {
        $record = [
            'id_product' => (int) $product['id_product'],
            'shopIds' => $this->ids($rows['shops'], 'id_shop'),
            'id_category_default' => $this->integer($product['id_category_default']),
            'categoryIds' => $this->ids($rows['categories'], 'id_category'),
            'active' => (bool) $product['active'],
            'product_shop' => array_map([$this, 'shop'], $rows['shops']),
            'date_add' => $product['date_add'],
        ] + $this->codes($product) + [
            'manufacturer' => $product['manufacturer_name'],
            'tags' => array_map([$this, 'tag'], $rows['tags']),
            'translations' => array_map([$this, 'translation'], $rows['translations']),
            'features' => $this->features($rows['features']),
            'options' => $this->options($rows['options']),
            'combinations' => array_map([$this, 'combination'], $rows['combinations']),
            'images' => $this->images($rows['images']),
            'stock_available' => array_map([$this, 'stock'], $rows['stock']),
        ];
        if (empty($record['combinations'])) {
            $record['prices'] = array_map([$this, 'price'], $rows['prices']);
        }

        return $record;
    }

    private function shop(array $row): array
    {
        return [
            'id_shop' => (int) $row['id_shop'],
            'active' => (bool) $row['active'],
            'id_category_default' => $this->integer($row['id_category_default']),
        ];
    }

    private function tag(array $row): array
    {
        return ['locale' => $this->locale($row), 'name' => $row['name']];
    }

    private function translation(array $row): array
    {
        return [
            'id_shop' => (int) $row['id_shop'],
            'locale' => $this->locale($row),
            'name' => $row['name'],
            'url' => $row['url'],
            'description' => $row['description'],
            'description_short' => $row['description_short'],
            'link_rewrite' => $row['link_rewrite'],
        ];
    }

    /** One feature per value the product holds, from its rows per language */
    private function features(array $rows): array
    {
        $features = [];
        foreach ($rows as $row) {
            $key = $row['id_feature'] . ':' . $row['id_feature_value'];
            if (!isset($features[$key])) {
                $features[$key] = [
                    'id_feature' => (int) $row['id_feature'],
                    'id_feature_value' => (int) $row['id_feature_value'],
                    'translations' => [],
                ];
            }
            if ($row['feature_name'] !== null || $row['feature_value'] !== null) {
                $features[$key]['translations'][] = [
                    'locale' => $this->locale($row),
                    'name' => $row['feature_name'],
                    'value' => $row['feature_value'],
                ];
            }
        }

        return array_values($features);
    }

    /** Attribute groups with their values, from one row per value and language */
    private function options(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $idGroup = (int) $row['id_attribute_group'];
            $idAttribute = (int) $row['id_attribute'];
            $locale = $this->locale($row);

            if (!isset($groups[$idGroup])) {
                $groups[$idGroup] = [
                    'id_attribute_group' => $idGroup,
                    'position' => $this->integer($row['group_position']),
                    'translations' => [],
                    'values' => [],
                ];
            }
            if (!isset($groups[$idGroup]['values'][$idAttribute])) {
                $groups[$idGroup]['values'][$idAttribute] = [
                    'id_attribute' => $idAttribute,
                    'position' => $this->integer($row['attribute_position']),
                    'translations' => [],
                ];
            }
            // Every value of the group repeats the group's name
            if ($row['group_name'] !== null) {
                $groups[$idGroup]['translations'][$locale] = ['locale' => $locale, 'name' => $row['group_name']];
            }
            if ($row['attribute_name'] !== null) {
                $groups[$idGroup]['values'][$idAttribute]['translations'][] = ['locale' => $locale, 'name' => $row['attribute_name']];
            }
        }

        return array_map(function (array $group): array {
            $group['translations'] = array_values($group['translations']);
            $group['values'] = array_values($group['values']);

            return $group;
        }, array_values($groups));
    }

    private function combination(array $row): array
    {
        return [
            'id_product_attribute' => (int) $row['id_product_attribute'],
            'shopIds' => $this->ids($row['shops'], 'id_shop'),
        ] + $this->codes($row) + [
            'imageIds' => $this->ids($row['images'], 'id_image'),
            'attributes' => array_map(function (array $attribute): array {
                return [
                    'id_attribute_group' => (int) $attribute['id_attribute_group'],
                    'id_attribute' => (int) $attribute['id_attribute'],
                ];
            }, $row['attributes']),
            'prices' => array_map([$this, 'price'], $row['prices']),
        ];
    }

    /** One requested shop and country pair, its amounts written with the currency's own decimals */
    private function price(array $row): array
    {
        return [
            'shopId' => $row['shopId'],
            'country' => $row['country'],
            'currency' => $row['currency'],
            'price' => number_format($row['price'], $row['precision'], '.', ''),
            'regularPrice' => $row['regularPrice'] === null ? null : number_format($row['regularPrice'], $row['precision'], '.', ''),
        ];
    }

    /** One image per id, from its rows per shop */
    private function images(array $rows): array
    {
        $images = [];
        foreach ($rows as $row) {
            $idImage = (int) $row['id_image'];
            if (!isset($images[$idImage])) {
                $images[$idImage] = [
                    'id_image' => $idImage,
                    'position' => $this->integer($row['position']),
                    'cover' => (bool) $row['cover'],
                    'shopIds' => [],
                    'coverShopIds' => [],
                    'url' => $row['url'],
                ];
            }
            if ($row['id_shop'] !== null) {
                $images[$idImage]['shopIds'][] = (int) $row['id_shop'];
                if ($row['shop_cover']) {
                    $images[$idImage]['coverShopIds'][] = (int) $row['id_shop'];
                }
            }
        }

        return array_values($images);
    }

    private function stock(array $row): array
    {
        return [
            'id_product_attribute' => (int) $row['id_product_attribute'],
            'id_shop' => (int) $row['id_shop'],
            // Above 0, the quantity is the one the group's shops share
            'id_shop_group' => (int) $row['id_shop_group'],
            'quantity' => $this->integer($row['quantity']),
            'physical_quantity' => $this->integer($row['physical_quantity']),
            'reserved_quantity' => $this->integer($row['reserved_quantity']),
            'out_of_stock' => $this->integer($row['out_of_stock']),
            'allowOutOfStockOrders' => $row['allows_orders'],
        ];
    }

    private function locale(array $row): string
    {
        return $this->locales[(int) $row['id_lang']];
    }

    private function codes(array $row): array
    {
        $codes = [];
        foreach (self::CODES as $code) {
            $codes[$code] = $row[$code] ?? null;
        }

        return $codes;
    }

    /** @return int[] */
    private function ids(array $rows, string $column): array
    {
        return array_map('intval', array_column($rows, $column));
    }

    private function integer($value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
