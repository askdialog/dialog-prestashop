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

use Dialog\AskDialog\Repository\LanguageRepository;
use Dialog\AskDialog\Repository\ShopRepository;
use Dialog\AskDialog\Service\Export\ShopMarketMap;

/**
 * The shops of the install as PrestaShop configures them, for Dialog to resolve its markets from
 *
 * A default PrestaShop resolves in no scope (shop, group, global) is null, never made up, and a country served by several
 * shops stays in each of them: choosing is Dialog's part.
 */
class ShopConfigurationReader
{
    /** @var ShopRepository */
    private $shopRepository;

    public function __construct(?ShopRepository $shopRepository = null)
    {
        $this->shopRepository = $shopRepository !== null ? $shopRepository : new ShopRepository();
    }

    /**
     * Every shop of a multistore install, inactive ones included. With the feature off,
     * PrestaShop serves a single shop whatever `ps_shop` holds: the context one.
     *
     * @return array{defaultShopId: int|null, shops: array<int, array<string, mixed>>}
     */
    public function read(int $contextShopId): array
    {
        $shops = \Shop::getShops(false);
        if (!\Shop::isFeatureActive()) {
            $shops = array_intersect_key($shops, [$contextShopId => true]);
        }
        ksort($shops);

        $countries = $this->shopRepository->findCountriesByShop();
        $currencies = $this->shopRepository->findCurrenciesByShop();
        $languages = $this->shopRepository->findLanguagesByShop();

        $configurations = [];
        foreach ($shops as $idShop => $shop) {
            $configurations[] = $this->toConfiguration(
                $shop,
                array_column($countries[$idShop] ?? [], 'iso_code'),
                array_column($currencies[$idShop] ?? [], 'iso_code'),
                $languages[$idShop] ?? []
            );
        }

        return [
            'defaultShopId' => (int) \Configuration::getGlobalValue('PS_SHOP_DEFAULT') ?: null,
            'shops' => $configurations,
        ];
    }

    /**
     * @param array<string, mixed> $shop a row of Shop::getShops()
     * @param string[] $countries
     * @param string[] $currencies
     * @param array<int, array<string, mixed>> $languages `lang` rows
     *
     * @return array<string, mixed>
     */
    private function toConfiguration(array $shop, array $countries, array $currencies, array $languages): array
    {
        $idShop = (int) $shop['id_shop'];
        $defaultLanguage = \Language::getLanguage((int) ShopMarketMap::shopConfiguration('PS_LANG_DEFAULT', $idShop)) ?: null;
        $ssl = ShopMarketMap::shopConfiguration('PS_SSL_ENABLED', $idShop)
            && ShopMarketMap::shopConfiguration('PS_SSL_ENABLED_EVERYWHERE', $idShop);

        return [
            'id_shop' => $idShop,
            'name' => $shop['name'] ?: null,
            'active' => (bool) $shop['active'],
            'defaultCountry' => ShopMarketMap::defaultCountryIso($idShop),
            'countries' => $countries,
            'currency' => $this->defaultCurrencyIso($idShop),
            'currencies' => $currencies,
            'defaultLanguage' => $defaultLanguage === null ? null : LanguageRepository::localeOf($defaultLanguage),
            'languages' => array_map([LanguageRepository::class, 'localeOf'], $languages),
            'url' => ShopRootUrl::build(
                $shop,
                $ssl,
                (bool) ShopMarketMap::shopConfiguration('PS_REWRITING_SETTINGS', $idShop),
                array_column($languages, 'iso_code'),
                $defaultLanguage['iso_code'] ?? null
            ),
        ];
    }

    private function defaultCurrencyIso(int $idShop): ?string
    {
        $idCurrency = (int) ShopMarketMap::shopConfiguration('PS_CURRENCY_DEFAULT', $idShop);

        return $idCurrency > 0 ? ((new \Currency($idCurrency))->iso_code ?: null) : null;
    }
}
