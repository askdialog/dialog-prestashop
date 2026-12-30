<?php
// Unit tests cover the classes that need no PrestaShop: the guard every module file starts with only needs the constant
define('_PS_VERSION_', 'test');
define('_PS_ROOT_DIR_', sys_get_temp_dir() . '/askdialog-tests-' . getmypid());

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/prestashop-stubs.php';
