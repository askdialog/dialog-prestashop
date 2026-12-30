<?php
// Offline replay of module hooks. See prestashop-tracking.md for the pinned revisions and setup.
if (PHP_SAPI !== 'cli') {
    exit;
}
define('_PS_VERSION_', '8.1.0');

class Module
{
    public $context;

    public function display($file, $template) {}
}

class Cart
{
    public $id = 17;
}

class Customer
{
    public $firstname = 'Sample';
    public $lastname = 'Shopper';

    public function __construct(public int $id) {}
}

class Validate
{
    public static function isLoadedObject($object)
    {
        return !empty($object->id);
    }
}

class Context
{
    public static $current;

    public static function getContext()
    {
        return self::$current;
    }
}

class OfflineTransport
{
    public static function create($options)
    {
        return new self();
    }

    public function request($method, $path, $options)
    {
        return $this->postJson($path, $options['json']);
    }

    public function postJson($path, $payload)
    {
        foreach ($payload['batch'] ?? [$payload] as $event) {
            $props = $event['properties'];
            $item = isset($props['productId'])
                ? $props['productId'] . 'x' . $props['quantity']
                : $props['order_reference'] . '/' . count($props['items']) . ' items';
            echo implode(' ', [$path, $event['event'], $item, $event['distinct_id'], $props['$session_id'] ?? '-']), PHP_EOL;
        }

        return $this;
    }

    public function getStatusCode()
    {
        return 200;
    }
}

class OfflineLogger
{
    public static function log($message, $severity)
    {
        if ($severity >= 3) {
            throw new RuntimeException('Unexpected error in replay');
        }
    }
}

class_alias(OfflineTransport::class, 'Symfony\Component\HttpClient\HttpClient');
class_alias(OfflineTransport::class, 'Dialog\AskDialog\Service\Http\HttpTransport');
class_alias(OfflineLogger::class, 'Dialog\AskDialog\Helper\Logger');

require 'src/Helper/ContextHelper.php';
require 'src/Service/PostHogService.php';
require 'askdialog.php';

$module = (new ReflectionClass(AskDialog::class))->newInstanceWithoutConstructor();
$module->context = Context::$current = (object) [
    'cart' => new Cart(),
    'customer' => new Customer(0),
    'currency' => (object) ['iso_code' => 'EUR'],
    'smarty' => new class {
        public function assign($values) {}
    },
];

if (in_array('--cookie', $argv, true)) {
    $project = (new ReflectionClass(Dialog\AskDialog\Service\PostHogService::class))->getConstant('API_KEY');
    $_COOKIE['ph_' . $project . '_posthog'] = json_encode(['distinct_id' => 'visitor', '$sesid' => [0, 'session', 0]]);
}

$change = function ($id, $quantity, $operator) use ($module) {
    $module->hookActionCartUpdateQuantityBefore([
        'product' => (object) ['id' => $id],
        'quantity' => $quantity,
        'operator' => $operator,
    ]);
};

$change(11, 1, 'up');
$change(11, 1, 'up');
$change(22, 1, 'up');
$change(11, 1, 'down');

if (in_array('--rebuild', $argv, true)) {
    $change(11, 1, 'up');
    $change(22, 1, 'up');
}

if (in_array('--no-confirmation', $argv, true)) {
    return;
}

$order = new class {
    public $id_customer = 42;
    public $id_currency = 0;
    public $reference = 'QA-1';
    public $total_paid = 20;
    public $date_add = '2026-12-01 10:00:00';

    public function getProducts()
    {
        return array_map(fn ($id) => [
            'product_id' => $id,
            'product_name' => 'Item ' . $id,
            'product_quantity' => 1,
            'product_price_wt' => 10,
        ], [11, 22]);
    }
};

$module->hookDisplayOrderConfirmation(['order' => $order]);
$module->hookDisplayOrderConfirmation(['order' => $order]);
