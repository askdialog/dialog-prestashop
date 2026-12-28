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

use Dialog\AskDialog\Repository\CmsRepository;

/**
 * Reads the native CMS pages of a set of shops: a page of records after an id, or one record
 *
 * A record holds the page's status, its shops and its texts per shop and language. Disabled
 * pages are included with `active: false`. The historical pages file is CmsExportService's.
 */
class CmsPageReader
{
    /** @var int[] */
    private $idShops;

    /** @var CmsRepository */
    private $cmsRepository;

    /**
     * @param int[] $idShops shops whose pages and texts are read
     */
    public function __construct(array $idShops, ?CmsRepository $cmsRepository = null)
    {
        $this->idShops = $idShops;
        $this->cmsRepository = $cmsRepository ?? new CmsRepository();
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, nextCursor: int|null}
     */
    public function readAfter(int $afterId, int $limit): array
    {
        // One more than asked tells whether another page follows
        $ids = $this->cmsRepository->findIdsAfter($this->idShops, $afterId, $limit + 1);
        $hasMore = count($ids) > $limit;
        $ids = array_slice($ids, 0, $limit);

        return [
            'items' => $this->toRecords($ids),
            'nextCursor' => $hasMore ? end($ids) : null,
        ];
    }

    /**
     * @return array<string, mixed>|null null when no shop has this page
     */
    public function readOne(int $id): ?array
    {
        return $this->toRecords([$id])[0] ?? null;
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function toRecords(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $records = [];
        foreach ($this->cmsRepository->findShopLinks($ids, $this->idShops) as $row) {
            $id = (int) $row['id_cms'];
            if (!isset($records[$id])) {
                $records[$id] = [
                    'id_cms' => $id,
                    'active' => (bool) $row['active'],
                    'shopIds' => [],
                    'translations' => [],
                ];
            }
            $records[$id]['shopIds'][] = (int) $row['id_shop'];
        }

        if ($records === []) {
            return [];
        }

        $rows = $this->cmsRepository->findTranslations(array_keys($records), $this->idShops);
        $urls = $rows === [] ? [] : $this->buildUrls($rows);
        foreach ($rows as $index => $row) {
            $translation = [
                'id_shop' => (int) $row['id_shop'],
                'locale' => $row['locale'],
                'title' => $row['meta_title'],
                'slug' => $row['link_rewrite'],
                'content' => (string) $row['content'],
            ];
            if (isset($urls[$index])) {
                $translation['url'] = $urls[$index];
            }
            $records[(int) $row['id_cms']]['translations'][] = $translation;
        }

        return array_values($records);
    }

    /**
     * The storefront address of each text, built from inside its own shop
     *
     * \Link reads the SSL setting of the shop in context, whatever shop it is given. Friendly URLs
     * are worse: PrestaShop settles them once per request, so a shop that sets them otherwise gets
     * the `index.php` address, which opens the page (or redirects to it) under both settings.
     * A disabled shop has no address: PrestaShop resolves no domain for it.
     *
     * @param array<int, array<string, mixed>> $rows sorted by shop
     *
     * @return array<int, string> keyed as the rows
     */
    private function buildUrls(array $rows): array
    {
        $context = \Context::getContext();
        $initialShop = $context->shop;
        $requestFriendlyUrls = (bool) \Configuration::get('PS_REWRITING_SETTINGS');
        $link = null;
        $urls = [];

        try {
            foreach ($rows as $index => $row) {
                $idShop = (int) $row['id_shop'];
                if ($link === null || (int) $context->shop->id !== $idShop) {
                    \Shop::setContext(\Shop::CONTEXT_SHOP, $idShop);
                    $context->shop = new \Shop($idShop);
                    $link = new \Link();
                }
                if (empty($context->shop->domain)) {
                    continue;
                }
                $urls[$index] = (bool) \Configuration::get('PS_REWRITING_SETTINGS') === $requestFriendlyUrls
                    ? $link->getCMSLink($this->toCms($row), null, null, (int) $row['id_lang'], $idShop)
                    : $link->getBaseLink($idShop) . 'index.php?' . http_build_query([
                        'id_cms' => (int) $row['id_cms'],
                        'controller' => 'cms',
                        'id_lang' => (int) $row['id_lang'],
                    ]);
            }
        } finally {
            \Shop::setContext(\Shop::CONTEXT_SHOP, (int) $initialShop->id);
            $context->shop = $initialShop;
        }

        return $urls;
    }

    /**
     * The page as \Link reads it: given an id only, it would load the page from the database one
     * by one when the shop's URL format holds the title or the keywords
     *
     * @param array<string, mixed> $row
     */
    private function toCms(array $row): \CMS
    {
        $cms = new \CMS();
        $cms->id = (int) $row['id_cms'];
        $cms->link_rewrite = $row['link_rewrite'];
        $cms->meta_title = $row['meta_title'];
        if (isset($row['meta_keywords'])) {
            $cms->meta_keywords = $row['meta_keywords'];
        }

        return $cms;
    }
}
