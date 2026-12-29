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
 * Starts the product bulk of an attempt, or takes it further:
 * POST productsexport {"runId", "attemptId", "pricingContexts": [{"shopId": 1, "country": "FR"}]}
 */
class AskDialogProductsexportModuleFrontController extends ModuleFrontController
{
    use ApiKeyAuthTrait;
    use JsonResponseTrait;

    private const UUID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD';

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
        $runId = $request['runId'] ?? null;
        $attemptId = $request['attemptId'] ?? null;
        if (!$this->isUuid($runId) || !$this->isUuid($attemptId)) {
            $this->sendJsonResponse(['error' => 'runId and attemptId must be UUIDs'], 400);
        }
        try {
            $pricingContexts = PricingContexts::fromList($request['pricingContexts'] ?? null);
        } catch (InvalidArgumentException $e) {
            $this->sendJsonResponse(['error' => $e->getMessage()], 400);
        }

        try {
            $operation = (new ProductBulkExport())->run(
                (int) $this->context->shop->id,
                NativeProductReader::shopScope(),
                $runId,
                $attemptId,
                $pricingContexts
            );
        } catch (Throwable $e) {
            Logger::log('[AskDialog] Product bulk: run ' . $runId . ' failed - ' . $e->getMessage(), 3);
            $this->sendJsonResponse(['error' => 'The product export could not run'], 500);
        }

        $this->sendJsonResponse($operation);
    }

    /** @param mixed $value */
    private function isUuid($value): bool
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1;
    }
}
