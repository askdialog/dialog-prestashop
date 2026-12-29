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

namespace Dialog\AskDialog\Repository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Repository for product data
 * Handles bulk loading of product information
 */
class ProductRepository extends AbstractRepository
{
    /**
     * Bulk load products with multilingual data
     *
     * @param array $productIds Array of product IDs
     * @param int $idLang Language ID
     * @param int $idShop Shop ID
     *
     * @return array Indexed by id_product
     */
    public function findByIdsWithLang(array $productIds, $idLang, $idShop)
    {
        if (empty($productIds)) {
            return [];
        }

        $sql = 'SELECT
                    p.id_product,
                    p.active,
                    p.date_add,
                    p.id_category_default,
                    p.ean13,
                    pl.name,
                    pl.description,
                    pl.description_short,
                    pl.link_rewrite
                FROM ' . $this->getPrefix() . 'product p
                INNER JOIN ' . $this->getPrefix() . 'product_lang pl
                    ON p.id_product = pl.id_product
                    AND pl.id_lang = ' . (int) $idLang . '
                    AND pl.id_shop = ' . (int) $idShop . '
                INNER JOIN ' . $this->getPrefix() . 'product_shop ps
                    ON p.id_product = ps.id_product
                    AND ps.id_shop = ' . (int) $idShop . '
                WHERE p.id_product IN (' . $this->escapeIds($productIds) . ')';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $this->indexBy($results, 'id_product');
    }

    /**
     * Get all product IDs for a specific shop
     *
     * @param int $idShop Shop ID
     *
     * @return array Array of product IDs
     */
    public function getProductIdsByShop($idShop)
    {
        $sql = 'SELECT p.id_product
                FROM ' . $this->getPrefix() . 'product p
                INNER JOIN ' . $this->getPrefix() . 'product_shop ps
                    ON p.id_product = ps.id_product
                WHERE ps.id_shop = ' . (int) $idShop;

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return array_column($results, 'id_product');
    }

    /**
     * Get all active product IDs across all active shops
     * Used in multistore mode for unified catalog generation
     *
     * @return array Array of product IDs
     */
    public function getAllProductIds()
    {
        $sql = 'SELECT DISTINCT ps.id_product
                FROM ' . $this->getPrefix() . 'product_shop ps
                INNER JOIN ' . $this->getPrefix() . 'shop s
                    ON ps.id_shop = s.id_shop
                    AND s.active = 1
                WHERE ps.active = 1';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return array_column($results, 'id_product');
    }

    /**
     * Get active shop IDs and names for each product
     * Used in multistore mode to populate the shops availability field
     *
     * @param array $productIds Array of product IDs
     *
     * @return array Grouped by id_product: [id_product => [['id_shop' => X, 'shop_name' => 'Y'], ...]]
     */
    public function getActiveShopsByProductIds(array $productIds)
    {
        if (empty($productIds)) {
            return [];
        }

        $sql = 'SELECT
                    ps.id_product,
                    s.id_shop,
                    s.name AS shop_name
                FROM ' . $this->getPrefix() . 'product_shop ps
                INNER JOIN ' . $this->getPrefix() . 'shop s
                    ON ps.id_shop = s.id_shop
                    AND s.active = 1
                WHERE ps.id_product IN (' . $this->escapeIds($productIds) . ')
                    AND ps.active = 1';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $this->groupBy($results, 'id_product');
    }

    /**
     * Bulk load products with multilingual data without filtering by shop
     * Used in multistore mode: loads all products across shops regardless of which shop triggered the export
     *
     * @param array $productIds Array of product IDs
     * @param int $idLang Language ID
     *
     * @return array Indexed by id_product
     */
    public function findByIdsWithLangAllShops(array $productIds, $idLang)
    {
        if (empty($productIds)) {
            return [];
        }

        // Scope to the product's default shop so the row is deterministic
        // (one per product) and coherent with the per-locale translations,
        // instead of a GROUP BY that picks an arbitrary shop's name. Using
        // id_shop_default still covers products absent from the triggering shop.
        $sql = 'SELECT
                    p.id_product,
                    p.active,
                    p.date_add,
                    p.id_category_default,
                    p.ean13,
                    pl.name,
                    pl.description,
                    pl.description_short,
                    pl.link_rewrite
                FROM ' . $this->getPrefix() . 'product p
                INNER JOIN ' . $this->getPrefix() . 'product_lang pl
                    ON p.id_product = pl.id_product
                    AND pl.id_lang = ' . (int) $idLang . '
                    AND pl.id_shop = p.id_shop_default
                WHERE p.id_product IN (' . $this->escapeIds($productIds) . ')';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $this->indexBy($results, 'id_product');
    }

    /**
     * Bulk load product names and URL slugs for ALL active languages.
     * Used to emit per-locale translations (translationsByLocale).
     *
     * @param array $productIds Array of product IDs
     * @param int|null $idShop Shop ID to scope names to, or null for all shops (multistore)
     *
     * @return array Nested: [id_product => [id_lang => ['name' => ..., 'link_rewrite' => ...]]]
     */
    public function findLangFieldsByIdsAllLanguages(array $productIds, $idShop = null)
    {
        if (empty($productIds)) {
            return [];
        }

        // Scope names to a single shop so there is exactly one row per
        // (product, lang): the triggering shop in single-shop mode, or the
        // product's default shop in multistore. Avoids a GROUP BY that would
        // pick an arbitrary shop's name (or fail under ONLY_FULL_GROUP_BY).
        $shopCondition = $idShop !== null
            ? 'pl.id_shop = ' . (int) $idShop
            : 'pl.id_shop = p.id_shop_default';

        $sql = 'SELECT
                    pl.id_product,
                    pl.id_lang,
                    pl.name,
                    pl.link_rewrite
                FROM ' . $this->getPrefix() . 'product p
                INNER JOIN ' . $this->getPrefix() . 'product_lang pl
                    ON pl.id_product = p.id_product
                    AND ' . $shopCondition . '
                INNER JOIN ' . $this->getPrefix() . 'lang l
                    ON pl.id_lang = l.id_lang
                    AND l.active = 1
                WHERE p.id_product IN (' . $this->escapeIds($productIds) . ')';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        $fieldsByProduct = [];
        foreach ($results as $row) {
            $fieldsByProduct[(int) $row['id_product']][(int) $row['id_lang']] = [
                'name' => $row['name'],
                'link_rewrite' => $row['link_rewrite'],
            ];
        }

        return $fieldsByProduct;
    }

    /**
     * Products associated with one of the shops, whatever their status, in id order after a cursor
     *
     * @param int[] $shopIds
     *
     * @return int[]
     */
    public function findIdsAfter(array $shopIds, int $afterId, int $limit): array
    {
        if (empty($shopIds)) {
            return [];
        }

        $rows = $this->selectRows('SELECT DISTINCT p.id_product
                FROM ' . $this->getPrefix() . 'product p
                INNER JOIN ' . $this->getPrefix() . 'product_shop ps
                    ON ps.id_product = p.id_product
                    AND ps.id_shop IN (' . $this->escapeIds($shopIds) . ')
                WHERE p.id_product > ' . $afterId . '
                ORDER BY p.id_product
                LIMIT ' . $limit);

        return array_map('intval', array_column($rows, 'id_product'));
    }

    /**
     * How many products findIdsAfter() goes through from the first one to the last
     *
     * @param int[] $shopIds
     */
    public function countInShops(array $shopIds): int
    {
        if (empty($shopIds)) {
            return 0;
        }

        return (int) $this->selectRows('SELECT COUNT(DISTINCT p.id_product) AS total
                FROM ' . $this->getPrefix() . 'product p
                INNER JOIN ' . $this->getPrefix() . 'product_shop ps
                    ON ps.id_product = p.id_product
                    AND ps.id_shop IN (' . $this->escapeIds($shopIds) . ')')[0]['total'];
    }

    /**
     * Native product rows with their manufacturer's name, in id order. Every column is read, since
     * `mpn` only exists from PrestaShop 1.7.7.
     *
     * @param int[] $productIds
     *
     * @return array<int, array<string, mixed>> Indexed by id_product
     */
    public function findNativeByIds(array $productIds): array
    {
        return $this->indexBy($this->selectRows('SELECT p.*, m.name AS manufacturer_name
                FROM ' . $this->getPrefix() . 'product p
                LEFT JOIN ' . $this->getPrefix() . 'manufacturer m
                    ON m.id_manufacturer = p.id_manufacturer
                WHERE p.id_product IN (' . $this->escapeIds($productIds) . ')
                ORDER BY p.id_product'), 'id_product');
    }

    /**
     * Shop associations of each product, with its status, default category and minimal quantity in each shop
     *
     * @param int[] $productIds
     * @param int[] $shopIds
     *
     * @return array<int, array<int, array<string, mixed>>> Grouped by id_product
     */
    public function findShopRowsByIds(array $productIds, array $shopIds): array
    {
        return $this->groupBy($this->selectRows('SELECT ps.id_product, ps.id_shop, ps.active, ps.id_category_default, ps.minimal_quantity
                FROM ' . $this->getPrefix() . 'product_shop ps
                WHERE ps.id_product IN (' . $this->escapeIds($productIds) . ')
                    AND ps.id_shop IN (' . $this->escapeIds($shopIds) . ')
                ORDER BY ps.id_product, ps.id_shop'), 'id_product');
    }

    /**
     * Texts of each product in every shop carrying it, in the languages that shop serves. Every
     * column is read: a merchant's product route can use the meta fields, which vary by version.
     *
     * @param int[] $productIds
     * @param int[] $shopIds
     *
     * @return array<int, array<int, array<string, mixed>>> Grouped by id_product
     */
    public function findTranslationsByIds(array $productIds, array $shopIds): array
    {
        return $this->groupBy($this->selectRows('SELECT pl.*
                FROM ' . $this->getPrefix() . 'product_lang pl
                INNER JOIN ' . $this->getPrefix() . 'product_shop ps
                    ON ps.id_product = pl.id_product
                    AND ps.id_shop = pl.id_shop
                INNER JOIN ' . $this->getPrefix() . 'lang_shop ls
                    ON ls.id_lang = pl.id_lang
                    AND ls.id_shop = pl.id_shop
                INNER JOIN ' . $this->getPrefix() . 'lang l
                    ON l.id_lang = pl.id_lang
                    AND l.active = 1
                WHERE pl.id_product IN (' . $this->escapeIds($productIds) . ')
                    AND pl.id_shop IN (' . $this->escapeIds($shopIds) . ')
                ORDER BY pl.id_product, pl.id_shop, pl.id_lang'), 'id_product');
    }
}
