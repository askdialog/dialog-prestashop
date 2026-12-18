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
     * Get the active CMS pages of a shop for a specific language
     *
     * A page the merchant disabled is left out: Dialog keeps only the pages of the last export.
     *
     * @param int $idLang Language ID
     * @param int $idShop Shop ID
     *
     * @return array Array of CMS pages with id_cms, link_rewrite, meta_title and content
     */
    public function findByLanguage($idLang, $idShop)
    {
        $sql = 'SELECT
                    c.id_cms,
                    cl.link_rewrite,
                    cl.meta_title,
                    cl.content
                FROM ' . $this->getPrefix() . 'cms_lang cl
                INNER JOIN ' . $this->getPrefix() . 'cms c ON c.id_cms = cl.id_cms
                INNER JOIN ' . $this->getPrefix() . 'cms_shop cs ON cs.id_cms = c.id_cms
                    AND cs.id_shop = cl.id_shop
                WHERE cl.id_lang = ' . (int) $idLang . '
                    AND cl.id_shop = ' . (int) $idShop . '
                    AND c.active = 1';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $results;
    }
}
