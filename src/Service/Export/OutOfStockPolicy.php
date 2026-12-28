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
 * Whether a shop takes orders for a product out of stock: Product::isAvailableWhenOutOfStock
 * with the given shop's configuration instead of the ambient one
 */
class OutOfStockPolicy
{
    /** `stock_available.out_of_stock` value deferring to the shop's PS_ORDER_OUT_OF_STOCK */
    private const SHOP_DEFAULT = 2;

    public static function allowsOrders(int $outOfStock, int $idShop): bool
    {
        if (!ShopMarketMap::shopConfiguration('PS_STOCK_MANAGEMENT', $idShop)) {
            return true;
        }

        return $outOfStock === self::SHOP_DEFAULT
            ? (bool) ShopMarketMap::shopConfiguration('PS_ORDER_OUT_OF_STOCK', $idShop)
            : (bool) $outOfStock;
    }
}
