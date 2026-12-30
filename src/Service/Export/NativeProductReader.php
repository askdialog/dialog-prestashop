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

use Dialog\AskDialog\Repository\CategoryRepository;
use Dialog\AskDialog\Repository\CombinationRepository;
use Dialog\AskDialog\Repository\FeatureRepository;
use Dialog\AskDialog\Repository\ImageRepository;
use Dialog\AskDialog\Repository\LanguageRepository;
use Dialog\AskDialog\Repository\ProductRepository;
use Dialog\AskDialog\Repository\StockRepository;
use Dialog\AskDialog\Repository\TagRepository;

/**
 * Reads products as native records: the one extraction path of the product bulk and of the
 * single product read, so both return the same record under the same shops.
 *
 * Rows are read for the whole batch, never per product; the default categories' slugs and the
 * stock take one query per shop. Prices are computed product by product, as each is handed over,
 * so a batch never holds those of all its products.
 */
class NativeProductReader
{
    /**
     * Combinations read at once, counted in each shop: about 20 MB, where 25 products of 800
     * combinations take more than the usual 128 MB
     */
    private const COMBINATIONS_PER_READ = 4000;

    private $productRepository;
    private $combinationRepository;
    private $imageRepository;
    private $stockRepository;
    private $categoryRepository;
    private $featureRepository;
    private $tagRepository;
    private $languageRepository;

    /** @var array<int, \Link|null> id_shop => its links, null for a shop without a domain */
    private $linkByShop = [];

    public function __construct()
    {
        $this->productRepository = new ProductRepository();
        $this->combinationRepository = new CombinationRepository();
        $this->imageRepository = new ImageRepository();
        $this->stockRepository = new StockRepository();
        $this->categoryRepository = new CategoryRepository();
        $this->featureRepository = new FeatureRepository();
        $this->tagRepository = new TagRepository();
        $this->languageRepository = new LanguageRepository();
    }

    /**
     * Shops a native read covers: every shop of a multistore install, inactive ones included since
     * their status is Dialog's to judge, otherwise the shop of the request
     *
     * @return int[]
     */
    public static function shopScope(): array
    {
        return \Shop::isFeatureActive()
            ? array_values(array_map('intval', \Shop::getShops(false, null, true)))
            : [(int) \Context::getContext()->shop->id];
    }

    /**
     * Ids of the next products of the shops, active or not: `$limit` of them, or fewer when their
     * combinations are too many to be read at once. A product is never split: one that passes the
     * bound alone is read alone.
     *
     * @param int[] $shopIds
     *
     * @return int[]
     */
    public function nextIds(array $shopIds, int $afterId, int $limit): array
    {
        $ids = $this->productRepository->findIdsAfter($shopIds, $afterId, $limit);
        if (count($ids) < 2) {
            return $ids;
        }

        $combinations = $this->combinationRepository->countByProductIds($ids);
        $read = 0;
        foreach ($ids as $index => $id) {
            $read += ($combinations[$id] ?? 0) * count($shopIds);
            if ($read > self::COMBINATIONS_PER_READ && $index > 0) {
                return array_slice($ids, 0, $index);
            }
        }

        return $ids;
    }

    /**
     * Records of the products, in id order. A product none of the shops carries has no record.
     *
     * @param int[] $productIds
     * @param int[] $shopIds
     * @param array<int, array{shopId: int, country: string}> $pricingContexts pairs to price the products in
     *
     * @return \Generator<int, array<string, mixed>> id_product => record
     */
    public function read(array $productIds, array $shopIds, array $pricingContexts): \Generator
    {
        if (empty($productIds) || empty($shopIds)) {
            return;
        }

        $languageIds = $this->languageRepository->findIdsServedByShops($shopIds);
        $products = $this->productRepository->findNativeByIds($productIds);
        $shopRows = $this->productRepository->findShopRowsByIds($productIds, $shopIds);
        $translations = $this->productRepository->findTranslationsByIds($productIds, $shopIds);
        $categorySlugs = $this->defaultCategorySlugs($shopRows);
        $categories = $this->categoryRepository->findCategoryIdsByProductIds($productIds);
        $features = $this->featureRepository->findByProductIdsInLanguages($productIds, $languageIds);
        $tags = $this->tagRepository->findByProductIdsInLanguages($productIds, $languageIds);
        $options = $this->combinationRepository->findOptionRowsByProductIds($productIds, $languageIds);
        $combinations = $this->combinationRepository->findNativeByProductIds($productIds);
        $combinationShops = $this->combinationRepository->findShopRowsByProductIds($productIds, $shopIds);
        $combinationAttributes = $this->combinationRepository->findAttributeIdsByProductIds($productIds);
        $combinationImages = $this->imageRepository->findCombinationImageIdsByProductIds($productIds);
        $images = $this->imageRepository->findByProductIdsInShops($productIds, $shopIds);
        $stock = $this->stockRepository->findByProductIdsInShops($productIds, $shopIds);
        // Without a protocol, Link writes image addresses with none
        $protocol = \Configuration::get('PS_SSL_ENABLED') ? 'https://' : 'http://';
        $link = new \Link($protocol, $protocol);
        $recordBuilder = new NativeProductRecordBuilder($this->locales());
        $priceCalculator = new NativePriceCalculator($pricingContexts, $shopIds);

        foreach ($products as $id => $product) {
            if (!isset($shopRows[$id])) {
                continue;
            }

            $productCategories = $categories[$id] ?? [];
            // The rows come by position in each category, which says nothing about the product
            usort($productCategories, function (array $a, array $b): int {
                return (int) $a['id_category'] <=> (int) $b['id_category'];
            });
            $prices = $priceCalculator->pricesOf(
                (int) $id,
                $this->soldQuantities($shopRows[$id], $combinations[$id] ?? [], $combinationShops)
            );

            yield (int) $id => $recordBuilder->build($product, [
                'shops' => $shopRows[$id],
                'categories' => $productCategories,
                'translations' => $this->withProductUrls($product, $shopRows[$id], $translations[$id] ?? [], $categorySlugs),
                'features' => $features[$id] ?? [],
                'tags' => $tags[$id] ?? [],
                'options' => $options[$id] ?? [],
                'combinations' => array_map(function (array $combination) use ($combinationShops, $combinationAttributes, $combinationImages, $prices): array {
                    $idCombination = $combination['id_product_attribute'];

                    return [
                        'shops' => $combinationShops[$idCombination] ?? [],
                        'attributes' => $combinationAttributes[$idCombination] ?? [],
                        'images' => $combinationImages[$idCombination] ?? [],
                        'prices' => $prices[$idCombination] ?? [],
                    ] + $combination;
                }, $combinations[$id] ?? []),
                'images' => $this->withImageUrls($link, (int) $id, $images[$id] ?? [], $translations[$id] ?? []),
                'stock' => $this->stockRows($shopRows[$id], $stock[$id] ?? []),
                'prices' => $prices[0] ?? [],
            ]);
        }
    }

    /**
     * What each shop sells of the product, for the shops where it is active: its combinations
     * there, or the product itself (0) when it has none anywhere, with their minimal quantity
     *
     * @param array<int, array<int, array<string, mixed>>> $combinationShops
     *
     * @return array<int, array<int, int>> id_shop => id_product_attribute => quantity
     */
    private function soldQuantities(array $shopRows, array $combinations, array $combinationShops): array
    {
        $quantities = [];
        foreach ($shopRows as $row) {
            if ($row['active']) {
                $quantities[(int) $row['id_shop']] = empty($combinations) ? [0 => max(1, (int) $row['minimal_quantity'])] : [];
            }
        }

        foreach ($combinations as $combination) {
            $idCombination = (int) $combination['id_product_attribute'];
            foreach ($combinationShops[$idCombination] ?? [] as $row) {
                if (isset($quantities[(int) $row['id_shop']])) {
                    $quantities[(int) $row['id_shop']][$idCombination] = max(1, (int) $row['minimal_quantity']);
                }
            }
        }

        return $quantities;
    }

    /** @return array<int, string> id_lang => locale, as the historical export writes it */
    private function locales(): array
    {
        $languages = $this->languageRepository->findAll();

        return array_combine(array_column($languages, 'id_lang'), array_map([LanguageRepository::class, 'localeOf'], $languages));
    }

    /**
     * Slugs of the default category of each product in each shop, which the default product route carries
     *
     * @param array<int, array<int, array<string, mixed>>> $shopRows
     *
     * @return array<int, array<int, array<int, array<string, mixed>>>> id_shop => id_category => id_lang => row
     */
    private function defaultCategorySlugs(array $shopRows): array
    {
        $categoryIdsByShop = [];
        foreach ($shopRows as $rows) {
            foreach ($rows as $row) {
                $categoryIdsByShop[(int) $row['id_shop']][(int) $row['id_category_default']] = (int) $row['id_category_default'];
            }
        }

        $slugs = [];
        foreach ($categoryIdsByShop as $idShop => $categoryIds) {
            $slugs[$idShop] = $this->categoryRepository->findLangFieldsByIdsAllLanguages($categoryIds, $idShop);
        }

        return $slugs;
    }

    /**
     * Adds to each translation the product page of its shop in its language; null for a shop
     * PrestaShop gives no address, as it does for an inactive one.
     *
     * Link loads the product from the database for every value it is not given, an empty EAN-13
     * included, once per shop and language. Handed a Product already filled from the batch, it
     * finds them there.
     */
    private function withProductUrls(array $product, array $shopRows, array $translations, array $categorySlugs): array
    {
        $defaultCategories = array_column($shopRows, 'id_category_default', 'id_shop');

        $native = new \Product();
        $native->id = (int) $product['id_product'];
        $native->ean13 = $product['ean13'];
        $native->reference = $product['reference'];
        $native->id_manufacturer = (int) $product['id_manufacturer'];
        $native->id_supplier = (int) $product['id_supplier'];

        foreach ($translations as $index => $translation) {
            $idShop = (int) $translation['id_shop'];
            $idLang = (int) $translation['id_lang'];
            $idCategory = (int) $defaultCategories[$idShop];
            $native->id_category_default = $idCategory;
            $native->category = $categorySlugs[$idShop][$idCategory][$idLang]['link_rewrite'] ?? null;
            $native->link_rewrite = $translation['link_rewrite'];
            $native->meta_title = $translation['meta_title'] ?? null;
            $native->meta_keywords = $translation['meta_keywords'] ?? null;

            $translations[$index]['url'] = $this->inShop($idShop, function (\Link $link) use ($native, $idLang, $idShop): string {
                return $link->getProductLink(
                    $native,
                    $native->link_rewrite,
                    $native->category,
                    $native->ean13,
                    $idLang,
                    $idShop
                );
            });
        }

        return $translations;
    }

    /**
     * What `$build` answers under the shop's own SSL and friendly URL settings, which Link reads
     * from the ambient shop; null for a shop without a domain, for which Link would answer an
     * address missing its host
     */
    private function inShop(int $idShop, callable $build): ?string
    {
        $context = \Shop::getContext();
        $idContext = $context === \Shop::CONTEXT_SHOP ? \Shop::getContextShopID() : \Shop::getContextShopGroupID();
        \Shop::setContext(\Shop::CONTEXT_SHOP, $idShop);

        try {
            if (!array_key_exists($idShop, $this->linkByShop)) {
                $hasDomain = (string) (new \Shop($idShop))->domain !== '';
                $this->linkByShop[$idShop] = $hasDomain ? new \Link() : null;
            }

            return $this->linkByShop[$idShop] === null ? null : $build($this->linkByShop[$idShop]);
        } finally {
            \Shop::setContext($context, $idContext);
        }
    }

    /** Adds to each image the address of its original file, which any slug opens */
    private function withImageUrls(\Link $link, int $idProduct, array $images, array $translations): array
    {
        $slugs = array_filter(array_column($translations, 'link_rewrite'));
        $slug = reset($slugs) ?: (string) $idProduct;

        foreach ($images as $index => $image) {
            $images[$index]['url'] = $link->getImageLink($slug, $image['id_image']);
        }

        return $images;
    }

    /**
     * The product's stock rows in each shop carrying it, with the shop's answer to an order out of
     * stock. PrestaShop reads that policy on the product's own row, for its combinations too.
     *
     * @param array<int, array<int, array<string, mixed>>> $stockByShop
     */
    private function stockRows(array $shopRows, array $stockByShop): array
    {
        $rows = [];
        foreach ($shopRows as $shopRow) {
            $idShop = (int) $shopRow['id_shop'];
            $shopStock = $stockByShop[$idShop] ?? [];
            $policies = array_column($shopStock, 'out_of_stock', 'id_product_attribute');
            $allowsOrders = OutOfStockPolicy::allowsOrders((int) ($policies[0] ?? 0), $idShop);
            foreach ($shopStock as $row) {
                $rows[] = ['id_shop' => $idShop, 'allows_orders' => $allowsOrders] + $row;
            }
        }

        return $rows;
    }
}
