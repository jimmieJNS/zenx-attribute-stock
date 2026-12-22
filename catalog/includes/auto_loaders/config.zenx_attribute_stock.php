<?php
/**
 * zenX Attribute Stock storefront auto-loader.
 * Point 78 loads the observer before the cart class (point 80);
 * point 139 validates the chosen combination just before cart handling.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
$autoLoadConfig[78][] = [
    'autoType' => 'class',
    'loadFile' => 'observers/class.zenx_attribute_stock_observer.php',
];
$autoLoadConfig[78][] = [
    'autoType' => 'classInstantiate',
    'className' => 'zenxAttributeStockObserver',
    'objectName' => 'zenxAttributeStockObserver',
];
$autoLoadConfig[139][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_zenx_attribute_stock_valid.php',
];
