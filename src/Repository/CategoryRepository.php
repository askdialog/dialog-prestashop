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
 * Repository for product categories
 * Handles bulk loading of category data and product-category relations
 */
class CategoryRepository extends AbstractRepository
{
    /**
     * Bulk load product-category relations
     *
     * @param array $productIds Array of product IDs
     *
     * @return array Grouped by id_product
     */
    public function findCategoryIdsByProductIds(array $productIds)
    {
        if (empty($productIds)) {
            return [];
        }

        $sql = 'SELECT
                    cp.id_product,
                    cp.id_category
                FROM ' . $this->getPrefix() . 'category_product cp
                WHERE cp.id_product IN (' . $this->escapeIds($productIds) . ')
                ORDER BY cp.id_product, cp.position';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $this->groupBy($results, 'id_product');
    }

    /**
     * Bulk load category details with multilingual data
     *
     * @param array $categoryIds Array of category IDs
     * @param int $idLang Language ID
     * @param int $idShop Shop ID
     *
     * @return array Indexed by id_category
     */
    public function findByIds(array $categoryIds, $idLang, $idShop)
    {
        if (empty($categoryIds)) {
            return [];
        }

        // Check if additional_description exists (PS 8+)
        $hasAdditionalDesc = $this->columnExists('category_lang', 'additional_description');

        $sql = 'SELECT
                    c.id_category,
                    c.active,
                    c.is_root_category,
                    cl.name,
                    cl.description,
                    ' . ($hasAdditionalDesc ? 'cl.additional_description,' : '') . '
                    cl.link_rewrite
                FROM ' . $this->getPrefix() . 'category c
                INNER JOIN ' . $this->getPrefix() . 'category_lang cl
                    ON c.id_category = cl.id_category
                    AND cl.id_lang = ' . (int) $idLang . '
                    AND cl.id_shop = ' . (int) $idShop . '
                WHERE c.id_category IN (' . $this->escapeIds($categoryIds) . ')
                    AND c.active = 1';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $this->indexBy($results, 'id_category');
    }

    /**
     * Load shop-scoped category names and slugs for product and category links.
     *
     * @param array $categoryIds Array of category IDs
     * @param int $idShop Shop ID
     *
     * @return array Nested: [id_category => [id_lang => row]]
     */
    public function findLangFieldsByIdsAllLanguages(array $categoryIds, $idShop)
    {
        if (empty($categoryIds)) {
            return [];
        }

        $sql = 'SELECT
                    cl.id_category,
                    cl.id_lang,
                    cl.name,
                    cl.link_rewrite
                FROM ' . $this->getPrefix() . 'category_lang cl
                INNER JOIN ' . $this->getPrefix() . 'lang l
                    ON cl.id_lang = l.id_lang
                    AND l.active = 1
                WHERE cl.id_category IN (' . $this->escapeIds($categoryIds) . ')
                    AND cl.id_shop = ' . (int) $idShop;

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        $fields = [];
        foreach ($results as $row) {
            $fields[(int) $row['id_category']][(int) $row['id_lang']] = $row;
        }

        return $fields;
    }

    /**
     * Load all active categories for export with full multilingual data
     *
     * @param int $idLang Language ID
     * @param int $idShop Shop ID
     *
     * @return array Array of categories with all fields
     */
    public function findAllForExport($idLang, $idShop)
    {
        $sql = 'SELECT
                    c.id_category,
                    c.id_parent,
                    cs.position,
                    cl.name,
                    cl.description,
                    cl.additional_description,
                    cl.link_rewrite,
                    cl.meta_title,
                    cl.meta_description
                FROM ' . $this->getPrefix() . 'category c
                INNER JOIN ' . $this->getPrefix() . 'category_lang cl
                    ON c.id_category = cl.id_category
                    AND cl.id_lang = ' . (int) $idLang . '
                    AND cl.id_shop = ' . (int) $idShop . '
                INNER JOIN ' . $this->getPrefix() . 'category_shop cs
                    ON c.id_category = cs.id_category
                    AND cs.id_shop = ' . (int) $idShop . '
                WHERE c.active = 1
                ORDER BY c.id_parent ASC, cs.position ASC';

        $results = $this->executeS($sql);

        return $results ?: [];
    }

    /**
     * Categories after an id that at least one of the shops has, active or not, in id order
     *
     * @param int[] $shopIds
     *
     * @return array<int, array<string, mixed>>
     */
    public function findNativePage(array $shopIds, int $afterId, int $limit): array
    {
        return $this->selectRows('SELECT c.id_category, c.id_parent, c.active
                FROM ' . $this->getPrefix() . 'category c
                WHERE c.id_category > ' . $afterId . '
                    AND EXISTS (
                        SELECT 1 FROM ' . $this->getPrefix() . 'category_shop cs
                        WHERE cs.id_category = c.id_category
                            AND cs.id_shop IN (' . $this->escapeIds($shopIds) . ')
                    )
                ORDER BY c.id_category
                LIMIT ' . $limit);
    }

    /**
     * @param int[] $shopIds
     *
     * @return array<int, int[]> Shop ids by id_category
     */
    public function findShopIdsByIds(array $categoryIds, array $shopIds): array
    {
        if (empty($categoryIds)) {
            return [];
        }

        $rows = $this->selectRows('SELECT cs.id_category, cs.id_shop
                FROM ' . $this->getPrefix() . 'category_shop cs
                WHERE cs.id_category IN (' . $this->escapeIds($categoryIds) . ')
                    AND cs.id_shop IN (' . $this->escapeIds($shopIds) . ')
                ORDER BY cs.id_category, cs.id_shop');

        $byCategory = [];
        foreach ($rows as $row) {
            $byCategory[(int) $row['id_category']][] = (int) $row['id_shop'];
        }

        return $byCategory;
    }

    /**
     * Texts of categories in each shop that has them, in the active languages the shop serves
     *
     * @param int[] $shopIds
     *
     * @return array<int, array<int, array<string, mixed>>> Grouped by id_category
     */
    public function findNativeTranslationsByIds(array $categoryIds, array $shopIds): array
    {
        if (empty($categoryIds)) {
            return [];
        }

        $hasAdditionalDesc = $this->columnExists('category_lang', 'additional_description');

        return $this->groupBy($this->selectRows('SELECT
                    cl.id_category,
                    cl.id_shop,
                    cl.id_lang,
                    l.locale,
                    l.language_code,
                    l.iso_code,
                    cl.name,
                    cl.description,
                    ' . ($hasAdditionalDesc ? 'cl.additional_description,' : '') . '
                    cl.link_rewrite
                FROM ' . $this->getPrefix() . 'category_lang cl
                INNER JOIN ' . $this->getPrefix() . 'category_shop cs
                    ON cs.id_category = cl.id_category
                    AND cs.id_shop = cl.id_shop
                INNER JOIN ' . $this->getPrefix() . 'lang l
                    ON l.id_lang = cl.id_lang
                    AND l.active = 1
                INNER JOIN ' . $this->getPrefix() . 'lang_shop ls
                    ON ls.id_lang = cl.id_lang
                    AND ls.id_shop = cl.id_shop
                WHERE cl.id_category IN (' . $this->escapeIds($categoryIds) . ')
                    AND cl.id_shop IN (' . $this->escapeIds($shopIds) . ')
                ORDER BY cl.id_category, cl.id_shop, cl.id_lang'), 'id_category');
    }
}
