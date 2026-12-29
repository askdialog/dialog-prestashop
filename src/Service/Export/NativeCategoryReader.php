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
use Dialog\AskDialog\Repository\LanguageRepository;

/**
 * Reads categories as PrestaShop stores them: every category linked to a shop in scope,
 * inactive and root ones included. Dialog decides which become collections.
 */
class NativeCategoryReader
{
    /** @var CategoryRepository */
    private $categories;

    /** @var \Link */
    private $link;

    /** @var int[] */
    private $shopIds;

    /** @var array<int, bool> Whether PrestaShop resolves an address for the shop, by shop id */
    private $hasAddress = [];

    /**
     * @param int $idShop Shop of the request, the only one in scope without multistore
     */
    public function __construct(\Link $link, int $idShop)
    {
        $this->categories = new CategoryRepository();
        $this->link = $link;
        $this->shopIds = \Shop::isFeatureActive()
            ? array_map('intval', array_values(\Shop::getShops(false, null, true)))
            : [$idShop];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, nextCursor: int|null}
     */
    public function readPage(int $afterId, int $limit): array
    {
        // One more row than the page tells whether another page follows
        $rows = $this->categories->findNativePage($this->shopIds, $afterId, $limit + 1);
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        return [
            'items' => $this->toRecords($rows),
            'nextCursor' => $hasMore ? (int) end($rows)['id_category'] : null,
        ];
    }

    /**
     * @return array<string, mixed>|null null when no category of the scope has this id
     */
    public function readOne(int $idCategory): ?array
    {
        $rows = $this->categories->findNativePage($this->shopIds, $idCategory - 1, 1);
        if (empty($rows) || (int) $rows[0]['id_category'] !== $idCategory) {
            return null;
        }

        return $this->toRecords($rows)[0];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function toRecords(array $rows): array
    {
        $ids = array_column($rows, 'id_category');
        $shopIds = $this->categories->findShopIdsByIds($ids, $this->shopIds);
        $translations = $this->categories->findNativeTranslationsByIds($ids, $this->shopIds);

        $records = [];
        foreach ($rows as $row) {
            $id = (int) $row['id_category'];
            $records[] = [
                'id_category' => $id,
                'id_parent' => (int) $row['id_parent'],
                'active' => (bool) $row['active'],
                'shopIds' => $shopIds[$id] ?? [],
                'images' => $this->toImages($id),
                'translations' => array_map([$this, 'toTranslation'], $translations[$id] ?? []),
            ];
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toTranslation(array $row): array
    {
        $translation = [
            'id_shop' => (int) $row['id_shop'],
            'locale' => LanguageRepository::localeOf($row),
            'name' => $row['name'],
            'description' => $row['description'],
        ];
        // A second description, below the products: PrestaShop 8 and later
        if (isset($row['additional_description'])) {
            $translation['additional_description'] = $row['additional_description'];
        }
        // Without a slug, Link would load the category for one it does not have
        if ((string) $row['link_rewrite'] !== '' && $this->hasAddress((int) $row['id_shop'])) {
            $translation['url'] = $this->link->getCategoryLink(
                (int) $row['id_category'],
                $row['link_rewrite'],
                (int) $row['id_lang'],
                null,
                (int) $row['id_shop']
            );
        }

        return $translation;
    }

    /**
     * PrestaShop resolves no domain for an inactive shop or one without a main URL: Link
     * would then build an address without a host
     */
    private function hasAddress(int $idShop): bool
    {
        if (!isset($this->hasAddress[$idShop])) {
            $this->hasAddress[$idShop] = !empty((new \Shop($idShop))->domain);
        }

        return $this->hasAddress[$idShop];
    }

    /**
     * The original cover image. PrestaShop keeps one per category, for every shop, and
     * records it nowhere but on disk.
     *
     * @return array<int, array{url: string}>
     */
    private function toImages(int $idCategory): array
    {
        if (!file_exists(_PS_CAT_IMG_DIR_ . $idCategory . '.jpg')) {
            return [];
        }

        return [['url' => $this->link->getCatImageLink('', $idCategory)]];
    }
}
