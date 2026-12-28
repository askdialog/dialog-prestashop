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
use Dialog\AskDialog\Service\ShopConfiguration\ShopConfigurationReader;
use Dialog\AskDialog\Traits\ApiKeyAuthTrait;
use Dialog\AskDialog\Traits\JsonResponseTrait;

/**
 * Class AskDialogShopsModuleFrontController
 *
 * The native configuration of the install's shops, which Dialog resolves its markets from.
 */
class AskDialogShopsModuleFrontController extends ModuleFrontController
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
        try {
            $configuration = (new ShopConfigurationReader())->read((int) $this->context->shop->id);
        } catch (Throwable $e) {
            Logger::log('[AskDialog] Shops: read failed - ' . $e->getMessage(), 3);
            $this->sendJsonResponse(['error' => 'Shops could not be read'], 500);
        }

        $this->sendJsonResponse($configuration);
    }
}
