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
use Dialog\AskDialog\Traits\ApiKeyAuthTrait;
use Dialog\AskDialog\Traits\JsonResponseTrait;

/**
 * Class AskDialogProductsModuleFrontController
 *
 * One product as a native record, the same as its line in the product bulk for the same pricing
 * contexts: GET products?id=42&pricingContexts=1:FR,2:FR
 */
class AskDialogProductsModuleFrontController extends ModuleFrontController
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
        $id = Tools::getValue('id');
        if (!is_string($id) || !ctype_digit($id) || (int) $id < 1) {
            $this->sendJsonResponse(['error' => 'id must be a product id'], 400);
        }

        $pricingContexts = Tools::getValue('pricingContexts', null);
        try {
            if ($pricingContexts !== null && !is_string($pricingContexts)) {
                throw new InvalidArgumentException('pricingContexts must be shop:country pairs, as 1:FR,2:FR');
            }
            $pricingContexts = $pricingContexts === null ? [] : PricingContexts::fromQuery($pricingContexts);
        } catch (InvalidArgumentException $e) {
            $this->sendJsonResponse(['error' => $e->getMessage()], 400);
        }

        try {
            $record = (new NativeProductReader())->read([(int) $id], NativeProductReader::shopScope(), $pricingContexts)->current();
        } catch (Throwable $e) {
            Logger::log('[AskDialog] Products: product ' . $id . ' read failed - ' . $e->getMessage(), 3);
            $this->sendJsonResponse(['error' => 'Product could not be read'], 500);
        }

        if ($record === null) {
            $this->sendJsonResponse(['error' => 'Product not found'], 404);
        }

        $this->sendJsonResponse($record);
    }
}
