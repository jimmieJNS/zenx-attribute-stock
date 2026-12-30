<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Attribute Stock installer (v1.2.2).
 * Creates Configuration > zenX Attribute Stock settings and the Catalog > zenX Attribute Stock
 * admin page. The variant-stock tables are created only if missing; the
 * pos_barcode column/index are added only if missing. Existing variant
 * data and other tools reading those tables are otherwise unaffected.
 * Settings from the pre-release zenX POSM name are carried over.
 * Storefront/admin hooks take over from legacy POSM: its settings are
 * carried into the zenX equivalents, then the other POSM installs are
 * deleted (plugin trees, plugin_control rows, admin pages, POSM config
 * keys) — variant-stock tables and data are always preserved.
 * v1.2.1 splits Dynamic Price Updater back out: price / model /
 * quantity updating is the standalone zenX Dynamic Price Updater
 * plugin; Attribute Stock keeps the picture swap on attribute select
 * (per-variant pos_image column, added only if missing). The nine
 * dynamic-price settings v1.2.0 created here are removed on upgrade
 * once the standalone plugin is installed (it carries their values
 * into its own ZENX_DPU_* settings — install it first); if the
 * standalone is not installed yet they are left in place, harmless,
 * so it can still carry them later. The two picture settings
 * (swap on/off, main image selector) stay here.
 * Uninstall removes
 * the page and settings but NEVER drops the variant-stock tables or
 * their data.
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** ScriptedInstallHelpers (addConfigurationKey/deleteConfigurationKeys/
     *  addConfigurationGroup) arrived in Zen Cart 2.0.1; on 2.0.0 do the
     *  same work directly. addConfigurationGroup also changed signature:
     *  2.0.1 takes (string $title, array $properties), 2.1+ takes
     *  (array $properties). */
    private function zenxAddConfigurationKey(string $key, array $properties): void
    {
        if (method_exists($this, 'addConfigurationKey')) {
            $this->addConfigurationKey($key, $properties);
            return;
        }
        global $db;
        $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        if (!$exists->EOF) return;
        $data = ['configuration_key' => $key, 'date_added' => 'now()'];
        foreach (['configuration_title', 'configuration_value', 'configuration_description',
                  'configuration_group_id', 'sort_order', 'use_function', 'set_function',
                  'val_function'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION, $data);
    }

    private function zenxAddConfigurationGroup(array $properties): int
    {
        global $db;
        $title = (string)($properties['configuration_group_title'] ?? '');
        if ($title !== '') {
            $existing = $db->Execute("SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
                . " WHERE configuration_group_title = '" . $db->prepare_input($title) . "'"
                . " ORDER BY configuration_group_id LIMIT 1");
            if (!$existing->EOF) return (int)$existing->fields['configuration_group_id'];
        }
        if (method_exists($this, 'addConfigurationGroup')) {
            $param = (new ReflectionMethod($this, 'addConfigurationGroup'))->getParameters()[0] ?? null;
            $type = $param !== null ? $param->getType() : null;
            if ($type instanceof ReflectionNamedType && $type->getName() === 'string') {
                // Zen Cart 2.0.1 signature. Its implementation runs a
                // broken UPDATE (double WHERE) when sort_order is empty,
                // which is a fatal DB error, so always supply one.
                if (empty($properties['sort_order'])) {
                    $max = $db->Execute("SELECT COALESCE(MAX(configuration_group_id), 0) AS m FROM " . TABLE_CONFIGURATION_GROUP);
                    $properties['sort_order'] = (int)$max->fields['m'] + 1;
                }
                return (int)$this->addConfigurationGroup($title, $properties);
            }
            return (int)$this->addConfigurationGroup($properties);
        }
        $data = [];
        foreach (['configuration_group_title', 'configuration_group_description',
                  'sort_order', 'visible'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION_GROUP, $data);
        $groupId = (int)$db->insert_ID();
        if (empty($properties['sort_order']) && $groupId > 0) {
            $db->Execute("UPDATE " . TABLE_CONFIGURATION_GROUP . " SET sort_order = " . $groupId
                . " WHERE configuration_group_id = " . $groupId);
        }
        return $groupId;
    }
    private function ensureTables(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $db->Execute("CREATE TABLE IF NOT EXISTS {$p}products_options_stock ("
            . " pos_id int(11) NOT NULL AUTO_INCREMENT,"
            . " products_id int(11) NOT NULL DEFAULT 0,"
            . " pos_name_id int(11) NOT NULL DEFAULT 1,"
            . " products_quantity float NOT NULL DEFAULT 0,"
            . " pos_hash char(32) NOT NULL DEFAULT '',"
            . " pos_model varchar(32) DEFAULT NULL,"
            . " pos_barcode varchar(128) DEFAULT NULL,"
            . " pos_image varchar(255) DEFAULT NULL,"
            . " pos_date date NOT NULL DEFAULT '0001-01-01',"
            . " last_modified datetime NOT NULL DEFAULT '0001-01-01 00:00:00',"
            . " PRIMARY KEY (pos_id), KEY idx_products_id (products_id),"
            . " KEY idx_pos_model (pos_model), KEY idx_pos_barcode (pos_barcode)) ENGINE=MyISAM");
        $column = $db->Execute("SHOW COLUMNS FROM {$p}products_options_stock LIKE 'pos_barcode'");
        if ($column->EOF) {
            $db->Execute("ALTER TABLE {$p}products_options_stock"
                . " ADD COLUMN pos_barcode varchar(128) DEFAULT NULL AFTER pos_model");
        }
        $column = $db->Execute("SHOW COLUMNS FROM {$p}products_options_stock LIKE 'pos_image'");
        if ($column->EOF) {
            $db->Execute("ALTER TABLE {$p}products_options_stock"
                . " ADD COLUMN pos_image varchar(255) DEFAULT NULL AFTER pos_barcode");
        }
        $index = $db->Execute("SHOW INDEX FROM {$p}products_options_stock"
            . " WHERE Key_name = 'idx_pos_barcode'");
        if ($index->EOF) {
            $db->Execute("ALTER TABLE {$p}products_options_stock"
                . " ADD INDEX idx_pos_barcode (pos_barcode)");
        }
        $db->Execute("CREATE TABLE IF NOT EXISTS {$p}products_options_stock_attributes ("
            . " pos_attribute_id int(11) NOT NULL AUTO_INCREMENT,"
            . " pos_id int(11) NOT NULL DEFAULT 0,"
            . " products_id int(11) NOT NULL DEFAULT 0,"
            . " options_id int(11) NOT NULL DEFAULT 0,"
            . " options_values_id int(11) NOT NULL DEFAULT 0,"
            . " PRIMARY KEY (pos_attribute_id), KEY idx_pos_id (pos_id),"
            . " KEY idx_options_id (options_id), KEY idx_options_values_id (options_values_id)"
            . ") ENGINE=MyISAM");
        $db->Execute("CREATE TABLE IF NOT EXISTS {$p}products_options_stock_names ("
            . " pos_name_id int(11) NOT NULL DEFAULT 0,"
            . " language_id int(11) NOT NULL DEFAULT 1,"
            . " pos_name varchar(64) NOT NULL DEFAULT '',"
            . " PRIMARY KEY (pos_name_id, language_id)) ENGINE=MyISAM");
        $db->Execute("INSERT IGNORE INTO {$p}products_options_stock_names"
            . " (pos_name_id, language_id, pos_name) VALUES (1, 1, 'Variant Stock')");
        // Out-of-stock label name/colour side table, keyed by the same
        // pos_name_id; display text stays in products_options_stock_names
        // so existing assignments are preserved exactly.
        $db->Execute("CREATE TABLE IF NOT EXISTS {$p}zenx_attribute_stock_labels ("
            . " pos_name_id int(11) NOT NULL DEFAULT 0,"
            . " label_name varchar(64) NOT NULL DEFAULT '',"
            . " label_color varchar(7) NOT NULL DEFAULT '#b45309',"
            . " PRIMARY KEY (pos_name_id)) ENGINE=MyISAM");
        $db->Execute("INSERT IGNORE INTO {$p}zenx_attribute_stock_labels"
            . " (pos_name_id, label_name, label_color)"
            . " SELECT pos_name_id, MIN(pos_name), '#b45309'"
            . " FROM {$p}products_options_stock_names GROUP BY pos_name_id");
    }

    private function installSettings(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP : $p . 'configuration_group';
        $legacyValues = [];
        $legacy = $db->Execute("SELECT configuration_key, configuration_value FROM " . $configTable
            . " WHERE configuration_key LIKE 'ZENX_POSM_%'");
        while (!$legacy->EOF) {
            $suffix = substr((string)$legacy->fields['configuration_key'], strlen('ZENX_POSM_'));
            $legacyValues['ZENX_ATTRIBUTE_STOCK_' . $suffix]
                = (string)$legacy->fields['configuration_value'];
            $legacy->MoveNext();
        }
        // Carry legacy POSM behaviour settings into zenX equivalents
        // (only where the store has not already set the zenX key).
        $posmMap = [
            'POSM_ENABLE' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_HOOKS_ENABLED',
            'POSM_DEPENDENT_ATTRS_ENABLE' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_DEPENDENT_ATTRIBUTES',
            'POSM_DEPENDENT_ATTRS_PLEASE_CHOOSE' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_PLEASE_CHOOSE',
            'POSM_DEPENDENT_ATTRS_SHOW_MODEL' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_MODEL',
            'POSM_DEPENDENT_ATTRS_STOCK_STATUS' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_STOCK',
            'POSM_DEPENDENT_ATTRS_STOCK_STATUS_QTY' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_QTY',
            'POSM_SHOW_IN_STOCK_MESSAGE' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_IN_STOCK_MESSAGE',
            'POSM_SHOW_STOCK_MESSAGES' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES',
            'POSM_OPTIONS_TYPES_TO_MANAGE' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_MANAGED_TYPES',
            'POSM_OPTIONAL_OPTION_TYPES_LIST' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_TYPES',
            'POSM_OPTIONAL_OPTION_NAMES_LIST' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_NAMES',
            'POSM_SHOW_UNMANAGED_OPTIONS_STATUS' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_UNMANAGED',
            'POSM_STOCK_REORDER_LEVEL' => 'ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD',
            'POSM_ATTRIBUTE_WRAPPER_SELECTOR' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_ATTRIBUTE_WRAPPER_SELECTOR',
            'POSM_ATTRIBUTE_SELECTOR' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_ATTRIBUTE_SELECTOR',
            'POSM_OPTION_NAME_SELECTOR' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_OPTION_NAME_SELECTOR',
            'POSM_ATTRIBUTE_IMAGE_SELECTOR' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_ATTRIBUTE_IMAGE_SELECTOR',
            'POSM_BIS_DATE_REMINDER' => 'ZENX_ATTRIBUTE_STOCK_BIS_DATE_REMINDER',
            'POSM_DUPLICATE_MODELNUMS' => 'ZENX_ATTRIBUTE_STOCK_DUPLICATE_MODELS',
            'POSM_CART_DISPLAY_MODEL_NUMBERS' => 'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_MODEL',
        ];
        $posmValues = [];
        foreach ($posmMap as $posmKey => $zenxKey) {
            $r = $db->Execute("SELECT configuration_value FROM " . $configTable
                . " WHERE configuration_key = '" . $posmKey . "' LIMIT 1");
            if (!$r->EOF) {
                $posmValues[$zenxKey] = (string)$r->fields['configuration_value'];
            }
        }
        // Reuse the existing group on upgrade/reinstall: the core helper
        // does not look the group up by title, so calling it blindly
        // would create a duplicate group on every run.
        $existingGroup = $db->Execute("SELECT configuration_group_id FROM " . $groupTable
            . " WHERE configuration_group_title = 'zenX Attribute Stock'"
            . " ORDER BY configuration_group_id LIMIT 1");
        $groupId = !$existingGroup->EOF
            ? (int)$existingGroup->fields['configuration_group_id']
            : $this->zenxAddConfigurationGroup([
                'configuration_group_title' => 'zenX Attribute Stock',
                'configuration_group_description' => 'Variant (attribute combination) stock manager',
                'visible' => 1,
            ]);
        $bool = "zen_cfg_select_option(['true', 'false'], ";
        $settings = [
            'ZENX_ATTRIBUTE_STOCK_ENABLED' => ['zenX Attribute Stock Enabled', 'true',
                'Master switch. When off, editing is blocked (settings stay reachable).', $bool],
            'ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD' => ['Low-Stock Threshold', '5',
                'Variants above zero and at or below this quantity count as low stock.', null],
            'ZENX_ATTRIBUTE_STOCK_BIS_DATE_REMINDER' => ['Back-in-Stock Date Reminder (Days)', '0',
                'Warn when a [date] out-of-stock label date is within this many days or overdue. 0 = reminder off.', null],
            'ZENX_ATTRIBUTE_STOCK_DUPLICATE_MODELS' => ['Duplicate Model Numbers', 'report',
                'allow = allow duplicates, report = warn but save, disallow = block the save.',
                "zen_cfg_select_option(['allow', 'report', 'disallow'], "],
            'ZENX_ATTRIBUTE_STOCK_ROWS_PER_PAGE' => ['Rows Per Page', '50',
                'Variant rows shown per page in the manager (10-500).', null],
            'ZENX_ATTRIBUTE_STOCK_RESYNC_MODE' => ['Parent Resync Behaviour', 'manual',
                'manual = resync parent quantity only from the preview/confirm actions; '
                . 'after_edit = also resync automatically after every variant edit.',
                "zen_cfg_select_option(['manual', 'after_edit'], "],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_STOCK' => ['Show Variant Stock On Product Pages', 'false',
                'Storefront display option for the zenX catalog hooks.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_HIDE_OUT_OF_STOCK' => ['Hide Out-Of-Stock Variant Choices', 'false',
                'Remove attribute values whose variant quantity is zero or below.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_DEPENDENT_ATTRIBUTES' => ['Dependent Attribute Choices', 'true',
                'Narrow later attribute choices to combinations that exist as variant rows.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_MODEL' => ['Show Variant Model', 'false',
                'Display the variant model/SKU on the product page and in dependent choices.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_HOOKS_ENABLED' => ['Storefront Hooks Enabled', 'true',
                'Master switch for the zenX storefront/admin hooks (variant decrement, dependent attributes, stock messages). Stands down automatically while legacy POSM is enabled.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_DECREMENT' => ['Decrement Variant Stock On Orders', 'true',
                'On order creation decrement the chosen variant and resync the parent quantity to the variant sum. Off = core parent-only decrement.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_PLEASE_CHOOSE' => ['Dependent Attributes: Please Choose', 'true',
                'Start dependent dropdowns on an empty Please Choose entry.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_QTY' => ['Show Variant Quantity In Stock Message', 'false',
                'Include the variant quantity in the in-stock message.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_IN_STOCK_MESSAGE' => ['Show In-Stock Message', 'false',
                'Append the variant stock message to ordered product names.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES' => ['Stock Messages', 'Neither',
                'Where variant stock messages are appended to product names.',
                "zen_cfg_select_option(['Neither', 'Store Only', 'Admin Only', 'Both'], "],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_CART_MODEL' => ['Variant Model On Ordered Products', 'true',
                'Store the variant model/SKU as the ordered product model.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_MANAGED_TYPES' => ['Managed Option Types', '0,2',
                'Comma-separated option types forming variant combinations (0=dropdown, 2=radio, 3=checkbox).', null],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_TYPES' => ['Optional Option Types', '',
                'Comma-separated option types excluded from variant combinations.', null],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_NAMES' => ['Optional Option Names', '',
                'Comma-separated option IDs excluded from variant combinations.', null],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_UNMANAGED' => ['Show Unmanaged Options Status', 'true',
                'Show stock status for options that are not variant-managed.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_ATTRIBUTE_WRAPPER_SELECTOR' => ['Attribute Wrapper Selector', '',
                'CSS selector of the attributes wrapper (stock message anchor).', null],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_ATTRIBUTE_SELECTOR' => ['Attribute Selector', '.wrapperAttribsOptions',
                'CSS selector for an attribute block.', null],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_OPTION_NAME_SELECTOR' => ['Option Name Selector', '.optionName',
                'CSS selector for an option name label.', null],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_ATTRIBUTE_IMAGE_SELECTOR' => ['Attribute Image Selector', '.attribImg',
                'CSS selector for attribute images.', null],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_SWAP_IMAGE' => ['Swap Picture On Attribute Select', 'true',
                'Swap the main product picture to the variant picture, or the chosen attribute picture; restores the original picture when the choice has none.', $bool],
            'ZENX_ATTRIBUTE_STOCK_CATALOG_MAIN_IMAGE_SELECTOR' => ['Main Image Selector', '',
                'CSS selector of the main product picture. Blank = gallery first slide / product main image automatically.', null],
        ];
        $sort = 1;
        foreach ($settings as $key => [$title, $default, $description, $setFunction]) {
            $properties = [
                'configuration_title' => $title,
                'configuration_value' => $default,
                'configuration_description' => $description,
                'configuration_group_id' => $groupId,
                'sort_order' => $sort++,
            ];
            if ($setFunction !== null) $properties['set_function'] = $setFunction;
            $this->zenxAddConfigurationKey($key, $properties);
        }
        // Keep every zenX key in the one group (self-heals split groups
        // left by earlier installer runs).
        $db->Execute("UPDATE " . $configTable
            . " SET configuration_group_id = " . (int)$groupId
            . " WHERE configuration_key LIKE 'ZENX_ATTRIBUTE_STOCK_%'");
        foreach ($posmValues as $key => $value) {
            if (!isset($settings[$key])) continue;
            // Do not override a zenX value the store already changed from
            // the shipped default on a previous zenX install: only fill
            // keys that still hold the default.
            $cur = $db->Execute("SELECT configuration_value FROM " . $configTable
                . " WHERE configuration_key = '" . zen_db_input($key) . "' LIMIT 1");
            if (!$cur->EOF && (string)$cur->fields['configuration_value'] === (string)$settings[$key][1]) {
                $db->Execute("UPDATE " . $configTable
                    . " SET configuration_value = '" . zen_db_input($value) . "', last_modified = NOW()"
                    . " WHERE configuration_key = '" . zen_db_input($key) . "'");
            }
        }
        foreach ($legacyValues as $key => $value) {
            if (!isset($settings[$key])) continue;
            $db->Execute("UPDATE " . $configTable
                . " SET configuration_value = '" . zen_db_input($value) . "', last_modified = NOW()"
                . " WHERE configuration_key = '" . zen_db_input($key) . "'");
        }
        if ($legacyValues) {
            $db->Execute("DELETE FROM " . $configTable
                . " WHERE configuration_key LIKE 'ZENX_POSM_%'");
            $db->Execute("DELETE FROM " . $groupTable
                . " WHERE configuration_group_title = 'zenX POSM'");
            $db->Execute("DELETE FROM {$p}admin_pages_to_profiles"
                . " WHERE page_key = 'catalogZenxPosm'");
            $db->Execute("DELETE FROM {$p}admin_pages WHERE page_key = 'catalogZenxPosm'");
        }
    }

    private function registerAdminPage(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('catalogZenxAttributeStock')) {
                zen_register_admin_page('catalogZenxAttributeStock', 'BOX_CATALOG_ZENX_ATTRIBUTE_STOCK',
                    'FILENAME_ZENX_ATTRIBUTE_STOCK', '', 'catalog', 'Y', 23);
            }
        } else {
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('catalogZenxAttributeStock','BOX_CATALOG_ZENX_ATTRIBUTE_STOCK','FILENAME_ZENX_ATTRIBUTE_STOCK','','catalog','Y',23)");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (1, 'catalogZenxAttributeStock')");
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (2, 'catalogZenxAttributeStock')");
    }

    /**
     * Delete the other POSM installs this module replaces: legacy POSM
     * plugin trees (all version folders), plugin_control rows, admin
     * page registrations and POSM configuration keys. Exact known
     * identifiers only; variant-stock tables/data are never touched.
     * Idempotent: a clean no-op when no POSM is present. Removals are
     * logged to logs/zenx-attribute-stock-installer.log.
     */
    private function removeOtherPosms(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $removed = [];

        // Admin pages (exact page keys registered by legacy POSM).
        $pageKeys = ['configOptionsStock', 'catalogOptionsStock',
            'catalogOptionsStockViewAll', 'reportsOptionsStock',
            'localizationOptionsStock', 'convertSBA2POSM',
            'toolsOptionsStockDupModels'];
        foreach ($pageKeys as $pageKey) {
            $r = $db->Execute("SELECT page_key FROM {$p}admin_pages"
                . " WHERE page_key = '" . $pageKey . "' LIMIT 1");
            if (!$r->EOF) {
                $removed[] = 'admin_page:' . $pageKey;
            }
            $db->Execute("DELETE FROM {$p}admin_pages_to_profiles"
                . " WHERE page_key = '" . $pageKey . "'");
            $db->Execute("DELETE FROM {$p}admin_pages"
                . " WHERE page_key = '" . $pageKey . "'");
        }

        // Configuration keys (exact POSM keys; values already carried).
        $configKeys = ['POSM_ENABLE', 'POSM_DUPLICATE_MODELNUMS',
            'POSM_DIVIDER_COLOR', 'POSM_STOCK_REORDER_LEVEL',
            'POSM_BIS_DATE_REMINDER', 'POSM_OPTIONS_TYPES_TO_MANAGE',
            'POSM_OPTIONAL_OPTION_TYPES_LIST', 'POSM_OPTIONAL_OPTION_NAMES_LIST',
            'POSM_SHOW_STOCK_MESSAGES', 'POSM_SHOW_UNMANAGED_OPTIONS_STATUS',
            'POSM_SHOW_IN_STOCK_MESSAGE', 'POSM_ADMIN_MODEL_WIDTH',
            'POSM_DEPENDENT_ATTRS_ENABLE', 'POSM_DEPENDENT_ATTRS_PLEASE_CHOOSE',
            'POSM_DEPENDENT_ATTRS_SHOW_MODEL', 'POSM_DEPENDENT_ATTRS_STOCK_STATUS',
            'POSM_DEPENDENT_ATTRS_STOCK_STATUS_QTY',
            'POSM_ATTRIBUTE_WRAPPER_SELECTOR', 'POSM_ATTRIBUTE_SELECTOR',
            'POSM_OPTION_NAME_SELECTOR', 'POSM_ATTRIBUTE_IMAGE_SELECTOR',
            'POSM_USE_MINIFIED_JSCRIPT', 'POSM_VIEW_ALL_MODEL_UPDATE',
            'POSM_MAX_PRODUCTS_VIEW_ALL', 'POSM_CART_DISPLAY_MODEL_NUMBERS',
            'POSM_ENABLE_DEBUG'];
        foreach ($configKeys as $configKey) {
            $r = $db->Execute("SELECT configuration_key FROM {$p}configuration"
                . " WHERE configuration_key = '" . $configKey . "' LIMIT 1");
            if (!$r->EOF) {
                $removed[] = 'config:' . $configKey;
            }
            $db->Execute("DELETE FROM {$p}configuration"
                . " WHERE configuration_key = '" . $configKey . "'");
        }
        $groupTitle = "Products' Options' Stock Manager";
        $r = $db->Execute("SELECT configuration_group_id FROM {$p}configuration_group"
            . " WHERE configuration_group_title = '" . zen_db_input($groupTitle) . "'");
        while (!$r->EOF) {
            $gid = (int)$r->fields['configuration_group_id'];
            $left = $db->Execute("SELECT COUNT(*) AS c FROM {$p}configuration"
                . " WHERE configuration_group_id = $gid");
            if ($left->EOF || (int)$left->fields['c'] === 0) {
                $db->Execute("DELETE FROM {$p}configuration_group"
                    . " WHERE configuration_group_id = $gid");
                $removed[] = 'config_group:' . $gid;
            }
            $r->MoveNext();
        }

        // Plugin registration rows.
        foreach (['plugin_control_versions', 'plugin_control'] as $table) {
            $exists = $db->Execute("SHOW TABLES LIKE '{$p}{$table}'");
            if ($exists->EOF) {
                continue;
            }
            $r = $db->Execute("SELECT unique_key FROM {$p}{$table}"
                . " WHERE unique_key = 'POSM' LIMIT 1");
            if (!$r->EOF) {
                $removed[] = $table . ':POSM';
            }
            $db->Execute("DELETE FROM {$p}{$table} WHERE unique_key = 'POSM'");
        }

        // Plugin trees: zc_plugins/POSM only, verified by manifest name
        // where a manifest exists, never following symlinks out of
        // zc_plugins, and never this plugin's own tree.
        $catalogDir = defined('DIR_FS_CATALOG') ? DIR_FS_CATALOG : '';
        if ($catalogDir !== '') {
            $pluginsDir = realpath($catalogDir . 'zc_plugins');
            $posmDir = $catalogDir . 'zc_plugins/POSM';
            if ($pluginsDir !== false && is_dir($posmDir) && !is_link($posmDir)) {
                $real = realpath($posmDir);
                if ($real !== false && dirname($real) === $pluginsDir
                    && basename($real) === 'POSM') {
                    $verified = true;
                    foreach (glob($real . '/*/manifest.php') ?: [] as $manifest) {
                        $text = (string)@file_get_contents($manifest);
                        if (!str_contains($text, "Options' Stock")
                            && !str_contains($text, 'Options Stock')) {
                            $verified = false;
                        }
                    }
                    if ($verified && $this->deleteTree($real)) {
                        $removed[] = 'tree:zc_plugins/POSM';
                    } elseif (!$verified) {
                        $removed[] = 'tree-skipped-unverified:zc_plugins/POSM';
                    } else {
                        $removed[] = 'tree-delete-failed:zc_plugins/POSM';
                    }
                }
            }
        }

        if ($removed) {
            $line = date('Y-m-d H:i:s') . ' zenX Attribute Stock installer'
                . ' removed other POSM installs: ' . implode(', ', $removed)
                . ' (variant-stock tables/data preserved)' . "\n";
            $logDir = defined('DIR_FS_LOGS') ? DIR_FS_LOGS : $catalogDir . 'logs/';
            @file_put_contents(rtrim($logDir, '/') . '/zenx-attribute-stock-installer.log',
                $line, FILE_APPEND);
        }
    }

    private function deleteTree(string $dir): bool
    {
        $items = scandir($dir);
        if ($items === false) {
            return false;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                if (!$this->deleteTree($path)) {
                    return false;
                }
            } elseif (!@unlink($path)) {
                return false;
            }
        }
        return @rmdir($dir);
    }

    /**
     * Remove the nine dynamic-price settings v1.2.0 created in this
     * plugin, once the standalone zenX Dynamic Price Updater is
     * installed (its installer carries the values into ZENX_DPU_*).
     * If the standalone is not installed yet, leave them: they are
     * harmless here and it can still carry them when installed.
     * The picture settings stay in Attribute Stock.
     */
    private function removeDynamicPriceKeys(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $standalone = $db->Execute("SELECT configuration_key FROM " . $configTable
            . " WHERE configuration_key = 'ZENX_DPU_ENABLED' LIMIT 1");
        if ($standalone->EOF) {
            return;
        }
        $keys = ['ZENX_ATTRIBUTE_STOCK_CATALOG_DYNAMIC_PRICE',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_UPDATE_MODEL',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_UPDATE_QTY',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_PRICE_SELECTOR',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_SECOND_PRICE_SELECTOR',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_MODEL_SELECTOR',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_WEIGHT_SELECTOR',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_DYNAMIC_SHOW_LOADING',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_DYNAMIC_SHOW_CURRENCY'];
        $removed = [];
        foreach ($keys as $key) {
            $r = $db->Execute("SELECT configuration_key FROM " . $configTable
                . " WHERE configuration_key = '" . $key . "' LIMIT 1");
            if (!$r->EOF) {
                $removed[] = $key;
            }
            $db->Execute("DELETE FROM " . $configTable
                . " WHERE configuration_key = '" . $key . "'");
        }
        if ($removed) {
            $catalogDir = defined('DIR_FS_CATALOG') ? DIR_FS_CATALOG : '';
            $logDir = defined('DIR_FS_LOGS') ? DIR_FS_LOGS : $catalogDir . 'logs/';
            @file_put_contents(rtrim($logDir, '/') . '/zenx-attribute-stock-installer.log',
                date('Y-m-d H:i:s') . ' zenX Attribute Stock v1.2.1 removed dynamic-price'
                . ' settings now owned by zenX Dynamic Price Updater: '
                . implode(', ', $removed) . "\n", FILE_APPEND);
        }
    }

    protected function executeInstall()
    {
        $this->ensureTables();
        $this->installSettings();
        $this->removeDynamicPriceKeys();
        $this->removeOtherPosms();
        $this->registerAdminPage();
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->ensureTables();
        $this->installSettings();
        $this->removeDynamicPriceKeys();
        $this->removeOtherPosms();
        $this->registerAdminPage();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['catalogZenxAttributeStock']);
        } else {
            $db->Execute("DELETE FROM " . $p . "admin_pages WHERE page_key = 'catalogZenxAttributeStock'");
        }
        $db->Execute("DELETE FROM " . $p . "admin_pages_to_profiles WHERE page_key = 'catalogZenxAttributeStock'");
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP : $p . 'configuration_group';
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'ZENX_ATTRIBUTE_STOCK_%'");
        $db->Execute("DELETE FROM " . $groupTable . " WHERE configuration_group_title = 'zenX Attribute Stock'");
        // Variant-stock tables and data are intentionally never dropped:
        // other tools (POS, order editing, inventory) depend on them.
        parent::executeUninstall();
    }
}
