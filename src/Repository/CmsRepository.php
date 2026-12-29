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

namespace Dialog\AskDialog\Repository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Repository for CMS pages data
 * Handles retrieval of CMS page information
 */
class CmsRepository extends AbstractRepository
{
    /**
     * Get the active CMS pages for a specific language
     *
     * A page the merchant disabled is left out: Dialog keeps only the pages of the last export.
     *
     * @param int $idLang Language ID
     *
     * @return array Array of CMS pages with meta_title and content
     */
    public function findByLanguage($idLang)
    {
        $sql = 'SELECT
                    cl.meta_title,
                    cl.content
                FROM ' . $this->getPrefix() . 'cms_lang cl
                INNER JOIN ' . $this->getPrefix() . 'cms c ON c.id_cms = cl.id_cms
                WHERE cl.id_lang = ' . (int) $idLang . '
                    AND c.active = 1';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $results;
    }

    /**
     * Ids of the CMS pages, active or not, associated with one of the shops, in increasing order
     *
     * @param int[] $idShops
     *
     * @return int[]
     */
    public function findIdsAfter(array $idShops, int $afterId, int $limit): array
    {
        $rows = $this->selectRows('SELECT DISTINCT c.id_cms
                FROM ' . $this->getPrefix() . 'cms c
                INNER JOIN ' . $this->getPrefix() . 'cms_shop cs ON cs.id_cms = c.id_cms
                WHERE c.id_cms > ' . (int) $afterId . '
                    AND cs.id_shop IN (' . $this->escapeIds($idShops) . ')
                ORDER BY c.id_cms ASC
                LIMIT ' . (int) $limit);

        return array_map('intval', array_column($rows, 'id_cms'));
    }

    /**
     * The pages' status, one row per associated shop
     *
     * @param int[] $ids
     * @param int[] $idShops
     *
     * @return array<int, array<string, mixed>> id_cms, active, id_shop
     */
    public function findShopLinks(array $ids, array $idShops): array
    {
        return $this->selectRows('SELECT c.id_cms, c.active, cs.id_shop
                FROM ' . $this->getPrefix() . 'cms c
                INNER JOIN ' . $this->getPrefix() . 'cms_shop cs ON cs.id_cms = c.id_cms
                WHERE c.id_cms IN (' . $this->escapeIds($ids) . ')
                    AND cs.id_shop IN (' . $this->escapeIds($idShops) . ')
                ORDER BY c.id_cms ASC, cs.id_shop ASC');
    }

    /**
     * The pages' texts, in the active languages of each associated shop, shop by shop
     *
     * Reads every column: `meta_keywords` can be part of a page's URL but is gone in PrestaShop 9.
     * `locale` falls back as in the product export: it can be empty for a
     * language the merchant added.
     *
     * @param int[] $ids
     * @param int[] $idShops
     *
     * @return array<int, array<string, mixed>> cms_lang rows with the language's locale
     */
    public function findTranslations(array $ids, array $idShops): array
    {
        return $this->selectRows('SELECT cl.*,
                    COALESCE(NULLIF(l.locale, \'\'), NULLIF(l.language_code, \'\'), l.iso_code) AS locale
                FROM ' . $this->getPrefix() . 'cms_lang cl
                INNER JOIN ' . $this->getPrefix() . 'cms_shop cs ON cs.id_cms = cl.id_cms
                    AND cs.id_shop = cl.id_shop
                INNER JOIN ' . $this->getPrefix() . 'lang_shop ls ON ls.id_lang = cl.id_lang
                    AND ls.id_shop = cl.id_shop
                INNER JOIN ' . $this->getPrefix() . 'lang l ON l.id_lang = cl.id_lang
                    AND l.active = 1
                WHERE cl.id_cms IN (' . $this->escapeIds($ids) . ')
                    AND cl.id_shop IN (' . $this->escapeIds($idShops) . ')
                ORDER BY cl.id_shop ASC, cl.id_lang ASC, cl.id_cms ASC');
    }
}
