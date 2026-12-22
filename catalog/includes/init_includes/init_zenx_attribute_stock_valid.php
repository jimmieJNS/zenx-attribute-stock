<?php
/**
 * zenX Attribute Stock — reject add-to-cart of a combination that has
 * no variant stock row (dependent-attribute safety net for shoppers
 * with JavaScript off, or stale pages).
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
if (isset($GLOBALS['zenxAttributeStockObserver'])
    && $GLOBALS['zenxAttributeStockObserver']->enabled
    && isset($_GET['action']) && $_GET['action'] === 'add_product'
    && isset($_GET['products_id'])) {
    $zasObserver = $GLOBALS['zenxAttributeStockObserver'];
    $zasPid = (int)zen_get_prid($_GET['products_id']);
    if ($zasPid > 0 && $zasObserver->isVariantProduct($zasPid)) {
        $zasChosen = [];
        if (isset($_POST['id']) && is_array($_POST['id'])) {
            $zasChosen = $_POST['id'];
        } elseif (isset($_POST['attrib_swatch_qty']) && is_array($_POST['attrib_swatch_qty'])) {
            // Swatch quantity grid: keys carry the chosen value(s).
            foreach ($_POST['attrib_swatch_qty'] as $zasKey => $zasQty) {
                if ((int)$zasQty > 0 && preg_match('/(\d+)[^\d]+(\d+)/', (string)$zasKey, $zasM)) {
                    $zasChosen[(int)$zasM[1]] = (int)$zasM[2];
                }
            }
        }
        $zasPairs = $zasObserver->normalisePairs($zasPid, $zasChosen);
        if (!$zasPairs || $zasObserver->findVariant($zasPid, $zasPairs) === null) {
            global $messageStack;
            $messageStack->add_session('header',
                defined('ZENX_ATTRIBUTE_STOCK_TEXT_INVALID_COMBINATION')
                    ? ZENX_ATTRIBUTE_STOCK_TEXT_INVALID_COMBINATION
                    : 'Please choose a valid combination of options for this product.',
                'error');
            zen_redirect(zen_href_link(zen_get_info_page($zasPid), 'products_id=' . $zasPid));
        }
    }
}
