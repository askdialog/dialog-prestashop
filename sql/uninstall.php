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
if (!defined('_PS_VERSION_')) {
    exit;
}

$sql = [];

$sql[] = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'askdialog_export_log`;';
$sql[] = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'askdialog_appearance`;';
$sql[] = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'askdialog_export_state`;';
$sql[] = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'askdialog_cart_visitor`;';
$sql[] = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'askdialog_cart_origin`;';
$sql[] = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'askdialog_product_bulk`;';

foreach ($sql as $query) {
    if (!Db::getInstance()->execute($query)) {
        return false;
    }
}

return true;
