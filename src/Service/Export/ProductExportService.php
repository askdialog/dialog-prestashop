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

use Dialog\AskDialog\Form\GeneralDataConfiguration;
use Dialog\AskDialog\Helper\Logger;
use Dialog\AskDialog\Helper\PathHelper;
use Dialog\AskDialog\Repository\CategoryRepository;
use Dialog\AskDialog\Repository\CombinationRepository;
use Dialog\AskDialog\Repository\FeatureRepository;
use Dialog\AskDialog\Repository\ImageRepository;
use Dialog\AskDialog\Repository\LanguageRepository;
use Dialog\AskDialog\Repository\ProductRepository;
use Dialog\AskDialog\Repository\StockRepository;
use Dialog\AskDialog\Repository\TagRepository;

/**
 * Service responsible for product catalog export
 * Handles bulk loading, transformation, and file generation
 */
class ProductExportService
{
    // Repositories
    private $productRepository;
    private $combinationRepository;
    private $imageRepository;
    private $stockRepository;
    private $categoryRepository;
    private $tagRepository;
    private $featureRepository;
    private $languageRepository;

    /** @var bool Cached result of Shop::isFeatureActive() — computed once in constructor */
    private $isMultistore;

    /** @var array Active languages as id_lang => locale; loaded once across batches */
    private $activeLanguages = [];

    // Preloaded data (indexed for O(1) lookup)
    private $productsData = [];
    private $combinationsData = [];
    private $combinationAttributesData = [];
    private $productImagesData = [];
    private $combinationImagesData = [];
    private $productStockData = [];
    private $combinationStockData = [];
    private $productCategoriesData = [];
    private $categoriesData = [];
    private $productTagsData = [];
    private $productFeaturesData = [];
    private $productShopsData = [];
    private $outOfStockByShop = [];

    // Per-language data for translationsByLocale (indexed for O(1) lookup)
    private $productLangFields = [];
    private $categoryLangFields = [];
    private $combinationAttributesByLanguage = [];
    private $productOptionsByLanguage = [];

    // Cached per-export market-pricing state (per-country tax prices).
    private $marketPricingByGroup = [];
    private $marketCountries;
    private $marketCurrency;

    /** @var ShopMarketMap Multistore topology: which shop owns which countries. */
    private $shopMarketMap;

    /**
     * Per-shop caches. `Configuration::get()` is shop-scoped, so a single cached
     * tax-display value would apply the exporting shop's setting to every other
     * shop — silently, since nothing errors. Keyed by shop for that reason.
     */
    private $displayTaxIncludedByShop = [];
    private $taxCalculatorByCountryAndGroup = [];
    private $shopContextCache = [];
    private $taxManagerPrimed = false;
    private $servedLanguageIdsByShop = [];
    private $defaultLanguageByShop = [];

    /** @var \Cart|null Unsaved, address-less cart: pricing then follows Context::country. */
    private $neutralCart;

    public function __construct()
    {
        $this->productRepository = new ProductRepository();
        $this->combinationRepository = new CombinationRepository();
        $this->imageRepository = new ImageRepository();
        $this->stockRepository = new StockRepository();
        $this->categoryRepository = new CategoryRepository();
        $this->tagRepository = new TagRepository();
        $this->featureRepository = new FeatureRepository();
        $this->languageRepository = new LanguageRepository();
        $this->isMultistore = \Shop::isFeatureActive();
        $this->shopMarketMap = new ShopMarketMap();
    }

    /**
     * Clear all preloaded data to free memory
     * Must be called after processing each batch
     *
     * @return void
     */
    private function clearLoadedData()
    {
        $this->productsData = [];
        $this->combinationsData = [];
        $this->combinationAttributesData = [];
        $this->productImagesData = [];
        $this->combinationImagesData = [];
        $this->productStockData = [];
        $this->combinationStockData = [];
        $this->productCategoriesData = [];
        $this->categoriesData = [];
        $this->productTagsData = [];
        $this->productFeaturesData = [];
        $this->productShopsData = [];
        $this->outOfStockByShop = [];
        $this->productLangFields = [];
        $this->categoryLangFields = [];
        $this->combinationAttributesByLanguage = [];
        $this->productOptionsByLanguage = [];
        // $activeLanguages is intentionally NOT cleared — it is shop-wide and reused across batches

        // Force garbage collection
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
    }

    /**
     * Get total product count for a shop
     *
     * @param int $idShop Shop ID
     *
     * @return int Total number of products
     */
    public function getProductCount($idShop)
    {
        return count($this->resolveProductIds($idShop));
    }

    /**
     * Generates catalog data using batch processing and streaming to file
     * Memory-efficient: processes products in batches and writes directly to file
     *
     * @param int $idShop Shop ID
     * @param int $idLang Language ID
     * @param string $countryCode Country code for tax calculation
     * @param int $batchSize Number of products per batch (default: from configuration)
     * @param callable|null $progressCallback Callback called after each batch: function(int $batchCompleted, int $totalBatches)
     *
     * @return string Path to generated JSON file
     *
     * @throws \Exception If no products found or file write fails
     */
    public function generateFileBatched($idShop, $idLang, $countryCode = 'fr', $batchSize = null, $progressCallback = null)
    {
        if ($batchSize === null) {
            $configBatchSize = \Configuration::get(GeneralDataConfiguration::ASKDIALOG_BATCH_SIZE);
            $batchSize = $configBatchSize !== false ? (int) $configBatchSize : GeneralDataConfiguration::DEFAULT_BATCH_SIZE;
        }
        $startTime = microtime(true);
        Logger::log('[AskDialog] ProductExport::generateFileBatched: START (batchSize=' . $batchSize . ')', 1);

        $productIds = $this->resolveProductIds($idShop);
        $totalProducts = count($productIds);
        Logger::log('[AskDialog] ProductExport::generateFileBatched: Found ' . $totalProducts . ' products', 1);

        if (empty($productIds)) {
            Logger::log('[AskDialog] ProductExport::generateFileBatched: ERROR - No products found for shop ID ' . $idShop, 3);
            throw new \Exception('No products found for shop ID ' . $idShop);
        }

        // Split into batches
        $batches = array_chunk($productIds, $batchSize);
        $totalBatches = count($batches);
        Logger::log('[AskDialog] ProductExport::generateFileBatched: Split into ' . $totalBatches . ' batches', 1);

        // Generate unique file path and open for streaming write
        $tmpFile = PathHelper::generateTmpFilePath('catalog');
        $handle = fopen($tmpFile, 'w');

        if ($handle === false) {
            Logger::log('[AskDialog] ProductExport::generateFileBatched: ERROR - Failed to open file ' . $tmpFile, 3);
            throw new \Exception('Failed to open catalog file for writing. Check permissions on var/modules/askdialog/');
        }

        // Start JSON array
        fwrite($handle, '[');

        $firstProduct = true;
        $processedCount = 0;

        foreach ($batches as $batchIndex => $batchProductIds) {
            $batchNumber = $batchIndex + 1;
            Logger::log('[AskDialog] ProductExport::generateFileBatched: Processing batch ' . $batchNumber . '/' . $totalBatches, 1);

            // Load data for this batch only
            $this->bulkLoadData($batchProductIds, $idLang, $idShop);

            // Process and write each product
            $linkObj = new \Link();
            foreach ($batchProductIds as $productId) {
                $productData = $this->getProductData($productId, $idLang, $linkObj, $countryCode);
                if (!empty($productData)) {
                    if (!$firstProduct) {
                        fwrite($handle, ',');
                    }
                    fwrite($handle, json_encode($productData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    $firstProduct = false;
                    ++$processedCount;
                }
            }

            // Free memory after each batch
            $this->clearLoadedData();
            unset($linkObj);

            Logger::log('[AskDialog] ProductExport::generateFileBatched: Batch ' . $batchNumber . ' completed, ' . $processedCount . ' products processed', 1);

            // Progress callback
            if ($progressCallback !== null) {
                $progressCallback($batchNumber, $totalBatches);
            }
        }

        // End JSON array
        fwrite($handle, ']');
        fclose($handle);

        $duration = round(microtime(true) - $startTime, 2);
        $fileSizeMb = round(filesize($tmpFile) / 1024 / 1024, 2);
        Logger::log('[AskDialog] ProductExport::generateFileBatched: SUCCESS - ' . $fileSizeMb . 'MB, ' . $processedCount . ' products in ' . $duration . 's', 1);

        return $tmpFile;
    }

    /**
     * Generates catalog data and saves to JSON file
     *
     * @param int $idShop Shop ID
     * @param int $idLang Language ID
     * @param string $countryCode Country code for tax calculation
     *
     * @return string Path to generated JSON file
     *
     * @throws \Exception If no products found or no valid data generated
     */
    public function generateFile($idShop, $idLang, $countryCode = 'fr')
    {
        $startTime = microtime(true);
        Logger::log('[AskDialog] ProductExport::generateFile: START', 1);

        $productIds = $this->resolveProductIds($idShop);
        Logger::log('[AskDialog] ProductExport::generateFile: Found ' . count($productIds) . ' product IDs', 1);

        if (empty($productIds)) {
            Logger::log('[AskDialog] ProductExport::generateFile: ERROR - No products found for shop ID ' . $idShop, 3);
            throw new \Exception('No products found for shop ID ' . $idShop);
        }

        Logger::log('[AskDialog] ProductExport::generateFile: Starting bulkLoadData...', 1);
        $this->bulkLoadData($productIds, $idLang, $idShop);
        Logger::log('[AskDialog] ProductExport::generateFile: bulkLoadData completed', 1);

        // Generate catalog data, uses preloaded data
        $catalogData = [];
        $linkObj = new \Link();

        Logger::log('[AskDialog] ProductExport::generateFile: Starting product transformation...', 1);
        foreach ($productIds as $productId) {
            $productData = $this->getProductData($productId, $idLang, $linkObj, $countryCode);
            if (!empty($productData)) {
                $catalogData[] = $productData;
            }
        }
        Logger::log('[AskDialog] ProductExport::generateFile: Transformed ' . count($catalogData) . '/' . count($productIds) . ' products', 1);

        if (empty($catalogData)) {
            Logger::log('[AskDialog] ProductExport::generateFile: ERROR - No valid product data generated', 3);
            throw new \Exception('No valid product data generated');
        }

        // Generate unique file path
        $tmpFile = PathHelper::generateTmpFilePath('catalog');
        Logger::log('[AskDialog] ProductExport::generateFile: Writing to file ' . $tmpFile, 1);

        // JSON optimized for LLM: unescaped unicode/slashes, pretty print for readability
        $jsonData = json_encode($catalogData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        if ($jsonData === false) {
            $jsonError = json_last_error_msg();
            Logger::log('[AskDialog] ProductExport::generateFile: ERROR - JSON encoding failed: ' . $jsonError, 3);
            throw new \Exception('JSON encoding failed: ' . $jsonError);
        }

        $bytesWritten = file_put_contents($tmpFile, $jsonData);

        if ($bytesWritten === false) {
            Logger::log('[AskDialog] ProductExport::generateFile: ERROR - Failed to write file ' . $tmpFile . ' - check permissions on var/modules/', 3);
            throw new \Exception('Failed to write catalog file. Check permissions on var/modules/askdialog/');
        }

        $duration = round(microtime(true) - $startTime, 2);
        $fileSizeMb = round($bytesWritten / 1024 / 1024, 2);
        Logger::log('[AskDialog] ProductExport::generateFile: SUCCESS - ' . $fileSizeMb . 'MB written in ' . $duration . 's', 1);

        return $tmpFile;
    }

    /**
     * Get catalog data for API consumption (no file generation)
     *
     * @return array Array of product data formatted for Dialog AI
     */
    public function getData()
    {
        $shopId = (int) \Context::getContext()->shop->id;
        $langId = (int) \Context::getContext()->language->id;
        $countryCode = \Context::getContext()->country->iso_code;

        $productIds = $this->productRepository->getProductIdsByShop($shopId);

        if (empty($productIds)) {
            return [];
        }

        $this->bulkLoadData($productIds, $langId, $shopId);

        $catalogData = [];
        $linkObj = new \Link();

        foreach ($productIds as $productId) {
            $productData = $this->getProductData($productId, $langId, $linkObj, $countryCode);
            if (!empty($productData)) {
                $catalogData[] = $productData;
            }
        }

        return $catalogData;
    }

    /**
     * Get single product data for API
     *
     * @param int $productId Product ID
     * @param int $idLang Language ID
     * @param \Link $linkObj Link object for URL generation
     * @param string $countryCode Country code for tax calculation
     *
     * @return array Product data
     */
    public function getSingleProductData($productId, $idLang, $linkObj, $countryCode = 'fr')
    {
        $context = \Context::getContext();
        $idShop = (int) $context->shop->id;

        // A storefront session can have a display currency selected (native
        // currency selector), and getPriceStatic() converts every
        // ambient-context computation into it — unlabelled. Pin the shop's
        // base currency for the whole single-product build so the scalar
        // price and the single-shop market entries always leave in the
        // catalog currency; the widget applies the display conversion itself.
        // Country and cart are deliberately left untouched: the browsing shop
        // must keep pricing by the visitor's delivery address.
        $originalCurrency = $context->currency;
        $idBaseCurrency = (int) ShopMarketMap::shopConfiguration('PS_CURRENCY_DEFAULT', $idShop);
        if ($idBaseCurrency > 0) {
            $context->currency = new \Currency($idBaseCurrency);
        }

        try {
            $this->bulkLoadData([$productId], $idLang, $idShop);

            return $this->getProductData($productId, $idLang, $linkObj, $countryCode);
        } finally {
            $context->currency = $originalCurrency;
        }
    }

    /**
     * Bulk load all data for multiple products
     *
     * @param array $productIds Array of product IDs
     * @param int $idLang Language ID
     * @param int $idShop Shop ID
     *
     * @return void
     */
    private function bulkLoadData(array $productIds, $idLang, $idShop)
    {
        if (empty($productIds)) {
            Logger::log('[AskDialog] bulkLoadData: No product IDs provided', 2);

            return;
        }

        Logger::log('[AskDialog] bulkLoadData: START - ' . count($productIds) . ' products, idLang=' . $idLang . ', idShop=' . $idShop, 1);

        // 1. Load products with multilingual data
        // In multistore mode, skip the shop filter on ps_product_shop so all shops' products are loaded
        if ($this->isMultistore) {
            $this->productsData = $this->productRepository->findByIdsWithLangAllShops($productIds, $idLang);
        } else {
            $this->productsData = $this->productRepository->findByIdsWithLang($productIds, $idLang, $idShop);
        }
        Logger::log('[AskDialog] bulkLoadData: [1/10] Products loaded: ' . count($this->productsData), 1);

        // 1b. Load product names and slugs for every active language (per-locale translations)
        $this->loadActiveLanguages();
        $this->productLangFields = $this->productRepository->findLangFieldsByIdsAllLanguages(
            $productIds,
            $this->isMultistore ? null : $idShop
        );
        Logger::log('[AskDialog] bulkLoadData: [1b] Product names by language loaded: ' . count($this->productLangFields), 1);

        // 2. Load combinations
        $this->combinationsData = $this->combinationRepository->findByProductIds($productIds);
        $combinationsCount = array_sum(array_map('count', $this->combinationsData));
        Logger::log('[AskDialog] bulkLoadData: [2/10] Combinations loaded: ' . $combinationsCount, 1);

        // Get all combination IDs for next queries
        $combinationIds = $this->combinationRepository->getCombinationIdsByProductIds($productIds);
        Logger::log('[AskDialog] bulkLoadData: Combination IDs: ' . count($combinationIds), 1);

        if (!empty($combinationIds)) {
            // 3. Load combination attributes
            $this->combinationAttributesData = $this->combinationRepository->findAttributesByCombinationIds($combinationIds, $idLang);
            Logger::log('[AskDialog] bulkLoadData: [3/10] Combination attributes loaded: ' . count($this->combinationAttributesData), 1);

            // 3b. Load combination attributes for every active language (per-locale variant translations)
            $this->combinationAttributesByLanguage = $this->combinationRepository->findAttributesByCombinationIdsAllLanguages($combinationIds);
            Logger::log('[AskDialog] bulkLoadData: [3b] Combination attributes by language loaded: ' . count($this->combinationAttributesByLanguage), 1);

            // 3c. Load product options (attribute groups + values) for every active language (structured options[])
            $this->productOptionsByLanguage = $this->combinationRepository->findOptionsByProductIdsAllLanguages($productIds);
            Logger::log('[AskDialog] bulkLoadData: [3c] Product options by language loaded: ' . count($this->productOptionsByLanguage), 1);

            // 4. Load combination images
            $this->combinationImagesData = $this->imageRepository->findByCombinationIds($combinationIds);
            Logger::log('[AskDialog] bulkLoadData: [4/10] Combination images loaded: ' . count($this->combinationImagesData), 1);

            // 5. Load combination stock
            $this->combinationStockData = $this->stockRepository->findByCombinationIds($combinationIds, $idShop);
            Logger::log('[AskDialog] bulkLoadData: [5/10] Combination stock loaded: ' . count($this->combinationStockData), 1);
        } else {
            Logger::log('[AskDialog] bulkLoadData: [3-5/10] Skipped (no combinations)', 1);
        }

        // 6. Load product images
        $this->productImagesData = $this->imageRepository->findByProductIds($productIds, $idShop);
        Logger::log('[AskDialog] bulkLoadData: [6/10] Product images loaded: ' . count($this->productImagesData), 1);

        // 7. Load product stock
        $this->productStockData = $this->stockRepository->findByProductIds($productIds, $idShop);
        Logger::log('[AskDialog] bulkLoadData: [7/10] Product stock loaded: ' . count($this->productStockData), 1);

        // 8. Load product-category relations
        $this->productCategoriesData = $this->categoryRepository->findCategoryIdsByProductIds($productIds);
        Logger::log('[AskDialog] bulkLoadData: [8/10] Product categories loaded: ' . count($this->productCategoriesData), 1);

        // Get all unique category IDs and load category details
        $categoryIds = [];
        foreach ($this->productCategoriesData as $categories) {
            foreach ($categories as $cat) {
                $categoryIds[] = $cat['id_category'];
            }
        }
        $categoryIds = array_unique($categoryIds);

        // Product URLs need the default category even when it is absent from category_product.
        $this->categoryLangFields = $this->categoryRepository->findLangFieldsByIdsAllLanguages(
            array_unique(array_merge($categoryIds, array_column($this->productsData, 'id_category_default'))),
            $idShop
        );

        if (!empty($categoryIds)) {
            $this->categoriesData = $this->categoryRepository->findByIds($categoryIds, $idLang, $idShop);
            $link = new \Link();
            foreach ($this->categoriesData as $id => $category) {
                $this->categoriesData[$id]['links'] = $this->categoryLinks($link, $category, (int) $idLang, (int) $idShop);
            }
            Logger::log('[AskDialog] bulkLoadData: Categories details loaded: ' . count($this->categoriesData), 1);
        }

        // 9. Load product tags
        $this->productTagsData = $this->tagRepository->findByProductIds($productIds, $idLang);
        Logger::log('[AskDialog] bulkLoadData: [9/10] Product tags loaded: ' . count($this->productTagsData), 1);

        // 10. Load product features
        $this->productFeaturesData = $this->featureRepository->findByProductIds($productIds, $idLang);
        Logger::log('[AskDialog] bulkLoadData: [10/10] Product features loaded: ' . count($this->productFeaturesData), 1);

        // 11. Load shops per product (multistore only)
        if ($this->isMultistore) {
            $this->productShopsData = $this->productRepository->getActiveShopsByProductIds($productIds);
            Logger::log('[AskDialog] bulkLoadData: [11/11] Product shops loaded: ' . count($this->productShopsData), 1);

            $shopIds = [];
            foreach (array_keys($this->productShopsData) as $productId) {
                $shopIds = array_merge($shopIds, $this->activeShopIdsFor($productId));
            }
            $this->outOfStockByShop = $this->stockRepository->findOutOfStockByProductIdsPerShop(
                $productIds,
                array_unique($shopIds)
            );
        }

        Logger::log('[AskDialog] bulkLoadData: COMPLETED', 1);
    }

    /** Resolve links once per category and served language in the exporting shop. */
    private function categoryLinks($link, array $category, $defaultLang, $idShop)
    {
        $id = (int) $category['id_category'];
        $handle = (string) $category['link_rewrite'];
        $links = [
            'handle' => $handle,
            'url' => $link->getCategoryLink($id, $handle, $defaultLang, null, $idShop),
        ];
        // The catalogue groups regional locales by language. Keep the exporting locale for its own language.
        $primary = strtolower(strtok($this->activeLanguages[$defaultLang] ?? '', '-_'));
        $translations = [];
        foreach ($this->servedLanguageIds($idShop) as $idLang) {
            if ($idLang === $defaultLang || !isset($this->activeLanguages[$idLang], $this->categoryLangFields[$id][$idLang])) {
                continue;
            }
            $locale = $this->activeLanguages[$idLang];
            if ($locale === '' || strtolower(strtok($locale, '-_')) === $primary) {
                continue;
            }
            $fields = $this->categoryLangFields[$id][$idLang];
            $slug = (string) $fields['link_rewrite'];
            if ($slug === '') {
                continue;
            }
            $translations[$locale] = [
                ['key' => 'title', 'value' => (string) $fields['name']],
                ['key' => 'handle', 'value' => $slug],
                ['key' => 'url', 'value' => $link->getCategoryLink($id, $slug, $idLang, null, $idShop)],
            ];
        }
        if (!empty($translations)) {
            $links['translationsByLocale'] = $translations;
        }

        return $links;
    }

    /**
     * Name of the product's default category, the closest PrestaShop has to a
     * product type. A shop's root category says nothing about the product.
     *
     * @param int $defaultCategoryId Default category ID
     *
     * @return string Category name, empty when there is no meaningful one
     */
    private function getProductType($defaultCategoryId)
    {
        if (!isset($this->categoriesData[$defaultCategoryId])) {
            return '';
        }

        $category = $this->categoriesData[$defaultCategoryId];

        return (int) $category['is_root_category'] === 1 ? '' : (string) $category['name'];
    }

    /**
     * Transform single product data into Dialog AI format
     *
     * @param int $product_id Product ID
     * @param int $defaultLang Language ID
     * @param \Link $linkObj Link object for URL generation
     * @param string $countryCode Country code for tax calculation
     *
     * @return array Product data formatted for Dialog AI
     */
    private function getProductData($product_id, $defaultLang, $linkObj, $countryCode = 'fr')
    {
        // Use preloaded data instead of loading Product object
        if (!isset($this->productsData[$product_id])) {
            return [];
        }

        $productData = $this->productsData[$product_id];

        $productItem = [];
        $publishedAt = (new \DateTime($productData['date_add']))->format('Y-m-d\TH:i:s\Z');
        $productItem['publishedAt'] = $publishedAt;
        $productItem['description'] = $productData['description'];
        $productItem['title'] = $productData['name'];
        $productItem['handle'] = $productData['link_rewrite'];

        $productItem['url'] = $this->productLink($linkObj, $productData, $defaultLang);

        if ($this->shopMarketMap->isMultishop()) {
            $urlByMarket = $this->buildUrlByMarket(
                $productData,
                $linkObj,
                $defaultLang,
                $this->activeShopIdsFor($product_id)
            );
            if (!empty($urlByMarket)) {
                $productItem['urlByMarket'] = $urlByMarket;
            }
        }

        // Handle product price with tax for the country
        $this->primeTaxManager();
        $idTaxRulesGroup = \Product::getIdTaxRulesGroupByIdProduct($product_id);
        $taxCalculator = $this->buildTaxCalculator(\Country::getByIso($countryCode), $idTaxRulesGroup);

        $priceWithoutTax = \Product::getPriceStatic($product_id, false, null, 6, null, false, true);
        $basePricing = $this->buildPricing($product_id, null, $priceWithoutTax, $taxCalculator, $idTaxRulesGroup);
        $productItem['price'] = $basePricing['price'];

        $inventoryPolicy = $this->inventoryPolicy($product_id);

        // Use preloaded combinations data
        $productCombinations = isset($this->combinationsData[$product_id]) ? $this->combinationsData[$product_id] : [];
        $productItem['totalVariants'] = count($productCombinations);

        $variants = [];
        foreach ($productCombinations as $combination) {
            $combinationId = (int) $combination['id_product_attribute'];
            $variant = [];

            // Use preloaded combination images
            if (isset($this->combinationImagesData[$combinationId]) && !empty($this->combinationImagesData[$combinationId])) {
                $firstImage = $this->combinationImagesData[$combinationId][0];
                $variant['image'] = [
                    'url' => $linkObj->getImageLink($productData['link_rewrite'], $firstImage['id_image']),
                ];
            }

            $variant['metafields'] = [];

            // Build display name from attributes with group names
            $displayNameParts = [];
            if (isset($this->combinationAttributesData[$combinationId])) {
                foreach ($this->combinationAttributesData[$combinationId] as $attr) {
                    $displayNameParts[] = $attr['group_name'] . ' - ' . $attr['attribute_name'];
                }
            }

            if (!empty($displayNameParts)) {
                $variant['displayName'] = $productData['name'] . ' : ' . implode(', ', $displayNameParts);
            } else {
                $variant['displayName'] = $productData['name'];
            }
            $variant['title'] = $variant['displayName'];

            // Per-locale variant title translations
            $variantTranslations = $this->buildVariantTranslations($product_id, $combinationId);
            if (!empty($variantTranslations)) {
                $variant['translationsByLocale'] = $variantTranslations;
            }

            // Use preloaded stock data
            $stock = isset($this->combinationStockData[$combinationId]) ? $this->combinationStockData[$combinationId] : null;
            $variant['inventoryQuantity'] = $stock ? (int) $stock['quantity'] : 0;
            $variant['inventoryPolicy'] = $inventoryPolicy;

            $variantPriceWithoutTax = \Product::getPriceStatic($product_id, false, $combinationId, 6, null, false, true);
            $variantPricing = $this->buildPricing(
                $product_id,
                $combinationId,
                $variantPriceWithoutTax,
                $taxCalculator,
                $idTaxRulesGroup
            );
            $variant['price'] = $variantPricing['price'];
            if ($variantPricing['prices'] !== null) {
                $variant['prices'] = $variantPricing['prices'];
            }
            if (!empty($variantPricing['excludedMarkets'])) {
                $variant['excludedMarkets'] = $variantPricing['excludedMarkets'];
            }

            // Use preloaded attributes for selectedOptions
            $options = [];
            if (isset($this->combinationAttributesData[$combinationId])) {
                foreach ($this->combinationAttributesData[$combinationId] as $attr) {
                    $options[] = [
                        'name' => $attr['group_name'],
                        'value' => $attr['attribute_name'],
                    ];
                }
            }
            $variant['selectedOptions'] = $options;
            $variant['id'] = $combinationId;
            $variants[] = $variant;
        }

        // Simple products (no combinations) still need one variant to carry the
        // price and per-market prices — like Shopify, where every product has a
        // default variant. Without it the export sends an empty variants array,
        // so ingestion has no price and its priceRange collapses to +/-Infinity.
        if (empty($variants)) {
            $productStock = isset($this->productStockData[$product_id])
                ? $this->productStockData[$product_id]
                : null;
            $defaultVariant = [
                'id' => (int) $product_id,
                'title' => $productData['name'],
                'displayName' => $productData['name'],
                'price' => $basePricing['price'],
                'inventoryQuantity' => $productStock ? (int) $productStock['quantity'] : 0,
                'inventoryPolicy' => $inventoryPolicy,
                'selectedOptions' => [],
            ];
            if ($basePricing['prices'] !== null) {
                $defaultVariant['prices'] = $basePricing['prices'];
            }
            if (!empty($basePricing['excludedMarkets'])) {
                $defaultVariant['excludedMarkets'] = $basePricing['excludedMarkets'];
            }
            $variants[] = $defaultVariant;
        }

        $productItem['variants'] = $variants;

        // Use preloaded product images
        $images = [];
        $productImages = isset($this->productImagesData[$product_id]) ? $this->productImagesData[$product_id] : [];

        foreach ($productImages as $image) {
            $linkImage = $linkObj->getImageLink($productData['link_rewrite'], $image['id_image'], 'large_default');

            if ($image['cover'] != null && $image['cover'] == '1') {
                $productItem['featuredImage'] = ['url' => $linkImage];
            }
            $images[] = ['url' => $linkImage];
        }
        $productItem['images'] = $images;

        // Use preloaded product stock
        $stock = isset($this->productStockData[$product_id]) ? $this->productStockData[$product_id] : null;
        $productItem['totalInventory'] = $stock ? (int) $stock['quantity'] : 0;
        $productItem['status'] = $productData['active'] ? 'ACTIVE' : 'NOT ACTIVE';

        // Use preloaded categories - build categories array with title and description
        $categories = [];
        if (isset($this->productCategoriesData[$product_id])) {
            foreach ($this->productCategoriesData[$product_id] as $catRelation) {
                $categoryId = $catRelation['id_category'];
                if (isset($this->categoriesData[$categoryId])) {
                    $category = $this->categoriesData[$categoryId];

                    // Concatenate description + additional_description (PS 8+)
                    $description = isset($category['description']) ? $category['description'] : null;
                    if (isset($category['additional_description']) && !empty($category['additional_description'])) {
                        $description = $description
                            ? $description . "\n\n" . $category['additional_description']
                            : $category['additional_description'];
                    }

                    $categories[] = [
                        'id' => (int) $categoryId,
                        'title' => $category['name'],
                        'description' => $description,
                    ] + $category['links'];
                }
            }
        }
        $productItem['categories'] = $categories;
        $productItem['productType'] = $this->getProductType((int) $productData['id_category_default']);

        // Use preloaded tags
        $productItem['tags'] = [];
        if (isset($this->productTagsData[$product_id])) {
            foreach ($this->productTagsData[$product_id] as $tag) {
                $productItem['tags'][] = $tag['name'];
            }
        }

        // Use preloaded features
        $productItem['metafields'] = [];
        if (isset($this->productFeaturesData[$product_id])) {
            foreach ($this->productFeaturesData[$product_id] as $feature) {
                $productItem['metafields'][] = [
                    'name' => $feature['feature_name'],
                    'value' => $feature['feature_value'] !== null ? $feature['feature_value'] : '',
                ];
            }
        }

        if ($productItem['totalVariants'] > 0) {
            $productItem['hasOnlyDefaultVariant'] = 0;
        } else {
            $productItem['hasOnlyDefaultVariant'] = 1;
        }
        $productItem['id'] = (int) $product_id;

        // Add shops availability field in multistore mode
        if ($this->isMultistore) {
            $shops = [];
            if (isset($this->productShopsData[$product_id])) {
                foreach ($this->productShopsData[$product_id] as $shopRow) {
                    $shops[] = [
                        'id' => (int) $shopRow['id_shop'],
                        'name' => $shopRow['shop_name'],
                    ];
                }
            }
            $productItem['shops'] = $shops;

            // Countries owned by the shops that do not carry this product:
            // retrieval turns them into a must_not filter, so it never surfaces
            // for a shopper of a shop where it is not for sale.
            $excludedMarkets = $this->shopMarketMap->excludedMarkets($this->activeShopIdsFor($product_id));
            if (!empty($excludedMarkets)) {
                $productItem['excludedMarkets'] = $excludedMarkets;
            }
        }

        // Per-locale product titles and URLs
        $productTranslations = $this->buildProductTranslations($productData, $linkObj);
        if (!empty($productTranslations)) {
            $productItem['translationsByLocale'] = $productTranslations;
        }

        // Structured options (attribute groups + values) with per-locale translations
        $productItem['options'] = $this->buildProductOptions($product_id, $defaultLang);

        return $productItem;
    }

    /**
     * CONTINUE when the storefront takes orders at zero stock (backorder). Reads
     * the product-level `out_of_stock` row like StockAvailable::outOfStock, which
     * also answers 0 when the row is missing. `Product::isAvailableWhenOutOfStock`
     * resolves the "default" value (2) against PS_ORDER_OUT_OF_STOCK and returns
     * true when stock management is disabled.
     *
     * Dialog carries one policy per variant for every market, so a multistore
     * product is CONTINUE only when each shop selling it takes the order.
     *
     * @param int $productId
     *
     * @return string
     */
    private function inventoryPolicy($productId)
    {
        if (!$this->isMultistore) {
            $outOfStock = isset($this->productStockData[$productId]['out_of_stock'])
                ? (int) $this->productStockData[$productId]['out_of_stock']
                : 0;

            return \Product::isAvailableWhenOutOfStock($outOfStock) ? 'CONTINUE' : 'DENY';
        }

        $shopIds = $this->activeShopIdsFor($productId);
        if (empty($shopIds)) {
            return 'DENY';
        }

        foreach ($shopIds as $idShop) {
            $outOfStock = isset($this->outOfStockByShop[$idShop][$productId])
                ? $this->outOfStockByShop[$idShop][$productId]
                : 0;
            if (!$this->shopTakesOrdersOutOfStock($outOfStock, $idShop)) {
                return 'DENY';
            }
        }

        return 'CONTINUE';
    }

    /**
     * Product::isAvailableWhenOutOfStock with the given shop's configuration
     * instead of the ambient one.
     *
     * @param int $outOfStock
     * @param int $idShop
     *
     * @return bool
     */
    private function shopTakesOrdersOutOfStock($outOfStock, $idShop)
    {
        if (!ShopMarketMap::shopConfiguration('PS_STOCK_MANAGEMENT', $idShop)) {
            return true;
        }

        return $outOfStock === 2
            ? (bool) ShopMarketMap::shopConfiguration('PS_ORDER_OUT_OF_STOCK', $idShop)
            : (bool) $outOfStock;
    }

    /**
     * Whether the storefront shows tax-included (TTC) prices, so the export
     * mirrors what the shopper sees (DEC-2474). Based on the Visitor group's
     * price display method — the anonymous shopper who sees the widget — and the
     * global tax toggle.
     *
     * Both settings are shop-scoped, so the answer is cached per shop: one cached
     * value would apply the exporting shop's tax display to every other shop of a
     * multistore export, silently. Passing no shop reads the ambient context,
     * which is what a single-shop export does.
     *
     * @param int|null $idShop Read this shop's settings instead of the context's
     *
     * @return bool
     */
    private function shouldDisplayTaxIncluded($idShop = null)
    {
        $cacheKey = $idShop !== null ? (int) $idShop : 'context';

        if (!isset($this->displayTaxIncludedByShop[$cacheKey])) {
            $taxEnabled = $idShop !== null
                ? ShopMarketMap::shopConfiguration('PS_TAX', $idShop)
                : \Configuration::get('PS_TAX');
            $unidentifiedGroup = $idShop !== null
                ? ShopMarketMap::shopConfiguration('PS_UNIDENTIFIED_GROUP', $idShop)
                : \Configuration::get('PS_UNIDENTIFIED_GROUP');

            $this->displayTaxIncludedByShop[$cacheKey] = (bool) $taxEnabled
                && (int) \Group::getPriceDisplayMethod((int) $unidentifiedGroup) === PS_TAX_INC;
        }

        return $this->displayTaxIncludedByShop[$cacheKey];
    }

    /**
     * Formats a tax-excluded price for export: adds tax when the storefront
     * displays tax-included prices, otherwise keeps it tax-excluded. Rounded to
     * 2 decimals either way.
     *
     * @param float $priceWithoutTax Tax-excluded price
     * @param \TaxCalculator|null $taxCalculator Tax calculator for the product
     * @param int|null $idShop Apply this shop's tax display instead of the context's
     *
     * @return float
     */
    private function applyDisplayTax($priceWithoutTax, $taxCalculator, $idShop = null)
    {
        if ($taxCalculator !== null && $this->shouldDisplayTaxIncluded($idShop)) {
            return round($taxCalculator->addTaxes($priceWithoutTax), 2);
        }

        return round($priceWithoutTax, 2);
    }

    /** Active countries of the shop, loaded once (id_country + iso_code). */
    private function getActiveCountries()
    {
        if ($this->marketCountries === null) {
            $this->marketCountries = \Country::getCountries(
                (int) \Context::getContext()->language->id,
                true
            );
        }

        return $this->marketCountries;
    }

    /** Shop currency ISO used for the exported prices (falls back to EUR). */
    private function getMarketCurrency()
    {
        if ($this->marketCurrency === null) {
            $context = \Context::getContext();
            $this->marketCurrency = ($context->currency && $context->currency->iso_code)
                ? $context->currency->iso_code
                : 'EUR';
        }

        return $this->marketCurrency;
    }

    /**
     * Per-tax-group market pricing, computed once per export: a TaxCalculator per
     * active country + whether the group actually varies by country. When it does
     * not (a single rate everywhere), the export keeps the DEC-2474 single price;
     * markets are emitted only for genuine per-country variation (e.g. per-EU
     * VAT + 0% outside), so a flat-rate shop is never inflated with one price per
     * country.
     *
     * @param int $idTaxRulesGroup
     *
     * @return array
     */
    private function getMarketPricing($idTaxRulesGroup)
    {
        if (!isset($this->marketPricingByGroup[$idTaxRulesGroup])) {
            $countries = [];
            $distinctRates = [];
            foreach ($this->getActiveCountries() as $country) {
                $calculator = $this->buildTaxCalculator($country['id_country'], $idTaxRulesGroup);
                // A null calculator means the country is treated as untaxed, so a
                // single tax group never fatals the whole export.
                $rate = $calculator !== null ? (float) $calculator->getTotalRate() : 0.0;
                $countries[] = [
                    'iso' => $country['iso_code'],
                    'calculator' => $calculator,
                    'rate' => $rate,
                ];
                $distinctRates[(string) $rate] = true;
            }
            $this->marketPricingByGroup[$idTaxRulesGroup] = [
                'countries' => $countries,
                // Only a tax-included storefront actually *displays* a different
                // price per country; a tax-excluded shop shows HT to everyone, so
                // keep the DEC-2474 single price there (no per-country entries).
                'isVaried' => $this->shouldDisplayTaxIncluded() && count($distinctRates) > 1,
            ];
        }

        return $this->marketPricingByGroup[$idTaxRulesGroup];
    }

    /**
     * Price fields for the base product or a variant. In a market group `prices`
     * carries one tax-included entry per taxed country, tagged by its ISO (the
     * ingestion keys `prices` by country directly). Otherwise the DEC-2474
     * single price, with no per-market entries.
     *
     * The scalar `price` always carries the store's tax display, in both
     * branches. It is what every consumer falls back to when the shopper's
     * country has no entry in `prices` — a shopper outside the taxed countries,
     * or a storefront widget localising a product for such a country. Returning
     * the raw tax-excluded base here quoted a tax-excluded price to those
     * shoppers, visibly cheaper than the storefront.
     *
     * @param float $priceWithoutTax
     * @param \TaxCalculator|null $taxCalculator
     * @param int $idTaxRulesGroup
     *
     * @return array
     */
    private function buildMarketPricing($priceWithoutTax, $taxCalculator, $idTaxRulesGroup)
    {
        $pricing = $this->getMarketPricing($idTaxRulesGroup);
        if (!$pricing['isVaried']) {
            return [
                'price' => $this->applyDisplayTax($priceWithoutTax, $taxCalculator),
                'prices' => null,
            ];
        }

        $prices = [];
        foreach ($pricing['countries'] as $country) {
            if ($country['rate'] <= 0) {
                continue;
            }
            $prices[] = [
                'amount' => round($country['calculator']->addTaxes($priceWithoutTax), 2),
                'currencyCode' => $this->getMarketCurrency(),
                'market' => $country['iso'],
            ];
        }

        return [
            'price' => $this->applyDisplayTax($priceWithoutTax, $taxCalculator),
            'prices' => $prices,
        ];
    }

    /**
     * Per-country prices for a product or combination across every shop.
     *
     * Each shop prices the countries it owns, in its own currency and with its
     * own tax display. The single-shop `isVaried` shortcut deliberately does not
     * apply here: a shop whose tax barème is flat — or disabled outright, which
     * is the norm for a non-EU satellite — must still emit its entries, or its
     * shoppers silently fall back to another shop's currency.
     *
     * The scalar `price` stays the exporting shop's, so it remains a coherent
     * default for a shopper no shop claims.
     *
     * @param int $productId
     * @param int|null $combinationId
     * @param float $scalarPrice Price computed in the exporting shop context
     *
     * @return array
     */
    private function buildMultishopPricing($productId, $combinationId, $scalarPrice)
    {
        $availableShopIds = $this->activeShopIdsFor($productId);
        $snapshot = $this->snapshotShopContext();
        $context = \Context::getContext();
        $entries = [];
        $excludedMarkets = [];

        try {
            foreach ($this->shopMarketMap->getShops() as $idShop => $shop) {
                if (empty($shop['ownedCountries'])) {
                    continue;
                }

                // A product a shop does not carry is excluded from that shop's
                // markets anyway, so pricing it there buys a context switch and
                // a price computation for entries retrieval always filters out.
                // An empty list means the topology is unknown: price everything
                // rather than emit nothing.
                if (!empty($availableShopIds) && !in_array((int) $idShop, $availableShopIds, true)) {
                    continue;
                }

                $this->enterShopContext($idShop);

                // A loaded cart with a delivery address (a shopper with an
                // address in session, on the widget path) makes getPriceStatic()
                // price by that address, over the country set just above. Only
                // the shop the shopper is browsing must follow their address —
                // that is what its page shows them. Every other shop is priced
                // for its own default country, as it prices an anonymous visitor.
                $context->cart = (int) $idShop === $snapshot['shopId'] ? $snapshot['cart'] : $this->neutralCart();

                $priceWithoutTax = \Product::getPriceStatic($productId, false, $combinationId, 6, null, false, true);

                // No product_shop / product_attribute_shop row on this shop:
                // the record is not carried there, whatever the product-level
                // association says (a combination created from another shop's
                // back office). Pricing it would emit a 0 amount.
                if ($priceWithoutTax === null) {
                    foreach ($shop['ownedCountries'] as $iso) {
                        $excludedMarkets[] = $iso;
                    }
                    continue;
                }

                $idTaxRulesGroup = \Product::getIdTaxRulesGroupByIdProduct($productId);

                foreach ($shop['ownedCountries'] as $iso) {
                    $entries[] = [
                        'amount' => $this->applyDisplayTax(
                            $priceWithoutTax,
                            $this->countryTaxCalculator($idShop, $iso, $idTaxRulesGroup),
                            $idShop
                        ),
                        'currencyCode' => $shop['currency'],
                        'market' => $iso,
                    ];
                }
            }
        } finally {
            $this->restoreShopContext($snapshot);
        }

        // A record the exporting shop does not carry has no scalar of its own;
        // the first carrying shop's entry stands in, so consumers falling back
        // to the scalar never see a 0.
        if ($scalarPrice === null) {
            $scalarPrice = !empty($entries) ? $entries[0]['amount'] : 0.0;
        }

        return [
            'price' => $scalarPrice,
            'prices' => !empty($entries) ? $entries : null,
            'excludedMarkets' => $excludedMarkets,
        ];
    }

    /**
     * Price fields for a product or one of its combinations.
     *
     * Branches before computing anything: in multistore the per-country map is
     * rebuilt from the shops that carry the product, so the single-shop map
     * would be a TaxCalculator pass over every active country — per product
     * *and* per combination — thrown away immediately. Only the scalar is shared.
     *
     * @param int $productId
     * @param int|null $combinationId
     * @param float $priceWithoutTax
     * @param \TaxCalculator|null $taxCalculator
     * @param int $idTaxRulesGroup
     *
     * @return array
     */
    private function buildPricing($productId, $combinationId, $priceWithoutTax, $taxCalculator, $idTaxRulesGroup)
    {
        if (!$this->shopMarketMap->isMultishop()) {
            return $this->buildMarketPricing($priceWithoutTax, $taxCalculator, $idTaxRulesGroup);
        }

        // getPriceStatic() returns null for a record the exporting shop does
        // not carry; the multishop pass resolves the scalar from a shop that does.
        return $this->buildMultishopPricing(
            $productId,
            $combinationId,
            $priceWithoutTax === null ? null : $this->applyDisplayTax($priceWithoutTax, $taxCalculator)
        );
    }

    /**
     * Shops carrying this product, from the preloaded `product_shop` rows.
     *
     * Empty outside multistore, or when the product sits on no active shop —
     * which is also when it is excluded from every market, so the caller may
     * safely treat empty as "unknown" and price the whole topology.
     *
     * @param int $productId
     *
     * @return array
     */
    private function activeShopIdsFor($productId)
    {
        if (!isset($this->productShopsData[$productId])) {
            return [];
        }

        return array_map(function ($shopRow) {
            return (int) $shopRow['id_shop'];
        }, $this->productShopsData[$productId]);
    }

    /**
     * Put back the context the caller had.
     *
     * Called from a `finally`: a throw inside the pricing loop would otherwise
     * leave every later product of the export running under the last shop
     * visited, with its currency — wrong prices for the rest of the run, and no
     * error anywhere to show for it.
     *
     * @param array $snapshot From snapshotShopContext()
     *
     * @return void
     */
    private function restoreShopContext(array $snapshot)
    {
        $context = \Context::getContext();

        if ($snapshot['shopId'] !== null) {
            $this->enterShopContext($snapshot['shopId']);
        } else {
            \Shop::setContext(\Shop::CONTEXT_ALL);
            $context->shop = null;
        }

        // enterShopContext() forced the exporting shop's configured currency and
        // country; give the caller back whatever it had, so the next product's
        // ambient scalar price is computed exactly as before.
        $context->currency = $snapshot['currency'];
        $context->country = $snapshot['country'];
        $context->cart = $snapshot['cart'];
    }

    /**
     * An unsaved cart. getPriceStatic() only reads a delivery address from a
     * *loaded* cart, so this one makes it fall back to Context::country while
     * still satisfying its "a cart must be in context" guard.
     *
     * @return \Cart
     */
    private function neutralCart()
    {
        if ($this->neutralCart === null) {
            $this->neutralCart = new \Cart();
        }

        return $this->neutralCart;
    }

    /**
     * The shop-scoped context to put back once pricing under another shop is
     * done. Paired with restoreShopContext() on purpose: the fields drift apart
     * the moment one call site captures some of them, and the symptom — a whole
     * export priced under the wrong shop — surfaces no error at all.
     *
     * @return array
     */
    private function snapshotShopContext()
    {
        $context = \Context::getContext();

        return [
            'shopId' => $context->shop !== null ? (int) $context->shop->id : null,
            'currency' => $context->currency,
            'country' => $context->country,
            'cart' => $context->cart,
        ];
    }

    /**
     * Point the export at a shop.
     *
     * Two assignments, both load-bearing. `Shop::setContext()` alone does not
     * move `Context::shop`, and `Context::currency` follows neither — yet
     * `Product::getPriceStatic()` converts into the context currency. Without
     * the reassignment every shop would export amounts converted to the first
     * shop's currency while carrying its own currency code: wrong prices, no
     * error anywhere.
     *
     * Shop and Currency objects are cached: this runs once per shop per
     * variant, and both are ObjectModel reads.
     *
     * @param int $idShop
     *
     * @return void
     */
    private function enterShopContext($idShop)
    {
        $idShop = (int) $idShop;
        $context = \Context::getContext();

        if (!isset($this->shopContextCache[$idShop])) {
            $idCurrency = (int) ShopMarketMap::shopConfiguration('PS_CURRENCY_DEFAULT', $idShop);
            $idCountry = (int) ShopMarketMap::shopConfiguration('PS_COUNTRY_DEFAULT', $idShop);
            $this->shopContextCache[$idShop] = [
                'shop' => new \Shop($idShop),
                'currency' => $idCurrency > 0 ? new \Currency($idCurrency) : null,
                'country' => $idCountry > 0 ? new \Country($idCountry) : null,
            ];
        }

        if ($context->shop === null || (int) $context->shop->id !== $idShop) {
            \Shop::setContext(\Shop::CONTEXT_SHOP, $idShop);
            $context->shop = $this->shopContextCache[$idShop]['shop'];
        }

        // Assigned even when the shop already matches: a storefront session can
        // have a non-default currency selected, and getPriceStatic() converts
        // into the context currency. Skipping it would emit that converted
        // amount under the shop's configured currency code.
        if ($this->shopContextCache[$idShop]['currency'] !== null) {
            $context->currency = $this->shopContextCache[$idShop]['currency'];
        }

        // getPriceStatic() resolves its country from Address::initialize(),
        // which is built from — and cached by — Context::country. Left on the
        // requesting shop's country, a satellite's country-restricted specific
        // prices and catalog price rules would never match, and the requesting
        // country's would leak in. Each shop is priced for its default country,
        // what its own storefront shows an unidentified visitor.
        if ($this->shopContextCache[$idShop]['country'] !== null) {
            $context->country = $this->shopContextCache[$idShop]['country'];
        }
    }

    /**
     * Build the first TaxCalculator of the request under a shop that has taxes
     * enabled, when there is one.
     *
     * TaxRulesTaxManager::getTaxCalculator() reads PS_TAX once per request into
     * a function-level static, from whichever shop is ambient at that first
     * call. An export served by a tax-excluded shop would otherwise get empty
     * calculators for every shop, and price the tax-included ones tax-excluded.
     *
     * @return void
     */
    private function primeTaxManager()
    {
        if ($this->taxManagerPrimed || !$this->shopMarketMap->isMultishop()) {
            return;
        }
        $this->taxManagerPrimed = true;

        foreach ($this->shopMarketMap->getShops() as $idShop => $shop) {
            if (!(bool) ShopMarketMap::shopConfiguration('PS_TAX', $idShop)) {
                continue;
            }

            $snapshot = $this->snapshotShopContext();
            try {
                $this->enterShopContext($idShop);
                $context = \Context::getContext();
                $idCountry = \Validate::isLoadedObject($context->country)
                    ? (int) $context->country->id
                    : (int) \Configuration::get('PS_COUNTRY_DEFAULT');
                $this->buildTaxCalculator($idCountry, 0);
            } finally {
                $this->restoreShopContext($snapshot);
            }

            return;
        }
    }

    /**
     * Tax calculator for one country and tax-rules group, within one shop.
     *
     * Core tax rules are keyed by group and country rather than by shop, so the
     * shop looks redundant in the key — but `TaxManagerFactory::getManager()`
     * fires the `taxManager` hook, and a third-party manager is free to read the
     * ambient shop. Two shops sharing a group would then reuse whichever context
     * happened to build the calculator first. The key states what the entry
     * actually holds.
     *
     * Custom TaxManager implementations can return null; the caller then treats
     * the country as untaxed rather than failing the whole export.
     *
     * @param int $idShop
     * @param string $countryIso
     * @param int $idTaxRulesGroup
     *
     * @return \TaxCalculator|null
     */
    private function countryTaxCalculator($idShop, $countryIso, $idTaxRulesGroup)
    {
        $key = (int) $idShop . ':' . $countryIso . ':' . (int) $idTaxRulesGroup;

        if (!array_key_exists($key, $this->taxCalculatorByCountryAndGroup)) {
            $this->taxCalculatorByCountryAndGroup[$key] = $this->buildTaxCalculator(
                \Country::getByIso($countryIso),
                $idTaxRulesGroup
            );
        }

        return $this->taxCalculatorByCountryAndGroup[$key];
    }

    /**
     * Tax calculator for one country and tax-rules group.
     *
     * Builds the neutral anonymous-shopper address PrestaShop needs to resolve a
     * rate: only the country carries information, every other field is zeroed.
     *
     * Custom TaxManager implementations (some B2B/VAT modules) can return null;
     * this returns null in turn and callers treat the country as untaxed, so a
     * single tax group never fatals the whole export.
     *
     * @param int $idCountry
     * @param int $idTaxRulesGroup
     *
     * @return \TaxCalculator|null
     */
    private function buildTaxCalculator($idCountry, $idTaxRulesGroup)
    {
        $address = new \Address();
        $address->id_state = 0;
        $address->postcode = '';
        $address->id_manufacturer = 0;
        $address->id_customer = 0;
        $address->id = 0;
        $address->id_country = (int) $idCountry;

        $manager = \TaxManagerFactory::getManager($address, (int) $idTaxRulesGroup);

        return $manager !== null ? $manager->getTaxCalculator() : null;
    }

    /**
     * Per-storefront product URLs, keyed by every country the storefront owns.
     *
     * The exporting shop is skipped: its URL is already `product.url`, and it
     * owns the bulk of the countries — an entry each would repeat one URL some
     * thirty times on every product. Satellite shops own few countries, so what
     * remains is a handful of entries. Each URL is in its shop's default
     * language, the one its shoppers browse it in.
     *
     * @param array $productData Preloaded product row
     * @param \Link $linkObj
     * @param int $defaultLang Fallback for a shop whose default language is unknown
     * @param array $availableShopIds Shops carrying the product; empty when unknown
     *
     * @return array
     */
    private function buildUrlByMarket(array $productData, $linkObj, $defaultLang, array $availableShopIds)
    {
        $context = \Context::getContext();
        $exportingShopId = $context->shop !== null ? (int) $context->shop->id : null;
        $urlByMarket = [];

        foreach ($this->shopMarketMap->getShops() as $idShop => $shop) {
            if ((int) $idShop === $exportingShopId || empty($shop['ownedCountries'])) {
                continue;
            }
            // Its markets are excluded for this product anyway; a URL there
            // would only cost a Product load per satellite.
            if (!empty($availableShopIds) && !in_array((int) $idShop, $availableShopIds, true)) {
                continue;
            }

            $idLang = $this->shopDefaultLanguage((int) $idShop, $defaultLang);
            $url = $this->productLink($linkObj, $productData, $idLang, (int) $idShop);

            foreach ($shop['ownedCountries'] as $iso) {
                $urlByMarket[$iso] = $url;
            }
        }

        return $urlByMarket;
    }

    /**
     * Build structured product-level options[] from the per-language attribute
     * groups + values, mirroring the Shopify shape:
     * { id, name, values, translationsByLocale: { locale: [{key:'name'}, {key:'values.<i>'}] } }.
     *
     * @param int $product_id Product ID
     * @param int $defaultLang Default language ID for the untranslated name/values
     *
     * @return array
     */
    private function buildProductOptions($product_id, $defaultLang)
    {
        if (!isset($this->productOptionsByLanguage[$product_id])) {
            return [];
        }

        // Assemble groups preserving SQL position order, with per-language names.
        $groups = [];
        foreach ($this->productOptionsByLanguage[$product_id] as $row) {
            $groupId = (int) $row['id_attribute_group'];
            $attributeId = (int) $row['id_attribute'];
            $idLang = (int) $row['id_lang'];

            if (!isset($groups[$groupId])) {
                $groups[$groupId] = ['id' => $groupId, 'names' => [], 'values' => []];
            }
            $groups[$groupId]['names'][$idLang] = $row['group_name'];

            if (!isset($groups[$groupId]['values'][$attributeId])) {
                $groups[$groupId]['values'][$attributeId] = [];
            }
            $groups[$groupId]['values'][$attributeId][$idLang] = $row['attr_name'];
        }

        $options = [];
        foreach ($groups as $group) {
            $options[] = $this->buildOptionItem($group, $defaultLang);
        }

        return $options;
    }

    /**
     * Build one option item: default-language name + values, plus the per-locale
     * translations array ({key:'name'} + {key:'values.<index>'} aligned to values[]).
     *
     * @param array $group Assembled group: ['id', 'names' => [lang => name], 'values' => [attrId => [lang => name]]]
     * @param int $defaultLang Default language ID
     *
     * @return array
     */
    private function buildOptionItem($group, $defaultLang)
    {
        $valuesByLang = array_values($group['values']); // ordered by attribute position
        $defaultValues = [];
        foreach ($valuesByLang as $names) {
            $defaultValues[] = isset($names[$defaultLang]) ? $names[$defaultLang] : reset($names);
        }

        $translations = [];
        foreach ($this->activeLanguages as $idLang => $locale) {
            $entries = [];
            if (isset($group['names'][$idLang])) {
                $entries[] = ['key' => 'name', 'value' => $group['names'][$idLang]];
            }
            foreach ($valuesByLang as $index => $names) {
                if (isset($names[$idLang])) {
                    $entries[] = ['key' => 'values.' . $index, 'value' => $names[$idLang]];
                }
            }
            if (!empty($entries)) {
                $translations[$locale] = $entries;
            }
        }

        $option = [
            'id' => $group['id'],
            'name' => isset($group['names'][$defaultLang]) ? $group['names'][$defaultLang] : reset($group['names']),
            'values' => $defaultValues,
        ];
        if (!empty($translations)) {
            $option['translationsByLocale'] = $translations;
        }

        return $option;
    }

    /**
     * Load active languages once (id_lang => locale), reused across batches.
     *
     * @return void
     */
    private function loadActiveLanguages()
    {
        if (!empty($this->activeLanguages)) {
            return;
        }

        foreach ($this->languageRepository->findAll() as $lang) {
            if (!empty($lang['active'])) {
                $this->activeLanguages[(int) $lang['id_lang']] = $this->resolveLocaleKey($lang);
            }
        }
    }

    /**
     * Resolve a usable locale key for a language. PrestaShop's `locale` can be
     * empty for manually-added custom languages, so fall back to `language_code`
     * then `iso_code` (always set) to avoid emitting translations under an empty
     * key that never resolves at read time.
     *
     * @param array $lang Row from LanguageRepository::findAll()
     *
     * @return string
     */
    private function resolveLocaleKey($lang)
    {
        if (!empty($lang['locale'])) {
            return $lang['locale'];
        }
        if (!empty($lang['language_code'])) {
            return $lang['language_code'];
        }

        return $lang['iso_code'];
    }

    /**
     * Build per-locale product translations: the title, and the product page
     * in that language when the exporting shop serves it, so Dialog links a
     * shopper to the page in the language they browse.
     *
     * @param array $productData Preloaded product row
     * @param \Link $linkObj Link object for URL generation
     *
     * @return array { locale => [['key' => 'title', 'value' => name], ['key' => 'url', 'value' => url]] }
     */
    private function buildProductTranslations(array $productData, $linkObj)
    {
        $product_id = (int) $productData['id_product'];
        $translations = [];
        if (!isset($this->productLangFields[$product_id])) {
            return $translations;
        }

        $shop = \Context::getContext()->shop;
        $servedLanguageIds = $shop !== null ? $this->servedLanguageIds((int) $shop->id) : [];
        foreach ($this->productLangFields[$product_id] as $idLang => $fields) {
            $locale = isset($this->activeLanguages[$idLang]) ? $this->activeLanguages[$idLang] : null;
            $name = $fields['name'];
            if ($locale === null || $name === null || $name === '') {
                continue;
            }
            $translations[$locale] = [
                ['key' => 'title', 'value' => $name],
            ];
            if (in_array($idLang, $servedLanguageIds, true)) {
                $translations[$locale][] = ['key' => 'url', 'value' => $this->productLink($linkObj, $productData, $idLang)];
            }
        }

        return $translations;
    }

    /**
     * The product page in a language, built from the preloaded slugs. Link
     * loads the product for any argument it is not given (the EAN-13 too,
     * which the default route carries), so every known one is passed.
     *
     * @param \Link $linkObj
     * @param array $productData Preloaded product row
     * @param int $idLang
     * @param int|null $idShop Null for the context shop
     *
     * @return string
     */
    private function productLink($linkObj, array $productData, $idLang, $idShop = null)
    {
        $productId = (int) $productData['id_product'];
        $categoryId = (int) $productData['id_category_default'];
        $linkRewrite = isset($this->productLangFields[$productId][$idLang]['link_rewrite'])
            ? $this->productLangFields[$productId][$idLang]['link_rewrite']
            : $productData['link_rewrite'];
        $categoryLinkRewrite = isset($this->categoryLangFields[$categoryId][$idLang]['link_rewrite'])
            ? $this->categoryLangFields[$categoryId][$idLang]['link_rewrite']
            : null;

        return $linkObj->getProductLink(
            $productId,
            $linkRewrite,
            $categoryLinkRewrite,
            $productData['ean13'],
            (int) $idLang,
            $idShop
        );
    }

    /**
     * Ids of the languages a shop serves its storefront in.
     *
     * @param int $idShop
     *
     * @return int[]
     */
    private function servedLanguageIds($idShop)
    {
        if (!isset($this->servedLanguageIdsByShop[$idShop])) {
            $this->servedLanguageIdsByShop[$idShop] = array_map('intval', \Language::getLanguages(true, $idShop, true));
        }

        return $this->servedLanguageIdsByShop[$idShop];
    }

    /**
     * A shop's default language, or the fallback when it has none.
     *
     * @param int $idShop
     * @param int $fallback
     *
     * @return int
     */
    private function shopDefaultLanguage($idShop, $fallback)
    {
        if (!isset($this->defaultLanguageByShop[$idShop])) {
            $this->defaultLanguageByShop[$idShop] = (int) ShopMarketMap::shopConfiguration('PS_LANG_DEFAULT', $idShop);
        }

        return $this->defaultLanguageByShop[$idShop] > 0 ? $this->defaultLanguageByShop[$idShop] : (int) $fallback;
    }

    /**
     * Build per-locale variant title translations, mirroring the default
     * displayName from the per-language product name + combination attributes.
     *
     * @param int $product_id Product ID
     * @param int $combinationId Combination ID (id_product_attribute)
     *
     * @return array { locale => [['key' => 'title', 'value' => displayName]] }
     */
    private function buildVariantTranslations($product_id, $combinationId)
    {
        $translations = [];
        if (!isset($this->productLangFields[$product_id])) {
            return $translations;
        }

        foreach ($this->productLangFields[$product_id] as $idLang => $fields) {
            $locale = isset($this->activeLanguages[$idLang]) ? $this->activeLanguages[$idLang] : null;
            $name = $fields['name'];
            if ($locale === null || $name === null || $name === '') {
                continue;
            }
            $displayName = $this->buildVariantDisplayName($name, $combinationId, $idLang);
            $translations[$locale] = [
                ['key' => 'title', 'value' => $displayName],
            ];
        }

        return $translations;
    }

    /**
     * Compose a localized variant display name: "<product name> : <group - value, ...>".
     *
     * @param string $name Per-language product name
     * @param int $combinationId Combination ID (id_product_attribute)
     * @param int $idLang Language ID
     *
     * @return string
     */
    private function buildVariantDisplayName($name, $combinationId, $idLang)
    {
        $parts = [];
        if (isset($this->combinationAttributesByLanguage[$combinationId][$idLang])) {
            foreach ($this->combinationAttributesByLanguage[$combinationId][$idLang] as $attr) {
                $parts[] = $attr['group_name'] . ' - ' . $attr['attribute_name'];
            }
        }

        return !empty($parts) ? $name . ' : ' . implode(', ', $parts) : $name;
    }

    /**
     * Get all product IDs for a shop
     *
     * @param int $idShop Shop ID
     *
     * @return array Array of product IDs
     */
    public function getProductIds($idShop)
    {
        return $this->resolveProductIds($idShop);
    }

    /**
     * Resolve product IDs based on multistore mode
     * In multistore mode, returns all active products across all active shops.
     * In single-shop mode, returns products for the given shop only.
     *
     * @param int $idShop Shop ID (ignored in multistore mode)
     *
     * @return array Array of product IDs
     */
    private function resolveProductIds($idShop)
    {
        if ($this->isMultistore) {
            return $this->productRepository->getAllProductIds();
        }

        return $this->productRepository->getProductIdsByShop($idShop);
    }

    /**
     * Process products in a resumable way with time limit protection
     * Writes to JSON file in streaming mode (memory-efficient)
     *
     * @param int $idShop Shop ID
     * @param int $idLang Language ID
     * @param string $countryCode Country code for tax calculation
     * @param int $offset Number of products already exported (resume point)
     * @param int $batchSize Number of products per batch
     * @param int $timeLimit Max seconds to run (should be max_execution_time - safety margin)
     * @param string|null $tmpFilePath Existing JSON temp file to append to, or null to create new
     *
     * @return array{
     *     productsProcessed: int,
     *     isComplete: bool,
     *     tmpFilePath: string,
     *     totalProducts: int
     * }
     *
     * @throws \Exception If file operations fail
     */
    public function processResumableBatch($idShop, $idLang, $countryCode, $offset, $batchSize, $timeLimit, $tmpFilePath = null)
    {
        $startTime = time();
        Logger::log('[AskDialog] ProductExport::processResumableBatch: START offset=' . $offset . ', batchSize=' . $batchSize . ', timeLimit=' . $timeLimit . 's', 1);

        $productIds = $this->resolveProductIds($idShop);
        $totalProducts = count($productIds);

        if (empty($productIds)) {
            Logger::log('[AskDialog] ProductExport::processResumableBatch: No products found', 3);
            throw new \Exception('No products found for shop ID ' . $idShop);
        }

        // Check if already complete
        if ($offset >= $totalProducts) {
            Logger::log('[AskDialog] ProductExport::processResumableBatch: Already complete (offset >= total)', 1);

            return [
                'productsProcessed' => 0,
                'isComplete' => true,
                'tmpFilePath' => $tmpFilePath,
                'totalProducts' => $totalProducts,
            ];
        }

        // Create new file if needed, write opening bracket
        $isNewFile = ($tmpFilePath === null);
        if ($isNewFile) {
            $tmpFilePath = PathHelper::generateTmpFilePath('catalog', 'json');
            $bytesWritten = file_put_contents($tmpFilePath, "[\n", LOCK_EX);
            if ($bytesWritten === false) {
                Logger::log('[AskDialog] ProductExport::processResumableBatch: ERROR - Failed to create JSON file: ' . $tmpFilePath, 3);
                throw new \Exception('Failed to create JSON file: ' . $tmpFilePath);
            }
            Logger::log('[AskDialog] ProductExport::processResumableBatch: Created JSON file: ' . $tmpFilePath, 1);
        }

        // Get products to process (from offset)
        $remainingProductIds = array_slice($productIds, $offset);
        $batches = array_chunk($remainingProductIds, $batchSize);

        // attemptedCount tracks all IDs consumed (for offset), successCount tracks written products (for progress)
        $attemptedCount = 0;
        $successCount = 0;
        $isFirstProduct = ($offset === 0);
        $linkObj = new \Link();
        $timeUp = false;

        foreach ($batches as $batchProductIds) {
            // Check time limit before processing batch
            $elapsed = time() - $startTime;
            if ($elapsed >= $timeLimit) {
                Logger::log('[AskDialog] ProductExport::processResumableBatch: Time limit reached after ' . $elapsed . 's', 1);
                break;
            }

            // Load and process batch
            $this->bulkLoadData($batchProductIds, $idLang, $idShop);

            // Build JSON content for this batch
            $jsonContent = '';
            foreach ($batchProductIds as $productId) {
                // Honor the time budget mid-batch. A single (configurable) batch
                // can be large and take longer than the whole budget on a slow
                // shop, so checking only between batches would overrun
                // max_execution_time / the ~100s CDN timeout before any progress
                // is returned. Products not yet attempted resume on the next call.
                // Guard on $attemptedCount so at least one product is always
                // processed per call, keeping the offset advancing (no infinite loop).
                if ($attemptedCount > 0 && (time() - $startTime) >= $timeLimit) {
                    $timeUp = true;
                    break;
                }
                ++$attemptedCount;
                $productData = $this->getProductData($productId, $idLang, $linkObj, $countryCode);
                if (!empty($productData)) {
                    // Add comma before product (except for first product)
                    if (!$isFirstProduct) {
                        $jsonContent .= ",\n";
                    }
                    $isFirstProduct = false;

                    $jsonContent .= json_encode($productData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
                    ++$successCount;
                }
            }

            // Append to file (atomic write for this batch)
            if (!empty($jsonContent)) {
                $bytesWritten = file_put_contents($tmpFilePath, $jsonContent, FILE_APPEND | LOCK_EX);
                if ($bytesWritten === false) {
                    Logger::log('[AskDialog] ProductExport::processResumableBatch: ERROR - Failed to append to JSON file: ' . $tmpFilePath, 3);
                    throw new \Exception('Failed to append to JSON file: ' . $tmpFilePath);
                }
            }

            // Free memory
            $this->clearLoadedData();

            Logger::log('[AskDialog] ProductExport::processResumableBatch: Batch done, attempted=' . $attemptedCount . ', success=' . $successCount . ', elapsed=' . (time() - $startTime) . 's', 1);

            if ($timeUp) {
                Logger::log('[AskDialog] ProductExport::processResumableBatch: Time limit reached mid-batch after ' . (time() - $startTime) . 's', 1);
                break;
            }
        }

        // Offset advances by all attempted IDs (including skipped ones) to prevent infinite loops
        $newOffset = $offset + $attemptedCount;
        $isComplete = ($newOffset >= $totalProducts);

        // If complete, write closing bracket
        if ($isComplete) {
            $bytesWritten = file_put_contents($tmpFilePath, "\n]", FILE_APPEND | LOCK_EX);
            if ($bytesWritten === false) {
                Logger::log('[AskDialog] ProductExport::processResumableBatch: ERROR - Failed to write closing bracket', 3);
                throw new \Exception('Failed to write closing bracket to JSON file');
            }
            Logger::log('[AskDialog] ProductExport::processResumableBatch: Wrote closing bracket, file complete', 1);
        }

        Logger::log('[AskDialog] ProductExport::processResumableBatch: END attempted=' . $attemptedCount . ', written=' . $successCount . ', newOffset=' . $newOffset . '/' . $totalProducts . ', isComplete=' . ($isComplete ? 'true' : 'false'), 1);

        return [
            'productsProcessed' => $attemptedCount,
            'isComplete' => $isComplete,
            'tmpFilePath' => $tmpFilePath,
            'totalProducts' => $totalProducts,
        ];
    }
}
