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
use Dialog\AskDialog\Service\Export\ProductBulkExport;
use Dialog\AskDialog\Traits\ApiKeyAuthTrait;
use Dialog\AskDialog\Traits\JsonResponseTrait;

/**
 * Class AskDialogProductsexportstatusModuleFrontController
 *
 * Where a product bulk of the shop stands: GET productsexportstatus?exportId=<id>
 */
class AskDialogProductsexportstatusModuleFrontController extends ModuleFrontController
{
    use ApiKeyAuthTrait;
    use JsonResponseTrait;

    public function __construct()
    {
        parent::__construct();
        // Before init(), which then skips the storefront header and its media hook
        $this->ajax = true;
        // PrestaShop would redirect a GET to the protocol of the shop's SSL settings; Dialog expects the answer here
        $this->ssl = Tools::usingSecureMode();
    }

    public function initContent()
    {
        parent::initContent();

        $this->requireApiKey('ASKDIALOG_API_KEY', 'Private');
    }

    public function displayAjax()
    {
        $exportId = Tools::getValue('exportId');
        if (!ProductBulkExport::isExportId($exportId)) {
            $this->sendJsonResponse(['error' => 'exportId must be a lower-case UUID'], 400);
        }

        try {
            $answer = (new ProductBulkExport())->status((int) $this->context->shop->id, $exportId);
        } catch (Throwable $e) {
            Logger::log('[AskDialog] Product bulk ' . $exportId . ': ' . $e->getMessage(), 3);
            $this->sendJsonResponse(['error' => 'The product export could not be read'], 500);
        }

        $this->sendJsonResponse($answer ?? ['error' => 'This shop has no such export'], $answer === null ? 404 : 200);
    }
}
