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
 * Repository for stock availability
 * Handles bulk loading of product and combination stock data
 */
class StockRepository extends AbstractRepository
{
    /** @var array<int, string> SQL fragments cached by id_shop */
    private $shopRestrictions = [];

    /**
     * Bulk load product stock (without combinations)
     *
     * @param array $productIds Array of product IDs
     * @param int $idShop Shop ID
     *
     * @return array Indexed by id_product
     */
    public function findByProductIds(array $productIds, $idShop)
    {
        if (empty($productIds)) {
            return [];
        }

        $sql = 'SELECT
                    sa.id_product,
                    sa.quantity,
                    sa.physical_quantity,
                    sa.reserved_quantity,
                    sa.out_of_stock
                FROM ' . $this->getPrefix() . 'stock_available sa
                WHERE sa.id_product IN (' . $this->escapeIds($productIds) . ')
                    AND sa.id_product_attribute = 0
                    AND ' . $this->getStockShopRestriction($idShop);

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $this->indexBy($results, 'id_product');
    }

    /**
     * Bulk load combination stock
     *
     * @param array $combinationIds Array of combination IDs
     * @param int $idShop Shop ID
     *
     * @return array Indexed by id_product_attribute
     */
    public function findByCombinationIds(array $combinationIds, $idShop)
    {
        if (empty($combinationIds)) {
            return [];
        }

        $sql = 'SELECT
                    sa.id_product_attribute,
                    sa.quantity,
                    sa.physical_quantity,
                    sa.reserved_quantity
                FROM ' . $this->getPrefix() . 'stock_available sa
                WHERE sa.id_product_attribute IN (' . $this->escapeIds($combinationIds) . ')
                    AND sa.id_product_attribute <> 0
                    AND ' . $this->getStockShopRestriction($idShop);

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $this->indexBy($results, 'id_product_attribute');
    }

    /**
     * Product-level out_of_stock of each shop, for a multistore export where
     * every shop allows or refuses orders at zero stock on its own.
     *
     * @param array $productIds Array of product IDs
     * @param array $shopIds Array of shop IDs
     *
     * @return array id_shop => [id_product => out_of_stock]
     */
    public function findOutOfStockByProductIdsPerShop(array $productIds, array $shopIds)
    {
        $outOfStockByShop = [];
        if (empty($productIds)) {
            return $outOfStockByShop;
        }

        foreach ($shopIds as $idShop) {
            $sql = 'SELECT sa.id_product, sa.out_of_stock
                    FROM ' . $this->getPrefix() . 'stock_available sa
                    WHERE sa.id_product IN (' . $this->escapeIds($productIds) . ')
                        AND sa.id_product_attribute = 0
                        AND ' . $this->getStockShopRestriction($idShop);

            $outOfStockByShop[(int) $idShop] = [];
            foreach ($this->executeS($sql) ?: [] as $row) {
                $outOfStockByShop[(int) $idShop][(int) $row['id_product']] = (int) $row['out_of_stock'];
            }
        }

        return $outOfStockByShop;
    }

    /**
     * Stock rows of the products and their combinations as each shop reads them: a shop sharing
     * its group's stock gets the group's rows, every other shop its own
     *
     * @param int[] $productIds
     * @param int[] $shopIds
     *
     * @return array<int, array<int, array<int, array<string, mixed>>>> id_product => id_shop => rows
     */
    public function findByProductIdsInShops(array $productIds, array $shopIds): array
    {
        $shopIdsByRestriction = [];
        foreach ($shopIds as $idShop) {
            $shopIdsByRestriction[$this->getStockShopRestriction($idShop)][] = (int) $idShop;
        }

        $rowsByProduct = [];
        foreach ($shopIdsByRestriction as $restriction => $readers) {
            $rows = $this->selectRows('SELECT
                        sa.id_product,
                        sa.id_product_attribute,
                        sa.id_shop_group,
                        sa.quantity,
                        sa.physical_quantity,
                        sa.reserved_quantity,
                        sa.out_of_stock
                    FROM ' . $this->getPrefix() . 'stock_available sa
                    WHERE sa.id_product IN (' . $this->escapeIds($productIds) . ')
                        AND ' . $restriction . '
                    ORDER BY sa.id_product, sa.id_product_attribute');
            foreach ($rows as $row) {
                foreach ($readers as $idShop) {
                    $rowsByProduct[(int) $row['id_product']][$idShop][] = $row;
                }
            }
        }

        return $rowsByProduct;
    }

    /**
     * WHERE fragment for ps_stock_available.
     * When share_stock is on, PS uses id_shop = 0 / id_shop_group = X instead of id_shop = X.
     */
    private function getStockShopRestriction($idShop)
    {
        if (isset($this->shopRestrictions[$idShop])) {
            return $this->shopRestrictions[$idShop];
        }

        $idShopGroup = (int) \Shop::getGroupFromShop($idShop);
        $shopGroup = new \ShopGroup($idShopGroup);

        if (\Shop::isFeatureActive() && $shopGroup->share_stock) {
            $this->shopRestrictions[$idShop] = 'sa.id_shop_group = ' . $idShopGroup . ' AND sa.id_shop = 0';
        } else {
            $this->shopRestrictions[$idShop] = 'sa.id_shop = ' . (int) $idShop;
        }

        return $this->shopRestrictions[$idShop];
    }
}
