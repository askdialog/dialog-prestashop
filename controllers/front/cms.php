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
if (!defined('_PS_VERSION_')) {
    exit;
}

use Dialog\AskDialog\Helper\Logger;
use Dialog\AskDialog\Service\Export\CmsPageReader;
use Dialog\AskDialog\Traits\ApiKeyAuthTrait;
use Dialog\AskDialog\Traits\JsonResponseTrait;

/**
 * Class AskDialogCmsModuleFrontController
 *
 * The store's native CMS pages, private key: `?afterId=<id>&limit=<1-500>` returns the records
 * after an id with `nextCursor`, null on the last page, and `?id=<id>` returns one record.
 */
class AskDialogCmsModuleFrontController extends ModuleFrontController
{
    use ApiKeyAuthTrait;
    use JsonResponseTrait;

    private const DEFAULT_LIMIT = 100;

    private const MAX_LIMIT = 500;

    public function __construct()
    {
        parent::__construct();
        // Before init(), which then skips the storefront header and its media hook
        $this->ajax = true;
    }

    public function initContent()
    {
        parent::initContent();

        $this->requireApiKey('ASKDIALOG_API_KEY', 'Private');
    }

    public function displayAjax()
    {
        if (Tools::getIsset('id')) {
            $this->respondWithOne();
        }

        $this->respondWithPage();
    }

    private function respondWithOne()
    {
        $id = (string) Tools::getValue('id');
        if (!ctype_digit($id)) {
            $this->sendJsonResponse(['error' => 'id must be a CMS page id'], 400);
        }

        $page = $this->read(function (CmsPageReader $reader) use ($id) {
            return $reader->readOne((int) $id);
        });
        if ($page === null) {
            $this->sendJsonResponse(['error' => 'CMS page not found'], 404);
        }

        $this->sendJsonResponse($page);
    }

    private function respondWithPage()
    {
        $afterId = (string) Tools::getValue('afterId', '0');
        $limit = (string) Tools::getValue('limit', (string) self::DEFAULT_LIMIT);
        if (!ctype_digit($afterId) || !ctype_digit($limit) || (int) $limit < 1 || (int) $limit > self::MAX_LIMIT) {
            $this->sendJsonResponse(['error' => 'afterId must be an id, limit 1 to ' . self::MAX_LIMIT], 400);
        }

        $this->sendJsonResponse($this->read(function (CmsPageReader $reader) use ($afterId, $limit) {
            return $reader->readAfter((int) $afterId, (int) $limit);
        }));
    }

    /**
     * A failed read answers 500: an empty page would tell Dialog the store has no more pages
     */
    private function read(callable $read)
    {
        try {
            return $read(new CmsPageReader($this->getShopIds()));
        } catch (Throwable $e) {
            Logger::log('[AskDialog] CMS pages read failed - ' . $e->getMessage(), 3);
            $this->sendJsonResponse(['error' => 'CMS pages could not be read'], 500);
        }
    }

    /**
     * Every shop of a multistore install, disabled ones included; otherwise the shop itself
     *
     * @return int[]
     */
    private function getShopIds(): array
    {
        if (!Shop::isFeatureActive()) {
            return [(int) $this->context->shop->id];
        }

        return array_map('intval', array_values(Shop::getShops(false, null, true)));
    }
}
