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

namespace Dialog\AskDialog\Service\ShopConfiguration;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The address of a shop's home page in its default language
 *
 * PrestaShop's Link reads the SSL and friendly URL settings of the request's shop, and gives an
 * inactive shop no domain, so it cannot answer for every shop of a multistore install.
 */
class ShopRootUrl
{
    /**
     * @param array<string, mixed> $shop `domain`, `domain_ssl` and `uri` of its main address, null without one
     * @param bool $friendlyUrls the only mode where the language is in the path
     * @param string[] $languages `lang.iso_code` of the shop's active languages: PrestaShop's paths use it, not the locale
     */
    public static function build(array $shop, bool $ssl, bool $friendlyUrls, array $languages, ?string $defaultLanguage): ?string
    {
        $domain = (string) $shop[$ssl ? 'domain_ssl' : 'domain'];
        if ($domain === '') {
            return null;
        }

        // PrestaShop puts the language in the path only when the shop has several
        $hasLanguageRoot = $friendlyUrls && count($languages) > 1 && in_array($defaultLanguage, $languages, true);

        return ($ssl ? 'https://' : 'http://') . $domain . $shop['uri'] . ($hasLanguageRoot ? $defaultLanguage . '/' : '');
    }
}
