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
 * Repository for product combinations/variants
 * Handles bulk loading of combination data and attributes
 */
class CombinationRepository extends AbstractRepository
{
    /**
     * Bulk load combinations for multiple products
     *
     * @param array $productIds Array of product IDs
     *
     * @return array Grouped by id_product
     */
    public function findByProductIds(array $productIds)
    {
        if (empty($productIds)) {
            return [];
        }

        $sql = 'SELECT
                    pa.id_product_attribute,
                    pa.id_product,
                    pa.reference,
                    pa.price,
                    pa.weight
                FROM ' . $this->getPrefix() . 'product_attribute pa
                WHERE pa.id_product IN (' . $this->escapeIds($productIds) . ')
                ORDER BY pa.id_product, pa.id_product_attribute';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $this->groupBy($results, 'id_product');
    }

    /**
     * Bulk load attribute details for combinations
     * Returns combination attributes with group names and attribute names
     *
     * @param array $combinationIds Array of combination IDs (id_product_attribute)
     * @param int $idLang Language ID
     *
     * @return array Grouped by id_product_attribute
     */
    public function findAttributesByCombinationIds(array $combinationIds, $idLang)
    {
        if (empty($combinationIds)) {
            return [];
        }

        $sql = 'SELECT
                    pac.id_product_attribute,
                    pac.id_attribute,
                    al.name AS attribute_name,
                    agl.public_name AS group_name
                FROM ' . $this->getPrefix() . 'product_attribute_combination pac
                INNER JOIN ' . $this->getPrefix() . 'attribute a
                    ON pac.id_attribute = a.id_attribute
                INNER JOIN ' . $this->getPrefix() . 'attribute_lang al
                    ON a.id_attribute = al.id_attribute
                    AND al.id_lang = ' . (int) $idLang . '
                INNER JOIN ' . $this->getPrefix() . 'attribute_group ag
                    ON a.id_attribute_group = ag.id_attribute_group
                INNER JOIN ' . $this->getPrefix() . 'attribute_group_lang agl
                    ON ag.id_attribute_group = agl.id_attribute_group
                    AND agl.id_lang = ' . (int) $idLang . '
                WHERE pac.id_product_attribute IN (' . $this->escapeIds($combinationIds) . ')
                ORDER BY pac.id_product_attribute, ag.position, a.position';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $this->groupBy($results, 'id_product_attribute');
    }

    /**
     * Bulk load combination attribute names for ALL active languages.
     * Used to emit per-locale variant translations (translationsByLocale).
     *
     * @param array $combinationIds Array of combination IDs (id_product_attribute)
     *
     * @return array Nested: [id_product_attribute => [id_lang => [['group_name', 'attribute_name'], ...]]]
     */
    public function findAttributesByCombinationIdsAllLanguages(array $combinationIds)
    {
        if (empty($combinationIds)) {
            return [];
        }

        $sql = 'SELECT
                    pac.id_product_attribute,
                    al.id_lang,
                    al.name AS attribute_name,
                    agl.public_name AS group_name
                FROM ' . $this->getPrefix() . 'product_attribute_combination pac
                INNER JOIN ' . $this->getPrefix() . 'attribute a
                    ON pac.id_attribute = a.id_attribute
                INNER JOIN ' . $this->getPrefix() . 'attribute_lang al
                    ON a.id_attribute = al.id_attribute
                INNER JOIN ' . $this->getPrefix() . 'lang l
                    ON al.id_lang = l.id_lang
                    AND l.active = 1
                INNER JOIN ' . $this->getPrefix() . 'attribute_group ag
                    ON a.id_attribute_group = ag.id_attribute_group
                INNER JOIN ' . $this->getPrefix() . 'attribute_group_lang agl
                    ON ag.id_attribute_group = agl.id_attribute_group
                    AND agl.id_lang = al.id_lang
                WHERE pac.id_product_attribute IN (' . $this->escapeIds($combinationIds) . ')
                ORDER BY pac.id_product_attribute, al.id_lang, ag.position, a.position';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        $attributesByCombination = [];
        foreach ($results as $row) {
            $attributesByCombination[(int) $row['id_product_attribute']][(int) $row['id_lang']][] = [
                'group_name' => $row['group_name'],
                'attribute_name' => $row['attribute_name'],
            ];
        }

        return $attributesByCombination;
    }

    /**
     * Bulk load a product's options (attribute groups) and their values for ALL
     * active languages, ordered by group + attribute position. Used to emit a
     * structured product-level options[] with per-locale translations.
     *
     * @param array $productIds Array of product IDs
     *
     * @return array Grouped by id_product; each row has id_attribute_group, group_position,
     *               id_attribute, attr_position, id_lang, group_name, attr_name
     */
    public function findOptionsByProductIdsAllLanguages(array $productIds)
    {
        if (empty($productIds)) {
            return [];
        }

        $sql = 'SELECT DISTINCT
                    pa.id_product,
                    ag.id_attribute_group,
                    ag.position AS group_position,
                    a.id_attribute,
                    a.position AS attr_position,
                    al.id_lang,
                    agl.public_name AS group_name,
                    al.name AS attr_name
                FROM ' . $this->getPrefix() . 'product_attribute pa
                INNER JOIN ' . $this->getPrefix() . 'product_attribute_combination pac
                    ON pa.id_product_attribute = pac.id_product_attribute
                INNER JOIN ' . $this->getPrefix() . 'attribute a
                    ON pac.id_attribute = a.id_attribute
                INNER JOIN ' . $this->getPrefix() . 'attribute_group ag
                    ON a.id_attribute_group = ag.id_attribute_group
                INNER JOIN ' . $this->getPrefix() . 'lang l
                    ON l.active = 1
                INNER JOIN ' . $this->getPrefix() . 'attribute_lang al
                    ON a.id_attribute = al.id_attribute
                    AND al.id_lang = l.id_lang
                INNER JOIN ' . $this->getPrefix() . 'attribute_group_lang agl
                    ON ag.id_attribute_group = agl.id_attribute_group
                    AND agl.id_lang = l.id_lang
                WHERE pa.id_product IN (' . $this->escapeIds($productIds) . ')
                ORDER BY pa.id_product, ag.position, a.position, al.id_lang';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $this->groupBy($results, 'id_product');
    }

    /**
     * Get all combination IDs for multiple products
     *
     * @param array $productIds Array of product IDs
     *
     * @return array Array of id_product_attribute values
     */
    public function getCombinationIdsByProductIds(array $productIds)
    {
        if (empty($productIds)) {
            return [];
        }

        $sql = 'SELECT id_product_attribute
                FROM ' . $this->getPrefix() . 'product_attribute
                WHERE id_product IN (' . $this->escapeIds($productIds) . ')';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return array_column($results, 'id_product_attribute');
    }

    /**
     * @param int[] $productIds
     *
     * @return array<int, int> id_product => number of combinations, products without any left out
     */
    public function countByProductIds(array $productIds): array
    {
        $rows = $this->selectRows('SELECT id_product, COUNT(*) AS total
                FROM ' . $this->getPrefix() . 'product_attribute
                WHERE id_product IN (' . $this->escapeIds($productIds) . ')
                GROUP BY id_product');

        return array_map('intval', array_column($rows, 'total', 'id_product'));
    }

    /**
     * Native combination rows, in id order. Every column is read, since `mpn` only exists from
     * PrestaShop 1.7.7.
     *
     * @param int[] $productIds
     *
     * @return array<int, array<int, array<string, mixed>>> Grouped by id_product
     */
    public function findNativeByProductIds(array $productIds): array
    {
        return $this->groupBy($this->selectRows('SELECT pa.*
                FROM ' . $this->getPrefix() . 'product_attribute pa
                WHERE pa.id_product IN (' . $this->escapeIds($productIds) . ')
                ORDER BY pa.id_product, pa.id_product_attribute'), 'id_product');
    }

    /**
     * Shops each combination is associated with, and its minimal quantity there
     *
     * @param int[] $productIds
     * @param int[] $shopIds
     *
     * @return array<int, array<int, array<string, mixed>>> Grouped by id_product_attribute
     */
    public function findShopRowsByProductIds(array $productIds, array $shopIds): array
    {
        return $this->groupBy($this->selectRows('SELECT pas.id_product_attribute, pas.id_shop, pas.minimal_quantity
                FROM ' . $this->getPrefix() . 'product_attribute pa
                INNER JOIN ' . $this->getPrefix() . 'product_attribute_shop pas
                    ON pas.id_product_attribute = pa.id_product_attribute
                    AND pas.id_shop IN (' . $this->escapeIds($shopIds) . ')
                WHERE pa.id_product IN (' . $this->escapeIds($productIds) . ')
                ORDER BY pas.id_product_attribute, pas.id_shop'), 'id_product_attribute');
    }

    /**
     * Attribute and group ids of each combination, in group order
     *
     * @param int[] $productIds
     *
     * @return array<int, array<int, array<string, mixed>>> Grouped by id_product_attribute
     */
    public function findAttributeIdsByProductIds(array $productIds): array
    {
        return $this->groupBy($this->selectRows('SELECT
                    pac.id_product_attribute, a.id_attribute, a.id_attribute_group
                FROM ' . $this->getPrefix() . 'product_attribute pa
                INNER JOIN ' . $this->getPrefix() . 'product_attribute_combination pac
                    ON pac.id_product_attribute = pa.id_product_attribute
                INNER JOIN ' . $this->getPrefix() . 'attribute a
                    ON a.id_attribute = pac.id_attribute
                INNER JOIN ' . $this->getPrefix() . 'attribute_group ag
                    ON ag.id_attribute_group = a.id_attribute_group
                WHERE pa.id_product IN (' . $this->escapeIds($productIds) . ')
                ORDER BY pac.id_product_attribute, ag.position, ag.id_attribute_group, a.position, a.id_attribute'), 'id_product_attribute');
    }

    /**
     * Attribute groups and values the products' combinations use, one row per value and language.
     * A value with no text in a language keeps its row, with null names.
     *
     * @param int[] $productIds
     * @param int[] $languageIds
     *
     * @return array<int, array<int, array<string, mixed>>> Grouped by id_product
     */
    public function findOptionRowsByProductIds(array $productIds, array $languageIds): array
    {
        return $this->groupBy($this->selectRows('SELECT DISTINCT
                    pa.id_product,
                    ag.id_attribute_group,
                    ag.position AS group_position,
                    a.id_attribute,
                    a.position AS attribute_position,
                    l.id_lang,
                    agl.public_name AS group_name,
                    al.name AS attribute_name
                FROM ' . $this->getPrefix() . 'product_attribute pa
                INNER JOIN ' . $this->getPrefix() . 'product_attribute_combination pac
                    ON pac.id_product_attribute = pa.id_product_attribute
                INNER JOIN ' . $this->getPrefix() . 'attribute a
                    ON a.id_attribute = pac.id_attribute
                INNER JOIN ' . $this->getPrefix() . 'attribute_group ag
                    ON ag.id_attribute_group = a.id_attribute_group
                INNER JOIN ' . $this->getPrefix() . 'lang l
                    ON l.id_lang IN (' . $this->escapeIds($languageIds) . ')
                LEFT JOIN ' . $this->getPrefix() . 'attribute_group_lang agl
                    ON agl.id_attribute_group = ag.id_attribute_group
                    AND agl.id_lang = l.id_lang
                LEFT JOIN ' . $this->getPrefix() . 'attribute_lang al
                    ON al.id_attribute = a.id_attribute
                    AND al.id_lang = l.id_lang
                WHERE pa.id_product IN (' . $this->escapeIds($productIds) . ')
                ORDER BY pa.id_product, ag.position, ag.id_attribute_group, a.position, a.id_attribute, l.id_lang'), 'id_product');
    }
}
