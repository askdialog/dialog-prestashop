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
 * The shop and country pairs a caller wants prices for, read from the query of a single product
 * read: `pricingContexts=1:FR,2:FR`
 */
class PricingContexts
{
    /** Each pair prices every combination of the product */
    public const MAX_PAIRS = 100;

    /**
     * @return array<int, array{shopId: int, country: string}> the shape of `pricingContexts` in the bulk request
     *
     * @throws \InvalidArgumentException when a pair is not `<shop id>:<two upper-case letters>`, or there are too many
     */
    public static function fromQuery(string $value): array
    {
        $pairs = explode(',', $value, self::MAX_PAIRS + 1);
        if (count($pairs) > self::MAX_PAIRS) {
            throw new \InvalidArgumentException('pricingContexts holds at most ' . self::MAX_PAIRS . ' pairs');
        }

        return array_map(function (string $pair): array {
            if (!preg_match('/^([1-9][0-9]{0,9}):([A-Z]{2})$/D', $pair, $matches)) {
                throw new \InvalidArgumentException('pricingContexts must be shop:country pairs, as 1:FR,2:FR');
            }

            return ['shopId' => (int) $matches[1], 'country' => $matches[2]];
        }, $pairs);
    }
}
