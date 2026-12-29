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

use Dialog\AskDialog\Helper\Logger;
use Dialog\AskDialog\Repository\ShopRepository;

/**
 * Prices of a product in the requested shop and country pairs, as PrestaShop computes them for a
 * visitor who is not logged in: the shop's default currency and tax display, the country's taxes,
 * the discounts open to that visitor, at the minimal quantity the product page starts from.
 *
 * Product::getPriceStatic() cannot serve several shops in one request: it takes the visitor group
 * and the address from static caches the first shop fills. Product::priceCalculation(), which it
 * ends in, takes them as arguments. What PrestaShop still reads from the ambient shop, or keeps
 * from the first one, is set for each shop here and put back after each product.
 */
class NativePriceCalculator
{
    /** Native computations PrestaShop may keep in its static caches, which nothing else empties */
    private const CACHED_COMPUTATIONS = 1000;

    /** Decimals of the product page's own computation, before it rounds to the currency's */
    private const COMPUTING_DECIMALS = 6;

    /** @var array<int, string[]> id_shop => requested countries it serves */
    private $countriesByShop = [];

    /** @var array<int, array<string, mixed>|null> id_shop => what its prices depend on, null without a currency */
    private $settingsByShop = [];

    /** @var array<string, bool> pairs whose failure is already logged */
    private $loggedFailures = [];

    /** @var \Cart|null unsaved, so no address or customer comes from it */
    private $cart;

    /** @var int */
    private $computations = 0;

    /**
     * @param array<int, array{shopId: int, country: string}> $pricingContexts a pair whose shop is not
     *                                                                         read, or does not serve the country, gets no price
     * @param int[] $shopIds shops being read
     */
    public function __construct(array $pricingContexts, array $shopIds, ?ShopRepository $shopRepository = null)
    {
        if (empty($pricingContexts)) {
            return;
        }

        $served = ($shopRepository ?? new ShopRepository())->findCountriesByShop();
        foreach ($pricingContexts as $pair) {
            $idShop = (int) $pair['shopId'];
            $country = $pair['country'];
            if (in_array($idShop, $shopIds, true) && in_array($country, array_column($served[$idShop] ?? [], 'iso_code'), true)) {
                $this->countriesByShop[$idShop][$country] = $country;
            }
        }
    }

    /** Whether a product can get a price at all: one pair names a shop being read and a country it serves */
    public function hasContexts(): bool
    {
        return !empty($this->countriesByShop);
    }

    /**
     * @param array<int, array<int, int>> $quantitiesByShop id_shop selling the product => id_product_attribute
     *                                                      (0 for the product itself) => quantity it is sold from
     *
     * @return array<int, array<int, array<string, mixed>>> id_product_attribute => its prices; a price
     *                                                      PrestaShop does not give is left out
     */
    public function pricesOf(int $idProduct, array $quantitiesByShop): array
    {
        $quantitiesByShop = array_intersect_key($quantitiesByShop, $this->countriesByShop);
        if (empty($quantitiesByShop)) {
            return [];
        }

        $restore = $this->rememberContext();
        try {
            $this->cart = $this->cart ?? new \Cart();

            $prices = [];
            foreach ($quantitiesByShop as $idShop => $quantities) {
                $settings = $this->enterShop($idShop);
                if ($settings === null) {
                    continue;
                }
                foreach ($settings['addresses'] as $country => $address) {
                    \Context::getContext()->country = $settings['countries'][$country];
                    foreach ($this->pricesInCountry($idProduct, $quantities, $idShop, $settings, $address) as $idCombination => $price) {
                        $prices[$idCombination][] = ['shopId' => $idShop, 'country' => $country] + $price;
                    }
                }
            }

            return $prices;
        } finally {
            $restore();
        }
    }

    /**
     * @param array<int, int> $quantities id_product_attribute => quantity
     *
     * @return array<int, array<string, mixed>> id_product_attribute => price
     */
    private function pricesInCountry(int $idProduct, array $quantities, int $idShop, array $settings, \Address $address): array
    {
        $prices = [];
        foreach ($quantities as $idCombination => $quantity) {
            $untaxed = null;
            try {
                $untaxed = $settings['isTaxEnabled'] ? null : $this->withoutTaxRules($idProduct, $address);
                $prices[$idCombination] = $this->compute($idProduct, $idCombination, $quantity, $idShop, $settings, $address);
            } catch (\Throwable $e) {
                // A module of the store can fail here: that price is missing, the export goes on
                $this->logFailure($idProduct, $idShop, (int) $address->id_country, $e);
            } finally {
                if ($untaxed !== null) {
                    $untaxed->tax_calculator = null;
                }
            }
        }

        return array_filter($prices);
    }

    /** Once per shop and country, or a module that always fails would write a log row per price */
    private function logFailure(int $idProduct, int $idShop, int $idCountry, \Throwable $e): void
    {
        $pair = $idShop . ':' . $idCountry;
        if (!isset($this->loggedFailures[$pair])) {
            $this->loggedFailures[$pair] = true;
            Logger::log('[AskDialog] Prices: product ' . $idProduct . ' could not be priced in shop ' . $idShop . ', country ' . $idCountry . ' - ' . $e->getMessage(), 3);
        }
    }

    /** @return array<string, mixed>|null */
    private function compute(int $idProduct, int $idCombination, int $quantity, int $idShop, array $settings, \Address $address): ?array
    {
        $discount = null;
        $price = $this->nativePrice($idProduct, $idCombination, $quantity, $idShop, $settings, $address, true, $discount);
        // PrestaShop answers null for a combination the shop does not carry
        if ($price === null) {
            return null;
        }

        $regularPrice = null;
        if ($discount) {
            $ignored = null;
            $regularPrice = $this->nativePrice($idProduct, $idCombination, $quantity, $idShop, $settings, $address, false, $ignored);
        }

        return [
            'currency' => $settings['currency']->iso_code,
            'precision' => (int) $settings['currency']->precision,
            'price' => $price,
            // A specific price can also set a price without taking anything off it
            'regularPrice' => $regularPrice > $price ? $regularPrice : null,
        ];
    }

    /** @param mixed $discount the specific price applied, filled by PrestaShop */
    private function nativePrice(int $idProduct, int $idCombination, int $quantity, int $idShop, array $settings, \Address $address, bool $isReduced, &$discount): ?float
    {
        if (++$this->computations % self::CACHED_COMPUTATIONS === 0) {
            \SpecificPrice::flushCache();
        }

        $price = \Product::priceCalculation(
            $idShop,
            $idProduct,
            $idCombination,
            (int) $address->id_country,
            (int) $address->id_state,
            $address->postcode,
            (int) $settings['currency']->id,
            $settings['idGroup'],
            $quantity,
            $settings['isTaxIncluded'],
            self::COMPUTING_DECIMALS,
            false,
            $isReduced,
            true,
            $discount,
            true
        );

        return $price === null ? null : (float) \Tools::ps_round($price, (int) $settings['currency']->precision);
    }

    /**
     * Makes the shop the ambient one, for what PrestaShop and the store's modules read there
     *
     * @return array<string, mixed>|null
     */
    private function enterShop(int $idShop): ?array
    {
        \Shop::setContext(\Shop::CONTEXT_SHOP, $idShop);
        if (!array_key_exists($idShop, $this->settingsByShop)) {
            $this->settingsByShop[$idShop] = $this->settingsOf($idShop);
        }

        $settings = $this->settingsByShop[$idShop];
        if ($settings !== null) {
            $context = \Context::getContext();
            $context->shop = $settings['shop'];
            $context->currency = $settings['currency'];
            $context->cart = $this->cart;
            // Read again from this shop's configuration on its first rounding
            \Tools::$round_mode = null;
        }

        return $settings;
    }

    /** Read once the shop is the ambient one */
    private function settingsOf(int $idShop): ?array
    {
        $currency = new \Currency((int) \Configuration::get('PS_CURRENCY_DEFAULT'), null, $idShop);
        if (!\Validate::isLoadedObject($currency)) {
            return null;
        }

        // Group::getCurrent() for a visitor, whose group ids are kept from the first shop
        $idGroup = (int) \Configuration::get('PS_UNIDENTIFIED_GROUP');
        if (!(new \Group($idGroup))->isAssociatedToShop($idShop)) {
            $idGroup = (int) \Configuration::get('PS_CUSTOMER_GROUP');
        }
        $isTaxEnabled = (bool) \Configuration::get('PS_TAX');

        $countries = [];
        $addresses = [];
        foreach ($this->countriesByShop[$idShop] as $iso) {
            $countries[$iso] = new \Country((int) \Country::getByIso($iso, true));
            $addresses[$iso] = $this->visitorAddress((int) $countries[$iso]->id);
        }

        return [
            'shop' => new \Shop($idShop),
            'currency' => $currency,
            'idGroup' => $idGroup,
            'isTaxEnabled' => $isTaxEnabled,
            'isTaxIncluded' => $isTaxEnabled && (int) \Group::getPriceDisplayMethod($idGroup) === PS_TAX_INC,
            'countries' => $countries,
            'addresses' => $addresses,
        ];
    }

    /**
     * Address::initialize() for a visitor from the country, which keeps the first shop's answer: in
     * the shop's own country, a visitor is taxed at the shop's state and postcode
     */
    private function visitorAddress(int $idCountry): \Address
    {
        $isShopCountry = $idCountry === (int) \Configuration::get('PS_SHOP_COUNTRY_ID');

        $address = new \Address();
        $address->id_country = $idCountry;
        $address->id_state = $isShopCountry ? (int) \Configuration::get('PS_SHOP_STATE_ID') : 0;
        $address->postcode = $isShopCountry ? (string) \Configuration::get('PS_SHOP_CODE') : '0';

        return $address;
    }

    /**
     * Empties the product's tax rules, as a shop with taxes disabled has none. PrestaShop reads PS_TAX
     * once per request, at the first tax rules it looks up: read in another shop, it would take tax off
     * a discount entered tax included here; read here, it would leave every other shop without taxes.
     *
     * @return \TaxRulesTaxManager|null the manager to give its rules back to, null for a module's own
     */
    private function withoutTaxRules(int $idProduct, \Address $address): ?\TaxRulesTaxManager
    {
        $manager = \TaxManagerFactory::getManager($address, \Product::getIdTaxRulesGroupByIdProduct($idProduct));
        if (!$manager instanceof \TaxRulesTaxManager) {
            return null;
        }
        $manager->tax_calculator = new \TaxCalculator([]);

        return $manager;
    }

    /** @return callable(): void puts the caller's context back */
    private function rememberContext(): callable
    {
        $context = \Context::getContext();
        $ambient = [$context->shop, $context->currency, $context->country, $context->cart];
        $roundMode = \Tools::$round_mode;
        $type = \Shop::getContext();
        $id = $type === \Shop::CONTEXT_SHOP ? \Shop::getContextShopID() : \Shop::getContextShopGroupID();

        return function () use ($context, $ambient, $roundMode, $type, $id): void {
            \Shop::setContext($type, $id);
            list($context->shop, $context->currency, $context->country, $context->cart) = $ambient;
            \Tools::$round_mode = $roundMode;
        };
    }
}
