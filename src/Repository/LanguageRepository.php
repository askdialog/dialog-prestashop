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
 * Repository for language data
 * Handles retrieval of language information
 */
class LanguageRepository extends AbstractRepository
{
    /**
     * Get all active languages
     *
     * @return array Array of languages with id_lang, name, iso_code, active
     */
    public function findAll()
    {
        $sql = 'SELECT
                    l.id_lang,
                    l.name,
                    l.iso_code,
                    l.active,
                    l.language_code,
                    l.locale
                FROM ' . $this->getPrefix() . 'lang l
                ORDER BY l.id_lang ASC';

        $results = $this->executeS($sql);

        if (!$results) {
            return [];
        }

        return $results;
    }

    /**
     * Active languages at least one of the shops serves
     *
     * @param int[] $shopIds
     *
     * @return int[]
     */
    public function findIdsServedByShops(array $shopIds): array
    {
        $rows = $this->selectRows('SELECT DISTINCT l.id_lang
                FROM ' . $this->getPrefix() . 'lang l
                INNER JOIN ' . $this->getPrefix() . 'lang_shop ls
                    ON ls.id_lang = l.id_lang
                    AND ls.id_shop IN (' . $this->escapeIds($shopIds) . ')
                WHERE l.active = 1
                ORDER BY l.id_lang');

        return array_map('intval', array_column($rows, 'id_lang'));
    }

    /**
     * A usable locale for a language. PrestaShop's `locale` can be empty for manually-added
     * custom languages, so fall back to `language_code` then `iso_code` (always set) to avoid
     * emitting translations under an empty key that never resolves at read time.
     *
     * @param array $lang Row with locale, language_code and iso_code
     *
     * @return string
     */
    public static function localeOf(array $lang)
    {
        if (!empty($lang['locale'])) {
            return $lang['locale'];
        }
        if (!empty($lang['language_code'])) {
            return $lang['language_code'];
        }

        return $lang['iso_code'];
    }
}
