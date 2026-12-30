<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Attribute Stock — admin observer (v1.1.0).
 *
 * Original zenX clean-room code. Keeps variant stock consistent when
 * orders are deleted with restock, products/attributes/option values
 * are deleted, products are copied, or languages change. Stands down
 * while legacy POSM is enabled so nothing is ever adjusted twice.
 * zenX Edit Orders and zenX POS adjust variant rows directly and do
 * not rely on these hooks.
 */
class zenxAttributeStockAdminObserver extends base
{
    public bool $enabled = false;

    public function __construct()
    {
        if (empty($_SESSION['admin_id'])) {
            return;
        }
        if (!$this->settingBool('ZENX_ATTRIBUTE_STOCK_ENABLED', true)
            || !$this->settingBool('ZENX_ATTRIBUTE_STOCK_CATALOG_HOOKS_ENABLED', true)
            || $this->legacyPosmActive()) {
            return;
        }
        $this->enabled = true;
        $this->attach($this, [
            'NOTIFIER_ADMIN_ZEN_REMOVE_ORDER',
            'NOTIFIER_ADMIN_ZEN_REMOVE_PRODUCT',
            'NOTIFY_ORDER_AFTER_QUERY',
            'OPTIONS_VALUES_MANAGER_DELETE_VALUE',
            'NOTIFY_ATTRIBUTE_CONTROLLER_DELETE_ATTRIBUTE',
            'NOTIFY_ATTRIBUTE_CONTROLLER_DELETE_ALL',
            'NOTIFY_ATTRIBUTE_CONTROLLER_DELETE_OPTION_NAME_VALUES',
            'ZEN_COPY_PRODUCTS_ATTRIBUTES_DELETE',
            'ZEN_COPY_PRODUCTS_ATTRIBUTES_COMPLETE',
            'NOTIFIER_ADMIN_ZEN_DELETE_PRODUCTS_ATTRIBUTES',
            'OPTIONS_NAME_MANAGER_UPDATE_OPTIONS_VALUES_DELETE',
            'NOTIFY_ADMIN_LANGUAGE_INSERT',
            'NOTIFY_ADMIN_LANGUAGE_DELETE',
            'NOTIFY_ADMIN_PROD_LISTING_ADD_ICON',
            'NOTIFY_ATTRIBUTE_CONTROLLER_ADDITIONAL_ACTIONS_DROPDOWN_SUBMENU',
        ]);
    }

    private function p(): string
    {
        return defined('DB_PREFIX') ? DB_PREFIX : '';
    }

    /** SQL: variant row $alias carries no Please Choose/Select placeholder. */
    private function noPlaceholderSql(string $alias = 'pos'): string
    {
        $p = $this->p();
        $lang = isset($_SESSION['languages_id']) ? max(1, (int)$_SESSION['languages_id']) : 1;
        return "NOT EXISTS (SELECT 1 FROM {$p}products_options_stock_attributes zposa"
            . " JOIN {$p}products_options_values zpov"
            . " ON zpov.products_options_values_id = zposa.options_values_id"
            . " AND zpov.language_id = $lang"
            . " WHERE zposa.pos_id = $alias.pos_id"
            . " AND zpov.products_options_values_name REGEXP"
            . " '^[^a-zA-Z]*please[[:space:]]+(choose|select)([^a-zA-Z]|$)')";
    }

    private function setting(string $key, string $default = ''): string
    {
        if (defined($key)) {
            return (string)constant($key);
        }
        return function_exists('zen_config') && zen_config($key) !== null
            ? (string)zen_config($key) : $default;
    }

    private function settingBool(string $key, bool $default): bool
    {
        return in_array(strtolower($this->setting($key, $default ? 'true' : 'false')),
            ['true', '1', 'yes', 'on'], true);
    }

    private function legacyPosmActive(): bool
    {
        global $db;
        $r = $db->Execute("SELECT status FROM " . $this->p() . "plugin_control"
            . " WHERE unique_key = 'POSM' LIMIT 1");
        if ($r->EOF || (int)$r->fields['status'] !== 1) {
            return false;
        }
        $c = $db->Execute("SELECT configuration_value FROM " . $this->p() . "configuration"
            . " WHERE configuration_key = 'POSM_ENABLE' LIMIT 1");
        return $c->EOF || strtolower((string)$c->fields['configuration_value']) === 'true';
    }

    private function hashFor(int $pid, array $pairs): string
    {
        ksort($pairs);
        $s = (string)$pid;
        foreach ($pairs as $oid => $vid) {
            $s .= (int)$oid . (int)$vid;
        }
        return md5($s);
    }

    private function findVariantId(int $pid, array $pairs): int
    {
        global $db;
        if (!$pairs) {
            return 0;
        }
        ksort($pairs);
        $r = $db->Execute("SELECT pos_id FROM " . $this->p() . "products_options_stock"
            . " WHERE products_id = $pid AND pos_hash = '" . $this->hashFor($pid, $pairs) . "' LIMIT 1");
        if (!$r->EOF) {
            return (int)$r->fields['pos_id'];
        }
        $conds = [];
        foreach ($pairs as $oid => $vid) {
            $conds[] = "(options_id = " . (int)$oid . " AND options_values_id = " . (int)$vid . ")";
        }
        $r = $db->Execute("SELECT pos.pos_id, COUNT(posa.pos_attribute_id) AS hits"
            . " FROM " . $this->p() . "products_options_stock pos"
            . " INNER JOIN " . $this->p() . "products_options_stock_attributes posa"
            . " ON posa.pos_id = pos.pos_id"
            . " WHERE pos.products_id = $pid AND (" . implode(' OR ', $conds) . ")"
            . " GROUP BY pos.pos_id HAVING hits = " . count($pairs) . " LIMIT 1");
        return $r->EOF ? 0 : (int)$r->fields['pos_id'];
    }

    private function resyncParent(int $pid): void
    {
        global $db;
        $r = $db->Execute("SELECT COUNT(*) AS c, COALESCE(SUM(pos.products_quantity),0) AS qty"
            . " FROM " . $this->p() . "products_options_stock pos WHERE pos.products_id = $pid"
            . " AND " . $this->noPlaceholderSql('pos'));
        if (!$r->EOF && (int)$r->fields['c'] > 0) {
            $db->Execute("UPDATE " . $this->p() . "products SET products_quantity = "
                . (float)$r->fields['qty'] . " WHERE products_id = $pid LIMIT 1");
        }
    }

    private function deleteVariantsWhere(string $where, bool $resync = true): void
    {
        global $db;
        $p = $this->p();
        $r = $db->Execute("SELECT DISTINCT pos.pos_id, pos.products_id"
            . " FROM {$p}products_options_stock pos"
            . " LEFT JOIN {$p}products_options_stock_attributes posa ON posa.pos_id = pos.pos_id"
            . " WHERE $where");
        $ids = [];
        $pids = [];
        while (!$r->EOF) {
            $ids[] = (int)$r->fields['pos_id'];
            $pids[(int)$r->fields['products_id']] = true;
            $r->MoveNext();
        }
        if (!$ids) {
            return;
        }
        $list = implode(',', $ids);
        $db->Execute("DELETE FROM {$p}products_options_stock_attributes WHERE pos_id IN ($list)");
        $db->Execute("DELETE FROM {$p}products_options_stock WHERE pos_id IN ($list)");
        if ($resync) {
            foreach (array_keys($pids) as $pid) {
                $this->resyncParent($pid);
            }
        }
    }

    // ---------- order deletion with restock ----------

    protected function notifier_admin_zen_remove_order(&$class, string $e, $unused = null, &$ordersId = null, &$restock = null): void
    {
        if (!($restock || $restock === 'on')) {
            return;
        }
        global $db;
        $p = $this->p();
        $oid = (int)$ordersId;
        $items = $db->Execute("SELECT orders_products_id, products_id, products_quantity"
            . " FROM {$p}orders_products WHERE orders_id = $oid");
        while (!$items->EOF) {
            $pid = (int)$items->fields['products_id'];
            $qty = (float)$items->fields['products_quantity'];
            $attrs = $db->Execute("SELECT products_options_id, products_options_values_id"
                . " FROM {$p}orders_products_attributes"
                . " WHERE orders_products_id = " . (int)$items->fields['orders_products_id']);
            $pairs = [];
            while (!$attrs->EOF) {
                $vid = (int)$attrs->fields['products_options_values_id'];
                if ($vid > 0) {
                    $pairs[(int)$attrs->fields['products_options_id']] = $vid;
                }
                $attrs->MoveNext();
            }
            $posId = $this->findVariantId($pid, $pairs);
            if ($posId > 0) {
                // Variant only: core order deletion restocks the parent.
                $db->Execute("UPDATE {$p}products_options_stock"
                    . " SET products_quantity = products_quantity + $qty, last_modified = NOW()"
                    . " WHERE pos_id = $posId AND products_id = $pid");
            }
            $items->MoveNext();
        }
    }

    protected function notify_order_after_query(&$order, string $e): void
    {
        $mode = $this->setting('ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES', 'Neither');
        if ($mode !== 'Both' && $mode !== 'Admin Only') {
            return;
        }
        if (empty($order->products) || empty($order->info['orders_id'] ?? $order->orderId ?? null)) {
            // Names are appended from the ordered attributes when present.
        }
        foreach (($order->products ?? []) as $i => $line) {
            $pid = (int)($line['id'] ?? 0);
            $pairs = [];
            foreach (($line['attributes'] ?? []) as $attr) {
                if (isset($attr['option_id'], $attr['value_id']) && (int)$attr['value_id'] > 0) {
                    $pairs[(int)$attr['option_id']] = (int)$attr['value_id'];
                }
            }
            $posId = $pid > 0 ? $this->findVariantId($pid, $pairs) : 0;
            if ($posId > 0) {
                global $db;
                $r = $db->Execute("SELECT products_quantity, pos_name_id, pos_date FROM " . $this->p()
                    . "products_options_stock WHERE pos_id = $posId LIMIT 1");
                if (!$r->EOF) {
                    $msg = (float)$r->fields['products_quantity'] > 0 ? 'In Stock' : 'Out of Stock';
                    if ((float)$r->fields['products_quantity'] <= 0) {
                        $n = $db->Execute("SELECT pos_name FROM " . $this->p()
                            . "products_options_stock_names WHERE pos_name_id = "
                            . (int)$r->fields['pos_name_id'] . " AND language_id = 1 LIMIT 1");
                        if (!$n->EOF && trim((string)$n->fields['pos_name']) !== '') {
                            $msg = (string)$n->fields['pos_name'];
                            $bis = (string)($r->fields['pos_date'] ?? '');
                            if (str_contains($msg, '[date]')) {
                                $when = ($bis !== '' && $bis !== '0001-01-01')
                                    ? date('M j, Y', strtotime($bis)) : '';
                                $msg = rtrim(trim(preg_replace('/\s+/', ' ',
                                    str_replace('[date]', $when, $msg))), " \t-:");
                            }
                        }
                    }
                    $order->products[$i]['name'] .= ' (' . $msg . ')';
                }
            }
        }
    }

    // ---------- product / attribute cleanup ----------

    protected function notifier_admin_zen_remove_product(&$class, string $e, $unused = null, &$productsId = null): void
    {
        $pid = (int)$productsId;
        if ($pid > 0) {
            $this->deleteVariantsWhere("pos.products_id = $pid", false);
        }
    }

    protected function notifier_admin_zen_delete_products_attributes(&$class, string $e, $unused = null, &$productsId = null): void
    {
        $pid = (int)$productsId;
        if ($pid > 0) {
            $this->deleteVariantsWhere("pos.products_id = $pid");
        }
    }

    protected function notify_attribute_controller_delete_all(&$class, string $e, $info = null): void
    {
        $pid = (int)($info['products_id'] ?? $_GET['products_filter'] ?? 0);
        if ($pid > 0) {
            $this->deleteVariantsWhere("pos.products_id = $pid");
        }
    }

    protected function notify_attribute_controller_delete_attribute(&$class, string $e, $info = null): void
    {
        $pid = (int)($info['products_id'] ?? 0);
        $oid = (int)($info['options_id'] ?? 0);
        $vid = (int)($info['options_values_id'] ?? 0);
        if ($pid > 0 && $oid > 0 && $vid > 0) {
            $this->deleteVariantsWhere(
                "pos.products_id = $pid AND posa.options_id = $oid AND posa.options_values_id = $vid");
        } elseif ($pid > 0 && $oid > 0) {
            $this->deleteVariantsWhere("pos.products_id = $pid AND posa.options_id = $oid");
        }
    }

    protected function notify_attribute_controller_delete_option_name_values(&$class, string $e, $info = null): void
    {
        $oid = (int)($info['options_id'] ?? $info['products_options_id'] ?? 0);
        if ($oid > 0) {
            $this->deleteVariantsWhere("posa.options_id = $oid");
        }
    }

    protected function updateOptionsValuesManagerDeleteValue(&$class, string $e, $info = null): void
    {
        $vid = (int)($info['options_values_id'] ?? $info['products_options_values_id'] ?? $info['value_id'] ?? 0);
        if ($vid > 0) {
            $this->deleteVariantsWhere("posa.options_values_id = $vid");
        }
    }

    protected function updateOptionsNameManagerUpdateOptionsValuesDelete(&$class, string $e, $info = null): void
    {
        $oid = (int)($info['options_id'] ?? $info['products_options_id'] ?? 0);
        if ($oid > 0) {
            $this->deleteVariantsWhere("posa.options_id = $oid");
        }
    }

    // ---------- product copy / languages ----------

    protected function updateZenCopyProductsAttributesDelete(&$class, string $e, $productsId = null): void
    {
        $pid = (int)$productsId;
        if ($pid > 0) {
            $this->deleteVariantsWhere("pos.products_id = $pid", false);
        }
    }

    protected function updateZenCopyProductsAttributesComplete(&$class, string $e, $info = null): void
    {
        $src = (int)($info['products_id'] ?? $info['source_products_id'] ?? 0);
        $dst = (int)($info['new_products_id'] ?? $info['target_products_id'] ?? $info['copy_products_id'] ?? 0);
        if ($src <= 0 || $dst <= 0 || $src === $dst) {
            return;
        }
        global $db;
        $p = $this->p();
        $this->deleteVariantsWhere("pos.products_id = $dst", false);
        $rows = $db->Execute("SELECT pos.pos_id, pos.pos_name_id, pos.products_quantity, pos.pos_model, pos.pos_date"
            . ( $this->columnExists('pos_barcode') ? ", pos.pos_barcode" : ", NULL AS pos_barcode")
            . " FROM {$p}products_options_stock pos WHERE pos.products_id = $src"
            . " AND " . $this->noPlaceholderSql('pos'));
        while (!$rows->EOF) {
            $attrs = $db->Execute("SELECT options_id, options_values_id"
                . " FROM {$p}products_options_stock_attributes"
                . " WHERE pos_id = " . (int)$rows->fields['pos_id']);
            $pairs = [];
            while (!$attrs->EOF) {
                $pairs[(int)$attrs->fields['options_id']] = (int)$attrs->fields['options_values_id'];
                $attrs->MoveNext();
            }
            $model = $rows->fields['pos_model'] === null ? 'NULL'
                : "'" . zen_db_input((string)$rows->fields['pos_model']) . "'";
            $barcode = empty($rows->fields['pos_barcode']) ? 'NULL'
                : "'" . zen_db_input((string)$rows->fields['pos_barcode']) . "'";
            $db->Execute("INSERT INTO {$p}products_options_stock"
                . " (products_id, pos_name_id, products_quantity, pos_hash, pos_model, pos_barcode, pos_date, last_modified)"
                . " VALUES ($dst, " . (int)$rows->fields['pos_name_id'] . ", "
                . (float)$rows->fields['products_quantity'] . ", '"
                . $this->hashFor($dst, $pairs) . "', $model, $barcode, '"
                . zen_db_input((string)($rows->fields['pos_date'] ?? '0001-01-01')) . "', NOW())");
            $newPosId = (int)$db->insert_ID();
            foreach ($pairs as $oid => $vid) {
                $db->Execute("INSERT INTO {$p}products_options_stock_attributes"
                    . " (pos_id, products_id, options_id, options_values_id)"
                    . " VALUES ($newPosId, $dst, " . (int)$oid . ", " . (int)$vid . ")");
            }
            $rows->MoveNext();
        }
        $this->resyncParent($dst);
    }

    private function columnExists(string $column): bool
    {
        global $db;
        $r = $db->Execute("SHOW COLUMNS FROM " . $this->p() . "products_options_stock LIKE '"
            . zen_db_input($column) . "'");
        return !$r->EOF;
    }


    // ---------- product listing / attributes controller links ----------
    protected function notify_admin_prod_listing_add_icon(&$class, string $e, $product = null, &$additional_icons = null): void
    {
        $pid = is_array($product) ? (int)($product['products_id'] ?? 0) : 0;
        if ($pid <= 0 || !defined('FILENAME_ZENX_ATTRIBUTE_STOCK')) return;
        global $db;
        $lang = isset($_SESSION['languages_id']) ? max(1, (int)$_SESSION['languages_id']) : 1;
        $r = $db->Execute("SELECT COUNT(*) AS c FROM " . $this->p() . "products_attributes pa"
            . " JOIN " . $this->p() . "products_options_values pov"
            . " ON pov.products_options_values_id = pa.options_values_id AND pov.language_id = $lang"
            . " AND pov.products_options_values_name NOT REGEXP"
            . " '^[^a-zA-Z]*please[[:space:]]+(choose|select)([^a-zA-Z]|$)'"
            . " WHERE pa.products_id = $pid");
        if ($r->EOF || (int)$r->fields['c'] === 0) return;
        $v = $db->Execute("SELECT COUNT(*) AS c FROM " . $this->p()
            . "products_options_stock pos WHERE pos.products_id = $pid"
            . " AND " . $this->noPlaceholderSql('pos'));
        $count = $v->EOF ? 0 : (int)$v->fields['c'];
        $additional_icons .= ' <a href="'
            . htmlspecialchars(html_entity_decode(zen_href_link(
                FILENAME_ZENX_ATTRIBUTE_STOCK, 'tab=product&products_id=' . $pid),
                ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8')
            . '" title="zenX Attribute Stock: ' . $count . ' variant row(s)">'
            . '<i class="fa-solid fa-layer-group fa-lg" aria-hidden="true"></i></a> ';
    }

    protected function notify_attribute_controller_additional_actions_dropdown_submenu(
        &$class, string $e, $products = null, $action = null, $productsFilter = null,
        $categoryId = null, &$additionalActions = null): void
    {
        $pid = (int)$productsFilter;
        if ($pid <= 0 || !defined('FILENAME_ZENX_ATTRIBUTE_STOCK')) return;
        if (!is_array($additionalActions)) $additionalActions = [];
        $additionalActions[] = [
            'link' => html_entity_decode(zen_href_link(
                FILENAME_ZENX_ATTRIBUTE_STOCK, 'tab=product&products_id=' . $pid),
                ENT_QUOTES, 'UTF-8'),
            'text' => 'zenX Attribute Stock (variant stock & labels)',
        ];
    }

    protected function notify_admin_language_insert(&$class, string $e, &$insertId = null): void
    {
        $lang = (int)$insertId;
        if ($lang <= 0) {
            return;
        }
        global $db;
        $p = $this->p();
        $db->Execute("INSERT IGNORE INTO {$p}products_options_stock_names (pos_name_id, language_id, pos_name)"
            . " SELECT pos_name_id, $lang, pos_name FROM {$p}products_options_stock_names"
            . " WHERE language_id = 1");
    }

    protected function notify_admin_language_delete(&$class, string $e, &$languageId = null): void
    {
        $lang = (int)$languageId;
        if ($lang > 1) {
            global $db;
            $db->Execute("DELETE FROM " . $this->p() . "products_options_stock_names"
                . " WHERE language_id = $lang");
        }
    }
}
