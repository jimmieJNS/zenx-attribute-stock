<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
$define = [
    'ZENX_ATTRIBUTE_STOCK_TEXT_IN_STOCK' => 'In Stock',
    'ZENX_ATTRIBUTE_STOCK_TEXT_OUT_OF_STOCK' => 'Out of Stock',
    'ZENX_ATTRIBUTE_STOCK_TEXT_PLEASE_CHOOSE' => 'Please Choose',
    'ZENX_ATTRIBUTE_STOCK_TEXT_INVALID_COMBINATION' => 'Please choose a valid combination of options for this product.',
];
return $define;
