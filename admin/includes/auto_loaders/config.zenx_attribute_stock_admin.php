<?php
/**
 * zenX Attribute Stock admin auto-loader (order/product cleanup hooks).
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
$autoLoadConfig[200][] = [
    'autoType' => 'class',
    'loadFile' => 'observers/class.zenx_attribute_stock_admin_observer.php',
    'classPath' => DIR_WS_CLASSES,
];
$autoLoadConfig[200][] = [
    'autoType' => 'classInstantiate',
    'className' => 'zenxAttributeStockAdminObserver',
    'objectName' => 'zenxAttributeStockAdminObserver',
];
