<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
// Variant-stock tables are shared with other tools; names only, no schema change.
if (!defined('TABLE_PRODUCTS_OPTIONS_STOCK')) {
    define('TABLE_PRODUCTS_OPTIONS_STOCK', DB_PREFIX . 'products_options_stock');
}
if (!defined('TABLE_PRODUCTS_OPTIONS_STOCK_ATTRIBUTES')) {
    define('TABLE_PRODUCTS_OPTIONS_STOCK_ATTRIBUTES', DB_PREFIX . 'products_options_stock_attributes');
}
if (!defined('TABLE_PRODUCTS_OPTIONS_STOCK_NAMES')) {
    define('TABLE_PRODUCTS_OPTIONS_STOCK_NAMES', DB_PREFIX . 'products_options_stock_names');
}
