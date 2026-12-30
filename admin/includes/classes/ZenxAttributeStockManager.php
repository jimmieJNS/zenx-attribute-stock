<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Attribute Stock manager — variant (attribute-combination) stock.
 *
 * Original zenX code. Reads and writes the long-standing
 * products_options_stock / products_options_stock_attributes tables so
 * other tools that use those tables (POS, order editing, inventory
 * importers) keep working unchanged. No schema changes are made.
 *
 * A variant row (pos_id) belongs to a product, carries its own quantity
 * model/SKU and barcode, and is keyed to one or more option/value pairs in the
 * attributes table. pos_hash is md5 of the product id followed by each
 * option id and value id concatenated (pairs ordered by option id),
 * matching the hash already stored in existing rows.
 */
class ZenxAttributeStockManager
{
    public const VERSION = 'v1.3.1';

    public static function e($v): string
    {
        // Option/product names are often stored entity-encoded (e.g.
        // 1/16&quot;). Decode first, then escape exactly once, so the
        // admin shows 1/16" instead of the literal &quot; — while any
        // stored markup still renders as inert text.
        return htmlspecialchars(
            html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ENT_QUOTES, 'UTF-8');
    }

    /** Decode stored entities for plain-text contexts (CSV, labels). */
    public static function plain($v): string
    {
        return html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function p(): string
    {
        return defined('DB_PREFIX') ? DB_PREFIX : '';
    }

    private static function langId(): int
    {
        return isset($_SESSION['languages_id']) ? max(1, (int)$_SESSION['languages_id']) : 1;
    }

    /** Please Choose / Please Select placeholder value (not a real variant). */
    public static function isPlaceholderValueName($name): bool
    {
        $name = trim(self::plain((string)$name));
        return (bool)preg_match('/^[^a-zA-Z]*please\s+(choose|select)\b/i', $name);
    }

    /** SQL: variant row $alias carries no placeholder attribute value. */
    private static function noPlaceholderSql(string $alias = 'pos'): string
    {
        $p = self::p();
        $lang = self::langId();
        return "NOT EXISTS (SELECT 1 FROM {$p}products_options_stock_attributes zposa"
            . " JOIN {$p}products_options_values zpov"
            . " ON zpov.products_options_values_id = zposa.options_values_id"
            . " AND zpov.language_id = $lang"
            . " WHERE zposa.pos_id = $alias.pos_id"
            . " AND zpov.products_options_values_name REGEXP"
            . " '^[^a-zA-Z]*please[[:space:]]+(choose|select)([^a-zA-Z]|$)')";
    }

    /** Do these option/value pairs include a placeholder value? */
    public static function pairsContainPlaceholder(array $pairs): bool
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $pairs))));
        if (!$ids) return false;
        global $db;
        $r = $db->Execute("SELECT products_options_values_name FROM " . self::p()
            . "products_options_values WHERE language_id = " . self::langId()
            . " AND products_options_values_id IN (" . implode(',', $ids) . ")");
        while (!$r->EOF) {
            if (self::isPlaceholderValueName($r->fields['products_options_values_name'])) return true;
            $r->MoveNext();
        }
        return false;
    }

    /** Is this existing variant row a placeholder combination? */
    public static function variantIsPlaceholder(int $posId): bool
    {
        if ($posId <= 0) return false;
        global $db;
        $r = $db->Execute("SELECT pos.pos_id FROM " . self::p()
            . "products_options_stock pos WHERE pos.pos_id = $posId AND "
            . self::noPlaceholderSql('pos') . " LIMIT 1");
        return $r->EOF;
    }

    public static function tablesExist(): bool
    {
        global $db;
        $r = $db->Execute("SHOW TABLES LIKE '" . self::p() . "products_options_stock'");
        return !$r->EOF;
    }

    public static function setting(string $key, string $default = ''): string
    {
        if (defined($key)) return (string)constant($key);
        global $db;
        $r = $db->Execute("SELECT configuration_value FROM " . self::p() . "configuration"
            . " WHERE configuration_key = '" . zen_db_input($key) . "' LIMIT 1");
        return $r->EOF ? $default : (string)$r->fields['configuration_value'];
    }

    public static function boolSetting(string $key, bool $default): bool
    {
        $v = strtolower(self::setting($key, $default ? 'true' : 'false'));
        return in_array($v, ['true', '1', 'yes', 'on'], true);
    }

    public static function intSetting(string $key, int $default, int $min, int $max): int
    {
        return max($min, min($max, (int)self::setting($key, (string)$default)));
    }

    /** Is the legacy POSM plugin still enabled (it drives storefront hooks)? */
    public static function legacyPosmEnabled(): bool
    {
        global $db;
        $r = $db->Execute("SELECT status FROM " . self::p() . "plugin_control"
            . " WHERE unique_key = 'POSM' LIMIT 1");
        return !$r->EOF && (int)$r->fields['status'] === 1;
    }



    // ---------- out-of-stock labels (Define Labels parity) ----------
    // Display text lives in the long-standing
    // products_options_stock_names table (pos_name, per language) so
    // existing assignments (products_options_stock.pos_name_id) and any
    // other tool reading those tables keep working unchanged. The
    // internal label name + colour live in a small zenX side table
    // keyed by the same pos_name_id; it is created/seeded lazily and
    // by the installer, never by rewriting variant rows.

    public static function ensureLabelMeta(): void
    {
        global $db;
        static $done = false;
        if ($done) return;
        $done = true;
        $p = self::p();
        $db->Execute("CREATE TABLE IF NOT EXISTS {$p}zenx_attribute_stock_labels ("
            . " pos_name_id int(11) NOT NULL DEFAULT 0,"
            . " label_name varchar(64) NOT NULL DEFAULT '',"
            . " label_color varchar(7) NOT NULL DEFAULT '#b45309',"
            . " PRIMARY KEY (pos_name_id)) ENGINE=MyISAM");
        // Seed a meta row for every existing label definition so old
        // labels (e.g. Ships from Vendor) appear with a name/colour
        // without touching their assignments.
        $db->Execute("INSERT IGNORE INTO {$p}zenx_attribute_stock_labels"
            . " (pos_name_id, label_name, label_color)"
            . " SELECT pos_name_id, MIN(pos_name), '#b45309'"
            . " FROM {$p}products_options_stock_names GROUP BY pos_name_id");
    }

    public static function normaliseColor(string $color): string
    {
        $color = trim($color);
        return preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtolower($color) : '#b45309';
    }

    /** '' / invalid / placeholder all normalise to the no-date value. */
    public static function normaliseBisDate(?string $date): string
    {
        $date = trim((string)$date);
        if ($date === '' || $date === '0001-01-01' || $date === '0000-00-00') {
            return '0001-01-01';
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return '0001-01-01';
        }
        return $date;
    }

    public static function isRealBisDate(?string $date): bool
    {
        return self::normaliseBisDate($date) !== '0001-01-01';
    }

    /** Label text with [date] replaced by the variant's date (or removed). */
    public static function labelText(string $display, ?string $bisDate): string
    {
        $text = trim($display);
        if (str_contains($text, '[date]')) {
            $when = self::isRealBisDate($bisDate)
                ? date('M j, Y', strtotime(self::normaliseBisDate($bisDate))) : '';
            $text = trim(preg_replace('/\s+/', ' ', str_replace('[date]', $when, $text)));
            $text = rtrim($text, " \t-:·");
        }
        return $text;
    }

    /** All label definitions with assignment counts (current language). */
    public static function labels(): array
    {
        global $db;
        self::ensureLabelMeta();
        $p = self::p();
        $lang = self::langId();
        $r = $db->Execute(
            "SELECT n.pos_name_id, n.pos_name AS display_text,"
            . " COALESCE(NULLIF(m.label_name, ''), n.pos_name) AS label_name,"
            . " COALESCE(m.label_color, '#b45309') AS label_color,"
            . " (SELECT COUNT(*) FROM {$p}products_options_stock s"
            . "   WHERE s.pos_name_id = n.pos_name_id AND " . self::noPlaceholderSql('s') . ") AS assigned,"
            . " (SELECT COUNT(*) FROM {$p}products_options_stock s"
            . "   WHERE s.pos_name_id = n.pos_name_id AND s.products_quantity <= 0"
            . "   AND " . self::noPlaceholderSql('s') . ") AS assigned_out"
            . " FROM {$p}products_options_stock_names n"
            . " LEFT JOIN {$p}zenx_attribute_stock_labels m ON m.pos_name_id = n.pos_name_id"
            . " WHERE n.language_id = $lang ORDER BY n.pos_name_id");
        $rows = [];
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }

    public static function labelExists(int $labelId): bool
    {
        global $db;
        if ($labelId <= 0) return false;
        $r = $db->Execute("SELECT pos_name_id FROM " . self::p()
            . "products_options_stock_names WHERE pos_name_id = $labelId LIMIT 1");
        return !$r->EOF;
    }

    public static function defaultLabelId(): int
    {
        $labels = self::labels();
        return $labels ? (int)$labels[0]['pos_name_id'] : 1;
    }

    /** Create a label definition. Returns new pos_name_id or 0. */
    public static function createLabel(string $name, string $display, string $color): int
    {
        global $db;
        self::ensureLabelMeta();
        $p = self::p();
        $name = substr(trim($name), 0, 64);
        $display = substr(trim($display), 0, 64);
        if ($name === '' || $display === '') return 0;
        $r = $db->Execute("SELECT COALESCE(MAX(pos_name_id), 0) AS m FROM ("
            . " SELECT pos_name_id FROM {$p}products_options_stock_names"
            . " UNION SELECT pos_name_id FROM {$p}zenx_attribute_stock_labels"
            . " UNION SELECT pos_name_id FROM {$p}products_options_stock) t");
        $id = ($r->EOF ? 0 : (int)$r->fields['m']) + 1;
        $langs = $db->Execute("SELECT languages_id FROM {$p}languages ORDER BY languages_id");
        $langIds = [];
        while (!$langs->EOF) { $langIds[] = (int)$langs->fields['languages_id']; $langs->MoveNext(); }
        if (!$langIds) $langIds = [1];
        foreach ($langIds as $langId) {
            $db->Execute("INSERT INTO {$p}products_options_stock_names"
                . " (pos_name_id, language_id, pos_name) VALUES ($id, $langId, '"
                . zen_db_input($display) . "')");
        }
        $db->Execute("INSERT INTO {$p}zenx_attribute_stock_labels"
            . " (pos_name_id, label_name, label_color) VALUES ($id, '"
            . zen_db_input($name) . "', '" . self::normaliseColor($color) . "')");
        return $id;
    }

    public static function updateLabel(int $labelId, string $name, string $display, string $color): bool
    {
        global $db;
        self::ensureLabelMeta();
        $p = self::p();
        $name = substr(trim($name), 0, 64);
        $display = substr(trim($display), 0, 64);
        if ($labelId <= 0 || $name === '' || $display === '' || !self::labelExists($labelId)) {
            return false;
        }
        $lang = self::langId();
        $r = $db->Execute("SELECT pos_name_id FROM {$p}products_options_stock_names"
            . " WHERE pos_name_id = $labelId AND language_id = $lang LIMIT 1");
        if ($r->EOF) {
            $db->Execute("INSERT INTO {$p}products_options_stock_names"
                . " (pos_name_id, language_id, pos_name) VALUES ($labelId, $lang, '"
                . zen_db_input($display) . "')");
        } else {
            $db->Execute("UPDATE {$p}products_options_stock_names SET pos_name = '"
                . zen_db_input($display) . "' WHERE pos_name_id = $labelId AND language_id = $lang");
        }
        // Make sure every other language has a row (display text as the
        // starting translation) without overwriting existing ones.
        $db->Execute("INSERT IGNORE INTO {$p}products_options_stock_names"
            . " (pos_name_id, language_id, pos_name)"
            . " SELECT $labelId, languages_id, '" . zen_db_input($display) . "' FROM {$p}languages");
        $db->Execute("INSERT INTO {$p}zenx_attribute_stock_labels"
            . " (pos_name_id, label_name, label_color) VALUES ($labelId, '"
            . zen_db_input($name) . "', '" . self::normaliseColor($color) . "')"
            . " ON DUPLICATE KEY UPDATE label_name = VALUES(label_name),"
            . " label_color = VALUES(label_color)");
        return true;
    }

    /**
     * Delete a label definition. Refused while any variant uses it, and
     * refused for the last remaining label. Returns '' on success or a
     * reason string.
     */
    public static function deleteLabel(int $labelId): string
    {
        global $db;
        self::ensureLabelMeta();
        $p = self::p();
        if (!self::labelExists($labelId)) return 'That label no longer exists.';
        $r = $db->Execute("SELECT COUNT(*) AS c FROM {$p}products_options_stock"
            . " WHERE pos_name_id = $labelId");
        $used = $r->EOF ? 0 : (int)$r->fields['c'];
        if ($used > 0) {
            return 'That label is assigned to ' . number_format($used)
                . ' variant row(s) — reassign them first, then delete it.';
        }
        if (count(self::labels()) <= 1) {
            return 'That is the only label left — define another label before deleting it.';
        }
        $db->Execute("DELETE FROM {$p}products_options_stock_names WHERE pos_name_id = $labelId");
        $db->Execute("DELETE FROM {$p}zenx_attribute_stock_labels WHERE pos_name_id = $labelId");
        return '';
    }

    /** Assign one label to many variant rows. Returns rows updated. */
    public static function assignLabel(array $posIds, int $labelId): int
    {
        global $db;
        $ids = array_values(array_unique(array_filter(array_map('intval', $posIds))));
        if (!$ids || !self::labelExists($labelId)) return 0;
        $db->Execute("UPDATE " . self::p() . "products_options_stock"
            . " SET pos_name_id = $labelId, last_modified = NOW()"
            . " WHERE pos_id IN (" . implode(',', $ids) . ")");
        return count($ids);
    }

    /** Back-in-stock reminder period in days (0 = reminder off). */
    public static function bisReminderDays(): int
    {
        global $db;
        $r = $db->Execute("SELECT configuration_value FROM " . self::p() . "configuration"
            . " WHERE configuration_key = 'ZENX_ATTRIBUTE_STOCK_BIS_DATE_REMINDER' LIMIT 1");
        if (!$r->EOF) return max(0, min(3650, (int)$r->fields['configuration_value']));
        // Not set here yet: fall back to the legacy value if present.
        $r = $db->Execute("SELECT configuration_value FROM " . self::p() . "configuration"
            . " WHERE configuration_key = 'POSM_BIS_DATE_REMINDER' LIMIT 1");
        return $r->EOF ? 0 : max(0, min(3650, (int)$r->fields['configuration_value']));
    }

    /**
     * Variants whose [date] label date is in the reminder period:
     * a real back-in-stock date within the reminder days ahead, or
     * already past (imminent or overdue). With the
     * reminder off (0) this returns every variant carrying a real date
     * so the Labels tab can still show them.
     */
    public static function bisReminderRows(int $limit = 50): array
    {
        global $db;
        self::ensureLabelMeta();
        $p = self::p();
        $lang = self::langId();
        $days = self::bisReminderDays();
        $dateWhere = $days > 0
            ? "pos.pos_date <= DATE_ADD(CURDATE(), INTERVAL $days DAY)"
            : "pos.pos_date <= CURDATE()";
        $r = $db->Execute(
            "SELECT pos.pos_id, pos.products_id, pos.products_quantity, pos.pos_model,"
            . " pos.pos_name_id, pos.pos_date, pd.products_name, p.products_model,"
            . " n.pos_name AS display_text,"
            . " COALESCE(m.label_color, '#b45309') AS label_color,"
            . " GROUP_CONCAT(CONCAT(po.products_options_name, ': ', pov.products_options_values_name)"
            . "   ORDER BY posa.options_id SEPARATOR ' / ') AS variant_label"
            . " FROM {$p}products_options_stock pos"
            . " JOIN {$p}products_options_stock_names n ON n.pos_name_id = pos.pos_name_id"
            . "   AND n.language_id = $lang AND n.pos_name LIKE '%[date]%'"
            . " LEFT JOIN {$p}zenx_attribute_stock_labels m ON m.pos_name_id = pos.pos_name_id"
            . " LEFT JOIN {$p}products p ON p.products_id = pos.products_id"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = pos.products_id"
            . "   AND pd.language_id = $lang"
            . " LEFT JOIN {$p}products_options_stock_attributes posa ON posa.pos_id = pos.pos_id"
            . " LEFT JOIN {$p}products_options po ON po.products_options_id = posa.options_id"
            . "   AND po.language_id = $lang"
            . " LEFT JOIN {$p}products_options_values pov"
            . "   ON pov.products_options_values_id = posa.options_values_id AND pov.language_id = $lang"
            . " WHERE pos.pos_date > '0001-01-01' AND $dateWhere AND " . self::noPlaceholderSql('pos')
            . " GROUP BY pos.pos_id ORDER BY pos.pos_date, pos.pos_id LIMIT " . max(1, $limit));
        $rows = [];
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }

    public static function bisReminderCount(): int
    {
        global $db;
        $p = self::p();
        $lang = self::langId();
        $days = self::bisReminderDays();
        $dateWhere = $days > 0
            ? "pos.pos_date <= DATE_ADD(CURDATE(), INTERVAL $days DAY)"
            : "pos.pos_date <= CURDATE()";
        $r = $db->Execute("SELECT COUNT(*) AS c FROM {$p}products_options_stock pos"
            . " JOIN {$p}products_options_stock_names n ON n.pos_name_id = pos.pos_name_id"
            . "   AND n.language_id = $lang AND n.pos_name LIKE '%[date]%'"
            . " WHERE pos.pos_date > '0001-01-01' AND $dateWhere AND " . self::noPlaceholderSql('pos'));
        return $r->EOF ? 0 : (int)$r->fields['c'];
    }

    public static function stats(): array
    {
        global $db;
        $p = self::p();
        $threshold = self::intSetting('ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD', 5, 0, 100000);
        $one = static function (string $sql) use ($db): float {
            $r = $db->Execute($sql);
            return $r->EOF ? 0.0 : (float)array_values($r->fields)[0];
        };
        return [
            'variants' => (int)$one("SELECT COUNT(*) FROM {$p}products_options_stock pos WHERE " . self::noPlaceholderSql('pos')),
            'products' => (int)$one("SELECT COUNT(DISTINCT pos.products_id) FROM {$p}products_options_stock pos WHERE " . self::noPlaceholderSql('pos')),
            'units' => $one("SELECT COALESCE(SUM(pos.products_quantity),0) FROM {$p}products_options_stock pos WHERE " . self::noPlaceholderSql('pos')),
            'out' => (int)$one("SELECT COUNT(*) FROM {$p}products_options_stock pos WHERE pos.products_quantity <= 0 AND " . self::noPlaceholderSql('pos')),
            'low' => (int)$one("SELECT COUNT(*) FROM {$p}products_options_stock pos"
                . " WHERE pos.products_quantity > 0 AND pos.products_quantity <= $threshold AND " . self::noPlaceholderSql('pos')),
            'mismatches' => count(self::mismatches()),
            'no_variant_products' => (int)$one(
                "SELECT COUNT(*) FROM (SELECT DISTINCT pa.products_id FROM {$p}products_attributes pa"
                . " JOIN {$p}products_options_values pov ON pov.products_options_values_id = pa.options_values_id"
                . "   AND pov.language_id = " . self::langId()
                . "   AND pov.products_options_values_name NOT REGEXP '^[^a-zA-Z]*please[[:space:]]+(choose|select)([^a-zA-Z]|$)'"
                . " LEFT JOIN {$p}products_options_stock pos ON pos.products_id = pa.products_id"
                . "   AND " . self::noPlaceholderSql('pos')
                . " WHERE pos.pos_id IS NULL) t"),
        ];
    }

    public static function hasImageColumn(): bool
    {
        global $db;
        static $has = null;
        if ($has === null) {
            $r = $db->Execute("SHOW COLUMNS FROM " . self::p()
                . "products_options_stock LIKE 'pos_image'");
            $has = !$r->EOF;
        }
        return $has;
    }

    private static function variantSelect(): string
    {
        $p = self::p();
        $lang = self::langId();
        $image = self::hasImageColumn() ? 'pos.pos_image' : 'NULL AS pos_image';
        self::ensureLabelMeta();
        return "SELECT pos.pos_id, pos.products_id, pos.products_quantity, pos.pos_model, pos.pos_barcode, $image,"
            . " pos.pos_name_id, pos.pos_date, posn.pos_name AS oos_label,"
            . " COALESCE(NULLIF(zal.label_name, ''), posn.pos_name) AS oos_label_name,"
            . " COALESCE(zal.label_color, '#b45309') AS oos_label_color,"
            . " pos.last_modified, p.products_model, p.products_quantity AS parent_qty,"
            . " p.products_status, pd.products_name,"
            . " GROUP_CONCAT(CONCAT(po.products_options_name, ': ', pov.products_options_values_name)"
            . "   ORDER BY posa.options_id SEPARATOR ' / ') AS variant_label,"
            . " GROUP_CONCAT(CONCAT(posa.options_id, ':', posa.options_values_id)"
            . "   ORDER BY posa.options_id SEPARATOR ';') AS pairs"
            . " FROM {$p}products_options_stock pos"
            . " LEFT JOIN {$p}products p ON p.products_id = pos.products_id"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = pos.products_id"
            . "   AND pd.language_id = $lang"
            . " LEFT JOIN {$p}products_options_stock_attributes posa ON posa.pos_id = pos.pos_id"
            . " LEFT JOIN {$p}products_options po ON po.products_options_id = posa.options_id"
            . "   AND po.language_id = $lang"
            . " LEFT JOIN {$p}products_options_values pov"
            . "   ON pov.products_options_values_id = posa.options_values_id AND pov.language_id = $lang"
            . " LEFT JOIN {$p}products_options_stock_names posn"
            . "   ON posn.pos_name_id = pos.pos_name_id AND posn.language_id = $lang"
            . " LEFT JOIN {$p}zenx_attribute_stock_labels zal"
            . "   ON zal.pos_name_id = pos.pos_name_id";
    }

    /** WHERE fragments for variant search + filter (aliases pos/p/pd). */
    private static function variantWhere(string $q, string $filter): array
    {
        $threshold = self::intSetting('ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD', 5, 0, 100000);
        $where = [self::noPlaceholderSql('pos')];
        if ($q !== '') {
            $like = "'%" . zen_db_input($q) . "%'";
            $where[] = "(pd.products_name LIKE $like OR p.products_model LIKE $like"
                . " OR pos.pos_model LIKE $like OR pos.pos_barcode LIKE $like"
                . (self::hasImageColumn() ? " OR pos.pos_image LIKE $like" : "")
                . " OR pos.pos_name_id IN (SELECT pos_name_id FROM " . self::p()
                . "products_options_stock_names WHERE pos_name LIKE $like)"
                . " OR CAST(pos.products_id AS CHAR) = '"
                . zen_db_input($q) . "')";
        }
        switch ($filter) {
            case 'low':
                $where[] = "pos.products_quantity > 0 AND pos.products_quantity <= $threshold";
                break;
            case 'out':
                $where[] = "pos.products_quantity <= 0";
                break;
            case 'negative':
                $where[] = "pos.products_quantity < 0";
                break;
            case 'mismatch':
                $ids = array_map(static fn($m) => (int)$m['products_id'], self::mismatches());
                $where[] = $ids ? 'pos.products_id IN (' . implode(',', $ids) . ')' : '1 = 0';
                break;
            case 'bis':
                $where[] = "pos.pos_date > '0001-01-01' AND pos.pos_name_id IN"
                    . " (SELECT pos_name_id FROM " . self::p() . "products_options_stock_names"
                    . " WHERE pos_name LIKE '%[date]%')";
                break;
            case 'orphan':
                // Red "Product #N gone" rows: the product was deleted and
                // its variant row was left behind.
                $where[] = 'p.products_id IS NULL';
                break;
        }
        return $where;
    }

    private static function variantFrom(): string
    {
        $p = self::p();
        return " FROM {$p}products_options_stock pos"
            . " LEFT JOIN {$p}products p ON p.products_id = pos.products_id"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = pos.products_id"
            . "   AND pd.language_id = " . self::langId();
    }

    /** Counts for the filter chips, honouring the current search. */
    public static function variantFilterCounts(string $q): array
    {
        global $db;
        $threshold = self::intSetting('ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD', 5, 0, 100000);
        $where = self::variantWhere($q, 'all');
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $r = $db->Execute("SELECT COUNT(DISTINCT pos.pos_id) AS all_rows,"
            . " COALESCE(SUM(p.products_id IS NULL), 0) AS orphan_rows,"
            . " COALESCE(SUM(pos.products_quantity > 0"
            . "   AND pos.products_quantity <= $threshold), 0) AS low_rows,"
            . " COALESCE(SUM(pos.products_quantity <= 0), 0) AS out_rows"
            . self::variantFrom() . $whereSql);
        if ($r->EOF) return ['all' => 0, 'orphan' => 0, 'low' => 0, 'out' => 0];
        return ['all' => (int)$r->fields['all_rows'],
            'orphan' => (int)$r->fields['orphan_rows'],
            'low' => (int)$r->fields['low_rows'],
            'out' => (int)$r->fields['out_rows']];
    }

    /** Every pos_id matching search + filter (select-all-matching). */
    public static function variantIds(string $q, string $filter): array
    {
        global $db;
        $where = self::variantWhere($q, $filter);
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $r = $db->Execute("SELECT DISTINCT pos.pos_id" . self::variantFrom()
            . $whereSql . " ORDER BY pos.pos_id");
        $ids = [];
        while (!$r->EOF) {
            $ids[] = (int)$r->fields['pos_id'];
            $r->MoveNext();
        }
        return $ids;
    }

    /**
     * Orphan cleanup preview: variant rows whose product no longer
     * exists. Returns row/product/attribute-row counts, units, and the
     * deleted product ids involved.
     */
    public static function orphanPreview(): array
    {
        global $db;
        $p = self::p();
        $r = $db->Execute("SELECT COUNT(*) AS rows_count,"
            . " COUNT(DISTINCT pos.products_id) AS products_count,"
            . " COALESCE(SUM(pos.products_quantity), 0) AS units"
            . " FROM {$p}products_options_stock pos"
            . " LEFT JOIN {$p}products pr ON pr.products_id = pos.products_id"
            . " WHERE pr.products_id IS NULL AND " . self::noPlaceholderSql('pos'));
        $preview = ['rows' => 0, 'products' => 0, 'units' => 0.0,
            'attribute_rows' => 0, 'product_ids' => []];
        if (!$r->EOF) {
            $preview['rows'] = (int)$r->fields['rows_count'];
            $preview['products'] = (int)$r->fields['products_count'];
            $preview['units'] = (float)$r->fields['units'];
        }
        $r = $db->Execute("SELECT COUNT(*) AS c"
            . " FROM {$p}products_options_stock_attributes posa"
            . " JOIN {$p}products_options_stock pos ON pos.pos_id = posa.pos_id"
            . " LEFT JOIN {$p}products pr ON pr.products_id = pos.products_id"
            . " WHERE pr.products_id IS NULL AND " . self::noPlaceholderSql('pos'));
        if (!$r->EOF) $preview['attribute_rows'] = (int)$r->fields['c'];
        $r = $db->Execute("SELECT DISTINCT pos.products_id"
            . " FROM {$p}products_options_stock pos"
            . " LEFT JOIN {$p}products pr ON pr.products_id = pos.products_id"
            . " WHERE pr.products_id IS NULL AND " . self::noPlaceholderSql('pos') . " ORDER BY pos.products_id LIMIT 50");
        while (!$r->EOF) {
            $preview['product_ids'][] = (int)$r->fields['products_id'];
            $r->MoveNext();
        }
        return $preview;
    }

    private static function sqlValue($v): string
    {
        if ($v === null) return 'NULL';
        return "'" . str_replace(['\\', "'", "\0", "\n", "\r"],
            ['\\\\', "\\'", '\\0', '\\n', '\\r'], (string)$v) . "'";
    }

    /**
     * Delete every orphaned variant row (product gone), after writing a
     * restorable SQL backup of both variant tables' orphan rows to the
     * logs folder. Aborts (deletes nothing) if the backup cannot be
     * written. Returns [deleted_rows, backup_filename].
     */
    public static function deleteOrphans(): array
    {
        global $db;
        $p = self::p();
        $ids = self::variantIds('', 'orphan');
        if (!$ids) return [0, ''];
        $logDir = defined('DIR_FS_LOGS') ? DIR_FS_LOGS
            : ((defined('DIR_FS_CATALOG') ? DIR_FS_CATALOG : '') . 'logs/');
        $logDir = rtrim($logDir, '/') . '/';
        $file = 'zenx-attribute-stock-orphans-' . date('Ymd-His') . '.sql';
        $path = $logDir . $file;
        $lines = ['-- zenX Attribute Stock orphan cleanup backup ' . date('Y-m-d H:i:s'),
            '-- ' . count($ids) . ' variant row(s) whose product no longer exists.',
            '-- Restore with: mysql <database> < ' . $file, ''];
        foreach (['products_options_stock', 'products_options_stock_attributes'] as $table) {
            $cols = [];
            $r = $db->Execute("SHOW COLUMNS FROM {$p}{$table}");
            while (!$r->EOF) {
                $cols[] = (string)$r->fields['Field'];
                $r->MoveNext();
            }
            foreach (array_chunk($ids, 200) as $chunk) {
                $r = $db->Execute("SELECT * FROM {$p}{$table}"
                    . " WHERE pos_id IN (" . implode(',', $chunk) . ") ORDER BY pos_id");
                while (!$r->EOF) {
                    $values = [];
                    foreach ($cols as $col) $values[] = self::sqlValue($r->fields[$col] ?? null);
                    $lines[] = "INSERT IGNORE INTO {$p}{$table} (`"
                        . implode('`, `', $cols) . "`) VALUES ("
                        . implode(', ', $values) . ");";
                    $r->MoveNext();
                }
            }
        }
        $written = @file_put_contents($path, implode("\n", $lines) . "\n");
        if ($written === false || $written < 1 || !is_file($path)) {
            return [0, ''];
        }
        @chmod($path, 0640);
        // Re-check still-orphaned ids right before deleting, materialised
        // in PHP (no same-table subquery deletes on MyISAM).
        $still = self::variantIds('', 'orphan');
        foreach (array_chunk($still, 200) as $chunk) {
            $in = implode(',', $chunk);
            $db->Execute("DELETE FROM {$p}products_options_stock_attributes"
                . " WHERE pos_id IN ($in)");
            $db->Execute("DELETE FROM {$p}products_options_stock"
                . " WHERE pos_id IN ($in)");
        }
        $remaining = count(self::variantIds('', 'orphan'));
        return [max(0, count($ids) - $remaining), $file];
    }

    /** Variant rows with search + filter. Returns [rows, total]. */
    public static function variants(string $q, string $filter, int $page, int $perPage): array
    {
        global $db;
        $p = self::p();
        $where = self::variantWhere($q, $filter);
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $count = $db->Execute("SELECT COUNT(DISTINCT pos.pos_id) AS c"
            . " FROM {$p}products_options_stock pos"
            . " LEFT JOIN {$p}products p ON p.products_id = pos.products_id"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = pos.products_id"
            . "   AND pd.language_id = " . self::langId() . $whereSql);
        $total = $count->EOF ? 0 : (int)$count->fields['c'];
        $offset = max(0, ($page - 1) * $perPage);
        $r = $db->Execute(self::variantSelect() . $whereSql
            . " GROUP BY pos.pos_id ORDER BY pd.products_name, pos.pos_model, pos.pos_id"
            . " LIMIT $perPage OFFSET $offset");
        $rows = [];
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        return [$rows, $total];
    }

    /** Products that have attributes but no variant rows at all. */
    public static function productsWithoutVariants(string $q, int $limit = 200): array
    {
        global $db;
        $p = self::p();
        $lang = self::langId();
        $where = '';
        if ($q !== '') {
            $like = "'%" . zen_db_input($q) . "%'";
            $where = " AND (pd.products_name LIKE $like OR p.products_model LIKE $like)";
        }
        $r = $db->Execute(
            "SELECT p.products_id, p.products_model, p.products_quantity, pd.products_name,"
            . " COUNT(DISTINCT pa.products_attributes_id) AS attr_count,"
            . " COUNT(DISTINCT pa.options_id) AS option_count"
            . " FROM {$p}products p"
            . " JOIN {$p}products_attributes pa ON pa.products_id = p.products_id"
            . " JOIN {$p}products_options_values pov ON pov.products_options_values_id = pa.options_values_id"
            . "   AND pov.language_id = $lang"
            . "   AND pov.products_options_values_name NOT REGEXP '^[^a-zA-Z]*please[[:space:]]+(choose|select)([^a-zA-Z]|$)'"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = p.products_id"
            . "   AND pd.language_id = $lang"
            . " LEFT JOIN {$p}products_options_stock pos ON pos.products_id = p.products_id"
            . "   AND " . self::noPlaceholderSql('pos')
            . " WHERE pos.pos_id IS NULL $where"
            . " GROUP BY p.products_id ORDER BY pd.products_name LIMIT $limit");
        $rows = [];
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        return $rows;
    }

    public static function product(int $productsId): ?array
    {
        global $db;
        $p = self::p();
        $lang = self::langId();
        $r = $db->Execute(
            "SELECT p.products_id, p.products_model, p.products_quantity, p.products_status,"
            . " pd.products_name,"
            . " (SELECT COALESCE(SUM(pos.products_quantity),0) FROM {$p}products_options_stock pos"
            . "   WHERE pos.products_id = p.products_id AND " . self::noPlaceholderSql('pos') . ") AS variant_sum,"
            . " (SELECT COUNT(*) FROM {$p}products_options_stock pos"
            . "   WHERE pos.products_id = p.products_id AND " . self::noPlaceholderSql('pos') . ") AS variant_count"
            . " FROM {$p}products p"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = p.products_id"
            . "   AND pd.language_id = $lang"
            . " WHERE p.products_id = $productsId LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    public static function productVariants(int $productsId): array
    {
        global $db;
        $r = $db->Execute(self::variantSelect()
            . " WHERE pos.products_id = $productsId AND " . self::noPlaceholderSql('pos') . " GROUP BY pos.pos_id"
            . " ORDER BY variant_label, pos.pos_model, pos.pos_id");
        $rows = [];
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        return $rows;
    }

    /** Attribute options/values assigned to a product, grouped by option. */
    public static function productAttributeOptions(int $productsId): array
    {
        global $db;
        $p = self::p();
        $lang = self::langId();
        $r = $db->Execute(
            "SELECT pa.options_id, po.products_options_name, pa.options_values_id,"
            . " pov.products_options_values_name"
            . " FROM {$p}products_attributes pa"
            . " LEFT JOIN {$p}products_options po ON po.products_options_id = pa.options_id"
            . "   AND po.language_id = $lang"
            . " LEFT JOIN {$p}products_options_values pov"
            . "   ON pov.products_options_values_id = pa.options_values_id AND pov.language_id = $lang"
            . " WHERE pa.products_id = $productsId"
            . " ORDER BY po.products_options_sort_order, pa.options_id,"
            . "   pa.products_options_sort_order, pov.products_options_values_name");
        $options = [];
        while (!$r->EOF) {
            if (self::isPlaceholderValueName($r->fields['products_options_values_name'])) {
                $r->MoveNext();
                continue;
            }
            $oid = (int)$r->fields['options_id'];
            if (!isset($options[$oid])) {
                $options[$oid] = ['name' => (string)$r->fields['products_options_name'], 'values' => []];
            }
            $options[$oid]['values'][(int)$r->fields['options_values_id']]
                = (string)$r->fields['products_options_values_name'];
            $r->MoveNext();
        }
        return $options;
    }

    public static function hashFor(int $productsId, array $pairs): string
    {
        ksort($pairs);
        $s = (string)$productsId;
        foreach ($pairs as $optionId => $valueId) {
            $s .= (int)$optionId . (int)$valueId;
        }
        return md5($s);
    }

    /** Existing variant pos_id for an exact option/value combination, or 0. */
    public static function findVariant(int $productsId, array $pairs): int
    {
        global $db;
        $p = self::p();
        $r = $db->Execute("SELECT pos_id FROM {$p}products_options_stock"
            . " WHERE products_id = $productsId AND pos_hash = '"
            . self::hashFor($productsId, $pairs) . "' LIMIT 1");
        return $r->EOF ? 0 : (int)$r->fields['pos_id'];
    }

    /** SQL fragment for label/date columns (only when supplied). */
    private static function labelDateSql(?int $labelId, ?string $bisDate): string
    {
        $sql = '';
        if ($labelId !== null && $labelId > 0 && self::labelExists($labelId)) {
            $sql .= ", pos_name_id = $labelId";
        }
        if ($bisDate !== null) {
            $sql .= ", pos_date = '" . self::normaliseBisDate($bisDate) . "'";
        }
        return $sql;
    }

    public static function updateVariant(int $posId, float $qty, string $model, string $barcode = '', ?string $image = null, ?int $labelId = null, ?string $bisDate = null): bool
    {
        global $db;
        $p = self::p();
        $model = substr(trim($model), 0, 32);
        $barcode = substr(trim($barcode), 0, 128);
        $imageSql = '';
        if ($image !== null && self::hasImageColumn()) {
            $image = substr(trim($image), 0, 255);
            $imageSql = ", pos_image = "
                . ($image === '' ? 'NULL' : "'" . zen_db_input($image) . "'");
        }
        $db->Execute("UPDATE {$p}products_options_stock"
            . " SET products_quantity = " . (float)$qty
            . ", pos_model = " . ($model === '' ? 'NULL' : "'" . zen_db_input($model) . "'")
            . ", pos_barcode = " . ($barcode === '' ? 'NULL' : "'" . zen_db_input($barcode) . "'")
            . $imageSql
            . self::labelDateSql($labelId, $bisDate)
            . ", last_modified = NOW() WHERE pos_id = $posId");
        return true;
    }

    public static function addVariant(int $productsId, array $pairs, float $qty, string $model, string $barcode = '', string $image = '', int $labelId = 0, string $bisDate = ''): int
    {
        global $db;
        $p = self::p();
        if (!$pairs || self::pairsContainPlaceholder($pairs) || self::findVariant($productsId, $pairs) > 0) return 0;
        $model = substr(trim($model), 0, 32);
        $barcode = substr(trim($barcode), 0, 128);
        $image = substr(trim($image), 0, 255);
        $imageCol = self::hasImageColumn() ? ', pos_image' : '';
        $imageVal = self::hasImageColumn()
            ? ', ' . ($image === '' ? 'NULL' : "'" . zen_db_input($image) . "'") : '';
        $db->Execute("INSERT INTO {$p}products_options_stock"
            . " (products_id, pos_name_id, products_quantity, pos_hash, pos_model, pos_barcode$imageCol, pos_date, last_modified)"
            . " VALUES ($productsId, " . ($labelId > 0 && self::labelExists($labelId) ? $labelId : self::defaultLabelId()) . ", " . (float)$qty . ", '"
            . self::hashFor($productsId, $pairs) . "', "
            . ($model === '' ? 'NULL' : "'" . zen_db_input($model) . "'") . ", "
            . ($barcode === '' ? 'NULL' : "'" . zen_db_input($barcode) . "'")
            . $imageVal
            . ", '" . self::normaliseBisDate($bisDate) . "', NOW())");
        $posId = (int)$db->insert_ID();
        foreach ($pairs as $optionId => $valueId) {
            $db->Execute("INSERT INTO {$p}products_options_stock_attributes"
                . " (pos_id, products_id, options_id, options_values_id)"
                . " VALUES ($posId, $productsId, " . (int)$optionId . ", " . (int)$valueId . ")");
        }
        return $posId;
    }

    public static function deleteVariant(int $posId): void
    {
        global $db;
        $p = self::p();
        $db->Execute("DELETE FROM {$p}products_options_stock_attributes WHERE pos_id = $posId");
        $db->Execute("DELETE FROM {$p}products_options_stock WHERE pos_id = $posId");
    }

    public static function variantProductId(int $posId): int
    {
        global $db;
        $r = $db->Execute("SELECT products_id FROM " . self::p() . "products_options_stock"
            . " WHERE pos_id = $posId LIMIT 1");
        return $r->EOF ? 0 : (int)$r->fields['products_id'];
    }

    /** Set parent quantity to the sum of its variants. Returns [before, after]. */
    public static function resyncProduct(int $productsId): array
    {
        global $db;
        $p = self::p();
        $r = $db->Execute("SELECT products_quantity FROM {$p}products"
            . " WHERE products_id = $productsId LIMIT 1");
        if ($r->EOF) return [0.0, 0.0];
        $before = (float)$r->fields['products_quantity'];
        $s = $db->Execute("SELECT COALESCE(SUM(pos.products_quantity),0) AS q"
            . " FROM {$p}products_options_stock pos WHERE pos.products_id = $productsId"
            . " AND " . self::noPlaceholderSql('pos'));
        $after = $s->EOF ? 0.0 : (float)$s->fields['q'];
        $db->Execute("UPDATE {$p}products SET products_quantity = $after,"
            . " products_last_modified = NOW() WHERE products_id = $productsId");
        return [$before, $after];
    }

    /** Maybe resync after an edit, per the resync-mode setting. */
    public static function maybeResync(int $productsId): void
    {
        if ($productsId > 0
            && self::setting('ZENX_ATTRIBUTE_STOCK_RESYNC_MODE', 'manual') === 'after_edit') {
            self::resyncProduct($productsId);
        }
    }

    /** Products whose parent quantity differs from the variant sum. */
    public static function mismatches(): array
    {
        global $db;
        $p = self::p();
        $lang = self::langId();
        $r = $db->Execute(
            "SELECT p.products_id, p.products_model, p.products_quantity AS parent_qty,"
            . " pd.products_name, SUM(pos.products_quantity) AS variant_sum,"
            . " COUNT(pos.pos_id) AS variant_count"
            . " FROM {$p}products p"
            . " JOIN {$p}products_options_stock pos ON pos.products_id = p.products_id AND " . self::noPlaceholderSql('pos')
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = p.products_id"
            . "   AND pd.language_id = $lang"
            . " GROUP BY p.products_id, p.products_quantity"
            . " HAVING parent_qty <> variant_sum ORDER BY p.products_model");
        $rows = [];
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        return $rows;
    }

    public static function audit(): array
    {
        global $db;
        $p = self::p();
        $lang = self::langId();
        $collect = static function (string $sql) use ($db): array {
            $r = $db->Execute($sql);
            $rows = [];
            while (!$r->EOF) {
                $rows[] = $r->fields;
                $r->MoveNext();
            }
            return $rows;
        };
        return [
            'mismatches' => self::mismatches(),
            'orphan_product' => $collect(
                "SELECT pos.pos_id, pos.products_id, pos.pos_model, pos.pos_barcode, pos.products_quantity"
                . " FROM {$p}products_options_stock pos"
                . " LEFT JOIN {$p}products pr ON pr.products_id = pos.products_id"
                . " WHERE pr.products_id IS NULL AND " . self::noPlaceholderSql('pos') . " ORDER BY pos.products_id, pos.pos_id LIMIT 500"),
            'orphan_option' => $collect(
                "SELECT posa.pos_attribute_id, posa.pos_id, posa.products_id,"
                . " posa.options_id, posa.options_values_id"
                . " FROM {$p}products_options_stock_attributes posa"
                . " LEFT JOIN {$p}products_options po ON po.products_options_id = posa.options_id"
                . "   AND po.language_id = $lang"
                . " LEFT JOIN {$p}products_options_values pov"
                . "   ON pov.products_options_values_id = posa.options_values_id"
                . "   AND pov.language_id = $lang"
                . " WHERE po.products_options_id IS NULL OR pov.products_options_values_id IS NULL"
                . " ORDER BY posa.pos_id LIMIT 500"),
            'orphan_attribute_row' => $collect(
                "SELECT posa.pos_attribute_id, posa.pos_id, posa.products_id"
                . " FROM {$p}products_options_stock_attributes posa"
                . " LEFT JOIN {$p}products_options_stock pos ON pos.pos_id = posa.pos_id"
                . " WHERE pos.pos_id IS NULL ORDER BY posa.pos_attribute_id LIMIT 500"),
            'no_attributes' => $collect(
                "SELECT pos.pos_id, pos.products_id, pos.pos_model, pos.pos_barcode, pos.products_quantity"
                . " FROM {$p}products_options_stock pos"
                . " LEFT JOIN {$p}products_options_stock_attributes posa ON posa.pos_id = pos.pos_id"
                . " WHERE posa.pos_attribute_id IS NULL ORDER BY pos.pos_id LIMIT 500"),
            'duplicate_combos' => $collect(
                "SELECT pos.products_id, pos.pos_hash, COUNT(*) AS c,"
                . " GROUP_CONCAT(pos.pos_id ORDER BY pos.pos_id) AS pos_ids"
                . " FROM {$p}products_options_stock pos WHERE " . self::noPlaceholderSql('pos')
                . " GROUP BY pos.products_id, pos.pos_hash"
                . " HAVING c > 1 ORDER BY products_id LIMIT 500"),
            'duplicate_models' => $collect(
                "SELECT pos.pos_model, COUNT(*) AS c, GROUP_CONCAT(pos.pos_id ORDER BY pos.pos_id) AS pos_ids,"
                . " GROUP_CONCAT(DISTINCT pos.products_id) AS product_ids"
                . " FROM {$p}products_options_stock pos"
                . " WHERE pos.pos_model IS NOT NULL AND pos.pos_model <> '' AND " . self::noPlaceholderSql('pos')
                . " GROUP BY pos.pos_model HAVING c > 1 ORDER BY pos.pos_model LIMIT 500"),
            'duplicate_barcodes' => $collect(
                "SELECT pos.pos_barcode, COUNT(*) AS c, GROUP_CONCAT(pos.pos_id ORDER BY pos.pos_id) AS pos_ids,"
                . " GROUP_CONCAT(DISTINCT pos.products_id) AS product_ids"
                . " FROM {$p}products_options_stock pos"
                . " WHERE pos.pos_barcode IS NOT NULL AND pos.pos_barcode <> '' AND " . self::noPlaceholderSql('pos')
                . " GROUP BY pos.pos_barcode HAVING c > 1 ORDER BY pos.pos_barcode LIMIT 500"),
            'negative' => $collect(self::variantSelect()
                . " WHERE pos.products_quantity < 0 AND " . self::noPlaceholderSql('pos') . " GROUP BY pos.pos_id ORDER BY pos.products_quantity"),
        ];
    }

    /**
     * Light occurrence list for Find Duplicate Models: one row per base
     * product model and per variant model. Models are compared trimmed and
     * case-insensitively. Variant rows whose product no longer exists are
     * always included (their status is unknown); variants of disabled
     * products follow the include-disabled choice.
     */
    private static function duplicateOccurrencesSql(bool $includeDisabled, bool $includeBlank): string
    {
        $p = self::p();
        $lang = self::langId();
        $baseWhere = [];
        if (!$includeDisabled) $baseWhere[] = 'p.products_status = 1';
        if (!$includeBlank) $baseWhere[] = "COALESCE(TRIM(p.products_model), '') <> ''";
        $variantWhere = [];
        if (!$includeDisabled) {
            $variantWhere[] = '(p.products_id IS NULL OR p.products_status = 1)';
        }
        if (!$includeBlank) $variantWhere[] = "COALESCE(TRIM(pos.pos_model), '') <> ''";
        $variantWhere[] = self::noPlaceholderSql('pos');
        return "SELECT UPPER(TRIM(COALESCE(p.products_model, ''))) AS model_key,"
            . " TRIM(COALESCE(p.products_model, '')) AS display_model,"
            . " 'base' AS source, pd.products_name AS search_name"
            . " FROM {$p}products p"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = p.products_id"
            . "   AND pd.language_id = $lang"
            . ($baseWhere ? ' WHERE ' . implode(' AND ', $baseWhere) : '')
            . " UNION ALL "
            . "SELECT UPPER(TRIM(COALESCE(pos.pos_model, ''))) AS model_key,"
            . " TRIM(COALESCE(pos.pos_model, '')) AS display_model,"
            . " 'variant' AS source, pd.products_name AS search_name"
            . " FROM {$p}products_options_stock pos"
            . " LEFT JOIN {$p}products p ON p.products_id = pos.products_id"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = pos.products_id"
            . "   AND pd.language_id = $lang"
            . ($variantWhere ? ' WHERE ' . implode(' AND ', $variantWhere) : '');
    }

    /** Grouped duplicate-model subquery (one row per duplicated model). */
    private static function duplicateGroupsSql(
        bool $includeDisabled, bool $includeBlank, string $q, string $kind): string
    {
        $having = ['occurrence_count > 1'];
        if ($kind === 'base_base') $having[] = 'base_count > 1';
        if ($kind === 'base_variant') $having[] = 'base_count >= 1 AND variant_count >= 1';
        if ($kind === 'variant_variant') $having[] = 'variant_count > 1';
        if ($q !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
            $like = "'%" . zen_db_input($escaped) . "%'";
            $having[] = "(model_key LIKE $like OR MAX(search_name LIKE $like))";
        }
        return "SELECT model_key, MIN(display_model) AS display_model,"
            . " COUNT(*) AS occurrence_count,"
            . " SUM(source = 'base') AS base_count,"
            . " SUM(source = 'variant') AS variant_count"
            . " FROM (" . self::duplicateOccurrencesSql($includeDisabled, $includeBlank) . ") occ"
            . " GROUP BY model_key HAVING " . implode(' AND ', $having);
    }

    /**
     * Detailed occurrences for the given duplicate model keys, keyed by
     * model_key. Base occurrences sort before variant occurrences.
     */
    private static function duplicateOccurrencesForKeys(
        array $keys, bool $includeDisabled): array
    {
        global $db;
        if (!$keys) return [];
        $p = self::p();
        $lang = self::langId();
        $in = implode(',', array_map(
            static fn($k) => "'" . zen_db_input((string)$k) . "'", $keys));
        $rows = [];
        $baseStatus = $includeDisabled ? '' : ' AND p.products_status = 1';
        $r = $db->Execute(
            "SELECT 'base' AS source, p.products_id, p.products_model AS base_model,"
            . " TRIM(COALESCE(p.products_model, '')) AS occurrence_model,"
            . " UPPER(TRIM(COALESCE(p.products_model, ''))) AS model_key,"
            . " p.products_type, p.master_categories_id, p.products_status,"
            . " pd.products_name, NULL AS pos_id, NULL AS pos_model,"
            . " NULL AS variant_label, NULL AS variant_qty, NULL AS pos_barcode"
            . " FROM {$p}products p"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = p.products_id"
            . "   AND pd.language_id = $lang"
            . " WHERE UPPER(TRIM(COALESCE(p.products_model, ''))) IN ($in)$baseStatus");
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        $variantStatus = $includeDisabled
            ? '' : ' AND (p.products_id IS NULL OR p.products_status = 1)';
        $r = $db->Execute(
            "SELECT 'variant' AS source, pos.products_id, p.products_model AS base_model,"
            . " TRIM(COALESCE(pos.pos_model, '')) AS occurrence_model,"
            . " UPPER(TRIM(COALESCE(pos.pos_model, ''))) AS model_key,"
            . " p.products_type, p.master_categories_id, p.products_status,"
            . " pd.products_name, pos.pos_id, pos.pos_model,"
            . " GROUP_CONCAT(CONCAT(po.products_options_name, ': ', pov.products_options_values_name)"
            . "   ORDER BY posa.options_id SEPARATOR ' / ') AS variant_label,"
            . " pos.products_quantity AS variant_qty, pos.pos_barcode"
            . " FROM {$p}products_options_stock pos"
            . " LEFT JOIN {$p}products p ON p.products_id = pos.products_id"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = pos.products_id"
            . "   AND pd.language_id = $lang"
            . " LEFT JOIN {$p}products_options_stock_attributes posa ON posa.pos_id = pos.pos_id"
            . " LEFT JOIN {$p}products_options po ON po.products_options_id = posa.options_id"
            . "   AND po.language_id = $lang"
            . " LEFT JOIN {$p}products_options_values pov"
            . "   ON pov.products_options_values_id = posa.options_values_id AND pov.language_id = $lang"
            . " WHERE UPPER(TRIM(COALESCE(pos.pos_model, ''))) IN ($in)$variantStatus AND " . self::noPlaceholderSql('pos')
            . " GROUP BY pos.pos_id");
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        usort($rows, static function ($a, $b) {
            $cmp = strcmp((string)$a['model_key'], (string)$b['model_key']);
            if ($cmp !== 0) return $cmp;
            $cmp = ($a['source'] === 'base' ? 0 : 1) <=> ($b['source'] === 'base' ? 0 : 1);
            if ($cmp !== 0) return $cmp;
            $cmp = strcasecmp((string)($a['products_name'] ?? ''), (string)($b['products_name'] ?? ''));
            if ($cmp !== 0) return $cmp;
            $cmp = (int)$a['products_id'] <=> (int)$b['products_id'];
            if ($cmp !== 0) return $cmp;
            return (int)($a['pos_id'] ?? 0) <=> (int)($b['pos_id'] ?? 0);
        });
        $byKey = [];
        foreach ($rows as $row) $byKey[(string)$row['model_key']][] = $row;
        return $byKey;
    }

    /**
     * Find Duplicate Models report: model numbers used more than once
     * across base products and variant rows combined. A base product and
     * one of its own variants sharing a model counts as a duplicate.
     * Returns ['groups' => [...], 'total' => int, 'summary' => [...]];
     * summary covers the whole report for the disabled/blank choices,
     * before the search/kind filters.
     */
    public static function duplicateModels(
        bool $includeDisabled, bool $includeBlank, string $q, string $kind,
        int $page, int $perPage): array
    {
        global $db;
        if (!in_array($kind, ['all', 'base_base', 'base_variant', 'variant_variant'], true)) {
            $kind = 'all';
        }
        $summarySql = self::duplicateGroupsSql($includeDisabled, $includeBlank, '', 'all');
        $r = $db->Execute("SELECT COUNT(*) AS groups_count,"
            . " COALESCE(SUM(base_count > 1), 0) AS base_base,"
            . " COALESCE(SUM(base_count >= 1 AND variant_count >= 1), 0) AS base_variant,"
            . " COALESCE(SUM(variant_count > 1), 0) AS variant_variant,"
            . " COALESCE(SUM(occurrence_count), 0) AS occurrences"
            . " FROM ($summarySql) dup");
        $summary = ['groups' => 0, 'base_base' => 0, 'base_variant' => 0,
            'variant_variant' => 0, 'occurrences' => 0];
        if (!$r->EOF) {
            $summary = [
                'groups' => (int)$r->fields['groups_count'],
                'base_base' => (int)$r->fields['base_base'],
                'base_variant' => (int)$r->fields['base_variant'],
                'variant_variant' => (int)$r->fields['variant_variant'],
                'occurrences' => (int)$r->fields['occurrences'],
            ];
        }
        $groupsSql = self::duplicateGroupsSql($includeDisabled, $includeBlank, $q, $kind);
        $r = $db->Execute("SELECT COUNT(*) AS c FROM ($groupsSql) dup");
        $total = $r->EOF ? 0 : (int)$r->fields['c'];
        $perPage = max(1, $perPage);
        $offset = max(0, ($page - 1) * $perPage);
        $r = $db->Execute("SELECT * FROM ($groupsSql) dup"
            . " ORDER BY model_key LIMIT $perPage OFFSET $offset");
        $groups = [];
        while (!$r->EOF) {
            $groups[] = $r->fields;
            $r->MoveNext();
        }
        $keys = array_map(static fn($g) => (string)$g['model_key'], $groups);
        $occurrences = self::duplicateOccurrencesForKeys($keys, $includeDisabled);
        foreach ($groups as &$group) {
            $key = (string)$group['model_key'];
            $group['occurrences'] = $occurrences[$key] ?? [];
            $group['display_model'] = $key === '' ? '(blank)'
                : (string)($group['occurrences'][0]['occurrence_model']
                    ?? $group['display_model'] ?? $key);
            $group['base_count'] = (int)$group['base_count'];
            $group['variant_count'] = (int)$group['variant_count'];
            $group['occurrence_count'] = (int)$group['occurrence_count'];
        }
        unset($group);
        return ['groups' => $groups, 'total' => $total, 'summary' => $summary];
    }

    /** Flat occurrence rows for the duplicate-models CSV export. */
    public static function duplicateModelExportRows(
        bool $includeDisabled, bool $includeBlank, string $q, string $kind): array
    {
        global $db;
        if (!in_array($kind, ['all', 'base_base', 'base_variant', 'variant_variant'], true)) {
            $kind = 'all';
        }
        $groupsSql = self::duplicateGroupsSql($includeDisabled, $includeBlank, $q, $kind);
        $r = $db->Execute("SELECT model_key FROM ($groupsSql) dup ORDER BY model_key");
        $keys = [];
        while (!$r->EOF) {
            $keys[] = (string)$r->fields['model_key'];
            $r->MoveNext();
        }
        $rows = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            $byKey = self::duplicateOccurrencesForKeys($chunk, $includeDisabled);
            foreach ($chunk as $key) {
                foreach ($byKey[$key] ?? [] as $row) {
                    $row['display_model'] = $key === '' ? '(blank)'
                        : (string)$row['occurrence_model'];
                    $rows[] = $row;
                }
            }
        }
        return $rows;
    }

    /** All variants for CSV export (optionally one product). */
    public static function exportRows(int $productsId = 0): array
    {
        global $db;
        $where = " WHERE " . self::noPlaceholderSql('pos')
            . ($productsId > 0 ? " AND pos.products_id = $productsId" : '');
        $r = $db->Execute(self::variantSelect() . $where
            . " GROUP BY pos.pos_id ORDER BY pos.products_id, pos.pos_id");
        $rows = [];
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        return $rows;
    }

    /**
     * Validate parsed CSV rows. Each row: pos_id, products_id, pairs
     * ("option:value;option:value"), variant_model, variant_barcode,
     * variant_image, quantity.
     * Returns list of ['row'=>..., 'status'=>..., 'detail'=>..., 'pos_id'=>int].
     */
    public static function previewImport(array $rows): array
    {
        global $db;
        $p = self::p();
        $out = [];
        foreach ($rows as $i => $row) {
            $line = $i + 2; // header is line 1
            $posId = (int)($row['pos_id'] ?? 0);
            $productsId = (int)($row['products_id'] ?? 0);
            $qtyRaw = trim((string)($row['quantity'] ?? ''));
            $model = substr(trim((string)($row['variant_model'] ?? '')), 0, 32);
            $barcode = substr(trim((string)($row['variant_barcode'] ?? $row['barcode'] ?? '')), 0, 128);
            $image = substr(trim((string)($row['variant_image'] ?? $row['image'] ?? '')), 0, 255);
            $labelId = array_key_exists('oos_label_id', $row) || array_key_exists('label_id', $row)
                ? (int)($row['oos_label_id'] ?? $row['label_id'] ?? 0) : null;
            $bisDate = array_key_exists('back_in_stock_date', $row) || array_key_exists('bis_date', $row)
                ? self::normaliseBisDate((string)($row['back_in_stock_date'] ?? $row['bis_date'] ?? '')) : null;
            $imageCol = self::hasImageColumn() ? ', pos_image' : ', NULL AS pos_image';
            $pairs = [];
            foreach (explode(';', (string)($row['pairs'] ?? '')) as $pair) {
                $pair = trim($pair);
                if ($pair === '' || strpos($pair, ':') === false) continue;
                [$o, $v] = explode(':', $pair, 2);
                if ((int)$o > 0 && (int)$v > 0) $pairs[(int)$o] = (int)$v;
            }
            if ($qtyRaw === '' || !is_numeric($qtyRaw)) {
                $out[] = ['line' => $line, 'status' => 'error',
                    'detail' => 'Quantity is missing or not a number.', 'pos_id' => 0,
                    'products_id' => $productsId, 'pairs' => $pairs, 'qty' => 0.0, 'model' => $model, 'barcode' => $barcode, 'image' => $image, 'label_id' => $labelId, 'bis_date' => $bisDate];
                continue;
            }
            $qty = (float)$qtyRaw;
            if (self::pairsContainPlaceholder($pairs) || self::variantIsPlaceholder($posId)) {
                $out[] = ['line' => $line, 'status' => 'error',
                    'detail' => 'Please Choose / Please Select is a placeholder, not a variant.',
                    'pos_id' => 0, 'products_id' => $productsId, 'pairs' => $pairs, 'qty' => $qty,
                    'model' => $model, 'barcode' => $barcode, 'label_id' => $labelId, 'bis_date' => $bisDate]
                    + (array_key_exists('image', $row) || array_key_exists('variant_image', $row)
                        ? ['image' => (string)($row['variant_image'] ?? $row['image'] ?? '')] : []);
                continue;
            }
            $existing = null;
            if ($posId > 0) {
                $r = $db->Execute("SELECT pos_id, products_id, products_quantity, pos_model, pos_barcode, pos_name_id, pos_date" . $imageCol
                    . " FROM {$p}products_options_stock WHERE pos_id = $posId LIMIT 1");
                if (!$r->EOF) $existing = $r->fields;
            }
            if ($existing === null && $productsId > 0 && $pairs) {
                $found = self::findVariant($productsId, $pairs);
                if ($found > 0) {
                    $r = $db->Execute("SELECT pos_id, products_id, products_quantity, pos_model, pos_barcode, pos_name_id, pos_date" . $imageCol
                        . " FROM {$p}products_options_stock WHERE pos_id = $found LIMIT 1");
                    if (!$r->EOF) $existing = $r->fields;
                }
            }
            if ($existing !== null) {
                $changed = (float)$existing['products_quantity'] !== $qty
                    || (string)($existing['pos_model'] ?? '') !== $model
                    || (string)($existing['pos_barcode'] ?? '') !== $barcode
                    || (string)($existing['pos_image'] ?? '') !== $image
                    || ($labelId !== null && (int)($existing['pos_name_id'] ?? 0) !== $labelId)
                    || ($bisDate !== null && self::normaliseBisDate((string)($existing['pos_date'] ?? '')) !== $bisDate);
                $out[] = ['line' => $line, 'status' => $changed ? 'update' : 'unchanged',
                    'detail' => 'Variant #' . (int)$existing['pos_id'] . ': qty '
                        . self::fmtQty((float)$existing['products_quantity']) . ' → ' . self::fmtQty($qty)
                        . ', model ' . ((string)($existing['pos_model'] ?? '') ?: '(none)')
                        . ' → ' . ($model ?: '(none)')
                        . ', barcode ' . ((string)($existing['pos_barcode'] ?? '') ?: '(none)')
                        . ' → ' . ($barcode ?: '(none)')
                        . ', image ' . ((string)($existing['pos_image'] ?? '') ?: '(none)')
                        . ' → ' . ($image ?: '(none)'),
                    'pos_id' => (int)$existing['pos_id'],
                    'products_id' => (int)$existing['products_id'],
                    'pairs' => $pairs, 'qty' => $qty, 'model' => $model, 'barcode' => $barcode, 'image' => $image, 'label_id' => $labelId, 'bis_date' => $bisDate];
            } elseif ($productsId > 0 && $pairs) {
                $prod = self::product($productsId);
                if ($prod === null) {
                    $out[] = ['line' => $line, 'status' => 'error',
                        'detail' => "Product $productsId does not exist.", 'pos_id' => 0,
                        'products_id' => $productsId, 'pairs' => $pairs, 'qty' => $qty, 'model' => $model, 'barcode' => $barcode, 'image' => $image, 'label_id' => $labelId, 'bis_date' => $bisDate];
                } else {
                    $out[] = ['line' => $line, 'status' => 'create',
                        'detail' => 'New variant for ' . (string)$prod['products_name']
                            . ' (' . (string)$prod['products_model'] . '), qty ' . self::fmtQty($qty),
                        'pos_id' => 0, 'products_id' => $productsId,
                        'pairs' => $pairs, 'qty' => $qty, 'model' => $model, 'barcode' => $barcode, 'image' => $image, 'label_id' => $labelId, 'bis_date' => $bisDate];
                }
            } else {
                $out[] = ['line' => $line, 'status' => 'error',
                    'detail' => 'No matching variant and no products_id + pairs to create one.',
                    'pos_id' => 0, 'products_id' => $productsId,
                    'pairs' => $pairs, 'qty' => $qty, 'model' => $model, 'barcode' => $barcode, 'image' => $image, 'label_id' => $labelId, 'bis_date' => $bisDate];
            }
        }
        return $out;
    }

    /** Apply a previewed import. Returns [updated, created, skipped]. */
    public static function applyImport(array $preview, bool $allowCreate): array
    {
        $updated = $created = $skipped = 0;
        $touchedProducts = [];
        foreach ($preview as $item) {
            if ($item['status'] === 'update') {
                self::updateVariant((int)$item['pos_id'], (float)$item['qty'], (string)$item['model'], (string)($item['barcode'] ?? ''), (string)($item['image'] ?? ''), isset($item['label_id']) ? (int)$item['label_id'] : null, $item['bis_date'] ?? null);
                $updated++;
                $touchedProducts[(int)$item['products_id']] = true;
            } elseif ($item['status'] === 'create' && $allowCreate) {
                if (self::addVariant((int)$item['products_id'], (array)$item['pairs'],
                    (float)$item['qty'], (string)$item['model'], (string)($item['barcode'] ?? ''), (string)($item['image'] ?? ''), (int)($item['label_id'] ?? 0), (string)($item['bis_date'] ?? '')) > 0) {
                    $created++;
                    $touchedProducts[(int)$item['products_id']] = true;
                } else {
                    $skipped++;
                }
            } else {
                $skipped++;
            }
        }
        foreach (array_keys($touchedProducts) as $pid) {
            self::maybeResync((int)$pid);
        }
        return [$updated, $created, $skipped];
    }


    // ---------- duplicate-model policy ----------
    /** allow | report | disallow (legacy value carried on install). */
    public static function duplicateModelMode(): string
    {
        global $db;
        $r = $db->Execute("SELECT configuration_value FROM " . self::p() . "configuration"
            . " WHERE configuration_key = 'ZENX_ATTRIBUTE_STOCK_DUPLICATE_MODELS' LIMIT 1");
        $v = $r->EOF ? '' : strtolower(trim((string)$r->fields['configuration_value']));
        if ($v === '') {
            $r = $db->Execute("SELECT configuration_value FROM " . self::p() . "configuration"
                . " WHERE configuration_key = 'POSM_DUPLICATE_MODELNUMS' LIMIT 1");
            $v = $r->EOF ? 'report' : strtolower(trim((string)$r->fields['configuration_value']));
        }
        return in_array($v, ['allow', 'report', 'disallow'], true) ? $v : 'report';
    }

    /** Another base product or variant already using this model? */
    public static function duplicateModelConflict(string $model, int $excludePosId = 0, int $excludeProductsId = 0): string
    {
        global $db;
        $model = trim($model);
        if ($model === '') return '';
        $p = self::p();
        $m = zen_db_input($model);
        $r = $db->Execute("SELECT pos.pos_id, pos.products_id FROM {$p}products_options_stock pos"
            . " WHERE TRIM(pos.pos_model) = '$m' AND pos.pos_id <> $excludePosId"
            . " AND " . self::noPlaceholderSql('pos') . " LIMIT 1");
        if (!$r->EOF) {
            return 'variant #' . (int)$r->fields['pos_id']
                . ' on product #' . (int)$r->fields['products_id'];
        }
        $r = $db->Execute("SELECT products_id FROM {$p}products"
            . " WHERE TRIM(products_model) = '$m' AND products_id <> $excludeProductsId LIMIT 1");
        if (!$r->EOF) return 'base product #' . (int)$r->fields['products_id'];
        return '';
    }

    // ---------- product picker / all combinations ----------
    public static function categories(): array
    {
        global $db;
        $p = self::p();
        $lang = self::langId();
        $r = $db->Execute("SELECT c.categories_id, cd.categories_name, c.parent_id"
            . " FROM {$p}categories c JOIN {$p}categories_description cd"
            . " ON cd.categories_id = c.categories_id AND cd.language_id = $lang"
            . " ORDER BY cd.categories_name");
        $rows = [];
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }

    /** Products with attributes, optionally in a category / matching search. */
    public static function pickerProducts(int $categoryId, string $q, int $limit = 200): array
    {
        global $db;
        $p = self::p();
        $lang = self::langId();
        $where = '';
        $join = '';
        if ($categoryId > 0) {
            $join = " JOIN {$p}products_to_categories ptc ON ptc.products_id = p.products_id"
                . " AND ptc.categories_id = $categoryId";
        }
        if ($q !== '') {
            $like = "'%" . zen_db_input($q) . "%'";
            $where = " AND (pd.products_name LIKE $like OR p.products_model LIKE $like"
                . " OR CAST(p.products_id AS CHAR) = '" . zen_db_input($q) . "')";
        }
        $r = $db->Execute("SELECT DISTINCT p.products_id, p.products_model, p.products_status,"
            . " pd.products_name,"
            . " (SELECT COUNT(*) FROM {$p}products_options_stock pos"
            . "   WHERE pos.products_id = p.products_id AND " . self::noPlaceholderSql('pos') . ") AS variant_count"
            . " FROM {$p}products p$join"
            . " JOIN {$p}products_attributes pa ON pa.products_id = p.products_id"
            . " JOIN {$p}products_options_values pov ON pov.products_options_values_id = pa.options_values_id"
            . "   AND pov.language_id = $lang"
            . "   AND pov.products_options_values_name NOT REGEXP '^[^a-zA-Z]*please[[:space:]]+(choose|select)([^a-zA-Z]|$)'"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = p.products_id"
            . "   AND pd.language_id = $lang"
            . " WHERE 1 = 1$where ORDER BY pd.products_name LIMIT " . max(1, $limit));
        $rows = [];
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }

    /**
     * Every attribute combination for a product (cartesian product of
     * its option values), each merged with its existing variant row.
     * Capped: returns [rows, totalCombinations, truncated].
     */
    public static function allCombinations(int $productsId, int $cap = 500): array
    {
        $options = self::productAttributeOptions($productsId);
        if (!$options) return [[], 0, false];
        $combos = [[]];
        $total = 1;
        foreach ($options as $optionId => $option) {
            $total *= max(1, count($option['values']));
            $next = [];
            foreach ($combos as $combo) {
                foreach ($option['values'] as $valueId => $valueName) {
                    $c = $combo;
                    $c[(int)$optionId] = (int)$valueId;
                    $next[] = $c;
                    if (count($next) > $cap) break 2;
                }
            }
            $combos = $next;
        }
        $existing = [];
        foreach (self::productVariants($productsId) as $v) {
            $pairs = [];
            foreach (explode(';', (string)($v['pairs'] ?? '')) as $pair) {
                if (str_contains($pair, ':')) {
                    [$o, $val] = explode(':', $pair, 2);
                    $pairs[(int)$o] = (int)$val;
                }
            }
            ksort($pairs);
            $existing[json_encode($pairs)] = $v;
        }
        $rows = [];
        foreach ($combos as $combo) {
            ksort($combo);
            $names = [];
            foreach ($combo as $oid => $vid) {
                $names[] = ($options[$oid]['name'] ?? $oid) . ': '
                    . ($options[$oid]['values'][$vid] ?? $vid);
            }
            $rows[] = ['pairs' => $combo, 'label' => implode(' / ', $names),
                'existing' => $existing[json_encode($combo)] ?? null];
        }
        return [$rows, $total, $total > count($rows)];
    }

    // ---------- variant sales report ----------
    /**
     * Variant sales between two dates (inclusive), optionally one
     * product. Order lines are matched to variant rows by their
     * ordered attribute pairs. Returns [rows, totals] where each row
     * has qty, revenue, % of qty and % of revenue.
     */
    public static function salesReport(string $start, string $end, int $productsId = 0): array
    {
        global $db;
        $p = self::p();
        $start = self::normaliseBisDate($start);
        $end = self::normaliseBisDate($end);
        if ($start === '0001-01-01') $start = date('Y-m-d', strtotime('-30 days'));
        if ($end === '0001-01-01') $end = date('Y-m-d');
        if ($end < $start) [$start, $end] = [$end, $start];
        // Variant lookup by product + hash, and by product + pairs.
        $variants = [];
        $r = $db->Execute("SELECT pos.pos_id, pos.products_id, pos.pos_model, pos.pos_hash,"
            . " pd.products_name, pr.products_model"
            . " FROM {$p}products_options_stock pos"
            . " LEFT JOIN {$p}products pr ON pr.products_id = pos.products_id"
            . " LEFT JOIN {$p}products_description pd ON pd.products_id = pos.products_id"
            . "   AND pd.language_id = " . self::langId()
            . " WHERE " . self::noPlaceholderSql('pos')
            . ($productsId > 0 ? " AND pos.products_id = $productsId" : ''));
        while (!$r->EOF) {
            $variants[(int)$r->fields['products_id'] . '|' . $r->fields['pos_hash']] = $r->fields;
            $r->MoveNext();
        }
        $where = "o.date_purchased >= '$start 00:00:00'"
            . " AND o.date_purchased <= '$end 23:59:59'"
            . ($productsId > 0 ? " AND op.products_id = $productsId" : '');
        $lines = $db->Execute("SELECT op.orders_products_id, op.products_id,"
            . " op.products_quantity, op.final_price, op.products_name"
            . " FROM {$p}orders_products op JOIN {$p}orders o ON o.orders_id = op.orders_id"
            . " WHERE $where ORDER BY o.date_purchased");
        $agg = [];
        $totalQty = 0.0;
        $totalRev = 0.0;
        $unmatchedQty = 0.0;
        while (!$lines->EOF) {
            $pid = (int)$lines->fields['products_id'];
            $qty = (float)$lines->fields['products_quantity'];
            $rev = $qty * (float)$lines->fields['final_price'];
            $attrs = $db->Execute("SELECT products_options_id, products_options_values_id"
                . " FROM {$p}orders_products_attributes"
                . " WHERE orders_products_id = " . (int)$lines->fields['orders_products_id']);
            $pairs = [];
            while (!$attrs->EOF) {
                $vid = (int)$attrs->fields['products_options_values_id'];
                if ($vid > 0) $pairs[(int)$attrs->fields['products_options_id']] = $vid;
                $attrs->MoveNext();
            }
            $variant = $pairs
                ? ($variants[$pid . '|' . self::hashFor($pid, $pairs)] ?? null) : null;
            if ($variant === null) {
                // Only count lines for variant-managed products as unmatched.
                $managed = false;
                foreach ($variants as $key => $v) {
                    if ((int)$v['products_id'] === $pid) { $managed = true; break; }
                }
                if ($managed) $unmatchedQty += $qty;
                $lines->MoveNext();
                continue;
            }
            $posId = (int)$variant['pos_id'];
            if (!isset($agg[$posId])) {
                $agg[$posId] = ['pos_id' => $posId, 'products_id' => $pid,
                    'products_name' => (string)($variant['products_name'] ?? $lines->fields['products_name']),
                    'products_model' => (string)($variant['products_model'] ?? ''),
                    'pos_model' => (string)($variant['pos_model'] ?? ''),
                    'qty' => 0.0, 'revenue' => 0.0, 'orders' => 0];
            }
            $agg[$posId]['qty'] += $qty;
            $agg[$posId]['revenue'] += $rev;
            $agg[$posId]['orders']++;
            $totalQty += $qty;
            $totalRev += $rev;
            $lines->MoveNext();
        }
        // Variant labels for the aggregated rows.
        foreach ($agg as $posId => $row) {
            $r = $db->Execute("SELECT GROUP_CONCAT(CONCAT(po.products_options_name, ': ',"
                . " pov.products_options_values_name) ORDER BY posa.options_id SEPARATOR ' / ')"
                . " AS variant_label FROM {$p}products_options_stock_attributes posa"
                . " LEFT JOIN {$p}products_options po ON po.products_options_id = posa.options_id"
                . "   AND po.language_id = " . self::langId()
                . " LEFT JOIN {$p}products_options_values pov"
                . "   ON pov.products_options_values_id = posa.options_values_id"
                . "   AND pov.language_id = " . self::langId()
                . " WHERE posa.pos_id = $posId");
            $agg[$posId]['variant_label'] = $r->EOF ? '' : (string)($r->fields['variant_label'] ?? '');
            $agg[$posId]['pct_qty'] = $totalQty > 0 ? 100 * $row['qty'] / $totalQty : 0;
            $agg[$posId]['pct_revenue'] = $totalRev > 0 ? 100 * $row['revenue'] / $totalRev : 0;
        }
        $rows = array_values($agg);
        usort($rows, static fn($a, $b) => $b['qty'] <=> $a['qty']);
        return [$rows, ['start' => $start, 'end' => $end, 'qty' => $totalQty,
            'revenue' => $totalRev, 'unmatched_qty' => $unmatchedQty]];
    }

    /** Legacy Stock-by-Attributes tables present? (for the audit note) */
    public static function legacySbaTables(): array
    {
        global $db;
        $r = $db->Execute("SELECT table_name FROM information_schema.tables"
            . " WHERE table_schema = DATABASE()"
            . " AND (table_name LIKE '%stock_by_attributes%' OR table_name LIKE '%sba%')");
        $tables = [];
        while (!$r->EOF) { $tables[] = (string)$r->fields['table_name']; $r->MoveNext(); }
        return $tables;
    }

    public static function fmtQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.') ?: '0';
    }
}
