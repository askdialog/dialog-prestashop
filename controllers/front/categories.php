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
use Dialog\AskDialog\Service\Export\NativeCategoryReader;
use Dialog\AskDialog\Traits\ApiKeyAuthTrait;
use Dialog\AskDialog\Traits\JsonResponseTrait;

/**
 * Native category records, private key protected
 *
 * `?afterId=<id>&limit=<1-500>` returns a page in increasing id order; `?id=<id>` returns
 * one record, identical to its item in a page.
 */
class AskDialogCategoriesModuleFrontController extends ModuleFrontController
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
        $id = Tools::getValue('id');
        if ($id !== false) {
            $this->sendCategory($id);
        }

        $this->sendPage(Tools::getValue('afterId', '0'), Tools::getValue('limit', (string) self::DEFAULT_LIMIT));
    }

    /**
     * @param mixed $id
     */
    private function sendCategory($id)
    {
        if (!$this->isId($id) || (int) $id < 1) {
            $this->sendJsonResponse(['error' => 'id must be a category id'], 400);
        }

        $category = $this->read(function (NativeCategoryReader $reader) use ($id) {
            return $reader->readOne((int) $id);
        });
        if ($category === null) {
            $this->sendJsonResponse(['error' => 'Category not found'], 404);
        }

        $this->sendJsonResponse($category);
    }

    /**
     * @param mixed $afterId
     * @param mixed $limit
     */
    private function sendPage($afterId, $limit)
    {
        if (!$this->isId($afterId) || !$this->isId($limit) || (int) $limit < 1 || (int) $limit > self::MAX_LIMIT) {
            $this->sendJsonResponse(['error' => 'afterId must be an id, limit 1 to ' . self::MAX_LIMIT], 400);
        }

        $this->sendJsonResponse($this->read(function (NativeCategoryReader $reader) use ($afterId, $limit) {
            return $reader->readPage((int) $afterId, (int) $limit);
        }));
    }

    /**
     * @param mixed $value a query parameter, an array when sent as `name[]`
     */
    private function isId($value): bool
    {
        return is_string($value) && ctype_digit($value);
    }

    private function read(callable $read): ?array
    {
        try {
            return $read(new NativeCategoryReader($this->context->link, (int) $this->context->shop->id));
        } catch (Throwable $e) {
            Logger::log('[AskDialog] Categories read failed - ' . $e->getMessage(), 3);
            $this->sendJsonResponse(['error' => 'Categories could not be read'], 500);
        }
    }
}
