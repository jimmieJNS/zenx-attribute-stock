<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * zenX Attribute Stock — admin (Catalog > zenX Attribute Stock).
 * Variant stock list/search/filter, inline quantity + model + barcode + picture editing,
 * bulk adjust, parent resync (preview first), product detail with
 * add/remove variant rows, Find Duplicate Models (base product models and
 * variant models combined), audit (mismatches, orphans, duplicates,
 * negative stock), CSV export/import with dry-run preview, settings.
 * Uses the existing products_options_stock tables unchanged.
 * Original zenX code.
 */
require 'includes/application_top.php';
require_once __DIR__ . '/includes/classes/ZenxAttributeStockManager.php';

function zas_e($v) { return ZenxAttributeStockManager::e($v); }

// zen_href_link() already returns &amp;-escaped URLs; escaping again turns
// &action= into amp;action= and the action never arrives. Normalize to one level.
function zas_link(string $params): string
{
    return htmlspecialchars(
        html_entity_decode(zen_href_link(FILENAME_ZENX_ATTRIBUTE_STOCK, $params), ENT_QUOTES, 'UTF-8'),
        ENT_QUOTES, 'UTF-8');
}

function zas_product_edit_link(int $productsId, int $productsType): string
{
    return htmlspecialchars(
        html_entity_decode(zen_href_link(FILENAME_PRODUCT,
            'product_type=' . $productsType . '&action=new_product&pID=' . $productsId),
            ENT_QUOTES, 'UTF-8'),
        ENT_QUOTES, 'UTF-8');
}

function zas_redirect(string $params): void
{
    // Location headers need raw &, not &amp;.
    zen_redirect(html_entity_decode(zen_href_link(FILENAME_ZENX_ATTRIBUTE_STOCK, $params), ENT_QUOTES, 'UTF-8'));
}

function zas_token_ok(): bool
{
    return !empty($_POST['securityToken']) && isset($_SESSION['securityToken'])
        && hash_equals((string)$_SESSION['securityToken'], (string)$_POST['securityToken']);
}


function zas_label_select(string $name, int $selected, string $class = 'form-select form-select-sm zas-labelsel'): string
{
    $html = '<select class="' . $class . '" name="' . zas_e($name) . '" aria-label="Out-of-stock label">';
    foreach (ZenxAttributeStockManager::labels() as $label) {
        $id = (int)$label['pos_name_id'];
        $html .= '<option value="' . $id . '"' . ($id === $selected ? ' selected' : '')
            . '>' . zas_e($label['label_name']) . ' (#' . $id . ')</option>';
    }
    return $html . '</select>';
}
function zas_bis_value($row): string
{
    $date = (string)($row['pos_date'] ?? '');
    return ZenxAttributeStockManager::isRealBisDate($date) ? $date : '';
}
function zas_date_ok(string $date): bool
{
    return $date === '' || ZenxAttributeStockManager::isRealBisDate($date);
}
/** Returns an error string when duplicate-model policy blocks/warns. */
function zas_dup_model_error(string $model, int $excludePosId, int $productsId): string
{
    $mode = ZenxAttributeStockManager::duplicateModelMode();
    if ($mode === 'allow' || trim($model) === '') return '';
    $conflict = ZenxAttributeStockManager::duplicateModelConflict($model, $excludePosId, $productsId);
    if ($conflict === '') return '';
    return ($mode === 'disallow' ? 'Duplicate model blocked: ' : 'Duplicate model warning: ')
        . '"' . trim($model) . '" is already used by ' . $conflict . '.';
}
function zas_dup_blocks(string $model, int $excludePosId, int $productsId): bool
{
    return ZenxAttributeStockManager::duplicateModelMode() === 'disallow'
        && zas_dup_model_error($model, $excludePosId, $productsId) !== '';
}

$tab = (string)($_GET['tab'] ?? 'variants');
if (!in_array($tab, ['variants', 'product', 'labels', 'duplicates', 'audit', 'sales', 'csv', 'settings'], true)) $tab = 'variants';
$action = (string)($_GET['action'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
$filter = (string)($_GET['filter'] ?? 'all');
if (!in_array($filter, ['all', 'low', 'out', 'negative', 'mismatch', 'orphan', 'novariant', 'bis'], true)) {
    $filter = 'all';
}
$pageNum = max(1, (int)($_GET['page'] ?? 1));
$productsId = max(0, (int)($_GET['products_id'] ?? $_POST['products_id'] ?? 0));
$dupKind = (string)($_GET['dup_kind'] ?? 'all');
if (!in_array($dupKind, ['all', 'base_base', 'base_variant', 'variant_variant'], true)) {
    $dupKind = 'all';
}
$includeDisabled = (($_GET['include_disabled'] ?? '') === '1');
$includeBlank = (($_GET['include_blank'] ?? '') === '1');
$token = (string)($_SESSION['securityToken'] ?? '');
$enabled = ZenxAttributeStockManager::boolSetting('ZENX_ATTRIBUTE_STOCK_ENABLED', true);
$threshold = ZenxAttributeStockManager::intSetting('ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD', 5, 0, 100000);
$perPage = ZenxAttributeStockManager::intSetting('ZENX_ATTRIBUTE_STOCK_ROWS_PER_PAGE', 50, 10, 500);
$resyncMode = ZenxAttributeStockManager::setting('ZENX_ATTRIBUTE_STOCK_RESYNC_MODE', 'manual');
$tablesOk = ZenxAttributeStockManager::tablesExist();

// ---- Find Duplicate Models CSV export (GET, token-protected) ----
if ($action === 'export_duplicates_csv') {
    if (!$enabled || !$tablesOk) {
        $messageStack->add_session('zenX Attribute Stock is disabled or its tables are missing.', 'error');
        zas_redirect('tab=settings');
    }
    if (empty($_GET['securityToken']) || !hash_equals($token, (string)$_GET['securityToken'])) {
        $messageStack->add_session('Security token mismatch', 'error');
        zas_redirect('tab=duplicates');
    }
    $rows = ZenxAttributeStockManager::duplicateModelExportRows(
        $includeDisabled, $includeBlank, $q, $dupKind);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="zenx-attribute-stock-duplicate-models-'
        . date('Ymd-His') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['duplicate_model', 'occurrence_type', 'products_id', 'product_name',
        'base_product_model', 'product_status', 'variant_pos_id', 'variant_label',
        'variant_model', 'variant_barcode', 'variant_quantity']);
    foreach ($rows as $r) {
        fputcsv($out, [(string)$r['display_model'], (string)$r['source'],
            (int)$r['products_id'], (string)($r['products_name'] ?? ''),
            (string)($r['base_model'] ?? ''),
            $r['products_status'] === null ? 'product gone'
                : ((int)$r['products_status'] === 1 ? 'enabled' : 'disabled'),
            $r['pos_id'] === null ? '' : (int)$r['pos_id'],
            (string)($r['variant_label'] ?? ''), (string)($r['pos_model'] ?? ''),
            (string)($r['pos_barcode'] ?? ''),
            $r['variant_qty'] === null ? ''
                : ZenxAttributeStockManager::fmtQty((float)$r['variant_qty'])]);
    }
    fclose($out);
    exit;
}

// ---- CSV export (GET, token-protected) ----
if ($action === 'export_csv') {
    if (!$enabled || !$tablesOk) {
        $messageStack->add_session('zenX Attribute Stock is disabled or its tables are missing.', 'error');
        zas_redirect('tab=settings');
    }
    if (empty($_GET['securityToken']) || !hash_equals($token, (string)$_GET['securityToken'])) {
        $messageStack->add_session('Security token mismatch', 'error');
        zas_redirect('tab=csv');
    }
    $rows = ZenxAttributeStockManager::exportRows($productsId);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="zenx-attribute-stock-variant-stock-'
        . date('Ymd-His') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['pos_id', 'products_id', 'products_model', 'product_name',
        'pairs', 'variant_label', 'variant_model', 'variant_barcode', 'variant_image', 'quantity',
        'oos_label_id', 'oos_label', 'back_in_stock_date']);
    foreach ($rows as $r) {
        fputcsv($out, [(int)$r['pos_id'], (int)$r['products_id'], (string)$r['products_model'],
            (string)$r['products_name'], (string)$r['pairs'], (string)$r['variant_label'],
            (string)($r['pos_model'] ?? ''), (string)($r['pos_barcode'] ?? ''),
            (string)($r['pos_image'] ?? ''),
            ZenxAttributeStockManager::fmtQty((float)$r['products_quantity']),
            (int)($r['pos_name_id'] ?? 0), (string)($r['oos_label'] ?? ''),
            ZenxAttributeStockManager::isRealBisDate((string)($r['pos_date'] ?? ''))
                ? (string)$r['pos_date'] : '']);
    }
    fclose($out);
    exit;
}

// ---- POST actions ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!zas_token_ok()) {
        $messageStack->add_session('Security token mismatch', 'error');
        zas_redirect('tab=' . $tab);
    }
    if (!$tablesOk && $action !== 'save_settings') {
        $messageStack->add_session('Variant stock tables are missing — reinstall the plugin.', 'error');
        zas_redirect('tab=settings');
    }
    if (!$enabled && $action !== 'save_settings') {
        $messageStack->add_session('zenX Attribute Stock is disabled in Settings.', 'error');
        zas_redirect('tab=settings');
    }

    $backToList = 'tab=variants&filter=' . urlencode($filter) . '&q=' . urlencode($q)
        . '&page=' . $pageNum;

    if ($action === 'delete_orphans') {
        if (($_POST['confirm_orphans'] ?? '') !== '1') {
            $messageStack->add_session('Orphan cleanup not confirmed — nothing was deleted.', 'error');
            zas_redirect($backToList);
        }
        [$deletedOrphans, $backupFile] = ZenxAttributeStockManager::deleteOrphans();
        if ($deletedOrphans > 0) {
            $messageStack->add_session('Deleted ' . $deletedOrphans
                . ' orphaned variant row(s). Backup saved to logs/' . $backupFile . '.', 'success');
        } elseif ($backupFile === '') {
            $messageStack->add_session('Orphan cleanup did not run — either there were no'
                . ' orphaned rows, or the backup file could not be written in the logs folder.'
                . ' Nothing was deleted without a backup.', 'error');
        }
        zas_redirect($backToList);
    }

    if ($action === 'save_selected' || $action === 'bulk_adjust' || $action === 'delete_selected' || $action === 'bulk_label') {
        $ids = array_values(array_filter(array_map('intval', (array)($_POST['pos_ids'] ?? []))));
        // Select-all-matching: bulk/delete apply to every row matching the
        // current search + filter, recomputed server-side. Save ticked
        // still saves the inline fields shown on this page.
        if ((($_POST['selection_scope'] ?? '') === 'matching')
            && $action !== 'save_selected') {
            $ids = ZenxAttributeStockManager::variantIds($q, $filter);
        }
        if (!$ids) {
            $messageStack->add_session('Tick at least one variant row first.', 'error');
            zas_redirect($backToList);
        }
        if ($action === 'delete_selected') {
            if (($_POST['confirm'] ?? '') !== '1') {
                $messageStack->add_session('Delete not confirmed — nothing was deleted.', 'error');
                zas_redirect($backToList);
            }
            $touched = [];
            foreach ($ids as $posId) {
                $touched[ZenxAttributeStockManager::variantProductId($posId)] = true;
                ZenxAttributeStockManager::deleteVariant($posId);
            }
            foreach (array_keys($touched) as $pid) ZenxAttributeStockManager::maybeResync((int)$pid);
            $messageStack->add_session('Deleted ' . count($ids) . ' variant row(s).', 'success');
            zas_redirect($backToList);
        }
        if ($action === 'bulk_label') {
            $labelId = (int)($_POST['bulk_label_id'] ?? 0);
            if (!ZenxAttributeStockManager::labelExists($labelId)) {
                $messageStack->add_session('Choose an out-of-stock label first (define labels on the Labels tab).', 'error');
                zas_redirect($backToList);
            }
            $done = ZenxAttributeStockManager::assignLabel($ids, $labelId);
            $messageStack->add_session('Out-of-stock label assigned to ' . number_format($done) . ' variant(s).', 'success');
            zas_redirect($backToList);
        }
        if ($action === 'bulk_adjust') {
            $mode = (string)($_POST['bulk_mode'] ?? 'add');
            $value = (float)($_POST['bulk_value'] ?? 0);
            if (!in_array($mode, ['add', 'set'], true)) $mode = 'add';
            $touched = [];
            foreach ($ids as $posId) {
                $pid = ZenxAttributeStockManager::variantProductId($posId);
                $touched[$pid] = true;
                global $db;
                $p = defined('DB_PREFIX') ? DB_PREFIX : '';
                if ($mode === 'set') {
                    $db->Execute("UPDATE {$p}products_options_stock SET products_quantity = $value,"
                        . " last_modified = NOW() WHERE pos_id = $posId");
                } else {
                    $db->Execute("UPDATE {$p}products_options_stock"
                        . " SET products_quantity = products_quantity + $value,"
                        . " last_modified = NOW() WHERE pos_id = $posId");
                }
            }
            foreach (array_keys($touched) as $pid) ZenxAttributeStockManager::maybeResync((int)$pid);
            $messageStack->add_session('Bulk ' . ($mode === 'set' ? 'set quantity to ' : 'adjusted by ')
                . ZenxAttributeStockManager::fmtQty($value) . ' on ' . count($ids) . ' variant(s).', 'success');
            zas_redirect($backToList);
        }
        // save_selected: inline qty/model/label/date for ticked rows
        $qtys = (array)($_POST['qty'] ?? []);
        $models = (array)($_POST['model'] ?? []);
        $barcodes = (array)($_POST['barcode'] ?? []);
        $labelIds = (array)($_POST['label'] ?? []);
        $bisDates = (array)($_POST['bis'] ?? []);
        foreach ($ids as $posId) {
            $bis = trim((string)($bisDates[$posId] ?? ''));
            if (!zas_date_ok($bis)) {
                $messageStack->add_session('Back-in-stock date for variant #' . $posId . ' is not a valid date — nothing was saved.', 'error');
                zas_redirect($backToList);
            }
            if (zas_dup_blocks((string)($models[$posId] ?? ''), $posId,
                    ZenxAttributeStockManager::variantProductId($posId))) {
                $messageStack->add_session(zas_dup_model_error((string)($models[$posId] ?? ''), $posId,
                    ZenxAttributeStockManager::variantProductId($posId)) . ' Nothing was saved.', 'error');
                zas_redirect($backToList);
            }
        }
        $touched = [];
        $warnings = [];
        foreach ($ids as $posId) {
            if (!isset($qtys[$posId]) || !is_numeric($qtys[$posId])) continue;
            $pid = ZenxAttributeStockManager::variantProductId($posId);
            $touched[$pid] = true;
            $warn = zas_dup_model_error((string)($models[$posId] ?? ''), $posId, $pid);
            if ($warn !== '') $warnings[] = $warn;
            ZenxAttributeStockManager::updateVariant($posId, (float)$qtys[$posId],
                (string)($models[$posId] ?? ''), (string)($barcodes[$posId] ?? ''), null, isset($labelIds[$posId]) ? (int)$labelIds[$posId] : null,
                array_key_exists($posId, $bisDates) ? trim((string)$bisDates[$posId]) : null);
        }
        foreach (array_unique($warnings) as $warn) $messageStack->add_session($warn, 'warning');
        foreach (array_keys($touched) as $pid) ZenxAttributeStockManager::maybeResync((int)$pid);
        $messageStack->add_session('Saved ' . count($ids) . ' variant(s).', 'success');
        zas_redirect($backToList);
    }

    if ($action === 'resync_product') {
        if (($_POST['confirm'] ?? '') !== '1' || $productsId <= 0) {
            $messageStack->add_session('Resync not confirmed — nothing changed.', 'error');
            zas_redirect('tab=product&products_id=' . $productsId);
        }
        [$before, $after] = ZenxAttributeStockManager::resyncProduct($productsId);
        $messageStack->add_session('Parent quantity resynced: '
            . ZenxAttributeStockManager::fmtQty($before) . ' → ' . ZenxAttributeStockManager::fmtQty($after) . '.', 'success');
        zas_redirect('tab=product&products_id=' . $productsId);
    }

    if ($action === 'resync_all') {
        if (($_POST['confirm'] ?? '') !== '1') {
            $messageStack->add_session('Bulk resync not confirmed — nothing changed.', 'error');
            zas_redirect('tab=audit');
        }
        $done = [];
        foreach (ZenxAttributeStockManager::mismatches() as $m) {
            [$before, $after] = ZenxAttributeStockManager::resyncProduct((int)$m['products_id']);
            $done[] = (string)$m['products_model'] . ' '
                . ZenxAttributeStockManager::fmtQty($before) . '→' . ZenxAttributeStockManager::fmtQty($after);
        }
        $messageStack->add_session($done
            ? 'Resynced ' . count($done) . ' product(s): ' . implode(', ', $done)
            : 'No mismatches to resync.', 'success');
        zas_redirect('tab=audit');
    }

    if ($action === 'add_variant') {
        $pairs = [];
        foreach ((array)($_POST['pair'] ?? []) as $optionId => $valueId) {
            if ((int)$optionId > 0 && (int)$valueId > 0) $pairs[(int)$optionId] = (int)$valueId;
        }
        $qty = is_numeric($_POST['new_qty'] ?? '') ? (float)$_POST['new_qty'] : 0.0;
        if (!zas_date_ok(trim((string)($_POST['new_bis'] ?? '')))) {
            $messageStack->add_session('Back-in-stock date is not a valid date.', 'error');
            zas_redirect('tab=product&products_id=' . $productsId);
        }
        if (zas_dup_blocks((string)($_POST['new_model'] ?? ''), 0, $productsId)) {
            $messageStack->add_session(zas_dup_model_error((string)($_POST['new_model'] ?? ''), 0, $productsId), 'error');
            zas_redirect('tab=product&products_id=' . $productsId);
        }
        $newId = ($productsId > 0 && $pairs)
            ? ZenxAttributeStockManager::addVariant($productsId, $pairs, $qty,
                (string)($_POST['new_model'] ?? ''), (string)($_POST['new_barcode'] ?? ''),
                (string)($_POST['new_image'] ?? ''), (int)($_POST['new_label'] ?? 0),
                trim((string)($_POST['new_bis'] ?? '')))
            : 0;
        if ($newId > 0) {
            ZenxAttributeStockManager::maybeResync($productsId);
            $messageStack->add_session('Variant row #' . $newId . ' added.', 'success');
        } else {
            $messageStack->add_session('Could not add — that combination may already have a variant row.', 'error');
        }
        zas_redirect('tab=product&products_id=' . $productsId);
    }

    if ($action === 'save_variant' || $action === 'delete_variant') {
        $posId = max(0, (int)($_POST['pos_id'] ?? 0));
        $pid = ZenxAttributeStockManager::variantProductId($posId);
        if ($action === 'delete_variant') {
            if (($_POST['confirm'] ?? '') !== '1') {
                $messageStack->add_session('Delete not confirmed — nothing was deleted.', 'error');
            } else {
                ZenxAttributeStockManager::deleteVariant($posId);
                ZenxAttributeStockManager::maybeResync($pid);
                $messageStack->add_session('Variant row #' . $posId . ' deleted.', 'success');
            }
        } elseif ($posId > 0 && is_numeric($_POST['qty'] ?? '')) {
            if (!zas_date_ok(trim((string)($_POST['bis'] ?? '')))) {
                $messageStack->add_session('Back-in-stock date is not a valid date — nothing was saved.', 'error');
            } elseif (zas_dup_blocks((string)($_POST['model'] ?? ''), $posId, $pid)) {
                $messageStack->add_session(zas_dup_model_error((string)($_POST['model'] ?? ''), $posId, $pid), 'error');
            } else {
                ZenxAttributeStockManager::updateVariant($posId, (float)$_POST['qty'],
                    (string)($_POST['model'] ?? ''), (string)($_POST['barcode'] ?? ''),
                    (string)($_POST['image'] ?? ''), (int)($_POST['label'] ?? 0),
                    trim((string)($_POST['bis'] ?? '')));
                ZenxAttributeStockManager::maybeResync($pid);
                $warn = zas_dup_model_error((string)($_POST['model'] ?? ''), $posId, $pid);
                if ($warn !== '') $messageStack->add_session($warn, 'warning');
                $messageStack->add_session('Variant #' . $posId . ' saved.', 'success');
            }
        }
        zas_redirect('tab=product&products_id=' . ($pid > 0 ? $pid : $productsId));
    }


    if ($action === 'label_create' || $action === 'label_update' || $action === 'label_delete') {
        $labelName = trim((string)($_POST['label_name'] ?? ''));
        $labelDisplay = trim((string)($_POST['label_display'] ?? ''));
        $labelColor = ZenxAttributeStockManager::normaliseColor((string)($_POST['label_color'] ?? ''));
        if ($action === 'label_delete') {
            if (($_POST['confirm'] ?? '') !== '1') {
                $messageStack->add_session('Delete not confirmed — nothing was deleted.', 'error');
            } else {
                $reason = ZenxAttributeStockManager::deleteLabel((int)($_POST['label_id'] ?? 0));
                $messageStack->add_session($reason === '' ? 'Label deleted.' : $reason,
                    $reason === '' ? 'success' : 'error');
            }
        } elseif ($labelName === '' || $labelDisplay === '') {
            $messageStack->add_session('Label name and display text are both required.', 'error');
        } elseif (str_contains($labelName, ',') || str_contains($labelDisplay, ',')) {
            $messageStack->add_session('A label name / display text cannot contain a comma (,).', 'error');
        } elseif (strlen($labelName) > 64 || strlen($labelDisplay) > 64) {
            $messageStack->add_session('Label name and display text are limited to 64 characters.', 'error');
        } elseif ($action === 'label_create') {
            $newLabelId = ZenxAttributeStockManager::createLabel($labelName, $labelDisplay, $labelColor);
            $messageStack->add_session($newLabelId > 0
                ? 'Label #' . $newLabelId . ' defined: ' . $labelName
                : 'Could not define that label.', $newLabelId > 0 ? 'success' : 'error');
        } else {
            $ok = ZenxAttributeStockManager::updateLabel(
                (int)($_POST['label_id'] ?? 0), $labelName, $labelDisplay, $labelColor);
            $messageStack->add_session($ok ? 'Label saved.' : 'Could not save that label.',
                $ok ? 'success' : 'error');
        }
        zas_redirect('tab=labels');
    }

    if ($action === 'save_combinations') {
        $mode = (($_POST['combo_mode'] ?? 'set') === 'add') ? 'add' : 'set';
        $defaultModel = trim((string)($_POST['default_model'] ?? ''));
        $fillBlanks = (($_POST['fill_blank_models'] ?? '') === '1');
        $rowsIn = (array)($_POST['combo'] ?? []);
        $created = $updated = $skipped = 0;
        $errors = [];
        foreach ($rowsIn as $rowIn) {
            if (!is_array($rowIn)) continue;
            $qtyRaw = trim((string)($rowIn['qty'] ?? ''));
            if ($qtyRaw === '' || !is_numeric($qtyRaw)) { $skipped++; continue; }
            $pairs = [];
            foreach (explode(';', (string)($rowIn['pairs'] ?? '')) as $pair) {
                if (str_contains($pair, ':')) {
                    [$o, $v] = explode(':', $pair, 2);
                    if ((int)$o > 0 && (int)$v > 0) $pairs[(int)$o] = (int)$v;
                }
            }
            if (!$pairs || $productsId <= 0) { $skipped++; continue; }
            $model = trim((string)($rowIn['model'] ?? ''));
            if ($model === '' && $fillBlanks) $model = $defaultModel;
            $bis = trim((string)($rowIn['bis'] ?? ''));
            if (!zas_date_ok($bis)) { $errors[] = 'Invalid back-in-stock date skipped.'; $skipped++; continue; }
            $existingId = ZenxAttributeStockManager::findVariant($productsId, $pairs);
            if (zas_dup_blocks($model, $existingId, $productsId)) {
                $errors[] = zas_dup_model_error($model, $existingId, $productsId);
                $skipped++;
                continue;
            }
            if ($existingId > 0) {
                $current = null;
                foreach (ZenxAttributeStockManager::productVariants($productsId) as $v) {
                    if ((int)$v['pos_id'] === $existingId) { $current = $v; break; }
                }
                $newQty = $mode === 'add'
                    ? (float)($current['products_quantity'] ?? 0) + (float)$qtyRaw
                    : (float)$qtyRaw;
                ZenxAttributeStockManager::updateVariant($existingId, $newQty, $model,
                    (string)($rowIn['barcode'] ?? $current['pos_barcode'] ?? ''), null,
                    (int)($rowIn['label'] ?? 0), $bis);
                $updated++;
            } else {
                $newId = ZenxAttributeStockManager::addVariant($productsId, $pairs, (float)$qtyRaw,
                    $model, (string)($rowIn['barcode'] ?? ''), '',
                    (int)($rowIn['label'] ?? 0), $bis);
                if ($newId > 0) $created++; else $skipped++;
            }
        }
        ZenxAttributeStockManager::maybeResync($productsId);
        foreach (array_unique($errors) as $err) $messageStack->add_session($err, 'error');
        $messageStack->add_session('Combinations saved (' . $mode . '): ' . $created
            . ' created, ' . $updated . ' updated, ' . $skipped . ' skipped (blank quantity).',
            'success');
        zas_redirect('tab=product&products_id=' . $productsId);
    }

    if ($action === 'import_preview') {
        if (empty($_FILES['csv_file']['tmp_name']) || !is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
            $messageStack->add_session('Choose a CSV file first.', 'error');
            zas_redirect('tab=csv');
        }
        $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
        $header = $handle ? fgetcsv($handle) : false;
        if (!$handle || $header === false) {
            $messageStack->add_session('Could not read that CSV file.', 'error');
            zas_redirect('tab=csv');
        }
        $header = array_map(static fn($h) => strtolower(trim((string)$h)), $header);
        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if ($line === [null] || $line === false) continue;
            $row = [];
            foreach ($header as $i => $name) $row[$name] = $line[$i] ?? '';
            $rows[] = $row;
            if (count($rows) > 5000) break;
        }
        fclose($handle);
        $_SESSION['zenx_attribute_stock_import_preview'] = ZenxAttributeStockManager::previewImport($rows);
        $messageStack->add_session('Dry-run preview ready below — nothing has been applied yet.', 'success');
        zas_redirect('tab=csv');
    }

    if ($action === 'import_apply') {
        $preview = $_SESSION['zenx_attribute_stock_import_preview'] ?? null;
        if (!is_array($preview) || !$preview) {
            $messageStack->add_session('No preview to apply — upload a CSV first.', 'error');
            zas_redirect('tab=csv');
        }
        if (($_POST['confirm'] ?? '') !== '1') {
            $messageStack->add_session('Import not confirmed — nothing was applied.', 'error');
            zas_redirect('tab=csv');
        }
        [$updated, $created, $skipped] = ZenxAttributeStockManager::applyImport(
            $preview, (($_POST['allow_create'] ?? '') === '1'));
        unset($_SESSION['zenx_attribute_stock_import_preview']);
        $messageStack->add_session("Import applied: $updated updated, $created created, $skipped skipped.",
            'success');
        zas_redirect('tab=csv');
    }

    if ($action === 'save_settings') {
        global $db;
        $boolKeys = ['ZENX_ATTRIBUTE_STOCK_ENABLED', 'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_STOCK',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_HIDE_OUT_OF_STOCK', 'ZENX_ATTRIBUTE_STOCK_CATALOG_DEPENDENT_ATTRIBUTES',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_MODEL', 'ZENX_ATTRIBUTE_STOCK_CATALOG_HOOKS_ENABLED',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_DECREMENT', 'ZENX_ATTRIBUTE_STOCK_CATALOG_PLEASE_CHOOSE',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_QTY', 'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_IN_STOCK_MESSAGE',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_CART_MODEL', 'ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_UNMANAGED',
            'ZENX_ATTRIBUTE_STOCK_CATALOG_SWAP_IMAGE'];
        $values = [];
        foreach ($boolKeys as $key) {
            $values[$key] = (($_POST[$key] ?? '') === 'true') ? 'true' : 'false';
        }
        $values['ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD'] = (string)max(0, min(100000,
            (int)($_POST['ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD'] ?? 5)));
        $values['ZENX_ATTRIBUTE_STOCK_ROWS_PER_PAGE'] = (string)max(10, min(500,
            (int)($_POST['ZENX_ATTRIBUTE_STOCK_ROWS_PER_PAGE'] ?? 50)));
        $values['ZENX_ATTRIBUTE_STOCK_BIS_DATE_REMINDER'] = (string)max(0, min(3650,
            (int)($_POST['ZENX_ATTRIBUTE_STOCK_BIS_DATE_REMINDER'] ?? 0)));
        $dupMode = strtolower((string)($_POST['ZENX_ATTRIBUTE_STOCK_DUPLICATE_MODELS'] ?? 'report'));
        $values['ZENX_ATTRIBUTE_STOCK_DUPLICATE_MODELS'] =
            in_array($dupMode, ['allow', 'report', 'disallow'], true) ? $dupMode : 'report';
        $mode = (string)($_POST['ZENX_ATTRIBUTE_STOCK_RESYNC_MODE'] ?? 'manual');
        $values['ZENX_ATTRIBUTE_STOCK_RESYNC_MODE'] = in_array($mode, ['manual', 'after_edit'], true) ? $mode : 'manual';
        $msgMode = (string)($_POST['ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES'] ?? 'Neither');
        $values['ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES'] =
            in_array($msgMode, ['Neither', 'Store Only', 'Admin Only', 'Both'], true) ? $msgMode : 'Neither';
        foreach (['ZENX_ATTRIBUTE_STOCK_CATALOG_MANAGED_TYPES', 'ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_TYPES',
                  'ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_NAMES'] as $listKey) {
            $parts = array_filter(array_map('trim', explode(',', (string)($_POST[$listKey] ?? ''))),
                static fn($v) => $v !== '' && ctype_digit($v));
            $values[$listKey] = implode(',', $parts);
        }
        foreach (['ZENX_ATTRIBUTE_STOCK_CATALOG_MAIN_IMAGE_SELECTOR'] as $textKey) {
            $values[$textKey] = substr(trim((string)($_POST[$textKey] ?? '')), 0, 200);
        }
        $groupId = 0;
        $r = $db->Execute("SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
            . " WHERE configuration_group_title = 'zenX Attribute Stock' LIMIT 1");
        if (!$r->EOF) $groupId = (int)$r->fields['configuration_group_id'];
        foreach ($values as $key => $value) {
            $r = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key = '" . zen_db_input($key) . "' LIMIT 1");
            if (!$r->EOF) {
                $db->Execute("UPDATE " . TABLE_CONFIGURATION
                    . " SET configuration_value = '" . zen_db_input($value) . "', last_modified = NOW()"
                    . " WHERE configuration_key = '" . zen_db_input($key) . "'");
            } elseif ($groupId > 0) {
                $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
                    . " (configuration_title, configuration_key, configuration_value,"
                    . " configuration_description, configuration_group_id, sort_order, date_added)"
                    . " VALUES ('" . zen_db_input($key) . "', '" . zen_db_input($key) . "', '"
                    . zen_db_input($value) . "', '', $groupId, 99, NOW())");
            }
        }
        $messageStack->add_session('zenX Attribute Stock settings saved.', 'success');
        zas_redirect('tab=settings');
    }
}

$stats = $tablesOk ? ZenxAttributeStockManager::stats()
    : ['variants' => 0, 'products' => 0, 'units' => 0, 'out' => 0, 'low' => 0,
       'mismatches' => 0, 'no_variant_products' => 0];
$legacy = ZenxAttributeStockManager::legacyPosmEnabled();
$tabs = ['variants' => 'Variant Stock', 'product' => 'Product Detail',
    'labels' => 'Define Labels', 'duplicates' => 'Find Duplicate Models', 'audit' => 'Audit',
    'sales' => 'Variant Sales', 'csv' => 'CSV Import / Export', 'settings' => 'Settings'];
?>
<!doctype html>
<html <?= HTML_PARAMS ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zas-admin form { display: block; }
.zas-admin .zas-num { text-align: right; font-variant-numeric: tabular-nums; }
.zas-admin .zas-qty { width: 6.5em; }
.zas-admin .zas-model { width: 11em; }
.zas-admin .zas-barcode { width: 13em; }
.zas-admin .zas-labelsel { width: 13em; }
.zas-admin .zas-bis { width: 9.75em; }
.zas-admin .zas-color { width: 4.5rem; padding: .15rem; }
.zas-admin .zas-label-row { display:grid; align-items:center; gap:.5rem;
  grid-template-columns: minmax(9rem,1fr) minmax(11rem,1.3fr) 4.5rem minmax(8rem,1fr) auto auto; }
.zas-admin .zas-label-preview { font-weight:600; }
.zas-admin tr.zas-bis-due td { background: rgba(245,158,11,.16) !important; }
.zas-admin .zas-reminder { border:1px solid rgba(245,158,11,.65); border-radius:.6rem;
  padding:.55rem .75rem; margin:0 0 .75rem; background:rgba(245,158,11,.13); }
@media (max-width: 900px) { .zas-admin .zas-label-row { grid-template-columns: 1fr 1fr; } }
.zas-admin .zas-image { width: 16em; }
.zas-admin .zas-thumb { width: 44px; height: 34px; object-fit: cover; border-radius: .35rem; border: 1px solid var(--bs-border-color, #dee2e6); }
.zas-admin .zas-intro { margin-bottom: .65rem; }
.zas-admin .zas-stats { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: .6rem; margin-bottom: .85rem; }
.zas-admin .zas-stats .card-body { padding: .6rem .75rem; }
.zas-admin .zas-searchbar, .zas-admin .zas-toolbar, .zas-admin .zas-openbar {
  display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin-bottom: .75rem; }
.zas-admin .zas-searchbar .zas-search { flex: 1 1 24rem; min-width: 0; }
.zas-admin .zas-searchbar .zas-filter { flex: 0 1 17rem; min-width: 12rem; }
.zas-admin .zas-openbar input[type="number"] { flex: 0 1 12rem; }
.zas-admin .zas-toolbar { padding: .6rem .7rem; border: 1px solid rgba(127,127,127,.38);
  border-radius: .6rem; }
.zas-admin .zas-group { display: flex; flex-wrap: wrap; align-items: center; gap: .45rem; }
.zas-admin .zas-toolbar select { width: auto; min-width: 10.5rem; }
.zas-admin .zas-divider { width: 1px; align-self: stretch; min-height: 2rem;
  background: rgba(127,127,127,.38); margin: 0 .15rem; }
.zas-admin .zas-check { display: inline-flex; align-items: center; gap: .35rem;
  margin: 0; white-space: nowrap; }
.zas-admin .zas-count { margin: 0 0 .5rem; }
.zas-admin .zas-chips { display:flex; flex-wrap:wrap; gap:.45rem; margin:0 0 .75rem; }
.zas-admin .zas-chip { display:inline-flex; align-items:center; gap:.4rem; border-radius:999px;
  padding:.34rem .85rem; font-weight:600; text-decoration:none;
  background:#fff; color:#334155; border:1px solid #94a3b8; }
.zas-admin .zas-chip:hover, .zas-admin .zas-chip:focus { background:#eef2f7; color:#1e293b; }
.zas-admin .zas-chip.zas-chip-active { background:#1d4ed8; color:#fff; border-color:#1d4ed8; }
.zas-admin .zas-chip .zas-chip-count { font-variant-numeric:tabular-nums; opacity:.85; }
.zas-admin .zas-chip.zas-chip-orphan { color:#b91c1c; border-color:#f0a3a3; }
.zas-admin .zas-chip.zas-chip-orphan.zas-chip-active { background:#b91c1c; color:#fff; border-color:#b91c1c; }
body.zenx-dark .zas-admin .zas-chip, [data-bs-theme="dark"] .zas-admin .zas-chip,
body.dark .zas-admin .zas-chip { background:#232b36; color:#e8eef5; border-color:#5b6b7d; }
body.zenx-dark .zas-admin .zas-chip.zas-chip-orphan, [data-bs-theme="dark"] .zas-admin .zas-chip.zas-chip-orphan,
body.dark .zas-admin .zas-chip.zas-chip-orphan { background:#3a2226; color:#fca5a5; border-color:#8a4a52; }
body.zenx-dark .zas-admin .zas-chip.zas-chip-active, [data-bs-theme="dark"] .zas-admin .zas-chip.zas-chip-active,
body.dark .zas-admin .zas-chip.zas-chip-active { background:#1d4ed8; color:#fff; border-color:#5b8dd9; }
body.zenx-dark .zas-admin .zas-chip.zas-chip-orphan.zas-chip-active,
[data-bs-theme="dark"] .zas-admin .zas-chip.zas-chip-orphan.zas-chip-active,
body.dark .zas-admin .zas-chip.zas-chip-orphan.zas-chip-active { background:#b91c1c; color:#fff; }
.zas-admin .zas-selectbar { display:none; flex-wrap:wrap; align-items:center; gap:.5rem;
  padding:.55rem .7rem; margin:0 0 .75rem; border-radius:.6rem;
  border:1px solid rgba(47,128,237,.55); background:rgba(47,128,237,.12); }
.zas-admin .zas-selectbar.zas-show { display:flex; }
.zas-admin .zas-orphan-card { border:1px solid rgba(220,53,69,.55); border-radius:.7rem;
  padding:.75rem .9rem; margin:0 0 .85rem; background:rgba(220,53,69,.08); }
.zas-admin .zas-orphan-card h2 { font-size:1rem; font-weight:700; margin:0 0 .35rem; }
.zas-admin .zas-orphan-card p { margin:0 0 .5rem; }
.zas-admin .zas-variant-row { display: grid; align-items: center; gap: .5rem;
  grid-template-columns: minmax(8.5rem, 1fr) minmax(8.5rem, 1fr) minmax(10rem, 12.5rem) 10rem 5.75rem minmax(3rem, auto) auto; }
.zas-admin .zas-variant-row .zas-model, .zas-admin .zas-variant-row .zas-barcode,
.zas-admin .zas-variant-row .zas-labelsel, .zas-admin .zas-variant-row .zas-bis,
.zas-admin .zas-variant-row .zas-qty { width: 100%; min-width: 0; max-width: 100%; box-sizing: border-box; }
.zas-admin .zas-qty { text-align: right; }
.zas-admin .table-responsive { overflow-x: auto; }
.zas-admin .table-responsive > table { min-width: 62rem; }
.zas-admin td .form-control, .zas-admin td .form-select { max-width: 100%; box-sizing: border-box; }
.zas-admin .zas-actions { display: flex; flex-wrap: nowrap; align-items: center; gap: .45rem; }
.zas-admin .zas-add-variant { display: flex; flex-wrap: wrap; align-items: end; gap: .6rem; }
.zas-admin .zas-add-variant .zas-field { flex: 0 1 14rem; min-width: 10rem; }
.zas-admin .zas-add-variant .zas-field-wide { flex: 0 1 17rem; }
@media (max-width: 1100px) {
  .zas-admin .zas-stats { grid-template-columns: repeat(3, minmax(0, 1fr)); }
  .zas-admin .zas-variant-row { grid-template-columns: minmax(10rem, 1fr) minmax(11rem, 1fr) 6.5rem auto; }
  .zas-admin .zas-pairs { display: none; }
}
@media (max-width: 640px) {
  .zas-admin .zas-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .zas-admin .zas-divider { display: none; }
}
.zas-admin .zas-stats-4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.zas-admin .zas-dup-model { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-weight: 700; word-break: break-all; }
.zas-admin tr.zas-dup-group td { background: rgba(127,127,127,.16); }
.zas-admin .zas-dup-actions { display: flex; flex-wrap: wrap; gap: .35rem; align-items: center; }
.zas-admin .zas-bubble-btn { border-radius: 999px; padding: .32rem .95rem;
  font-weight: 600; line-height: 1.25; box-shadow: 0 1px 3px rgba(0,0,0,.22); }
@media (max-width: 1100px) {
  .zas-admin .zas-stats-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
.zas-admin tr.zas-out td { background: rgba(220,53,69,.10); }
.zas-admin tr.zas-low td { background: rgba(253,126,20,.12); }
.zas-admin tr.zas-mismatch td { background: rgba(255,193,7,.14); }
@media (prefers-color-scheme: dark) {
  .zas-admin tr.zas-out td { background: rgba(220,53,69,.22); }
  .zas-admin tr.zas-low td { background: rgba(253,126,20,.22); }
  .zas-admin tr.zas-mismatch td { background: rgba(255,193,7,.22); }
}
[data-bs-theme="dark"] .zas-admin tr.zas-out td, body.dark .zas-admin tr.zas-out td { background: rgba(220,53,69,.22); }
[data-bs-theme="dark"] .zas-admin tr.zas-low td, body.dark .zas-admin tr.zas-low td { background: rgba(253,126,20,.22); }
[data-bs-theme="dark"] .zas-admin tr.zas-mismatch td, body.dark .zas-admin tr.zas-mismatch td { background: rgba(255,193,7,.22); }

/* Settings: sectioned layout (labels left, fields right) */
.zas-admin .zas-set-wrap { max-width: 62rem; }
.zas-admin .zas-set-tools { display:flex; flex-wrap:wrap; gap:.5rem; align-items:center; margin:0 0 .8rem; }
.zas-admin .zas-set-tools .zas-set-search { flex:1 1 20rem; min-width:0; }
/* Settings + outline buttons: explicit colors both themes (v1.2.3).
   Zen Cart admin is Bootstrap 3, which has no btn-outline-* classes,
   so those buttons inherited the dark skin's near-white body text on
   a white button face = invisible. Never rely on inheritance here. */
.zas-admin .zas-set-btn, .zas-admin .btn-outline-secondary {
  background:#fff; color:#334155; border:1px solid #94a3b8; font-weight:600; }
.zas-admin .zas-set-btn:hover, .zas-admin .btn-outline-secondary:hover,
.zas-admin .zas-set-btn:focus, .zas-admin .btn-outline-secondary:focus,
.zas-admin .zas-set-btn:active, .zas-admin .btn-outline-secondary:active {
  background:#eef2f7; color:#1e293b; border-color:#64748b; }
.zas-admin .btn-outline-primary { background:#fff; color:#1d4ed8; border:1px solid #93b4e8; font-weight:600; }
.zas-admin .btn-outline-primary:hover, .zas-admin .btn-outline-primary:focus,
.zas-admin .btn-outline-primary:active { background:#e8f1fa; color:#1e40af; border-color:#5b8dd9; }
.zas-admin .btn-outline-danger { background:#fff; color:#b91c1c; border:1px solid #f0a3a3; font-weight:600; }
.zas-admin .btn-outline-danger:hover, .zas-admin .btn-outline-danger:focus,
.zas-admin .btn-outline-danger:active { background:#fdecec; color:#991b1b; border-color:#dc2626; }
.zas-admin .zas-set-savebar .btn-primary {
  background:var(--zenx-accent,#2f80ed); color:#fff;
  border:1px solid var(--zenx-accent,#2f80ed); font-weight:700; }
.zas-admin .zas-set-savebar .btn-primary:hover,
.zas-admin .zas-set-savebar .btn-primary:focus,
.zas-admin .zas-set-savebar .btn-primary:active {
  background:#1d6fd1; color:#fff; border-color:#1d6fd1; }
.zas-admin .zas-set-btn:focus-visible, .zas-admin .btn-outline-primary:focus-visible,
.zas-admin .btn-outline-danger:focus-visible, .zas-admin .btn-outline-secondary:focus-visible,
.zas-admin .zas-set-savebar .btn-primary:focus-visible {
  outline:3px solid rgba(47,128,237,.55); outline-offset:2px; }
body.zenx-dark .zas-admin .zas-set-btn, body.zenx-dark .zas-admin .btn-outline-secondary,
[data-bs-theme="dark"] .zas-admin .zas-set-btn, [data-bs-theme="dark"] .zas-admin .btn-outline-secondary,
body.dark .zas-admin .zas-set-btn, body.dark .zas-admin .btn-outline-secondary {
  background:#232b36; color:#e8eef5; border-color:#5b6b7d; }
body.zenx-dark .zas-admin .zas-set-btn:hover, body.zenx-dark .zas-admin .btn-outline-secondary:hover,
body.zenx-dark .zas-admin .zas-set-btn:focus, body.zenx-dark .zas-admin .btn-outline-secondary:focus,
body.zenx-dark .zas-admin .zas-set-btn:active, body.zenx-dark .zas-admin .btn-outline-secondary:active,
[data-bs-theme="dark"] .zas-admin .zas-set-btn:hover, [data-bs-theme="dark"] .zas-admin .btn-outline-secondary:hover,
[data-bs-theme="dark"] .zas-admin .zas-set-btn:focus, [data-bs-theme="dark"] .zas-admin .btn-outline-secondary:focus,
body.dark .zas-admin .zas-set-btn:hover, body.dark .zas-admin .btn-outline-secondary:hover,
body.dark .zas-admin .zas-set-btn:focus, body.dark .zas-admin .btn-outline-secondary:focus {
  background:#2c3846; color:#fff; border-color:#8aa0b5; }
body.zenx-dark .zas-admin .btn-outline-primary,
[data-bs-theme="dark"] .zas-admin .btn-outline-primary, body.dark .zas-admin .btn-outline-primary {
  background:#1e2a3a; color:#8fc1f0; border-color:#4a6a8a; }
body.zenx-dark .zas-admin .btn-outline-primary:hover, body.zenx-dark .zas-admin .btn-outline-primary:focus,
[data-bs-theme="dark"] .zas-admin .btn-outline-primary:hover, [data-bs-theme="dark"] .zas-admin .btn-outline-primary:focus,
body.dark .zas-admin .btn-outline-primary:hover, body.dark .zas-admin .btn-outline-primary:focus {
  background:#27394f; color:#cfe6ff; border-color:#8fc1f0; }
body.zenx-dark .zas-admin .btn-outline-danger,
[data-bs-theme="dark"] .zas-admin .btn-outline-danger, body.dark .zas-admin .btn-outline-danger {
  background:#3a2226; color:#fca5a5; border-color:#8a4a52; }
body.zenx-dark .zas-admin .btn-outline-danger:hover, body.zenx-dark .zas-admin .btn-outline-danger:focus,
[data-bs-theme="dark"] .zas-admin .btn-outline-danger:hover, [data-bs-theme="dark"] .zas-admin .btn-outline-danger:focus,
body.dark .zas-admin .btn-outline-danger:hover, body.dark .zas-admin .btn-outline-danger:focus {
  background:#4a2a30; color:#fecaca; border-color:#f87171; }

.zas-admin .zas-set-section { border:1px solid rgba(127,127,127,.42); border-radius:.7rem;
  margin:0 0 .8rem; overflow:hidden; }
.zas-admin .zas-set-head { display:flex; width:100%; align-items:baseline; gap:.6rem; text-align:left;
  background:rgba(127,127,127,.14); border:0; padding:.65rem .9rem; color:inherit; cursor:pointer; }
.zas-admin .zas-set-head .zas-set-title { font-weight:700; font-size:1rem; }
.zas-admin .zas-set-head .zas-set-sub { opacity:.78; font-size:.86rem; }
.zas-admin .zas-set-head .zas-set-count { margin-left:auto; opacity:.7; font-size:.82rem; white-space:nowrap; }
.zas-admin .zas-set-head .zas-set-chev { transition:transform .15s; }
.zas-admin .zas-set-section.zas-open .zas-set-chev { transform:rotate(90deg); }
.zas-admin .zas-set-body { display:none; padding:.35rem .9rem .7rem; }
.zas-admin .zas-set-section.zas-open .zas-set-body { display:block; }
.zas-admin .zas-set-row { display:grid; grid-template-columns:minmax(13rem,20rem) minmax(0,1fr);
  gap:.4rem 1.2rem; align-items:start; padding:.55rem 0; border-bottom:1px solid rgba(127,127,127,.22); }
.zas-admin .zas-set-row:last-child { border-bottom:0; }
.zas-admin .zas-set-label { font-weight:600; line-height:1.3; padding-top:.35rem; }
.zas-admin .zas-set-help { font-weight:400; font-size:.86rem; opacity:.78; margin-top:.15rem; line-height:1.35; }
.zas-admin .zas-set-field { min-width:0; }
.zas-admin .zas-set-field .form-control, .zas-admin .zas-set-field .form-select { width:100%; max-width:34rem; }
.zas-admin .zas-set-field input[type="number"] { max-width:12rem; }
.zas-admin .zas-set-check { padding-top:.45rem; }
.zas-admin .zas-set-check .form-check-input { width:1.25em; height:1.25em; margin:0; float:none; }
.zas-admin .zas-set-key { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
  font-size:.72rem; opacity:.55; margin-top:.2rem; word-break:break-all; }
.zas-admin .zas-set-note { padding:.55rem 0 .1rem; font-size:.9rem; opacity:.85; }
.zas-admin .zas-set-savebar { position:sticky; bottom:0; z-index:5; display:flex; flex-wrap:wrap;
  gap:.6rem; align-items:center; padding:.6rem .2rem; margin-top:.4rem;
  background:rgba(127,127,127,.20); backdrop-filter:blur(6px); border-radius:.5rem;
  border-top:1px solid rgba(127,127,127,.42); }
.zas-admin .zas-set-dirty { font-size:.9rem; opacity:.8; }
.zas-admin .zas-set-dirty.zas-dirty-on { opacity:1; font-weight:700; color:#b45309; }
@media (max-width:720px) {
  .zas-admin .zas-set-row { grid-template-columns:minmax(0,1fr); gap:.25rem; }
  .zas-admin .zas-set-label { padding-top:0; }
  .zas-admin .zas-set-field .form-control, .zas-admin .zas-set-field .form-select { max-width:none; }
}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zas-admin">
  <h1 class="h3">zenX Attribute Stock <small class="text-muted"><?= ZenxAttributeStockManager::VERSION ?></small></h1>
  <p class="text-muted zas-intro">Quantity, model/SKU, barcode and picture for each attribute
     combination. On the product page, choosing attributes swaps the main picture
     to the variant / attribute picture. (Dynamic price, model and quantity
     updating is the separate zenX Dynamic Price Updater plugin, under Tools.)</p>

  <?php if (!$tablesOk) { ?>
  <div class="alert alert-danger">The variant-stock tables
    (<code>products_options_stock</code>) were not found. Reinstall the plugin to create them.</div>
  <?php } ?>
  <?php if ($legacy) { ?>
  <div class="alert alert-warning"><strong>Legacy POSM is still enabled, so the zenX storefront hooks are standing down (no double decrement). Installing/upgrading zenX Attribute Stock v1.1.0 deletes the other POSM installs and takes over those hooks; variant-stock data is preserved.</div>
  <?php } ?>
  <?php if (!$enabled) { ?>
  <div class="alert alert-warning">zenX Attribute Stock is disabled in Settings — editing is blocked.</div>
  <?php } ?>

  <div class="zas-stats">
    <div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= number_format($stats['variants']) ?></div>
      <div class="text-muted small">Variant rows</div></div></div>
    <div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= number_format($stats['products']) ?></div>
      <div class="text-muted small">Products with variants</div></div></div>
    <div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= zas_e(ZenxAttributeStockManager::fmtQty((float)$stats['units'])) ?></div>
      <div class="text-muted small">Variant units</div></div></div>
    <div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= number_format($stats['low']) ?></div>
      <div class="text-muted small">Low (≤ <?= $threshold ?>)</div></div></div>
    <div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= number_format($stats['out']) ?></div>
      <div class="text-muted small">Out of stock</div></div></div>
    <div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= number_format($stats['mismatches']) ?></div>
      <div class="text-muted small">Parent ≠ variant sum</div></div></div>
  </div>

  <ul class="nav nav-tabs mb-3">
    <?php foreach ($tabs as $key => $label) { ?>
    <li class="nav-item"><a class="nav-link<?= $tab === $key ? ' active' : '' ?>"
      href="<?= zas_link('tab=' . $key . ($key === 'product' && $productsId > 0
        ? '&products_id=' . $productsId : '')) ?>"><?= zas_e($label) ?></a></li>
    <?php } ?>
  </ul>

<?php if ($tab === 'variants') { ?>
  <form method="get" action="<?= zas_link('tab=variants') ?>" class="zas-searchbar">
    <input type="hidden" name="cmd" value="zenx_attribute_stock">
    <input type="hidden" name="tab" value="variants">
    <input type="search" class="form-control zas-search" name="q" value="<?= zas_e($q) ?>"
      placeholder="Search product, model, variant model, barcode, picture or product ID">
    <select class="form-select zas-filter" name="filter">
      <?php foreach (['all' => 'All variants', 'low' => 'Low stock', 'out' => 'Out of stock',
          'negative' => 'Negative stock', 'mismatch' => 'Parent ≠ variant sum',
          'orphan' => 'Orphan (product gone)',
          'novariant' => 'Attributes but no variant rows',
          'bis' => 'Back-in-stock date set'] as $k => $label) { ?>
      <option value="<?= $k ?>"<?= $filter === $k ? ' selected' : '' ?>><?= zas_e($label) ?></option>
      <?php } ?>
    </select>
    <button class="btn btn-primary" type="submit">Search</button>
  </form>

  <?php if ($tablesOk && ZenxAttributeStockManager::bisReminderDays() > 0
        && ZenxAttributeStockManager::bisReminderCount() > 0) { ?>
  <div class="zas-reminder"><strong>Back-in-stock reminder:</strong>
    <?= number_format(ZenxAttributeStockManager::bisReminderCount()) ?> variant(s) with a
    [date] label are due within <?= ZenxAttributeStockManager::bisReminderDays() ?> day(s)
    or overdue. <a href="<?= zas_link('tab=labels') ?>">Review on Define Labels</a>.</div>
  <?php } ?>
  <?php $chipCounts = $tablesOk ? ZenxAttributeStockManager::variantFilterCounts($q)
      : ['all' => 0, 'orphan' => 0, 'low' => 0, 'out' => 0]; ?>
  <div class="zas-chips" aria-label="Variant filters">
    <?php foreach (['all' => 'All', 'orphan' => 'Orphaned (product gone)',
        'low' => 'Low', 'out' => 'Out'] as $chipKey => $chipLabel) { ?>
    <a class="zas-chip<?= $chipKey === 'orphan' ? ' zas-chip-orphan' : '' ?><?= $filter === $chipKey ? ' zas-chip-active' : '' ?>"
      href="<?= zas_link('tab=variants&filter=' . $chipKey . '&q=' . urlencode($q)) ?>">
      <?= zas_e($chipLabel) ?> <span class="zas-chip-count"><?= number_format($chipCounts[$chipKey]) ?></span></a>
    <?php } ?>
  </div>

  <?php if ($tablesOk && in_array($filter, ['all', 'orphan'], true)) {
      $orphans = ZenxAttributeStockManager::orphanPreview();
      if ($orphans['rows'] > 0) { ?>
  <div class="zas-orphan-card">
    <h2>Orphaned variant rows — cleanup preview</h2>
    <p>Rows shown in red as <span class="text-danger"><strong>Product #N gone</strong></span>
       mean the product was deleted and its variant row was left behind.
       There are <strong><?= number_format($orphans['rows']) ?></strong> orphaned row(s)
       from <strong><?= number_format($orphans['products']) ?></strong> deleted product(s)
       (<?= zas_e(ZenxAttributeStockManager::fmtQty((float)$orphans['units'])) ?> units,
       <?= number_format($orphans['attribute_rows']) ?> attribute link row(s))<?php
       if ($orphans['product_ids']) { ?> — product #<?= zas_e(implode(', #', $orphans['product_ids'])) ?><?php
       if ($orphans['products'] > count($orphans['product_ids'])) { ?> and more<?php } } ?>.</p>
    <p>Deleting them only removes these leftover variant rows — no live product is touched.
       A restorable SQL backup is written to the logs folder first; if the backup
       cannot be written, nothing is deleted.</p>
    <form method="post" action="<?= zas_link('tab=variants&action=delete_orphans&filter='
        . urlencode($filter) . '&q=' . urlencode($q)) ?>"
        onsubmit="return confirm('Delete <?= number_format($orphans['rows']) ?> orphaned variant row(s)? A backup is saved to the logs folder first.');">
      <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
      <label class="zas-check" for="zasConfirmOrphans">
        <input class="form-check-input" type="checkbox" name="confirm_orphans" value="1"
          id="zasConfirmOrphans"> Confirm orphan cleanup</label>
      <button class="btn btn-outline-danger" type="submit">Delete orphaned rows</button>
    </form>
  </div>
  <?php } } ?>

  <?php if ($filter === 'novariant') {
      $rows = $tablesOk ? ZenxAttributeStockManager::productsWithoutVariants($q) : []; ?>
  <p><?= number_format(count($rows)) ?> product(s) have attributes but no variant stock rows.
     Open one to add variant rows.</p>
  <div class="table-responsive"><table class="table table-sm table-striped align-middle">
    <thead><tr><th>Product</th><th>Model</th><th class="zas-num">Parent qty</th>
      <th class="zas-num">Attribute values</th><th class="zas-num">Options</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r) { ?>
      <tr><td><?= zas_e($r['products_name']) ?> <span class="text-muted">#<?= (int)$r['products_id'] ?></span></td>
        <td><?= zas_e($r['products_model']) ?></td>
        <td class="zas-num"><?= zas_e(ZenxAttributeStockManager::fmtQty((float)$r['products_quantity'])) ?></td>
        <td class="zas-num"><?= (int)$r['attr_count'] ?></td>
        <td class="zas-num"><?= (int)$r['option_count'] ?></td>
        <td><a class="btn btn-sm btn-outline-primary"
          href="<?= zas_link('tab=product&products_id=' . (int)$r['products_id']) ?>">Open</a></td></tr>
    <?php } ?>
    </tbody></table></div>
  <?php } else {
      [$rows, $total] = $tablesOk
          ? ZenxAttributeStockManager::variants($q, $filter, $pageNum, $perPage) : [[], 0];
      $pages = max(1, (int)ceil($total / $perPage)); ?>
  <p class="zas-count"><strong><?= number_format($total) ?></strong> variant row(s).
     Tick rows to save, bulk-adjust or delete them.</p>
  <form method="post" action="<?= zas_link('tab=variants&filter=' . urlencode($filter)
      . '&q=' . urlencode($q) . '&page=' . $pageNum) ?>">
    <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
    <input type="hidden" name="selection_scope" id="zasSelectionScope" value="page">
    <div class="zas-selectbar" id="zasSelectBar" aria-live="polite">
      <span id="zasSelectText"></span>
      <button type="button" class="btn btn-sm btn-primary" id="zasSelectMatching"
        data-total="<?= (int)$total ?>">Select all <?= number_format($total) ?> matching this filter</button>
      <button type="button" class="btn btn-sm btn-outline-secondary zas-set-btn"
        id="zasClearSelection">Clear selection</button>
    </div>
    <div class="zas-toolbar" aria-label="Ticked variant actions">
      <div class="zas-group">
        <label class="zas-check" for="zasSelectAllPage">
          <input class="form-check-input zas-select-all" type="checkbox"
            id="zasSelectAllPage"> Select all on page</label>
        <span class="text-muted small" id="zasSelectedCount"></span>
      </div>
      <div class="zas-divider" aria-hidden="true"></div>
      <div class="zas-group">
        <button class="btn btn-primary" type="submit" name="action"
          value="save_selected" formaction="<?= zas_link('tab=variants&action=save_selected&filter='
          . urlencode($filter) . '&q=' . urlencode($q) . '&page=' . $pageNum) ?>">Save ticked</button>
      </div>
      <div class="zas-divider" aria-hidden="true"></div>
      <div class="zas-group">
        <label class="form-label small mb-0" for="zasBulkMode">Bulk qty</label>
        <select class="form-select" name="bulk_mode" id="zasBulkMode">
          <option value="add">Add / subtract</option><option value="set">Set to</option>
        </select>
        <input type="number" step="any" class="form-control zas-qty" name="bulk_value"
          value="0" aria-label="Bulk quantity value">
        <button class="btn btn-outline-primary" type="submit"
          formaction="<?= zas_link('tab=variants&action=bulk_adjust&filter=' . urlencode($filter)
          . '&q=' . urlencode($q) . '&page=' . $pageNum) ?>">Apply</button>
      </div>
      <div class="zas-divider" aria-hidden="true"></div>
      <div class="zas-group">
        <label class="form-label small mb-0" for="zasBulkLabel">Out-of-stock label</label>
        <?= zas_label_select('bulk_label_id', ZenxAttributeStockManager::defaultLabelId(), 'form-select') ?>
        <button class="btn btn-outline-primary" type="submit"
          formaction="<?= zas_link('tab=variants&action=bulk_label&filter=' . urlencode($filter)
          . '&q=' . urlencode($q) . '&page=' . $pageNum) ?>">Apply label</button>
        <a class="btn btn-outline-secondary zas-set-btn" href="<?= zas_link('tab=labels') ?>">Define Labels</a>
      </div>
      <div class="zas-divider" aria-hidden="true"></div>
      <div class="zas-group">
        <label class="zas-check" for="zasConfirmDelete">
          <input class="form-check-input" type="checkbox" name="confirm" value="1"
            id="zasConfirmDelete"> Confirm delete</label>
        <button class="btn btn-outline-danger" type="submit"
          formaction="<?= zas_link('tab=variants&action=delete_selected&filter=' . urlencode($filter)
          . '&q=' . urlencode($q) . '&page=' . $pageNum) ?>">Delete ticked</button>
      </div>
    </div>
    <div class="table-responsive"><table class="table table-sm table-striped align-middle">
      <thead><tr><th><input type="checkbox" class="form-check-input zas-select-all"
        aria-label="Select all on page"></th><th>Product</th><th>Variant</th><th>Variant model / SKU</th>
        <th>Barcode</th><th>Picture</th><th>Out-of-stock label</th><th>Back-in-stock date</th>
        <th class="zas-num">Qty</th><th class="zas-num">Parent qty</th>
        <th>Last modified</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r) {
          $qty = (float)$r['products_quantity'];
          $cls = $qty <= 0 ? 'zas-out' : ($qty <= $threshold ? 'zas-low' : '');
          $bisDue = ZenxAttributeStockManager::bisReminderDays() > 0
              && zas_bis_value($r) !== ''
              && str_contains((string)($r['oos_label'] ?? ''), '[date]')
              && zas_bis_value($r) <= date('Y-m-d', strtotime('+' . ZenxAttributeStockManager::bisReminderDays() . ' days'));
          if ($bisDue) $cls .= ' zas-bis-due'; ?>
        <tr class="<?= $cls ?>">
          <td><input type="checkbox" class="form-check-input zas-row-check" name="pos_ids[]"
            value="<?= (int)$r['pos_id'] ?>" aria-label="Select variant row"></td>
          <td><?php if ($r['products_name'] !== null) { ?>
            <a href="<?= zas_link('tab=product&products_id=' . (int)$r['products_id']) ?>">
              <?= zas_e($r['products_name']) ?></a>
            <span class="text-muted">(<?= zas_e($r['products_model']) ?>)</span>
            <?php } else { ?><span class="text-danger">Product #<?= (int)$r['products_id'] ?> gone</span><?php } ?>
          </td>
          <td><?= zas_e($r['variant_label'] ?: '(no attributes)') ?></td>
          <td><input type="text" class="form-control form-control-sm zas-model" maxlength="32"
            name="model[<?= (int)$r['pos_id'] ?>]" value="<?= zas_e($r['pos_model'] ?? '') ?>"
            aria-label="Variant model"></td>
          <td><input type="text" class="form-control form-control-sm zas-barcode" maxlength="128"
            name="barcode[<?= (int)$r['pos_id'] ?>]" value="<?= zas_e($r['pos_barcode'] ?? '') ?>"
            placeholder="Barcode" aria-label="Variant barcode"></td>
          <td><?php if (!empty($r['pos_image'])) { ?><img class="zas-thumb" alt=""
            src="<?= zas_e((defined('DIR_WS_CATALOG_IMAGES') ? DIR_WS_CATALOG_IMAGES : DIR_WS_IMAGES) . $r['pos_image']) ?>"
            title="<?= zas_e($r['pos_image']) ?>"><?php } else { ?><span class="text-muted small">—</span><?php } ?></td>
          <td><?= zas_label_select('label[' . (int)$r['pos_id'] . ']', (int)($r['pos_name_id'] ?? 0)) ?>
            <?php if ($qty <= 0 && !empty($r['oos_label'])) { ?><div class="small" style="color:<?= zas_e(ZenxAttributeStockManager::normaliseColor((string)($r['oos_label_color'] ?? ''))) ?>"><?= zas_e(ZenxAttributeStockManager::labelText((string)$r['oos_label'], zas_bis_value($r))) ?></div><?php } ?></td>
          <td><input type="date" class="form-control form-control-sm zas-bis"
            name="bis[<?= (int)$r['pos_id'] ?>]" value="<?= zas_e(zas_bis_value($r)) ?>"
            aria-label="Back-in-stock date"></td>
          <td class="zas-num"><input type="number" step="any"
            class="form-control form-control-sm zas-qty" name="qty[<?= (int)$r['pos_id'] ?>]"
            value="<?= zas_e(ZenxAttributeStockManager::fmtQty($qty)) ?>"></td>
          <td class="zas-num"><?= $r['parent_qty'] === null ? '—'
              : zas_e(ZenxAttributeStockManager::fmtQty((float)$r['parent_qty'])) ?></td>
          <td class="small text-muted"><?= zas_e($r['last_modified']) ?></td>
          <td class="small text-muted">#<?= (int)$r['pos_id'] ?></td>
        </tr>
      <?php } ?>
      <?php if (!$rows) { ?><tr><td colspan="12" class="text-muted">No variant rows match.</td></tr><?php } ?>
      </tbody></table></div>
  </form>
  <script>
  (function () {
    var checks = Array.prototype.slice.call(document.querySelectorAll('.zas-row-check'));
    var masters = Array.prototype.slice.call(document.querySelectorAll('.zas-select-all'));
    var scope = document.getElementById('zasSelectionScope');
    var bar = document.getElementById('zasSelectBar');
    var text = document.getElementById('zasSelectText');
    var count = document.getElementById('zasSelectedCount');
    var matchBtn = document.getElementById('zasSelectMatching');
    var clearBtn = document.getElementById('zasClearSelection');
    if (!checks.length || !scope || !bar) return;
    var total = matchBtn ? parseInt(matchBtn.getAttribute('data-total'), 10) || 0 : 0;
    function selected() { return checks.filter(function (c) { return c.checked; }).length; }
    function refresh() {
      var n = selected();
      var allPage = n === checks.length && n > 0;
      masters.forEach(function (m) {
        m.checked = allPage;
        m.indeterminate = n > 0 && !allPage;
      });
      count.textContent = scope.value === 'matching'
        ? total.toLocaleString() + ' matching selected'
        : (n ? n + ' selected' : '');
      if (scope.value === 'matching') {
        text.textContent = 'All ' + total.toLocaleString()
          + ' rows matching this filter are selected. Bulk qty, Apply label and Delete apply to all of them;'
          + ' Save ticked saves the fields on this page.';
        matchBtn.style.display = 'none';
        bar.classList.add('zas-show');
      } else if (allPage && total > checks.length) {
        text.textContent = 'All ' + checks.length + ' rows on this page are selected.';
        matchBtn.style.display = '';
        bar.classList.add('zas-show');
      } else {
        bar.classList.remove('zas-show');
      }
    }
    masters.forEach(function (m) {
      m.addEventListener('change', function () {
        scope.value = 'page';
        checks.forEach(function (c) { c.checked = m.checked; });
        refresh();
      });
    });
    checks.forEach(function (c) {
      c.addEventListener('change', function () {
        if (scope.value === 'matching') scope.value = 'page';
        refresh();
      });
    });
    if (matchBtn) matchBtn.addEventListener('click', function () {
      scope.value = 'matching';
      checks.forEach(function (c) { c.checked = true; });
      refresh();
    });
    if (clearBtn) clearBtn.addEventListener('click', function () {
      scope.value = 'page';
      checks.forEach(function (c) { c.checked = false; });
      refresh();
    });
    var form = scope.form;
    if (form) form.addEventListener('submit', function (ev) {
      var btn = ev.submitter;
      var action = btn && btn.getAttribute('formaction') || '';
      if (scope.value === 'matching' && /action=(delete_selected|bulk_adjust|bulk_label)/.test(action)) {
        var verb = action.indexOf('delete_selected') !== -1 ? 'Delete' : (action.indexOf('bulk_label') !== -1 ? 'Assign label to' : 'Bulk-adjust');
        if (!window.confirm(verb + ' all ' + total.toLocaleString()
            + ' rows matching this filter?')) ev.preventDefault();
      }
    });
    refresh();
  })();
  </script>
  <?php if ($pages > 1) { ?>
  <nav><ul class="pagination">
    <?php for ($i = 1; $i <= $pages; $i++) { ?>
    <li class="page-item<?= $i === $pageNum ? ' active' : '' ?>"><a class="page-link"
      href="<?= zas_link('tab=variants&filter=' . urlencode($filter) . '&q=' . urlencode($q)
        . '&page=' . $i) ?>"><?= $i ?></a></li>
    <?php } ?>
  </ul></nav>
  <?php } ?>
  <?php } ?>
<?php } ?>

<?php if ($tab === 'product') {
    $product = ($tablesOk && $productsId > 0) ? ZenxAttributeStockManager::product($productsId) : null; ?>
  <?php $pickerCategory = max(0, (int)($_GET['picker_category'] ?? 0));
      $pickerQ = trim((string)($_GET['picker_q'] ?? ''));
      $pickerProducts = $tablesOk
          ? ZenxAttributeStockManager::pickerProducts($pickerCategory, $pickerQ) : []; ?>
  <form method="get" class="zas-openbar">
    <input type="hidden" name="cmd" value="zenx_attribute_stock">
    <input type="hidden" name="tab" value="product">
    <select class="form-select" name="picker_category" aria-label="Category" style="max-width:16rem">
      <option value="0">All categories</option>
      <?php foreach (ZenxAttributeStockManager::categories() as $cat) { ?>
      <option value="<?= (int)$cat['categories_id'] ?>"<?= $pickerCategory === (int)$cat['categories_id'] ? ' selected' : '' ?>><?= zas_e($cat['categories_name']) ?></option>
      <?php } ?>
    </select>
    <input type="search" class="form-control" name="picker_q" value="<?= zas_e($pickerQ) ?>"
      placeholder="Search product name / model" aria-label="Search products" style="max-width:16rem">
    <button class="btn btn-outline-primary" type="submit">Find products</button>
  </form>
  <form method="get" class="zas-openbar">
    <input type="hidden" name="cmd" value="zenx_attribute_stock">
    <input type="hidden" name="tab" value="product">
    <select class="form-select" name="products_id" aria-label="Product with attributes" style="max-width:34rem">
      <option value="0">Choose a product with attributes…</option>
      <?php foreach ($pickerProducts as $pp) { ?>
      <option value="<?= (int)$pp['products_id'] ?>"<?= $productsId === (int)$pp['products_id'] ? ' selected' : '' ?>><?= zas_e($pp['products_name']) ?> (<?= zas_e($pp['products_model']) ?>, #<?= (int)$pp['products_id'] ?>, <?= (int)$pp['variant_count'] ?> variant row(s)<?= (int)$pp['products_status'] === 1 ? '' : ', disabled' ?>)</option>
      <?php } ?>
    </select>
    <button class="btn btn-primary" type="submit">Open product</button>
    <span class="text-muted small">Or type a product ID in the address, or click a product name in Variant Stock.</span>
  </form>
  <?php if ($productsId > 0 && $product === null) { ?>
  <div class="alert alert-danger">Product #<?= $productsId ?> was not found.</div>
  <?php } elseif ($product !== null) {
      $variants = ZenxAttributeStockManager::productVariants($productsId);
      $options = ZenxAttributeStockManager::productAttributeOptions($productsId);
      $parentQty = (float)$product['products_quantity'];
      $sum = (float)$product['variant_sum'];
      $mismatch = $parentQty !== $sum && (int)$product['variant_count'] > 0; ?>
  <h2 class="h5"><?= zas_e($product['products_name']) ?>
    <span class="text-muted">(<?= zas_e($product['products_model']) ?>, #<?= $productsId ?>)</span></h2>
  <p>Parent quantity <strong><?= zas_e(ZenxAttributeStockManager::fmtQty($parentQty)) ?></strong> ·
     variant sum <strong><?= zas_e(ZenxAttributeStockManager::fmtQty($sum)) ?></strong> ·
     <?= (int)$product['variant_count'] ?> variant row(s)
     <?php if ($mismatch) { ?><span class="badge bg-warning text-dark">mismatch</span><?php } ?></p>

  <?php if ((int)$product['variant_count'] > 0) { ?>
  <form method="post" class="mb-3" action="<?= zas_link('tab=product&action=resync_product&products_id=' . $productsId) ?>">
    <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
    <input type="hidden" name="products_id" value="<?= $productsId ?>">
    <div class="form-check d-inline-block me-2">
      <input class="form-check-input" type="checkbox" name="confirm" value="1" id="zasResyncConfirm">
      <label class="form-check-label" for="zasResyncConfirm">
        Set parent quantity to <?= zas_e(ZenxAttributeStockManager::fmtQty($sum)) ?> (preview: <?= zas_e(ZenxAttributeStockManager::fmtQty($parentQty)) ?> → <?= zas_e(ZenxAttributeStockManager::fmtQty($sum)) ?>)</label>
    </div>
    <button class="btn btn-outline-primary btn-sm" type="submit">Resync parent</button>
  </form>
  <?php } ?>

  <div class="table-responsive"><table class="table table-sm table-striped align-middle">
    <thead><tr><th>Variant</th><th>Variant model / SKU</th><th>Barcode</th><th>Picture</th>
      <th>Out-of-stock label</th><th>Back-in-stock date</th>
      <th class="zas-num">Qty</th><th class="zas-pairs">Pairs</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($variants as $r) { $qty = (float)$r['products_quantity']; ?>
      <tr class="<?= $qty <= 0 ? 'zas-out' : ($qty <= $threshold ? 'zas-low' : '') ?>">
        <td><?= zas_e($r['variant_label'] ?: '(no attributes)') ?>
          <span class="text-muted small">#<?= (int)$r['pos_id'] ?></span></td>
        <td colspan="8">
          <form method="post" class="zas-variant-row"
            action="<?= zas_link('tab=product&action=save_variant&products_id=' . $productsId) ?>">
            <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
            <input type="hidden" name="pos_id" value="<?= (int)$r['pos_id'] ?>">
            <input type="text" class="form-control form-control-sm zas-model" maxlength="32"
              name="model" value="<?= zas_e($r['pos_model'] ?? '') ?>" aria-label="Variant model">
            <input type="text" class="form-control form-control-sm zas-barcode" maxlength="128"
              name="barcode" value="<?= zas_e($r['pos_barcode'] ?? '') ?>" placeholder="Barcode"
              aria-label="Variant barcode">
            <span class="d-inline-flex align-items-center gap-1">
              <?php if (!empty($r['pos_image'])) { ?><img class="zas-thumb" alt=""
                src="<?= zas_e((defined('DIR_WS_CATALOG_IMAGES') ? DIR_WS_CATALOG_IMAGES : DIR_WS_IMAGES) . $r['pos_image']) ?>"><?php } ?>
              <input type="text" class="form-control form-control-sm zas-image" maxlength="255"
                name="image" value="<?= zas_e($r['pos_image'] ?? '') ?>"
                placeholder="Picture path e.g. attributes/red.jpg"
                aria-label="Variant picture path"></span>
            <?= zas_label_select('label', (int)($r['pos_name_id'] ?? 0)) ?>
            <input type="date" class="form-control form-control-sm zas-bis" name="bis"
              value="<?= zas_e(zas_bis_value($r)) ?>" aria-label="Back-in-stock date">
            <input type="number" step="any" class="form-control form-control-sm zas-qty"
              name="qty" value="<?= zas_e(ZenxAttributeStockManager::fmtQty($qty)) ?>"
              aria-label="Variant quantity">
            <span class="zas-pairs small text-muted"><?= zas_e($r['pairs']) ?></span>
            <span class="zas-actions">
              <label class="zas-check small"><input class="form-check-input" type="checkbox"
                name="confirm" value="1"> confirm</label>
              <button class="btn btn-sm btn-primary" type="submit">Save</button>
              <button class="btn btn-sm btn-outline-danger" type="submit"
                formaction="<?= zas_link('tab=product&action=delete_variant&products_id=' . $productsId) ?>">Delete</button>
            </span>
          </form>
        </td>
      </tr>
    <?php } ?>
    <?php if (!$variants) { ?><tr><td colspan="9" class="text-muted">
      No variant rows yet for this product.</td></tr><?php } ?>
    </tbody></table></div>

  <h3 class="h6 mt-4">Add a variant row</h3>
  <?php if (!$options) { ?>
  <p class="text-muted">This product has no attributes assigned, so there are no combinations to add.</p>
  <?php } else { ?>
  <form method="post" class="zas-add-variant"
    action="<?= zas_link('tab=product&action=add_variant&products_id=' . $productsId) ?>">
    <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
    <input type="hidden" name="products_id" value="<?= $productsId ?>">
    <?php foreach ($options as $optionId => $option) { ?>
    <div class="zas-field"><label class="form-label small"><?= zas_e($option['name']) ?></label>
      <select class="form-select" name="pair[<?= (int)$optionId ?>]">
        <option value="0">— not part of variant —</option>
        <?php foreach ($option['values'] as $valueId => $valueName) { ?>
        <option value="<?= (int)$valueId ?>"><?= zas_e($valueName) ?></option>
        <?php } ?>
      </select></div>
    <?php } ?>
    <div class="zas-field"><label class="form-label small">Quantity</label>
      <input type="number" step="any" class="form-control" name="new_qty" value="0"></div>
    <div class="zas-field"><label class="form-label small">Variant model / SKU</label>
      <input type="text" class="form-control" maxlength="32" name="new_model" value=""></div>
    <div class="zas-field zas-field-wide"><label class="form-label small">Barcode</label>
      <input type="text" class="form-control" maxlength="128" name="new_barcode" value=""
        placeholder="Scan or type barcode"></div>
    <div class="zas-field zas-field-wide"><label class="form-label small">Picture</label>
      <input type="text" class="form-control" maxlength="255" name="new_image" value=""
        placeholder="Picture path e.g. attributes/red.jpg"></div>
    <div class="zas-field"><label class="form-label small">Out-of-stock label</label>
      <?= zas_label_select('new_label', ZenxAttributeStockManager::defaultLabelId(), 'form-select') ?></div>
    <div class="zas-field"><label class="form-label small">Back-in-stock date</label>
      <input type="date" class="form-control" name="new_bis" value=""></div>
    <button class="btn btn-primary" type="submit">Add variant</button>
  </form>
  <?php } ?>

  <?php [$comboRows, $comboTotal, $comboTruncated] = $tablesOk
      ? ZenxAttributeStockManager::allCombinations($productsId) : [[], 0, false]; ?>
  <h3 class="h6 mt-4">All combinations — Add / Set quantities</h3>
  <p>Every attribute combination for this product (<?= number_format($comboTotal) ?>).
     Leave quantity blank to skip a combination. <strong>Set</strong> replaces the
     quantity; <strong>Add</strong> adds to it (new combinations are created either way).
     <?php if ($comboTruncated) { ?>Showing the first <?= count($comboRows) ?> combinations only.<?php } ?></p>
  <form method="post" action="<?= zas_link('tab=product&action=save_combinations&products_id=' . $productsId) ?>">
    <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
    <input type="hidden" name="products_id" value="<?= $productsId ?>">
    <div class="zas-toolbar">
      <div class="zas-group" role="radiogroup" aria-label="Quantity mode">
        <label class="zas-check"><input class="form-check-input" type="radio" name="combo_mode" value="set" checked> Set quantity</label>
        <label class="zas-check"><input class="form-check-input" type="radio" name="combo_mode" value="add"> Add to quantity</label>
      </div>
      <div class="zas-divider" aria-hidden="true"></div>
      <div class="zas-group">
        <label class="form-label small mb-0" for="zasDefaultModel">Default model</label>
        <input type="text" class="form-control zas-model" maxlength="32" name="default_model"
          id="zasDefaultModel" value="<?= zas_e($product['products_model']) ?>">
        <label class="zas-check"><input class="form-check-input" type="checkbox"
          name="fill_blank_models" value="1"> Use for blank variant models</label>
      </div>
      <button class="btn btn-primary" type="submit">Save combinations</button>
    </div>
    <div class="table-responsive"><table class="table table-sm table-striped align-middle">
      <thead><tr><th>Combination</th><th>Variant model / SKU</th><th>Barcode</th>
        <th>Out-of-stock label</th><th>Back-in-stock date</th><th class="zas-num">Current qty</th>
        <th class="zas-num">Quantity</th></tr></thead>
      <tbody>
      <?php foreach ($comboRows as $i => $combo) {
          $ex = $combo['existing'];
          $pairStr = [];
          foreach ($combo['pairs'] as $oid => $vid) $pairStr[] = $oid . ':' . $vid; ?>
        <tr class="<?= $ex === null ? '' : ((float)$ex['products_quantity'] <= 0 ? 'zas-out' : '') ?>">
          <td><?= zas_e($combo['label']) ?><?php if ($ex === null) { ?>
            <span class="badge bg-secondary">new</span><?php } else { ?>
            <span class="text-muted small">#<?= (int)$ex['pos_id'] ?></span><?php } ?>
            <input type="hidden" name="combo[<?= $i ?>][pairs]" value="<?= zas_e(implode(';', $pairStr)) ?>"></td>
          <td><input type="text" class="form-control form-control-sm zas-model" maxlength="32"
            name="combo[<?= $i ?>][model]" value="<?= zas_e($ex['pos_model'] ?? '') ?>"></td>
          <td><input type="text" class="form-control form-control-sm zas-barcode" maxlength="128"
            name="combo[<?= $i ?>][barcode]" value="<?= zas_e($ex['pos_barcode'] ?? '') ?>"></td>
          <td><?= zas_label_select('combo[' . $i . '][label]',
              (int)($ex['pos_name_id'] ?? ZenxAttributeStockManager::defaultLabelId())) ?></td>
          <td><input type="date" class="form-control form-control-sm zas-bis"
            name="combo[<?= $i ?>][bis]" value="<?= zas_e($ex ? zas_bis_value($ex) : '') ?>"></td>
          <td class="zas-num"><?= $ex === null ? '—'
              : zas_e(ZenxAttributeStockManager::fmtQty((float)$ex['products_quantity'])) ?></td>
          <td class="zas-num"><input type="number" step="any" class="form-control form-control-sm zas-qty"
            name="combo[<?= $i ?>][qty]" value="" placeholder="skip"></td>
        </tr>
      <?php } ?>
      <?php if (!$comboRows) { ?><tr><td colspan="7" class="text-muted">No attribute combinations.</td></tr><?php } ?>
      </tbody></table></div>
  </form>
  <?php } ?>
<?php } ?>


<?php if ($tab === 'labels') {
    $labelRows = $tablesOk ? ZenxAttributeStockManager::labels() : [];
    $reminderDays = ZenxAttributeStockManager::bisReminderDays();
    $reminderRows = $tablesOk ? ZenxAttributeStockManager::bisReminderRows(50) : [];
    $reminderCount = $tablesOk ? ZenxAttributeStockManager::bisReminderCount() : 0; ?>
  <h2 class="h5">Define out-of-stock labels</h2>
  <p>Define the labels you assign to variant combinations. When a variant is
     out of stock, shoppers see its label&rsquo;s <strong>display text</strong> instead of a
     generic out-of-stock message, on the product page and in the cart.
     Put <code>[date]</code> in the display text where the variant&rsquo;s
     back-in-stock date should appear (for example
     <code>Back in stock [date]</code>); the date is set per variant on
     Variant Stock / Product Detail. Display text is limited to 64
     characters and cannot contain a comma. Existing labels and every
     variant assignment are kept as they are.</p>
  <div class="table-responsive"><table class="table table-sm table-striped align-middle">
    <thead><tr><th>ID</th><th>Label name (admin)</th><th>Display text (shoppers)</th>
      <th>Colour</th><th>Preview</th><th class="zas-num">Assigned</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($labelRows as $label) { $lid = (int)$label['pos_name_id']; ?>
      <tr>
        <td>#<?= $lid ?></td>
        <td colspan="6">
          <form method="post" class="zas-label-row"
            action="<?= zas_link('tab=labels&action=label_update') ?>">
            <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
            <input type="hidden" name="label_id" value="<?= $lid ?>">
            <input type="text" class="form-control form-control-sm" maxlength="64" required
              name="label_name" value="<?= zas_e($label['label_name']) ?>" aria-label="Label name">
            <input type="text" class="form-control form-control-sm" maxlength="64" required
              name="label_display" value="<?= zas_e($label['display_text']) ?>" aria-label="Display text">
            <input type="color" class="form-control form-control-sm zas-color" name="label_color"
              value="<?= zas_e(ZenxAttributeStockManager::normaliseColor((string)$label['label_color'])) ?>"
              aria-label="Label colour">
            <span class="zas-label-preview" style="color:<?= zas_e(ZenxAttributeStockManager::normaliseColor((string)$label['label_color'])) ?>">
              <?= zas_e(ZenxAttributeStockManager::labelText((string)$label['display_text'], date('Y-m-d', strtotime('+14 days')))) ?></span>
            <span class="zas-num"><?= number_format((int)$label['assigned']) ?>
              <span class="text-muted small">(<?= number_format((int)$label['assigned_out']) ?> out)</span></span>
            <span class="zas-actions">
              <button class="btn btn-sm btn-primary" type="submit">Save</button>
              <label class="zas-check small"><input class="form-check-input" type="checkbox"
                name="confirm" value="1"> confirm</label>
              <button class="btn btn-sm btn-outline-danger" type="submit"
                formaction="<?= zas_link('tab=labels&action=label_delete') ?>">Delete</button>
            </span>
          </form>
        </td>
      </tr>
    <?php } ?>
    <?php if (!$labelRows) { ?><tr><td colspan="7" class="text-muted">No labels defined yet — add one below.</td></tr><?php } ?>
    </tbody></table></div>
  <p class="text-muted small">A label that is assigned to variant rows cannot be deleted —
     reassign those variants first (Variant Stock: tick rows, choose a label, Apply label).</p>

  <h3 class="h6 mt-4">Add a label</h3>
  <form method="post" class="zas-add-variant" action="<?= zas_link('tab=labels&action=label_create') ?>">
    <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
    <div class="zas-field"><label class="form-label small">Label name (admin)</label>
      <input type="text" class="form-control" maxlength="64" required name="label_name"
        placeholder="e.g. Ships from Vendor"></div>
    <div class="zas-field zas-field-wide"><label class="form-label small">Display text (shoppers, [date] allowed)</label>
      <input type="text" class="form-control" maxlength="64" required name="label_display"
        placeholder="e.g. Back in stock [date]"></div>
    <div class="zas-field"><label class="form-label small">Colour</label>
      <input type="color" class="form-control zas-color" name="label_color" value="#b45309"></div>
    <button class="btn btn-primary" type="submit">Define label</button>
  </form>

  <h3 class="h6 mt-4">Back-in-stock date reminders</h3>
  <?php if ($reminderDays > 0) { ?>
  <p>Reminder period: <strong><?= $reminderDays ?> day(s)</strong> before the back-in-stock
     date (Settings &rarr; General). <strong><?= number_format($reminderCount) ?></strong>
     variant(s) with a <code>[date]</code> label are due within that period or overdue.</p>
  <?php } else { ?>
  <p>Reminders are off (0 days). Set <strong>Back-in-stock date reminder</strong> in
     Settings &rarr; General to be warned before a date arrives. Variants below already
     have a back-in-stock date that has arrived or passed.</p>
  <?php } ?>
  <?php if (!$reminderRows) { ?>
  <p class="text-success">Nothing due.</p>
  <?php } else { ?>
  <div class="table-responsive"><table class="table table-sm table-striped align-middle">
    <thead><tr><th>Product</th><th>Variant</th><th>Label</th><th>Back-in-stock date</th>
      <th class="zas-num">Qty</th></tr></thead>
    <tbody>
    <?php foreach ($reminderRows as $r) { ?>
      <tr class="zas-bis-due">
        <td><?php if ($r['products_name'] !== null) { ?><a href="<?= zas_link('tab=product&products_id=' . (int)$r['products_id']) ?>"><?= zas_e($r['products_name']) ?></a>
          <span class="text-muted">(<?= zas_e($r['products_model']) ?>)</span>
          <?php } else { ?><span class="text-danger">Product #<?= (int)$r['products_id'] ?> gone</span><?php } ?></td>
        <td><?= zas_e($r['variant_label'] ?: '(no attributes)') ?></td>
        <td style="color:<?= zas_e(ZenxAttributeStockManager::normaliseColor((string)$r['label_color'])) ?>">
          <?= zas_e(ZenxAttributeStockManager::labelText((string)$r['display_text'], (string)$r['pos_date'])) ?></td>
        <td><?= zas_e($r['pos_date']) ?></td>
        <td class="zas-num"><?= zas_e(ZenxAttributeStockManager::fmtQty((float)$r['products_quantity'])) ?></td>
      </tr>
    <?php } ?>
    </tbody></table></div>
  <?php if ($reminderCount > count($reminderRows)) { ?>
  <p class="text-muted small">Showing first <?= count($reminderRows) ?> of <?= number_format($reminderCount) ?>.</p>
  <?php } } ?>
<?php } ?>

<?php if ($tab === 'sales') {
    $preset = (string)($_GET['preset'] ?? '30');
    $presets = ['today' => 'Today', '7' => 'Last 7 days', '30' => 'Last 30 days',
        '90' => 'Last 90 days', 'month' => 'This month', 'lastmonth' => 'Last month',
        'year' => 'This year', 'custom' => 'Custom dates'];
    if (!isset($presets[$preset])) $preset = '30';
    $salesEnd = date('Y-m-d');
    $salesStart = date('Y-m-d', strtotime('-29 days'));
    if ($preset === 'today') $salesStart = $salesEnd;
    if ($preset === '7') $salesStart = date('Y-m-d', strtotime('-6 days'));
    if ($preset === '90') $salesStart = date('Y-m-d', strtotime('-89 days'));
    if ($preset === 'month') $salesStart = date('Y-m-01');
    if ($preset === 'lastmonth') {
        $salesStart = date('Y-m-01', strtotime('first day of last month'));
        $salesEnd = date('Y-m-t', strtotime('last day of last month'));
    }
    if ($preset === 'year') $salesStart = date('Y-01-01');
    if ($preset === 'custom') {
        $salesStart = (string)($_GET['start'] ?? $salesStart);
        $salesEnd = (string)($_GET['end'] ?? $salesEnd);
    }
    [$salesRows, $salesTotals] = $tablesOk
        ? ZenxAttributeStockManager::salesReport($salesStart, $salesEnd, $productsId)
        : [[], ['start' => $salesStart, 'end' => $salesEnd, 'qty' => 0, 'revenue' => 0, 'unmatched_qty' => 0]]; ?>
  <h2 class="h5">Variant sales report</h2>
  <p>Units and revenue per variant combination for the chosen period, matched
     from ordered attribute choices. Revenue uses each order line&rsquo;s final price.</p>
  <form method="get" class="zas-searchbar">
    <input type="hidden" name="cmd" value="zenx_attribute_stock">
    <input type="hidden" name="tab" value="sales">
    <select class="form-select zas-filter" name="preset" aria-label="Timeframe">
      <?php foreach ($presets as $k => $label) { ?>
      <option value="<?= $k ?>"<?= $preset === $k ? ' selected' : '' ?>><?= zas_e($label) ?></option>
      <?php } ?>
    </select>
    <label class="form-label small mb-0">From <input type="date" class="form-control" name="start"
      value="<?= zas_e($salesTotals['start']) ?>"></label>
    <label class="form-label small mb-0">To <input type="date" class="form-control" name="end"
      value="<?= zas_e($salesTotals['end']) ?>"></label>
    <label class="form-label small mb-0">Product ID (blank = all)
      <input type="number" class="form-control" name="products_id" min="0"
        value="<?= $productsId ?: '' ?>"></label>
    <button class="btn btn-primary" type="submit">Run report</button>
  </form>
  <p><strong><?= zas_e($salesTotals['start']) ?> to <?= zas_e($salesTotals['end']) ?></strong> ·
     <?= zas_e(ZenxAttributeStockManager::fmtQty((float)$salesTotals['qty'])) ?> variant unit(s) ·
     $<?= number_format((float)$salesTotals['revenue'], 2) ?> revenue
     <?php if ((float)$salesTotals['unmatched_qty'] > 0) { ?> ·
     <?= zas_e(ZenxAttributeStockManager::fmtQty((float)$salesTotals['unmatched_qty'])) ?>
     unit(s) on variant products could not be matched to a current variant row<?php } ?></p>
  <div class="table-responsive"><table class="table table-sm table-striped align-middle">
    <thead><tr><th>Product</th><th>Variant</th><th>Variant model / SKU</th>
      <th class="zas-num">Qty</th><th class="zas-num">% Qty</th>
      <th class="zas-num">Revenue</th><th class="zas-num">% Revenue</th>
      <th class="zas-num">Order lines</th></tr></thead>
    <tbody>
    <?php foreach ($salesRows as $r) { ?>
      <tr><td><a href="<?= zas_link('tab=product&products_id=' . (int)$r['products_id']) ?>"><?= zas_e($r['products_name']) ?></a>
          <span class="text-muted">(<?= zas_e($r['products_model']) ?>)</span></td>
        <td><?= zas_e($r['variant_label'] ?: '(no attributes)') ?></td>
        <td><?= zas_e($r['pos_model']) ?></td>
        <td class="zas-num"><?= zas_e(ZenxAttributeStockManager::fmtQty((float)$r['qty'])) ?></td>
        <td class="zas-num"><?= number_format((float)$r['pct_qty'], 1) ?>%</td>
        <td class="zas-num">$<?= number_format((float)$r['revenue'], 2) ?></td>
        <td class="zas-num"><?= number_format((float)$r['pct_revenue'], 1) ?>%</td>
        <td class="zas-num"><?= number_format((int)$r['orders']) ?></td></tr>
    <?php } ?>
    <?php if (!$salesRows) { ?><tr><td colspan="8" class="text-muted">No variant sales in this period.</td></tr><?php } ?>
    </tbody></table></div>
<?php } ?>

<?php if ($tab === 'duplicates') {
    $dupPerPage = max(10, min(50, $perPage));
    $dup = $tablesOk
        ? ZenxAttributeStockManager::duplicateModels(
            $includeDisabled, $includeBlank, $q, $dupKind, $pageNum, $dupPerPage)
        : ['groups' => [], 'total' => 0, 'summary' => ['groups' => 0, 'base_base' => 0,
            'base_variant' => 0, 'variant_variant' => 0, 'occurrences' => 0]];
    $dupPages = max(1, (int)ceil($dup['total'] / $dupPerPage));
    $dupParams = 'tab=duplicates&dup_kind=' . urlencode($dupKind)
        . '&q=' . urlencode($q)
        . ($includeDisabled ? '&include_disabled=1' : '')
        . ($includeBlank ? '&include_blank=1' : ''); ?>
  <h2 class="h5">Find Duplicate Models</h2>
  <p class="text-muted">Model numbers used more than once across base products and
     variant rows combined, compared trimmed and case-insensitively. A base product
     and one of its own variants sharing a model counts as a duplicate. This report
     is read-only — fix a model from <strong>Edit product</strong> (base model) or
     <strong>Variants</strong> (variant model). Only enabled products are included
     unless you tick otherwise; blank models are left out unless you tick them in.
     Variant rows whose product no longer exists are always listed and marked
     “product gone”.</p>

  <div class="zas-stats zas-stats-4">
    <div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= number_format($dup['summary']['groups']) ?></div>
      <div class="text-muted small">Duplicate models (<?= number_format($dup['summary']['occurrences']) ?> occurrences)</div></div></div>
    <div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= number_format($dup['summary']['base_base']) ?></div>
      <div class="text-muted small">Base product vs base product</div></div></div>
    <div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= number_format($dup['summary']['base_variant']) ?></div>
      <div class="text-muted small">Base product vs variant</div></div></div>
    <div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= number_format($dup['summary']['variant_variant']) ?></div>
      <div class="text-muted small">Variant vs variant</div></div></div>
  </div>

  <form method="get" action="<?= zas_link('tab=duplicates') ?>" class="zas-searchbar">
    <input type="hidden" name="cmd" value="zenx_attribute_stock">
    <input type="hidden" name="tab" value="duplicates">
    <input type="search" class="form-control zas-search" name="q" value="<?= zas_e($q) ?>"
      placeholder="Search duplicate model or product name">
    <select class="form-select zas-filter" name="dup_kind" aria-label="Duplicate type">
      <?php foreach (['all' => 'All duplicates',
          'base_base' => 'Base product vs base product',
          'base_variant' => 'Base product vs variant',
          'variant_variant' => 'Variant vs variant'] as $k => $label) { ?>
      <option value="<?= $k ?>"<?= $dupKind === $k ? ' selected' : '' ?>><?= zas_e($label) ?></option>
      <?php } ?>
    </select>
    <label class="zas-check"><input class="form-check-input" type="checkbox"
      name="include_disabled" value="1"<?= $includeDisabled ? ' checked' : '' ?>>
      Include disabled products</label>
    <label class="zas-check"><input class="form-check-input" type="checkbox"
      name="include_blank" value="1"<?= $includeBlank ? ' checked' : '' ?>>
      Include blank models</label>
    <button class="btn btn-primary" type="submit">Search</button>
  </form>

  <p class="zas-count"><strong><?= number_format($dup['total']) ?></strong>
     duplicate model group(s) match. Page <?= $pageNum ?> of <?= $dupPages ?>.
     <a class="btn btn-sm btn-outline-primary ms-2"
       href="<?= zas_link($dupParams . '&action=export_duplicates_csv&securityToken='
           . urlencode($token)) ?>">Export matching duplicates (CSV)</a></p>

  <?php if (!$dup['groups']) { ?>
  <p class="text-success">No duplicate models found for these choices.</p>
  <?php } else { ?>
  <div class="table-responsive"><table class="table table-sm table-striped align-middle">
    <thead><tr><th>Type</th><th>Product</th><th>Variant</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($dup['groups'] as $group) { ?>
      <tr class="zas-dup-group"><td colspan="4">
        <span class="zas-dup-model"><?= zas_e($group['display_model']) ?></span>
        <span class="badge bg-secondary"><?= (int)$group['occurrence_count'] ?> occurrences</span>
        <span class="badge bg-primary"><?= (int)$group['base_count'] ?> base</span>
        <span class="badge bg-info text-dark"><?= (int)$group['variant_count'] ?> variant</span>
        <?php if ($group['base_count'] > 1) { ?>
        <span class="badge bg-warning text-dark">Base vs base</span><?php } ?>
        <?php if ($group['base_count'] >= 1 && $group['variant_count'] >= 1) { ?>
        <span class="badge bg-warning text-dark">Base vs variant</span><?php } ?>
        <?php if ($group['variant_count'] > 1) { ?>
        <span class="badge bg-warning text-dark">Variant vs variant</span><?php } ?>
      </td></tr>
      <?php foreach ($group['occurrences'] as $occ) {
          $productExists = $occ['products_status'] !== null; ?>
      <tr>
        <td><?php if ($occ['source'] === 'base') { ?>
          <span class="badge bg-primary">Base product</span>
          <?php } else { ?><span class="badge bg-info text-dark">Variant</span><?php } ?></td>
        <td><?php if ($productExists) { ?>
          <?= zas_e($occ['products_name'] ?? '(no name)') ?>
          <span class="text-muted">(<?= zas_e($occ['base_model'] ?? '') ?>)</span>
          <span class="text-muted">#<?= (int)$occ['products_id'] ?></span>
          <?php if ((int)$occ['products_status'] !== 1) { ?>
          <span class="badge bg-secondary">disabled</span><?php } ?>
          <?php } else { ?>
          <span class="text-danger">Product #<?= (int)$occ['products_id'] ?> gone</span>
          <?php } ?></td>
        <td><?php if ($occ['source'] === 'variant') { ?>
          <?= zas_e($occ['variant_label'] ?: '(no attributes)') ?>
          <span class="text-muted">· qty <?= zas_e(ZenxAttributeStockManager::fmtQty((float)$occ['variant_qty'])) ?>
          <?php if (!empty($occ['pos_barcode'])) { ?>
          · barcode <?= zas_e($occ['pos_barcode']) ?><?php } ?>
          · variant #<?= (int)$occ['pos_id'] ?></span>
          <?php } else { ?><span class="text-muted">—</span><?php } ?></td>
        <td><div class="zas-dup-actions">
          <?php if ($productExists) { ?>
          <a class="btn btn-sm btn-outline-primary"
            href="<?= zas_product_edit_link((int)$occ['products_id'], (int)$occ['products_type']) ?>">Edit product</a>
          <a class="btn btn-sm btn-primary rounded-pill zas-bubble-btn"
            href="<?= zas_link('tab=product&products_id=' . (int)$occ['products_id']) ?>">Variants</a>
          <?php } else { ?><span class="text-muted small">—</span><?php } ?>
        </div></td>
      </tr>
      <?php } ?>
    <?php } ?>
    </tbody></table></div>
  <?php if ($dupPages > 1) { ?>
  <nav><ul class="pagination">
    <?php for ($i = 1; $i <= $dupPages; $i++) { ?>
    <li class="page-item<?= $i === $pageNum ? ' active' : '' ?>"><a class="page-link"
      href="<?= zas_link($dupParams . '&page=' . $i) ?>"><?= $i ?></a></li>
    <?php } ?>
  </ul></nav>
  <?php } ?>
  <?php } ?>
<?php } ?>

<?php if ($tab === 'audit') {
    $audit = $tablesOk ? ZenxAttributeStockManager::audit()
        : ['mismatches' => [], 'orphan_product' => [], 'orphan_option' => [],
           'orphan_attribute_row' => [], 'no_attributes' => [], 'duplicate_combos' => [],
           'duplicate_models' => [], 'duplicate_barcodes' => [], 'negative' => []]; ?>
  <h2 class="h5">Parent quantity vs variant sum</h2>
  <?php if (!$audit['mismatches']) { ?><p class="text-success">No mismatches.</p><?php } else { ?>
  <div class="table-responsive"><table class="table table-sm table-striped">
    <thead><tr><th>Product</th><th>Model</th><th class="zas-num">Parent qty</th>
      <th class="zas-num">Variant sum</th><th class="zas-num">Variants</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($audit['mismatches'] as $m) { ?>
      <tr class="zas-mismatch"><td><?= zas_e($m['products_name']) ?></td>
        <td><?= zas_e($m['products_model']) ?></td>
        <td class="zas-num"><?= zas_e(ZenxAttributeStockManager::fmtQty((float)$m['parent_qty'])) ?></td>
        <td class="zas-num"><?= zas_e(ZenxAttributeStockManager::fmtQty((float)$m['variant_sum'])) ?></td>
        <td class="zas-num"><?= (int)$m['variant_count'] ?></td>
        <td><a class="btn btn-sm btn-outline-primary"
          href="<?= zas_link('tab=product&products_id=' . (int)$m['products_id']) ?>">Open</a></td></tr>
    <?php } ?>
    </tbody></table></div>
  <form method="post" class="mb-4" action="<?= zas_link('tab=audit&action=resync_all') ?>">
    <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
    <div class="form-check d-inline-block me-2">
      <input class="form-check-input" type="checkbox" name="confirm" value="1" id="zasResyncAll">
      <label class="form-check-label" for="zasResyncAll">Confirm: set every mismatched parent
        quantity to its variant sum (<?= count($audit['mismatches']) ?> product(s), preview above)</label>
    </div>
    <button class="btn btn-outline-primary btn-sm" type="submit">Resync all mismatched</button>
  </form>
  <?php } ?>

  <?php
  $sections = [
      'orphan_product' => ['Orphan variant rows — product no longer exists', ['pos_id', 'products_id', 'pos_model', 'pos_barcode', 'products_quantity']],
      'orphan_option' => ['Variant attribute rows — option or value no longer exists', ['pos_attribute_id', 'pos_id', 'products_id', 'options_id', 'options_values_id']],
      'orphan_attribute_row' => ['Variant attribute rows — variant row no longer exists', ['pos_attribute_id', 'pos_id', 'products_id']],
      'no_attributes' => ['Variant rows with no attribute pairs', ['pos_id', 'products_id', 'pos_model', 'pos_barcode', 'products_quantity']],
      'duplicate_combos' => ['Duplicate combinations (same product + option/value set)', ['products_id', 'pos_hash', 'c', 'pos_ids']],
      'duplicate_models' => ['Duplicate variant models / SKUs', ['pos_model', 'c', 'pos_ids', 'product_ids']],
      'duplicate_barcodes' => ['Duplicate variant barcodes', ['pos_barcode', 'c', 'pos_ids', 'product_ids']],
  ];
  foreach ($sections as $key => [$title, $cols]) { ?>
  <h2 class="h5 mt-4"><?= zas_e($title) ?>
    <span class="badge bg-secondary"><?= count($audit[$key]) ?></span>
    <?php if ($key === 'duplicate_models') { ?>
    <a class="btn btn-sm btn-outline-primary ms-2"
      href="<?= zas_link('tab=duplicates') ?>">Open Find Duplicate Models</a><?php } ?></h2>
  <?php if (!$audit[$key]) { ?><p class="text-success">None found.</p><?php } else { ?>
  <div class="table-responsive"><table class="table table-sm table-striped">
    <thead><tr><?php foreach ($cols as $c) { ?><th><?= zas_e($c) ?></th><?php } ?></tr></thead>
    <tbody>
    <?php foreach (array_slice($audit[$key], 0, 100) as $r) { ?>
      <tr><?php foreach ($cols as $c) { ?><td><?= zas_e($r[$c] ?? '') ?></td><?php } ?></tr>
    <?php } ?>
    </tbody></table></div>
  <?php if (count($audit[$key]) > 100) { ?>
  <p class="text-muted small">Showing first 100 of <?= count($audit[$key]) ?>.</p><?php } ?>
  <?php } } ?>

  <h2 class="h5 mt-4">Negative stock <span class="badge bg-secondary"><?= count($audit['negative']) ?></span></h2>
  <?php if (!$audit['negative']) { ?><p class="text-success">None found.</p><?php } else { ?>
  <div class="table-responsive"><table class="table table-sm table-striped">
    <thead><tr><th>Product</th><th>Variant</th><th>Model</th><th>Barcode</th><th class="zas-num">Qty</th></tr></thead>
    <tbody>
    <?php foreach ($audit['negative'] as $r) { ?>
      <tr class="zas-out"><td><?= zas_e($r['products_name']) ?> (<?= zas_e($r['products_model']) ?>)</td>
        <td><?= zas_e($r['variant_label']) ?></td><td><?= zas_e($r['pos_model'] ?? '') ?></td>
        <td><?= zas_e($r['pos_barcode'] ?? '') ?></td>
        <td class="zas-num"><?= zas_e(ZenxAttributeStockManager::fmtQty((float)$r['products_quantity'])) ?></td></tr>
    <?php } ?>
    </tbody></table></div>
  <?php } ?>
<?php } ?>

<?php if ($tab === 'audit') { $sbaTables = ZenxAttributeStockManager::legacySbaTables(); ?>
  <h2 class="h5 mt-4">Legacy Stock-by-Attributes tables</h2>
  <?php if ($sbaTables) { ?>
  <p>Found: <code><?= zas_e(implode(', ', $sbaTables)) ?></code>. These are not converted
     automatically — export them to the CSV format on the CSV tab and import with the
     dry-run preview, so nothing is overwritten blind.</p>
  <?php } else { ?>
  <p class="text-success">None found — no Stock-by-Attributes conversion is needed on this store.
     Variant data already lives in the shared variant-stock tables.</p>
  <?php } ?>
<?php } ?>

<?php if ($tab === 'csv') {
    $preview = $_SESSION['zenx_attribute_stock_import_preview'] ?? null; ?>
  <h2 class="h5">Export</h2>
  <p>Download every variant row as CSV. Columns: <code>pos_id, products_id, products_model,
     product_name, pairs, variant_label, variant_model, variant_barcode, variant_image, quantity, oos_label_id, oos_label, back_in_stock_date</code> —
     <code>pairs</code> is <code>option_id:value_id</code> joined by <code>;</code>.</p>
  <p><a class="btn btn-primary"
    href="<?= zas_link('tab=csv&action=export_csv&securityToken=' . urlencode($token)) ?>">
    Export all variant stock (CSV)</a></p>

  <h2 class="h5 mt-4">Import</h2>
  <p>Upload a CSV in the export format. Rows match by <code>pos_id</code> first, then by
     <code>products_id</code> + <code>pairs</code>. You always get a dry-run preview before
     anything is applied. Only <code>quantity</code>, <code>variant_model</code>,
     <code>variant_barcode</code>, <code>oos_label_id</code> and
     <code>back_in_stock_date</code> are written (label/date only when those
     columns are present).</p>
  <form method="post" enctype="multipart/form-data" class="row g-2 mb-3"
    action="<?= zas_link('tab=csv&action=import_preview') ?>">
    <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
    <div class="col-md-5"><input type="file" class="form-control" name="csv_file" accept=".csv,text/csv"></div>
    <div class="col-md-3"><button class="btn btn-outline-primary" type="submit">Preview import (dry run)</button></div>
  </form>

  <?php if (is_array($preview) && $preview) {
      $counts = ['update' => 0, 'create' => 0, 'unchanged' => 0, 'error' => 0];
      foreach ($preview as $item) $counts[$item['status']]++; ?>
  <h3 class="h6">Dry-run preview — nothing applied yet</h3>
  <p><?= $counts['update'] ?> update(s), <?= $counts['create'] ?> create(s),
     <?= $counts['unchanged'] ?> unchanged, <?= $counts['error'] ?> error(s).</p>
  <div class="table-responsive"><table class="table table-sm table-striped">
    <thead><tr><th>Line</th><th>Status</th><th>Detail</th></tr></thead>
    <tbody>
    <?php foreach (array_slice($preview, 0, 300) as $item) { ?>
      <tr><td><?= (int)$item['line'] ?></td>
        <td><span class="badge bg-<?= $item['status'] === 'error' ? 'danger'
            : ($item['status'] === 'update' ? 'primary'
            : ($item['status'] === 'create' ? 'success' : 'secondary')) ?>">
          <?= zas_e($item['status']) ?></span></td>
        <td><?= zas_e($item['detail']) ?></td></tr>
    <?php } ?>
    </tbody></table></div>
  <?php if (count($preview) > 300) { ?>
  <p class="text-muted small">Showing first 300 of <?= count($preview) ?> preview rows;
    applying covers all of them.</p><?php } ?>
  <form method="post" action="<?= zas_link('tab=csv&action=import_apply') ?>">
    <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
    <div class="form-check"><input class="form-check-input" type="checkbox"
      name="allow_create" value="1" id="zasAllowCreate">
      <label class="form-check-label" for="zasAllowCreate">Also create new variant rows
        (<?= $counts['create'] ?> in preview)</label></div>
    <div class="form-check"><input class="form-check-input" type="checkbox"
      name="confirm" value="1" id="zasImportConfirm">
      <label class="form-check-label" for="zasImportConfirm">Confirm apply</label></div>
    <button class="btn btn-primary mt-2" type="submit">Apply import</button>
  </form>
  <?php } ?>
<?php } ?>

<?php if ($tab === 'settings') {
    $bool = static fn(string $key, bool $default): bool => ZenxAttributeStockManager::boolSetting($key, $default);
    $check = static function (string $key, bool $default, string $label, string $help) use ($bool): void { ?>
    <div class="zas-set-row" data-zas-row data-search="<?= zas_e(strtolower($label . ' ' . $help . ' ' . $key)) ?>">
      <div><label class="zas-set-label" for="<?= $key ?>"><?= zas_e($label) ?></label>
        <div class="zas-set-help"><?= zas_e($help) ?></div>
        <div class="zas-set-key"><?= $key ?></div></div>
      <div class="zas-set-field zas-set-check">
        <input class="form-check-input" type="checkbox" name="<?= $key ?>" value="true"
          id="<?= $key ?>"<?= $bool($key, $default) ? ' checked' : '' ?>>
      </div>
    </div>
    <?php }; ?>
  <form method="post" class="zas-set-wrap" id="zasSettingsForm"
        action="<?= zas_link('tab=settings&action=save_settings') ?>">
    <input type="hidden" name="securityToken" value="<?= zas_e($token) ?>">
    <div class="zas-set-tools">
      <input type="search" class="form-control zas-set-search" id="zasSettingsSearch"
        placeholder="Search settings (e.g. low, decrement, picture)" aria-label="Search settings">
      <button type="button" class="btn btn-outline-secondary zas-set-btn" id="zasExpandAll">Expand all</button>
      <button type="button" class="btn btn-outline-secondary zas-set-btn" id="zasCollapseAll">Collapse all</button>
      <span class="text-muted small" id="zasSearchCount" aria-live="polite"></span>
    </div>

    <section class="zas-set-section zas-open" data-zas-section>
      <button type="button" class="zas-set-head" aria-expanded="true">
        <span class="zas-set-chev" aria-hidden="true">&#9656;</span>
        <span class="zas-set-title">1. General</span>
        <span class="zas-set-sub">Master switch, low-stock level, list size, parent quantity</span>
        <span class="zas-set-count">6 settings</span></button>
      <div class="zas-set-body">
        <?php $check('ZENX_ATTRIBUTE_STOCK_ENABLED', true, 'zenX Attribute Stock enabled',
            'Master switch. When off, editing is blocked (settings stay reachable).'); ?>
        <div class="zas-set-row" data-zas-row data-search="low-stock threshold low stock zenx_attribute_stock_low_stock_threshold">
          <div><label class="zas-set-label" for="ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD">Low-stock threshold</label>
            <div class="zas-set-help">Variants above zero and at or below this count as low.</div>
            <div class="zas-set-key">ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD</div></div>
          <div class="zas-set-field"><input type="number" class="form-control"
            id="ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD"
            name="ZENX_ATTRIBUTE_STOCK_LOW_STOCK_THRESHOLD" value="<?= $threshold ?>" min="0"></div>
        </div>
        <div class="zas-set-row" data-zas-row data-search="rows per page list zenx_attribute_stock_rows_per_page">
          <div><label class="zas-set-label" for="ZENX_ATTRIBUTE_STOCK_ROWS_PER_PAGE">Rows per page</label>
            <div class="zas-set-help">Variant rows shown per page in this admin.</div>
            <div class="zas-set-key">ZENX_ATTRIBUTE_STOCK_ROWS_PER_PAGE</div></div>
          <div class="zas-set-field"><input type="number" class="form-control"
            id="ZENX_ATTRIBUTE_STOCK_ROWS_PER_PAGE"
            name="ZENX_ATTRIBUTE_STOCK_ROWS_PER_PAGE" value="<?= $perPage ?>" min="10" max="500"></div>
        </div>
        <div class="zas-set-row" data-zas-row data-search="parent resync behaviour behavior quantity sum zenx_attribute_stock_resync_mode">
          <div><label class="zas-set-label" for="ZENX_ATTRIBUTE_STOCK_RESYNC_MODE">Parent resync behaviour</label>
            <div class="zas-set-help">Parent quantity = sum of variant quantities.</div>
            <div class="zas-set-key">ZENX_ATTRIBUTE_STOCK_RESYNC_MODE</div></div>
          <div class="zas-set-field"><select class="form-select" id="ZENX_ATTRIBUTE_STOCK_RESYNC_MODE"
              name="ZENX_ATTRIBUTE_STOCK_RESYNC_MODE">
            <option value="manual"<?= $resyncMode === 'manual' ? ' selected' : '' ?>>
              Manual only (preview, then confirm)</option>
            <option value="after_edit"<?= $resyncMode === 'after_edit' ? ' selected' : '' ?>>
              Automatically after every variant edit</option>
          </select></div>
        </div>
        <div class="zas-set-row" data-zas-row data-search="back in stock date reminder bis label zenx_attribute_stock_bis_date_reminder">
          <div><label class="zas-set-label" for="ZENX_ATTRIBUTE_STOCK_BIS_DATE_REMINDER">Back-in-stock date reminder (days)</label>
            <div class="zas-set-help">Warn on Variant Stock / Define Labels when a [date] label&rsquo;s back-in-stock date is within this many days or overdue. 0 = reminder off.</div>
            <div class="zas-set-key">ZENX_ATTRIBUTE_STOCK_BIS_DATE_REMINDER</div></div>
          <div class="zas-set-field"><input type="number" class="form-control"
            id="ZENX_ATTRIBUTE_STOCK_BIS_DATE_REMINDER"
            name="ZENX_ATTRIBUTE_STOCK_BIS_DATE_REMINDER"
            value="<?= ZenxAttributeStockManager::bisReminderDays() ?>" min="0" max="3650"></div>
        </div>
        <div class="zas-set-row" data-zas-row data-search="duplicate model numbers disallow report allow zenx_attribute_stock_duplicate_models">
          <div><label class="zas-set-label" for="ZENX_ATTRIBUTE_STOCK_DUPLICATE_MODELS">Duplicate model numbers</label>
            <div class="zas-set-help">What happens when a variant model matches another variant or a base product model. Find Duplicate Models reports them either way.</div>
            <div class="zas-set-key">ZENX_ATTRIBUTE_STOCK_DUPLICATE_MODELS</div></div>
          <div class="zas-set-field"><select class="form-select" id="ZENX_ATTRIBUTE_STOCK_DUPLICATE_MODELS"
              name="ZENX_ATTRIBUTE_STOCK_DUPLICATE_MODELS">
            <?php foreach (['allow' => 'Allow duplicates', 'report' => 'Report (warn, still save)',
                'disallow' => 'Disallow (block the save)'] as $opt => $optLabel) { ?>
            <option value="<?= $opt ?>"<?= ZenxAttributeStockManager::duplicateModelMode() === $opt ? ' selected' : '' ?>><?= $optLabel ?></option>
            <?php } ?>
          </select></div>
        </div>
      </div>
    </section>

    <section class="zas-set-section zas-open" data-zas-section>
      <button type="button" class="zas-set-head" aria-expanded="true">
        <span class="zas-set-chev" aria-hidden="true">&#9656;</span>
        <span class="zas-set-title">2. Storefront hooks</span>
        <span class="zas-set-sub">What happens on orders and attribute choices</span>
        <span class="zas-set-count">4 settings</span></button>
      <div class="zas-set-body">
        <p class="zas-set-note">zenX drives variant decrement on orders, dependent attribute
           choices and stock messages. While legacy POSM is still enabled these hooks stand
           down automatically so nothing double-decrements; the installer deletes the other
           POSM installs and carries their settings into the options below.</p>
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_HOOKS_ENABLED', true, 'Storefront hooks enabled',
            'Master switch for variant decrement, dependent attributes and stock messages.'); ?>
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_DECREMENT', true, 'Decrement variant stock on orders',
            'Decrement the chosen variant exactly once and resync the parent quantity to the variant sum.'); ?>
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_PLEASE_CHOOSE', true, 'Dependent attributes: Please Choose',
            'Start dependent dropdowns on an empty Please Choose entry.'); ?>
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_CART_MODEL', true, 'Variant model on ordered products',
            'Store the variant model/SKU as the ordered product model.'); ?>
      </div>
    </section>

    <section class="zas-set-section" data-zas-section>
      <button type="button" class="zas-set-head" aria-expanded="false">
        <span class="zas-set-chev" aria-hidden="true">&#9656;</span>
        <span class="zas-set-title">3. Stock messages</span>
        <span class="zas-set-sub">Stock wording appended to product names</span>
        <span class="zas-set-count">3 settings</span></button>
      <div class="zas-set-body">
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_IN_STOCK_MESSAGE', false, 'Show in-stock message',
            'Append the variant stock message to ordered product names.'); ?>
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_QTY', false, 'Show variant quantity in stock message',
            'Include the variant quantity in the in-stock message.'); ?>
        <div class="zas-set-row" data-zas-row data-search="stock messages where store admin zenx_attribute_stock_catalog_stock_messages">
          <div><label class="zas-set-label" for="ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES">Stock messages</label>
            <div class="zas-set-help">Where variant stock messages are appended to product names.</div>
            <div class="zas-set-key">ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES</div></div>
          <div class="zas-set-field"><select class="form-select"
              id="ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES"
              name="ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES">
            <?php foreach (['Neither', 'Store Only', 'Admin Only', 'Both'] as $opt) { ?>
            <option value="<?= $opt ?>"<?= ZenxAttributeStockManager::setting('ZENX_ATTRIBUTE_STOCK_CATALOG_STOCK_MESSAGES', 'Neither') === $opt ? ' selected' : '' ?>><?= $opt ?></option>
            <?php } ?>
          </select></div>
        </div>
      </div>
    </section>

    <section class="zas-set-section" data-zas-section>
      <button type="button" class="zas-set-head" aria-expanded="false">
        <span class="zas-set-chev" aria-hidden="true">&#9656;</span>
        <span class="zas-set-title">4. Product page &amp; cart</span>
        <span class="zas-set-sub">What shoppers see for variant choices</span>
        <span class="zas-set-count">5 settings</span></button>
      <div class="zas-set-body">
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_DEPENDENT_ATTRIBUTES', true, 'Dependent attribute choices',
            'Narrow later attribute choices to combinations that exist as variant rows.'); ?>
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_HIDE_OUT_OF_STOCK', false, 'Hide out-of-stock variant choices',
            'Remove attribute values whose variant quantity is zero or below.'); ?>
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_STOCK', false, 'Show variant stock on product pages',
            'Mirror of the legacy stock-message option.'); ?>
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_UNMANAGED', true, 'Show unmanaged options status',
            'Show stock status for options that are not variant-managed.'); ?>
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_SHOW_VARIANT_MODEL', false, 'Show variant model / SKU in cart',
            'Display the variant model alongside the product model in the cart.'); ?>
      </div>
    </section>

    <section class="zas-set-section" data-zas-section>
      <button type="button" class="zas-set-head" aria-expanded="false">
        <span class="zas-set-chev" aria-hidden="true">&#9656;</span>
        <span class="zas-set-title">5. Option types (advanced)</span>
        <span class="zas-set-sub">Which option types form variant combinations</span>
        <span class="zas-set-count">3 settings</span></button>
      <div class="zas-set-body">
        <div class="zas-set-row" data-zas-row data-search="managed option types dropdown radio checkbox zenx_attribute_stock_catalog_managed_types">
          <div><label class="zas-set-label" for="ZENX_ATTRIBUTE_STOCK_CATALOG_MANAGED_TYPES">Managed option types</label>
            <div class="zas-set-help">Comma-separated (0=dropdown, 2=radio, 3=checkbox).</div>
            <div class="zas-set-key">ZENX_ATTRIBUTE_STOCK_CATALOG_MANAGED_TYPES</div></div>
          <div class="zas-set-field"><input class="form-control"
            id="ZENX_ATTRIBUTE_STOCK_CATALOG_MANAGED_TYPES"
            name="ZENX_ATTRIBUTE_STOCK_CATALOG_MANAGED_TYPES"
            value="<?= zas_e(ZenxAttributeStockManager::setting('ZENX_ATTRIBUTE_STOCK_CATALOG_MANAGED_TYPES', '0,2')) ?>"></div>
        </div>
        <div class="zas-set-row" data-zas-row data-search="optional option types excluded zenx_attribute_stock_catalog_optional_types">
          <div><label class="zas-set-label" for="ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_TYPES">Optional option types</label>
            <div class="zas-set-help">Excluded from variant combinations.</div>
            <div class="zas-set-key">ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_TYPES</div></div>
          <div class="zas-set-field"><input class="form-control"
            id="ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_TYPES"
            name="ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_TYPES"
            value="<?= zas_e(ZenxAttributeStockManager::setting('ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_TYPES', '')) ?>"></div>
        </div>
        <div class="zas-set-row" data-zas-row data-search="optional option names ids excluded zenx_attribute_stock_catalog_optional_names">
          <div><label class="zas-set-label" for="ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_NAMES">Optional option names (IDs)</label>
            <div class="zas-set-help">Option IDs excluded from variant combinations.</div>
            <div class="zas-set-key">ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_NAMES</div></div>
          <div class="zas-set-field"><input class="form-control"
            id="ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_NAMES"
            name="ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_NAMES"
            value="<?= zas_e(ZenxAttributeStockManager::setting('ZENX_ATTRIBUTE_STOCK_CATALOG_OPTIONAL_NAMES', '')) ?>"></div>
        </div>
      </div>
    </section>

    <section class="zas-set-section" data-zas-section>
      <button type="button" class="zas-set-head" aria-expanded="false">
        <span class="zas-set-chev" aria-hidden="true">&#9656;</span>
        <span class="zas-set-title">6. Picture swap</span>
        <span class="zas-set-sub">Main picture follows the chosen attributes</span>
        <span class="zas-set-count">2 settings</span></button>
      <div class="zas-set-body">
        <p class="zas-set-note">Choosing attributes swaps the main picture to the variant
           picture (set per variant on Product Detail, or CSV <code>variant_image</code>),
           or the chosen attribute picture, and restores the original picture when the
           choice has none. Dynamic price, model and quantity updating is the separate
           <strong>zenX Dynamic Price Updater</strong> under Tools.</p>
        <?php $check('ZENX_ATTRIBUTE_STOCK_CATALOG_SWAP_IMAGE', true, 'Swap picture on attribute select',
            'Swap the main picture to the variant / attribute picture; restores the original when the choice has none.'); ?>
        <div class="zas-set-row" data-zas-row data-search="main image selector picture gallery zenx_attribute_stock_catalog_main_image_selector">
          <div><label class="zas-set-label" for="ZENX_ATTRIBUTE_STOCK_CATALOG_MAIN_IMAGE_SELECTOR">Main image selector</label>
            <div class="zas-set-help">Blank = gallery first slide / main image automatically.</div>
            <div class="zas-set-key">ZENX_ATTRIBUTE_STOCK_CATALOG_MAIN_IMAGE_SELECTOR</div></div>
          <div class="zas-set-field"><input class="form-control" id="ZENX_ATTRIBUTE_STOCK_CATALOG_MAIN_IMAGE_SELECTOR"
            name="ZENX_ATTRIBUTE_STOCK_CATALOG_MAIN_IMAGE_SELECTOR"
            value="<?= zas_e(ZenxAttributeStockManager::setting('ZENX_ATTRIBUTE_STOCK_CATALOG_MAIN_IMAGE_SELECTOR', '')) ?>"></div>
        </div>
      </div>
    </section>

    <div class="zas-set-savebar">
      <button class="btn btn-primary" type="submit">Save settings</button>
      <span class="zas-set-dirty" id="zasDirtyState">No unsaved changes</span>
    </div>
  </form>
  <script>
  (function () {
    var form = document.getElementById('zasSettingsForm');
    if (!form) return;
    var sections = Array.prototype.slice.call(form.querySelectorAll('[data-zas-section]'));
    function setOpen(section, open) {
      section.classList.toggle('zas-open', open);
      var head = section.querySelector('.zas-set-head');
      if (head) head.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    sections.forEach(function (section) {
      var head = section.querySelector('.zas-set-head');
      if (head) head.addEventListener('click', function () {
        setOpen(section, !section.classList.contains('zas-open'));
      });
    });
    var expand = document.getElementById('zasExpandAll');
    var collapse = document.getElementById('zasCollapseAll');
    if (expand) expand.addEventListener('click', function () {
      sections.forEach(function (s) { setOpen(s, true); });
    });
    if (collapse) collapse.addEventListener('click', function () {
      sections.forEach(function (s) { setOpen(s, false); });
    });
    var search = document.getElementById('zasSettingsSearch');
    var count = document.getElementById('zasSearchCount');
    var savedOpen = null;
    if (search) search.addEventListener('input', function () {
      var q = search.value.trim().toLowerCase();
      if (!q) {
        form.querySelectorAll('[data-zas-row]').forEach(function (r) { r.style.display = ''; });
        if (savedOpen) sections.forEach(function (s, i) { setOpen(s, savedOpen[i]); });
        savedOpen = null;
        if (count) count.textContent = '';
        return;
      }
      if (!savedOpen) savedOpen = sections.map(function (s) { return s.classList.contains('zas-open'); });
      var shown = 0;
      sections.forEach(function (section) {
        var any = false;
        section.querySelectorAll('[data-zas-row]').forEach(function (row) {
          var hit = (row.getAttribute('data-search') || '').indexOf(q) !== -1;
          row.style.display = hit ? '' : 'none';
          if (hit) { any = true; shown++; }
        });
        section.style.display = any ? '' : 'none';
        if (any) setOpen(section, true);
      });
      if (count) count.textContent = shown + (shown === 1 ? ' setting' : ' settings') + ' match';
    });
    function snapshot() {
      var parts = [];
      form.querySelectorAll('input, select, textarea').forEach(function (el) {
        if (!el.name || el.type === 'hidden' || el.type === 'search') return;
        parts.push(el.name + '=' + (el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value));
      });
      return parts.join('&');
    }
    var initial = snapshot();
    var dirtyEl = document.getElementById('zasDirtyState');
    var submitting = false;
    function refreshDirty() {
      var dirty = snapshot() !== initial;
      if (dirtyEl) {
        dirtyEl.textContent = dirty ? 'Unsaved changes — press Save settings' : 'No unsaved changes';
        dirtyEl.classList.toggle('zas-dirty-on', dirty);
      }
      return dirty;
    }
    form.addEventListener('input', refreshDirty);
    form.addEventListener('change', refreshDirty);
    form.addEventListener('submit', function () { submitting = true; });
    window.addEventListener('beforeunload', function (e) {
      if (!submitting && refreshDirty()) { e.preventDefault(); e.returnValue = ''; }
    });
  })();
  </script>
<?php } ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
