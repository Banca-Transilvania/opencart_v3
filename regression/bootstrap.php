<?php
define('DIR_SYSTEM', __DIR__ . '/../upload/system/');
define('DB_PREFIX', 'ipay_regression_');
define('DB_DATABASE', 'ipay_regression');

require_once DIR_SYSTEM . 'library/bt_ipay.php';

class Model
{
    public $db;
}

class Log
{
    public static array $entries = [];

    public function write($entry)
    {
        self::$entries[] = $entry;
    }
}

require_once __DIR__ . '/../upload/catalog/model/extension/payment/bt_ipay.php';

class Controller
{
    public $load, $config, $url, $response, $request, $session, $language;
    public $bt_ipay, $model_extension_payment_bt_ipay;

    public function language($name) {}
    public function get($name) { return $name; }
    public function link($route) { return $route; }
    public function redirect($route) { throw new Redirect($route); }
}

class Redirect extends RuntimeException {}

require_once __DIR__ . '/../upload/catalog/controller/extension/payment/bt_ipay.php';
