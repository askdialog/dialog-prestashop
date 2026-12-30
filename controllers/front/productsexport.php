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
use Dialog\AskDialog\Service\Export\NativeProductReader;
use Dialog\AskDialog\Service\Export\PricingContexts;
use Dialog\AskDialog\Service\Export\ProductBulkExport;
use Dialog\AskDialog\Traits\ApiKeyAuthTrait;
use Dialog\AskDialog\Traits\JsonResponseTrait;

/**
 * Class AskDialogProductsexportModuleFrontController
 *
 * Starts a product bulk, or takes it further:
 * POST productsexport {"exportId", "pricingContexts": [{"shopId": 1, "country": "FR"}]}
 */
class AskDialogProductsexportModuleFrontController extends ModuleFrontController
{
    use ApiKeyAuthTrait;
    use JsonResponseTrait;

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
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->sendJsonResponse(['error' => 'Send a POST request'], 405);
        }

        $request = json_decode((string) file_get_contents('php://input'), true);
        $exportId = $request['exportId'] ?? null;
        if (!ProductBulkExport::isExportId($exportId)) {
            $this->sendJsonResponse(['error' => 'exportId must be a lower-case UUID'], 400);
        }
        try {
            $pricingContexts = PricingContexts::fromList($request['pricingContexts'] ?? null);
        } catch (InvalidArgumentException $e) {
            $this->sendJsonResponse(['error' => $e->getMessage()], 400);
        }

        try {
            list($status, $answer) = (new ProductBulkExport())->run(
                (int) $this->context->shop->id,
                NativeProductReader::shopScope(),
                $exportId,
                $pricingContexts
            );
        } catch (Throwable $e) {
            Logger::log('[AskDialog] Product bulk ' . $exportId . ': ' . $e->getMessage(), 3);
            $this->sendJsonResponse(['error' => 'The product export could not run'], 500);
        }

        $this->sendJsonResponse($answer, $status);
    }
}
