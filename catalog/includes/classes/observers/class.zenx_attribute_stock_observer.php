<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Attribute Stock — storefront observer (v1.2.1).
 *
 * Original zenX clean-room code. Takes over the storefront behaviour a
 * variant-stock store needs once the legacy POSM plugin is removed:
 * variant quantity decrement on order creation (exactly once, parent
 * quantity resynced to the variant sum), variant-aware stock lookups,
 * keyword search by variant model, dependent attribute choices on the
 * product page, invalid-combination rejection on add-to-cart, and
 * optional stock messages / variant model display.
 *
 * On the product page, choosing attributes swaps the main picture to
 * the variant picture (per-variant pos_image) or the chosen attribute
 * picture, restoring the original when the choice has none. Dynamic
 * price / model / quantity updating is NOT part of this plugin — that
 * is the standalone zenX Dynamic Price Updater.
 *
 * Safety: while legacy POSM is still enabled the stock hooks stand
 * down, so the two can never double-decrement; the picture swap runs
 * independently. zenX POS sales
 * insert orders directly (no core order-creation notifiers fire), so
 * they are never seen here and keep decrementing variants themselves.
 */
class zenxAttributeStockObserver extends base
{
    public bool $enabled = false;
    /** @var array<int,array> per-order-line variant info captured at INIT */
    private array $lines = [];
    private bool $legacyPosm = false;

    public function __construct()
    {
        if (!$this->settingBool('ZENX_ATTRIBUTE_STOCK_ENABLED', true)
            || !$this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_HOOKS_ENABLED', true)) {
            return;
        }
        $this->enabled = true;
        $this->legacyPosm = $this->legacyPosmActive();
        // Product-page script (dependent choices when zenX drives stock,
        // picture swap on attribute select in any case).
        $this->attach($this, ['NOTIFY_HTML_HEAD_END']);
        if ($this->legacyPosm) {
            // Legacy POSM still drives stock: never double-decrement.
            return;
        }
        $this->attach($this, [
            'NOTIFY_ORDER_PROCESSING_STOCK_DECREMENT_INIT',
            'NOTIFY_ORDER_PROCESSING_STOCK_DECREMENT_BEGIN',
            'NOTIFY_ORDER_PROCESSING_STOCK_DECREMENT_END',
            'NOTIFY_ORDER_DURING_CREATE_ADDED_PRODUCT_LINE_ITEM',
            'NOTIFY_ORDER_CART_FINISHED',
            'ZEN_GET_PRODUCTS_STOCK',
            'NOTIFY_SEARCH_FROM_STRING',
            'NOTIFY_AJAX_BOOTSTRAP_SEARCH_CLAUSES',
            'NOTIFY_BUILD_KEYWORD_SEARCH',
            'NOTIFY_HEADER_END_ACCOUNT_HISTORY_INFO',
            'NOTIFY_HEADER_END_CHECKOUT_CONFIRMATION',
            'NOTIFY_HEADER_END_CHECKOUT_ONE',
            'NOTIFY_HEADER_END_CHECKOUT_ONE_CONFIRMATION',
            'NOTIFY_HEADER_END_CHECKOUT_SUCCESS',
            'NOTIFY_HEADER_END_SHOPPING_CART',
        ]);
    }

    // ---------- settings / shared helpers ----------

    private function p(): string
    {
        return defined('DB_PREFIX') ? DB_PREFIX : '';
    }

    private function setting(string $key, string $default = ''): string
    {
        if (defined($key)) {
            return (string)constant($key);
        }
        if (function_exists('zen_config')) {
            $v = zen_config($key);
            return $v === null ? $default : (string)$v;
        }
        return $default;
    }

    private function settingBool(string $key, bool $default): bool
    {
        return in_array(strtolower($this->setting($key, $default ? 'true' : 'false')),
            ['true', '1', 'yes', 'on'], true);
    }

    /** Legacy POSM still driving the storefront? Then zenX must not. */
    private function legacyPosmActive(): bool
    {
        global $db;
        if (!isset($db) || !is_object($db)) {
            return false;
        }
        $r = $db->Execute("SELECT status FROM " . $this->p() . "plugin_control"
            . " WHERE unique_key = 'POSM' LIMIT 1");
        if ($r->EOF || (int)$r->fields['status'] !== 1) {
            return false;
        }
        // POSM present but switched off in its own settings = not active.
        $c = $db->Execute("SELECT configuration_value FROM " . $this->p() . "configuration"
            . " WHERE configuration_key = 'POSM_ENABLE' LIMIT 1");
        return $c->EOF || strtolower((string)$c->fields['configuration_value']) === 'true';
    }


    private function hasColumn(string $table, string $column): bool
    {
        global $db;
        static $cache = [];
        $key = $table . '.' . $column;
        if (!isset($cache[$key])) {
            $r = $db->Execute("SHOW COLUMNS FROM " . $this->p() . $table
                . " LIKE '" . zen_db_input($column) . "'");
            $cache[$key] = !$r->EOF;
        }
        return $cache[$key];
    }

    /** Option types whose values form variant combinations (default dropdown+radio). */
    private function managedTypes(): array
    {
        $raw = $this->setting('ZENX_ATTRIBUTE_STOCK_CATALOG_MANAGED_TYPES', '0,2');
        $types = array_filter(array_map('intval', explode(',', $raw)), static fn($t) => $t >= 0);
        return $types ?: [0, 2];
    }

    private function optionalOptionIds(): array
    {
        $raw = $this->setting('ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_NAMES', '');
        return $raw === '' ? [] : array_map('intval', explode(',', $raw));
    }

    private function optionalTypes(): array
    {
        $raw = $this->setting('ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_TYPES', '');
        return $raw === '' ? [] : array_map('intval', explode(',', $raw));
    }

    public function isVariantProduct(int $productsId): bool
    {
        global $db;
        $r = $db->Execute("SELECT pos_id FROM " . $this->p() . "products_options_stock"
            . " WHERE products_id = $productsId LIMIT 1");
        return !$r->EOF;
    }

    /**
     * Normalise chosen attributes to [option_id => value_id] pairs that
     * form a variant combination: managed option types only, optional
     * options excluded, checkbox keys (oid_chkvid) unfolded, empty
     * text/file values skipped.
     */
    public function normalisePairs(int $productsId, array $attributes): array
    {
        global $db;
        $pairs = [];
        foreach ($attributes as $key => $value) {
            // Order-class format: list of ['option_id'=>x,'value_id'=>y,...]
            if (is_array($value) && isset($value['option_id'])) {
                $oid = (int)$value['option_id'];
                $vid = (int)($value['value_id'] ?? 0);
            } else {
                $k = (string)$key;
                if (str_contains($k, '_chk')) {
                    [$oid, $vid] = array_map('intval', explode('_chk', $k, 2));
                } else {
                    $oid = (int)preg_replace('/^(txt_|file_)/', '', $k);
                    $vid = is_array($value) ? (int)reset($value) : (int)$value;
                    if ($vid === 0 && is_string($value) && $value !== '') {
                        continue; // free-text value: not a stock combination
                    }
                }
            }
            if ($oid > 0 && $vid > 0) {
                $pairs[$oid] = $vid;
            }
        }
        if (!$pairs) {
            return [];
        }
        $optional = $this->optionalOptionIds();
        $types = $this->managedTypes();
        $optTypes = $this->optionalTypes();
        $keep = [];
        foreach ($pairs as $oid => $vid) {
            if (in_array($oid, $optional, true)) {
                continue;
            }
            $r = $db->Execute("SELECT products_options_type FROM " . $this->p() . "products_options"
                . " WHERE products_options_id = $oid LIMIT 1");
            if ($r->EOF) {
                continue;
            }
            $type = (int)$r->fields['products_options_type'];
            if (!in_array($type, $types, true) || in_array($type, $optTypes, true)) {
                continue;
            }
            $keep[$oid] = $vid;
        }
        ksort($keep);
        return $keep;
    }

    public static function hashFor(int $productsId, array $pairs): string
    {
        ksort($pairs);
        $s = (string)$productsId;
        foreach ($pairs as $oid => $vid) {
            $s .= (int)$oid . (int)$vid;
        }
        return md5($s);
    }

    /** Variant row for an exact combination, or null. */
    public function findVariant(int $productsId, array $pairs): ?array
    {
        global $db;
        if (!$pairs) {
            return null;
        }
        $r = $db->Execute("SELECT pos_id, products_quantity, pos_model, pos_name_id, pos_date"
            . " FROM " . $this->p() . "products_options_stock"
            . " WHERE products_id = $productsId AND pos_hash = '"
            . self::hashFor($productsId, $pairs) . "' LIMIT 1");
        if (!$r->EOF) {
            return $r->fields;
        }
        // Fallback: exact match through the attributes table (covers rows
        // whose stored hash was built under different optional settings).
        $conds = [];
        foreach ($pairs as $oid => $vid) {
            $conds[] = "(options_id = " . (int)$oid . " AND options_values_id = " . (int)$vid . ")";
        }
        $r = $db->Execute("SELECT pos.pos_id, pos.products_quantity, pos.pos_model, pos.pos_name_id, pos.pos_date,"
            . " COUNT(posa.pos_attribute_id) AS hits"
            . " FROM " . $this->p() . "products_options_stock pos"
            . " INNER JOIN " . $this->p() . "products_options_stock_attributes posa"
            . " ON posa.pos_id = pos.pos_id"
            . " WHERE pos.products_id = $productsId AND (" . implode(' OR ', $conds) . ")"
            . " GROUP BY pos.pos_id HAVING hits = " . count($pairs) . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    public function variantSum(int $productsId): float
    {
        global $db;
        $r = $db->Execute("SELECT COALESCE(SUM(products_quantity),0) AS qty"
            . " FROM " . $this->p() . "products_options_stock WHERE products_id = $productsId");
        return $r->EOF ? 0.0 : (float)$r->fields['qty'];
    }

    private function stockMessage(array $variant): string
    {
        $qty = (float)$variant['products_quantity'];
        if ($qty > 0) {
            $msg = defined('ZENX_ATTRIBUTE_STOCK_TEXT_IN_STOCK')
                ? ZENX_ATTRIBUTE_STOCK_TEXT_IN_STOCK : 'In Stock';
            if ($this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_QTY', false)) {
                $msg .= ': ' . rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
            }
            return $msg;
        }
        global $db;
        $lang = isset($_SESSION['languages_id']) ? (int)$_SESSION['languages_id'] : 1;
        $r = $db->Execute("SELECT pos_name FROM " . $this->p() . "products_options_stock_names"
            . " WHERE pos_name_id = " . (int)($variant['pos_name_id'] ?? 1)
            . " AND language_id = $lang LIMIT 1");
        if (!$r->EOF && trim((string)$r->fields['pos_name']) !== '') {
            return $this->labelText((string)$r->fields['pos_name'],
                (string)($variant['pos_date'] ?? ''));
        }
        return defined('ZENX_ATTRIBUTE_STOCK_TEXT_OUT_OF_STOCK')
            ? ZENX_ATTRIBUTE_STOCK_TEXT_OUT_OF_STOCK : 'Out of Stock';
    }

    /** Label display text with [date] replaced (or removed if no date). */
    private function labelText(string $display, string $bisDate): string
    {
        $text = trim($display);
        if (str_contains($text, '[date]')) {
            $when = '';
            if ($bisDate !== '' && $bisDate !== '0001-01-01' && $bisDate !== '0000-00-00'
                && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $bisDate, $m)
                && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                $when = date('M j, Y', strtotime($bisDate));
            }
            $text = trim(preg_replace('/\s+/', ' ', str_replace('[date]', $when, $text)));
            $text = rtrim($text, " \t-:·");
        }
        return $text;
    }

    /** Defined label colour for an out-of-stock variant, or ''. */
    private function labelColor(array $variant): string
    {
        if ((float)($variant['products_quantity'] ?? 0) > 0) return '';
        global $db;
        static $hasTable = null;
        if ($hasTable === null) {
            $r = $db->Execute("SHOW TABLES LIKE '" . $this->p() . "zenx_attribute_stock_labels'");
            $hasTable = !$r->EOF;
        }
        if (!$hasTable) return '';
        $r = $db->Execute("SELECT label_color FROM " . $this->p() . "zenx_attribute_stock_labels"
            . " WHERE pos_name_id = " . (int)($variant['pos_name_id'] ?? 1) . " LIMIT 1");
        $color = $r->EOF ? '' : trim((string)$r->fields['label_color']);
        return preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtolower($color) : '';
    }

    private function messagesForStore(): bool
    {
        $mode = $this->setting('ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES', 'Neither');
        return $mode === 'Both' || $mode === 'Store Only'
            || $this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_IN_STOCK_MESSAGE', false);
    }

    // ---------- order stock decrement ----------

    protected function notify_order_processing_stock_decrement_init(&$order, string $e, $params = null, $product = null, $index = null): void
    {
        $i = is_array($params) && isset($params['i']) ? (int)$params['i'] : (int)$index;
        $line = $order->products[$i] ?? null;
        if (!is_array($line)) {
            return;
        }
        $pid = (int)zen_get_prid($line['id']);
        $pairs = $this->normalisePairs($pid, $line['attributes'] ?? []);
        $variant = $pairs ? $this->findVariant($pid, $pairs) : null;
        $this->lines[$i] = [
            'products_id' => $pid,
            'qty' => (float)($line['qty'] ?? 0),
            'pairs' => $pairs,
            'variant' => $variant,
        ];
    }

    protected function notify_order_processing_stock_decrement_begin(&$order, string $e, $index = null, $stockValues = null): void
    {
        $i = (int)$index;
        $info = $this->lines[$i] ?? null;
        if (!$info || !$info['variant']
            || !$this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_DECREMENT', true)) {
            return;
        }
        // Virtual / downloadable lines keep core handling.
        global $db;
        $r = $db->Execute("SELECT products_virtual FROM " . $this->p() . "products"
            . " WHERE products_id = " . $info['products_id'] . " LIMIT 1");
        if (!$r->EOF && (int)$r->fields['products_virtual'] === 1) {
            $this->lines[$i]['variant'] = null;
            return;
        }
        if (is_object($stockValues) && !$stockValues->EOF
            && !empty($stockValues->fields['products_attributes_filename'])
            && defined('DOWNLOAD_ENABLED') && DOWNLOAD_ENABLED === 'true') {
            $this->lines[$i]['variant'] = null;
            return;
        }
        // Core would decrement the parent only; we decrement the variant
        // and resync the parent to the variant sum at END instead.
        $order->doStockDecrement = false;
        $this->lines[$i]['handled'] = true;
    }

    protected function notify_order_processing_stock_decrement_end(&$order, string $e, $index = null): void
    {
        $i = (int)$index;
        $info = $this->lines[$i] ?? null;
        if (!$info || empty($info['handled']) || !$info['variant']) {
            return;
        }
        global $db;
        $pid = $info['products_id'];
        $posId = (int)$info['variant']['pos_id'];
        $qty = $info['qty'];
        $db->Execute("UPDATE " . $this->p() . "products_options_stock"
            . " SET products_quantity = GREATEST(0, products_quantity - " . $qty . ")"
            . ", last_modified = NOW() WHERE pos_id = $posId AND products_id = $pid");
        $parentQty = $this->variantSum($pid);
        $statusSql = '';
        if ($parentQty <= 0 && defined('SHOW_PRODUCTS_SOLD_OUT') && SHOW_PRODUCTS_SOLD_OUT == '0') {
            $statusSql = ', products_status = 0';
        }
        $db->Execute("UPDATE " . $this->p() . "products SET products_quantity = $parentQty"
            . $statusSql . " WHERE products_id = $pid LIMIT 1");
        // Low-stock email parity with the core decrement path we replaced.
        if (defined('STOCK_REORDER_LEVEL') && $parentQty <= (float)STOCK_REORDER_LEVEL
            && isset($order->email_low_stock)) {
            $model = (string)($order->products[$i]['model'] ?? '');
            $order->email_low_stock .= ($model === '' ? '' : $model . "\t\t")
                . ' "' . ($order->products[$i]['name'] ?? '') . '" (#' . $pid . ')'
                . "\t\t" . ' ' . (defined('TEXT_PRODUCTS_QUANTITY') ? TEXT_PRODUCTS_QUANTITY : 'Quantity')
                . ' ' . $parentQty . "\n";
        }
        $this->lines[$i]['decremented'] = true;
        // Bracketed stock message stored with the ordered product name
        // (matches the behaviour stores have today); removed from the
        // in-memory order name at line-item time unless store stock
        // messages are enabled.
        $fresh = $this->findVariant($pid, $info['pairs']);
        $message = ' [' . $this->stockMessage($fresh ?? $info['variant']) . ']';
        $this->lines[$i]['stock_message'] = $message;
        $name = (string)($order->products[$i]['name'] ?? '');
        $max = function_exists('zen_field_length')
            ? (int)zen_field_length($this->p() . 'orders_products', 'products_name') : 255;
        if ($max > 0 && strlen($name . $message) > $max) {
            $name = substr($name, 0, max(0, $max - strlen($message) - 3)) . '...';
        }
        $order->products[$i]['name'] = $name . $message;
    }

    protected function notify_order_during_create_added_product_line_item(&$order, string $e, $orderedProduct = null): void
    {
        if (!is_array($orderedProduct) || empty($orderedProduct['orders_products_id'])) {
            return;
        }
        $i = isset($orderedProduct['i']) ? (int)$orderedProduct['i'] : null;
        $info = $i !== null ? ($this->lines[$i] ?? null) : null;
        if (!$info || !$info['variant']) {
            return;
        }
        global $db;
        $opId = (int)$orderedProduct['orders_products_id'];
        if ($this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_CART_MODEL', true)
            && trim((string)($info['variant']['pos_model'] ?? '')) !== '') {
            $db->Execute("UPDATE " . $this->p() . "orders_products SET products_model = '"
                . zen_db_input((string)$info['variant']['pos_model'])
                . "' WHERE orders_products_id = $opId");
        }
        // The bracketed message stays on the stored ordered name; take
        // it back off the in-memory order (confirmation email) unless
        // store stock messages are enabled.
        if (!$this->messagesForStore() && !empty($info['stock_message'])
            && isset($order->products[$i]['name'])) {
            $order->products[$i]['name'] = str_replace(
                $info['stock_message'], '', $order->products[$i]['name']);
        }
    }

    protected function notify_order_cart_finished(&$order, string $e): void
    {
        if (empty($order->products)
            || !$this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_CART_MODEL', true)) {
            return;
        }
        foreach ($order->products as $i => $line) {
            $pid = (int)zen_get_prid($line['id']);
            $pairs = $this->normalisePairs($pid, $line['attributes'] ?? []);
            $variant = $pairs ? $this->findVariant($pid, $pairs) : null;
            if ($variant && trim((string)($variant['pos_model'] ?? '')) !== '') {
                $order->products[$i]['model'] = (string)$variant['pos_model'];
            }
        }
    }

    // ---------- stock lookup / search ----------

    protected function updateZenGetProductsStock(&$class, string $e, $productsId, &$productsQuantity, &$quantityHandled): void
    {
        $pid = (int)zen_get_prid((string)$productsId);
        if ($pid <= 0 || !$this->isVariantProduct($pid)) {
            return;
        }
        // uprid form: pid{option_id}value_id{option_id}value_id...
        $pairs = [];
        if (preg_match_all('/\{(\d+)\}(\d+)/', (string)$productsId, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $pairs[(int)$hit[1]] = (int)$hit[2];
            }
            $pairs = $this->normalisePairs($pid, $pairs);
        }
        if ($pairs) {
            $variant = $this->findVariant($pid, $pairs);
            if ($variant) {
                $productsQuantity = (float)$variant['products_quantity'];
                $quantityHandled = true;
            }
            return;
        }
        $productsQuantity = $this->variantSum($pid);
        $quantityHandled = true;
    }

    protected function notify_search_from_string(&$class, string $e, $fromIn, &$fromOut): void
    {
        if (!str_contains((string)$fromOut, 'products_options_stock')) {
            $fromOut .= " LEFT JOIN " . $this->p() . "products_options_stock pos"
                . " ON pos.products_id = p.products_id";
        }
    }

    protected function notify_build_keyword_search(&$class, string $e, $unused, &$fields): void
    {
        if (is_array($fields) && !in_array('pos.pos_model', $fields, true)) {
            $fields[] = 'pos.pos_model';
        }
    }

    protected function notify_ajax_bootstrap_search_clauses(&$class, string $e, $keywords = null, &$select = null, &$from = null, &$where = null, &$orderBy = null, &$limit = null): void
    {
        if (is_string($from) && !str_contains($from, 'products_options_stock')) {
            $from .= " LEFT JOIN " . $this->p() . "products_options_stock pos"
                . " ON pos.products_id = p.products_id";
        }
        if (is_string($select) && !str_contains($select, 'pos.pos_model')) {
            $select .= ', pos.pos_model';
        }
    }

    // ---------- display: header-end + dependent attributes JS ----------

    private function appendMessagesToGlobalOrder(): void
    {
        if (empty($GLOBALS['order']->products)) {
            return;
        }
        foreach ($GLOBALS['order']->products as $i => $line) {
            if (!empty($line['zenx_stock_message_added'])) {
                continue;
            }
            $pid = (int)zen_get_prid($line['id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $pairs = $this->normalisePairs($pid, $line['attributes'] ?? []);
            $variant = $pairs ? $this->findVariant($pid, $pairs) : null;
            if ($variant) {
                $isOut = (float)$variant['products_quantity'] <= 0;
                // Out-of-stock label always shows in cart/checkout/history;
                // in-stock wording follows the stock-message settings.
                if ($isOut || $this->messagesForStore()) {
                    $GLOBALS['order']->products[$i]['name'] .= ' (' . $this->stockMessage($variant) . ')';
                }
                if ($this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_MODEL', false)
                    && trim((string)($variant['pos_model'] ?? '')) !== ''
                    && !str_contains((string)$GLOBALS['order']->products[$i]['name'],
                        (string)$variant['pos_model'])) {
                    $GLOBALS['order']->products[$i]['name'] .= ' [' . $variant['pos_model'] . ']';
                }
                $GLOBALS['order']->products[$i]['zenx_stock_message_added'] = true;
            } elseif ($this->messagesForStore()
                && $this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_UNMANAGED', true)) {
                // Unmanaged product: stock wording from parent quantity.
                global $db;
                $r = $db->Execute("SELECT products_quantity FROM " . $this->p() . "products"
                    . " WHERE products_id = $pid LIMIT 1");
                if (!$r->EOF) {
                    $msg = (float)$r->fields['products_quantity'] > 0
                        ? (defined('ZENX_ATTRIBUTE_STOCK_TEXT_IN_STOCK')
                            ? ZENX_ATTRIBUTE_STOCK_TEXT_IN_STOCK : 'In Stock')
                        : (defined('ZENX_ATTRIBUTE_STOCK_TEXT_OUT_OF_STOCK')
                            ? ZENX_ATTRIBUTE_STOCK_TEXT_OUT_OF_STOCK : 'Out of Stock');
                    $GLOBALS['order']->products[$i]['name'] .= ' (' . $msg . ')';
                    $GLOBALS['order']->products[$i]['zenx_stock_message_added'] = true;
                }
            }
        }
    }

    protected function notify_header_end_account_history_info(&$class, string $e): void { $this->appendMessagesToGlobalOrder(); }
    protected function notify_header_end_checkout_confirmation(&$class, string $e): void { $this->appendMessagesToGlobalOrder(); }
    protected function notify_header_end_checkout_one(&$class, string $e): void { $this->appendMessagesToGlobalOrder(); }
    protected function notify_header_end_checkout_one_confirmation(&$class, string $e): void { $this->appendMessagesToGlobalOrder(); }
    protected function notify_header_end_checkout_success(&$class, string $e): void { $this->appendMessagesToGlobalOrder(); }
    protected function notify_header_end_shopping_cart(&$class, string $e): void { $this->appendMessagesToGlobalOrder(); }

    protected function notify_html_head_end(&$class, string $e, $currentPageBase = null): void
    {
        $pid = isset($_GET['products_id']) ? (int)zen_get_prid($_GET['products_id']) : 0;
        if ($pid <= 0) {
            return;
        }
        $page = (string)($currentPageBase ?? ($GLOBALS['current_page_base'] ?? ''));
        if ($page !== '' && function_exists('zen_get_info_page') && $page !== zen_get_info_page($pid)) {
            return;
        }
        global $db;
        $dependent = !$this->legacyPosm;
        $swapImage = $this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_SWAP_IMAGE', true);
        if (!$dependent && !$swapImage) {
            return;
        }
        $prod = $db->Execute("SELECT products_id FROM " . $this->p() . "products"
            . " WHERE products_id = $pid AND products_status = 1 LIMIT 1");
        if ($prod->EOF) {
            return;
        }

        // Variant rows (quantity / model / picture per combination).
        $variants = [];
        $imageCol = $this->hasColumn('products_options_stock', 'pos_image')
            ? ', pos.pos_image' : '';
        $r = $db->Execute("SELECT pos.pos_id, pos.products_quantity, pos.pos_model, pos.pos_name_id"
            . $imageCol . ", posa.options_id, posa.options_values_id"
            . " FROM " . $this->p() . "products_options_stock pos"
            . " INNER JOIN " . $this->p() . "products_options_stock_attributes posa"
            . " ON posa.pos_id = pos.pos_id"
            . " WHERE pos.products_id = $pid ORDER BY pos.pos_id");
        $byId = [];
        while (!$r->EOF) {
            $posId = (int)$r->fields['pos_id'];
            if (!isset($byId[$posId])) {
                $image = trim((string)($r->fields['pos_image'] ?? ''));
                $byId[$posId] = [
                    'pairs' => [],
                    'qty' => (float)$r->fields['products_quantity'],
                    'model' => (string)($r->fields['pos_model'] ?? ''),
                    'message' => $this->stockMessage($r->fields),
                    'color' => $this->labelColor($r->fields),
                    'out' => (float)$r->fields['products_quantity'] <= 0,
                    'image' => $image !== ''
                        ? (defined('DIR_WS_IMAGES') ? DIR_WS_IMAGES : 'images/') . $image : '',
                ];
            }
            $byId[$posId]['pairs'][(int)$r->fields['options_id']] = (int)$r->fields['options_values_id'];
            $r->MoveNext();
        }
        $variants = array_values($byId);

        // Attribute pictures per option value (style 7 = never show).
        $attrImages = [];
        if ($swapImage) {
            $r = $db->Execute("SELECT pa.options_id, pa.options_values_id, pa.attributes_image,"
                . " po.products_options_images_style"
                . " FROM " . $this->p() . "products_attributes pa"
                . " INNER JOIN " . $this->p() . "products_options po"
                . " ON po.products_options_id = pa.options_id"
                . " WHERE pa.products_id = $pid");
            while (!$r->EOF) {
                $image = trim((string)($r->fields['attributes_image'] ?? ''));
                if ($image !== '' && (int)$r->fields['products_options_images_style'] !== 7) {
                    $attrImages[(int)$r->fields['options_id']][(int)$r->fields['options_values_id']]
                        = (defined('DIR_WS_IMAGES') ? DIR_WS_IMAGES : 'images/') . $image;
                }
                $r->MoveNext();
            }
        }

        if (!$variants && !$attrImages) {
            return;
        }
        if ($dependent && !$variants) {
            $dependent = false;
        }
        $config = [
            'dependent' => $dependent
                && $this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_DEPENDENT_ATTRIBUTES', true),
            'pleaseChoose' => $this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_PLEASE_CHOOSE', true),
            'hideOos' => !$this->legacyPosm
                && $this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_HIDE_OUT_OF_STOCK', false),
            'showStock' => !$this->legacyPosm
                && ($this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_STOCK', false)
                    || $this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_IN_STOCK_MESSAGE', false)),
            'showModel' => !$this->legacyPosm
                && $this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_MODEL', false),
            'showOosLabel' => !$this->legacyPosm,
            'wrapper' => $this->setting('ZENX_ATTRIBUTE_STOCK_CATALOG_ATTRIBUTE_WRAPPER_SELECTOR', ''),
            'pleaseText' => defined('ZENX_ATTRIBUTE_STOCK_TEXT_PLEASE_CHOOSE')
                ? ZENX_ATTRIBUTE_STOCK_TEXT_PLEASE_CHOOSE : 'Please Choose',
            'swapImage' => $swapImage,
            'mainImageSelector' => $this->setting('ZENX_ATTRIBUTE_STOCK_CATALOG_MAIN_IMAGE_SELECTOR', ''),
        ];
        echo '<script>window.zenxAttributeStock=' . json_encode(
            ['variants' => $variants, 'attrImages' => $attrImages, 'config' => $config],
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) . ";</script>\n";
        echo '<script>' . $this->productPageJs() . "</script>\n";
    }

    private function productPageJs(): string
    {
        return <<<'JS'
(function(){
  var data = window.zenxAttributeStock; if(!data) return;
  var cfg = data.config || {};
  function fields(){
    var out = {};
    document.querySelectorAll('select[name^="id["], input[type="radio"][name^="id["], input[type="checkbox"][name^="id["]').forEach(function(el){
      var m = el.name.match(/^id\[(\d+)(?:_chk(\d+))?\]/); if(!m) return;
      (out[m[1]] = out[m[1]] || []).push(el);
    });
    return out;
  }
  function chosen(f){
    var sel = {};
    Object.keys(f).forEach(function(oid){
      f[oid].forEach(function(el){
        if(el.tagName === 'SELECT' && el.value) sel[oid] = parseInt(el.value,10);
        if((el.type === 'radio' || el.type === 'checkbox') && el.checked){
          var m = el.name.match(/_chk(\d+)\]/);
          sel[oid] = m ? parseInt(m[1],10) : parseInt(el.value,10);
        }
      });
    });
    return sel;
  }
  function consistent(variant, sel, exceptOid){
    return Object.keys(sel).every(function(oid){
      return oid === exceptOid || variant.pairs[oid] === sel[oid];
    });
  }
  function exactVariant(sel){
    return data.variants.filter(function(v){
      var keys = Object.keys(v.pairs);
      return keys.length && keys.length === Object.keys(sel).length
        && keys.every(function(oid){ return sel[oid] === v.pairs[oid]; });
    })[0] || null;
  }

  // ---- variant stock message / model box (stock display only) ----
  function updateStockBox(exact){
    if(!cfg.showStock && !cfg.showModel && !cfg.showOosLabel) return;
    var box = document.getElementById('zenx-variant-stock');
    if(!box){
      box = document.createElement('div');
      box.id = 'zenx-variant-stock'; box.className = 'zenx-variant-stock';
      var anchor = cfg.wrapper ? document.querySelector(cfg.wrapper) : null;
      if(anchor) anchor.appendChild(box);
      else {
        var first = document.querySelector('select[name^="id["], input[name^="id["]');
        var form = first ? first.closest('form') : null;
        if(form) form.appendChild(box);
      }
    }
    if(!box) return;
    var parts = [];
    if(exact && (cfg.showStock || (cfg.showOosLabel && exact.out))) parts.push(exact.message);
    if(exact && cfg.showModel && exact.model) parts.push(exact.model);
    box.textContent = parts.join(' - ');
    box.style.color = (exact && exact.out && exact.color) ? exact.color : '';
    box.style.fontWeight = (exact && exact.out) ? '600' : '';
    box.style.display = parts.length ? '' : 'none';
  }

  // ---- picture swap on attribute select ----
  var galleryOriginal = null;
  function galleryParts(){
    var main = null;
    if(cfg.mainImageSelector) main = document.querySelector(cfg.mainImageSelector);
    if(!main) main = document.querySelector(
      '#zenxGalleryMain .zenx-gallery-link img, #zenxGalleryMain img,'
      + ' #productMainImage img, .productMainImage img, #mainImage img');
    if(!main) return null;
    return {
      main: main,
      link: main.closest('a'),
      thumb: document.querySelector('#zenxGalleryThumbs .zenx-thumb-slide img')
    };
  }
  function swapImage(image){
    if(!cfg.swapImage) return;
    var parts = galleryParts(); if(!parts) return;
    if(!galleryOriginal){
      galleryOriginal = {
        src: parts.main.getAttribute('src'),
        href: parts.link ? parts.link.getAttribute('href') : null,
        thumb: parts.thumb ? parts.thumb.getAttribute('src') : null
      };
    }
    if(image){
      parts.main.setAttribute('src', image);
      if(parts.link) parts.link.setAttribute('href', image);
      if(parts.thumb) parts.thumb.setAttribute('src', image);
    } else {
      if(galleryOriginal.src) parts.main.setAttribute('src', galleryOriginal.src);
      if(parts.link && galleryOriginal.href) parts.link.setAttribute('href', galleryOriginal.href);
      if(parts.thumb && galleryOriginal.thumb) parts.thumb.setAttribute('src', galleryOriginal.thumb);
    }
    var gallery = document.querySelector('[data-zenx-gallery]');
    if(gallery) gallery.setAttribute('data-zenx-attrib-swapped', image ? '1' : '0');
    // Bring the first slide (the swapped one) into view.
    var mainEl = document.getElementById('zenxGalleryMain');
    if(mainEl && mainEl.swiper && mainEl.swiper.slideTo) mainEl.swiper.slideTo(0);
    document.querySelectorAll('#zenxGalleryMain .zenx-gallery-static-slide,'
      + ' #zenxGalleryThumbs .zenx-thumb-static').forEach(function(slide){
      slide.classList.toggle('is-active',
        slide.getAttribute('data-zenx-gallery-index') === '0');
    });
  }
  function chosenImage(sel, exact){
    if(exact && exact.image) return exact.image;
    var image = '';
    Object.keys(sel).forEach(function(oid){
      var map = (data.attrImages || {})[oid];
      if(map && map[sel[oid]]) image = map[sel[oid]];
    });
    if(image) return image;
    // Fallback: image maps annotated on the fields themselves
    // (data-zenx-attrib-images / data-jns-attrib-images).
    document.querySelectorAll('select[data-zenx-attrib-images], select[data-jns-attrib-images]')
      .forEach(function(el){
        if(!el.value) return;
        try {
          var m = JSON.parse(el.getAttribute('data-zenx-attrib-images')
            || el.getAttribute('data-jns-attrib-images') || '{}');
          if(m[el.value]) image = m[el.value];
        } catch(e) {}
      });
    return image;
  }


  function annotateFinal(f, sel){
    // Final selectable attribute: append model / stock status to each
    // option that resolves to exactly one variant (when enabled).
    var oids = Object.keys(f);
    if(!oids.length) return;
    var lastOid = oids[oids.length - 1];
    f[lastOid].forEach(function(el){
      if(el.tagName !== 'SELECT') return;
      Array.prototype.forEach.call(el.options, function(opt){
        if(!opt.dataset.zasText) opt.dataset.zasText = opt.textContent;
        var text = opt.dataset.zasText;
        if(opt.value){
          var trial = Object.assign({}, sel); trial[lastOid] = parseInt(opt.value,10);
          var matches = data.variants.filter(function(v){
            return Object.keys(v.pairs).every(function(oid){ return trial[oid] === v.pairs[oid]; });
          });
          if(matches.length === 1){
            var v = matches[0], bits = [];
            if((cfg.showStock || (cfg.showOosLabel && v.out)) && v.message) bits.push(v.message);
            if(cfg.showModel && v.model) bits.push(v.model);
            if(bits.length) text += ' - ' + bits.join(' - ');
          }
        }
        if(opt.textContent !== text) opt.textContent = text;
      });
    });
  }
  function refresh(){
    var f = fields();
    var sel = chosen(f);
    if((cfg.dependent || cfg.hideOos) && data.variants.length){
      Object.keys(f).forEach(function(oid){
        var available = {};
        data.variants.forEach(function(v){
          if(v.pairs[oid] === undefined) return;
          if(!consistent(v, sel, oid)) return;
          if(cfg.hideOos && v.qty <= 0) return;
          available[v.pairs[oid]] = true;
        });
        f[oid].forEach(function(el){
          if(el.tagName === 'SELECT'){
            Array.prototype.forEach.call(el.options, function(opt){
              if(!opt.value) return;
              var ok = !!available[parseInt(opt.value,10)];
              opt.disabled = !ok; opt.hidden = !ok;
            });
            if(el.value && el.selectedOptions[0] && el.selectedOptions[0].disabled) el.value = '';
          } else if(el.type === 'radio' || el.type === 'checkbox'){
            var m = el.name.match(/_chk(\d+)\]/);
            var val = m ? parseInt(m[1],10) : parseInt(el.value,10);
            var ok = !!available[val];
            el.disabled = !ok;
            var wrap = el.closest('label, .form-check, li, div');
            if(wrap && el.type === 'radio') wrap.style.display = ok ? '' : 'none';
            if(!ok && el.checked) el.checked = false;
          }
        });
      });
      sel = chosen(f);
    }
    var exact = exactVariant(sel);
    annotateFinal(f, sel);
    updateStockBox(exact);
    swapImage(chosenImage(sel, exact));
  }
  document.addEventListener('DOMContentLoaded', function(){
    var f = fields();
    if(cfg.pleaseChoose){
      Object.keys(f).forEach(function(oid){
        f[oid].forEach(function(el){
          if(el.tagName !== 'SELECT') return;
          var please = null;
          Array.prototype.forEach.call(el.options, function(o){
            if(/please (choose|select)/i.test(o.textContent || '')) please = o;
          });
          if(please){
            please.value = ''; please.textContent = cfg.pleaseText;
            please.disabled = false; please.hidden = false;
            el.insertBefore(please, el.options[0]);
          } else if(el.options.length){
            var opt = document.createElement('option');
            opt.value = ''; opt.textContent = cfg.pleaseText;
            el.insertBefore(opt, el.options[0]);
          }
          // Always start on Please Choose, even when no placeholder
          // attribute value exists and the browser auto-selected the
          // first real value (e.g. 101 White).
          el.value = '';
        });
      });
      document.querySelectorAll('form').forEach(function(form){
        if(!form.querySelector('select[name^="id["]')) return;
        form.addEventListener('submit', function(ev){
          var bad = null;
          form.querySelectorAll('select[name^="id["]').forEach(function(el){
            if(!bad && !el.value) bad = el;
          });
          if(bad){
            ev.preventDefault();
            var lab = bad.id ? document.querySelector('label[for="' + bad.id + '"]') : null;
            var name = lab ? lab.textContent.trim() : 'an option';
            var msg = document.getElementById('zenx-please-choose-msg');
            if(!msg){
              msg = document.createElement('div');
              msg.id = 'zenx-please-choose-msg';
              msg.setAttribute('role','alert');
              msg.style.cssText = 'background:#f8d7da;color:#842029;border:1px solid #f5c2c7;border-radius:6px;padding:10px 14px;margin:10px 0;font-weight:600;';
              bad.closest('.wrapperAttribsOptions, .attribBlock, form').prepend(msg);
            }
            msg.textContent = 'Please choose ' + name + ' before adding to cart.';
            bad.style.outline = '2px solid #dc3545';
            bad.focus();
            msg.scrollIntoView({behavior:'smooth', block:'center'});
          }
        });
      });
    }
    document.addEventListener('change', function(ev){
      var name = (ev.target && ev.target.name) || '';
      if(/^id\[/.test(name)) refresh();
    });
    refresh();
  });
})();
JS;
    }

}
