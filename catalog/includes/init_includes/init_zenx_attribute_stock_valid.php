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
    && (isset($_GET['products_id']) || isset($_POST['products_id']))) {
    $zasObserver = $GLOBALS['zenxAttributeStockObserver'];
    $zasPid = (int)zen_get_prid($_GET['products_id'] ?? $_POST['products_id']);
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
        // Required choice: a Please Choose / Please Select placeholder
        // (or no value at all) must never reach the cart.
        global $db;
        $zasMissing = '';
        $zasOpts = $db->Execute("SELECT DISTINCT po.products_options_id, po.products_options_name"
            . " FROM " . DB_PREFIX . "products_attributes pa"
            . " INNER JOIN " . DB_PREFIX . "products_options po ON po.products_options_id = pa.options_id"
            . " WHERE pa.products_id = $zasPid AND po.products_options_type IN (0,2)");
        while (!$zasOpts->EOF && $zasMissing === '') {
            $zasOid = (int)$zasOpts->fields['products_options_id'];
            $zasVid = isset($zasChosen[$zasOid]) ? (int)$zasChosen[$zasOid] : 0;
            if ($zasVid <= 0) {
                $zasMissing = (string)$zasOpts->fields['products_options_name'];
            } else {
                $zasVal = $db->Execute("SELECT products_options_values_name FROM " . DB_PREFIX . "products_options_values"
                    . " WHERE products_options_values_id = $zasVid LIMIT 1");
                if (!$zasVal->EOF && preg_match('/please (choose|select)/i', (string)$zasVal->fields['products_options_values_name'])) {
                    $zasMissing = (string)$zasOpts->fields['products_options_name'];
                }
            }
            $zasOpts->MoveNext();
        }
        if ($zasMissing !== '') {
            global $messageStack;
            $messageStack->add_session('header', 'Please choose ' . $zasMissing . ' before adding to cart.', 'error');
            zen_redirect(zen_href_link(zen_get_info_page($zasPid), 'products_id=' . $zasPid));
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
