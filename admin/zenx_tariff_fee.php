<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * zenX Tariff Fee — admin rules manager.
 * Add/edit/toggle tariff rules (manufacturer, category, product-name),
 * exemptions, effective dates, a fee tester, legacy-rule import and
 * CSV export. Original code.
 */
require 'includes/application_top.php';
require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxTariffFeeManager.php';

function ztf_e($v): string { return ZenxTariffFeeManager::e($v); }
$table = ZenxTariffFeeManager::rulesTable();
$token = $_SESSION['securityToken'] ?? '';
$lang = (int)($_SESSION['languages_id'] ?? 1);
if ($lang <= 0) $lang = 1;
$action = (string)($_GET['action'] ?? '');
$editId = (int)($_GET['edit'] ?? 0);

function ztf_redirect(string $params = ''): void
{
    zen_redirect(zen_href_link(FILENAME_ZENX_TARIFF_FEE, $params));
}

if ($action === 'csv_export') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="zenx-tariff-rules.csv"');
    $fh = fopen('php://output', 'w');
    fputcsv($fh, ['rule_type', 'manufacturers_id', 'categories_id', 'name_contains',
        'label', 'rate_percent', 'flat_per_unit', 'is_exempt', 'status',
        'sort_order', 'effective_from', 'effective_to']);
    foreach (ZenxTariffFeeManager::allRules() as $r) {
        fputcsv($fh, [$r['rule_type'], $r['manufacturers_id'], $r['categories_id'],
            $r['name_contains'], $r['label'], $r['rate_percent'], $r['flat_per_unit'],
            $r['is_exempt'] ? 1 : 0, $r['status'] ? 1 : 0, $r['sort_order'],
            $r['effective_from'], $r['effective_to']]);
    }
    fclose($fh);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['securityToken']) || !isset($_SESSION['securityToken'])
        || $_POST['securityToken'] !== $_SESSION['securityToken']) {
        $messageStack->add_session('Security token mismatch', 'error');
        ztf_redirect();
    }
    if ($action === 'save') {
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        $type = (string)($_POST['rule_type'] ?? 'manufacturer');
        if (!in_array($type, ['manufacturer', 'category', 'name'], true)) $type = 'manufacturer';
        $manuId = (int)($_POST['manufacturers_id'] ?? 0);
        $catId = (int)($_POST['categories_id'] ?? 0);
        $nameContains = trim((string)($_POST['name_contains'] ?? ''));
        $label = trim((string)($_POST['label'] ?? ''));
        $rate = max(0.0, (float)($_POST['rate_percent'] ?? 0));
        $flat = max(0.0, (float)($_POST['flat_per_unit'] ?? 0));
        $exempt = !empty($_POST['is_exempt']) ? 1 : 0;
        $status = !empty($_POST['status']) ? 1 : 0;
        $sort = (int)($_POST['sort_order'] ?? 0);
        $from = trim((string)($_POST['effective_from'] ?? ''));
        $to = trim((string)($_POST['effective_to'] ?? ''));
        $fromSql = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? "'" . $from . "'" : 'NULL';
        $toSql = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? "'" . $to . "'" : 'NULL';
        $valid = ($type === 'manufacturer' && $manuId > 0)
            || ($type === 'category' && $catId > 0)
            || ($type === 'name' && $nameContains !== '');
        if (!$valid || (!$exempt && $rate <= 0 && $flat <= 0)) {
            $messageStack->add_session(
                'Rule not saved: pick a manufacturer/category or enter a name word, and a rate or flat amount (or mark Exempt).',
                'error'
            );
            ztf_redirect($ruleId > 0 ? 'edit=' . $ruleId : '');
        }
        if ($label === '') $label = 'Tariff Fee';
        $fields = "rule_type = '" . $type . "', manufacturers_id = " . $manuId
            . ", categories_id = " . $catId
            . ", name_contains = '" . zen_db_input($nameContains) . "'"
            . ", label = '" . zen_db_input($label) . "'"
            . ", rate_percent = " . $rate . ", flat_per_unit = " . $flat
            . ", is_exempt = " . $exempt . ", status = " . $status
            . ", sort_order = " . $sort
            . ", effective_from = " . $fromSql . ", effective_to = " . $toSql;
        if ($ruleId > 0) {
            $db->Execute("UPDATE " . $table . " SET " . $fields . " WHERE rule_id = " . $ruleId);
            $messageStack->add_session('Tariff rule updated.', 'success');
        } else {
            $db->Execute("INSERT INTO " . $table . " SET " . $fields . ", date_added = now()");
            $messageStack->add_session('Tariff rule added.', 'success');
        }
        ztf_redirect();
    }
    if ($action === 'toggle') {
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        $db->Execute("UPDATE " . $table . " SET status = 1 - status WHERE rule_id = " . $ruleId);
        ztf_redirect();
    }
    if ($action === 'delete') {
        $ruleId = (int)($_POST['rule_id'] ?? 0);
        $db->Execute("DELETE FROM " . $table . " WHERE rule_id = " . $ruleId);
        $messageStack->add_session('Tariff rule deleted.', 'success');
        ztf_redirect();
    }
    if ($action === 'import_legacy') {
        $raw = '';
        $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_EXTRAORDERFEE_RULES'");
        if (!$r->EOF) $raw = (string)$r->fields['configuration_value'];
        $added = $raw !== '' ? ZenxTariffFeeManager::importLegacyRules($raw) : 0;
        $messageStack->add_session(
            $added > 0 ? $added . ' legacy tariff rule(s) imported.' : 'No legacy rules found to import.',
            $added > 0 ? 'success' : 'warning'
        );
        ztf_redirect();
    }
}

// Fee tester (GET, read-only).
$testResult = null;
$testToken = trim((string)($_GET['test'] ?? ''));
if ($testToken !== '') {
    $pid = 0;
    if (ctype_digit($testToken)) {
        $r = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS
            . " WHERE products_id = " . (int)$testToken);
        if (!$r->EOF) $pid = (int)$testToken;
    }
    if ($pid === 0) {
        $r = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS
            . " WHERE products_model = '" . zen_db_input($testToken) . "' ORDER BY products_id LIMIT 1");
        if (!$r->EOF) $pid = (int)$r->fields['products_id'];
    }
    if ($pid > 0) {
        $price = (float)($_GET['test_price'] ?? 0);
        if ($price <= 0) {
            $r = $db->Execute("SELECT products_price FROM " . TABLE_PRODUCTS
                . " WHERE products_id = " . $pid);
            $price = $r->EOF ? 0.0 : (float)$r->fields['products_price'];
        }
        $qty = max(1, (int)($_GET['test_qty'] ?? 1));
        $calc = ZenxTariffFeeManager::calculate(
            [['id' => $pid, 'final_price' => $price, 'qty' => $qty]]
        );
        $r = $db->Execute("SELECT pd.products_name, p.products_model FROM " . TABLE_PRODUCTS . " p"
            . " JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd ON pd.products_id = p.products_id"
            . " AND pd.language_id = " . $lang . " WHERE p.products_id = " . $pid);
        $testResult = [
            'name' => $r->EOF ? '#' . $pid : $r->fields['products_name'],
            'model' => $r->EOF ? '' : $r->fields['products_model'],
            'price' => $price, 'qty' => $qty, 'calc' => $calc,
        ];
    } else {
        $testResult = ['error' => 'No product found for "' . $testToken . '".'];
    }
}

$manufacturers = [];
$r = $db->Execute("SELECT manufacturers_id, manufacturers_name FROM " . TABLE_MANUFACTURERS
    . " ORDER BY manufacturers_name");
while (!$r->EOF) {
    $manufacturers[(int)$r->fields['manufacturers_id']] = (string)$r->fields['manufacturers_name'];
    $r->MoveNext();
}
$categories = [];
$r = $db->Execute("SELECT c.categories_id, c.parent_id, cd.categories_name FROM " . TABLE_CATEGORIES . " c"
    . " JOIN " . TABLE_CATEGORIES_DESCRIPTION . " cd ON cd.categories_id = c.categories_id"
    . " AND cd.language_id = " . $lang . " ORDER BY cd.categories_name");
while (!$r->EOF) {
    $categories[(int)$r->fields['categories_id']] = (string)$r->fields['categories_name'];
    $r->MoveNext();
}
$rules = ZenxTariffFeeManager::allRules();
$editing = null;
foreach ($rules as $rule) {
    if ($rule['rule_id'] === $editId) $editing = $rule;
}
$form = $editing ?? [
    'rule_id' => 0, 'rule_type' => 'manufacturer', 'manufacturers_id' => 0,
    'categories_id' => 0, 'name_contains' => '', 'label' => '',
    'rate_percent' => '', 'flat_per_unit' => '', 'is_exempt' => false,
    'status' => true, 'sort_order' => 0, 'effective_from' => '', 'effective_to' => '',
];
$enabled = defined('MODULE_ORDER_TOTAL_ZENX_TARIFF_STATUS')
    && MODULE_ORDER_TOTAL_ZENX_TARIFF_STATUS === 'true';
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<meta charset="<?php echo CHARSET; ?>">
<title>Tariff Fee</title>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.ztf{--zx-card:#fff;--zx-text:#1c2b3a;--zx-muted:#5b6b7b;--zx-border:#cfdbe6;--zx-head:#eef4fa;--zx-accent:#1769c2;--zx-input:#fff}
.ztf form{display:block!important}
.ztf h1{margin-bottom:8px}
.ztf-badges{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
.ztf-badge{display:inline-block;padding:3px 11px;border-radius:999px;font-weight:700;font-size:12px;border:1px solid var(--zx-border);background:var(--zx-head);color:var(--zx-text);text-decoration:none}
.ztf-badge.on{background:#e9f9ef;color:#147a39;border-color:#1a9e4b}
.ztf-badge.off{background:#eef2f6;color:#43586b}
.ztf-badge.warn{background:#fff4e5;color:#92400e;border-color:#d97706}
.ztf-card{background:var(--zx-card);color:var(--zx-text);border:1px solid var(--zx-border);border-radius:10px;padding:14px 16px;margin:0 0 14px}
.ztf-card p{color:var(--zx-text)}
.ztf-toolbar{position:sticky;top:0;z-index:30;background:var(--zx-card);border:1px solid var(--zx-border);border-radius:10px;padding:10px 12px;margin:0 0 14px;box-shadow:0 2px 8px rgba(0,0,0,.08)}
.ztf-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px}
.ztf-tab{appearance:none;border:1px solid var(--zx-accent);background:var(--zx-card);color:var(--zx-accent);border-radius:999px;padding:7px 15px;font-weight:700;cursor:pointer}
.ztf-tab:hover{background:var(--zx-head)}
.ztf-tab.active{background:var(--zx-accent);color:#fff}
.ztf-tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.ztf-tools input[type=search]{flex:1 1 220px;max-width:420px;padding:7px 10px;border:1px solid var(--zx-border);border-radius:8px;background:var(--zx-input);color:var(--zx-text)}
.ztf-unsaved{display:none;font-weight:700;color:#92400e}
.ztf-unsaved.show{display:inline}
.ztf-pane{display:none}
.ztf-pane.active{display:block}
.ztf.show-all .ztf-pane{display:block}
.ztf h2.ztf-sec{font-size:17px;margin:0 0 4px;padding:8px 12px;background:var(--zx-head);color:var(--zx-text);border:1px solid var(--zx-border);border-radius:8px}
.ztf-sec-help{color:var(--zx-muted);margin:8px 2px 12px}
.ztf-row{display:grid;grid-template-columns:290px 1fr;gap:8px 18px;padding:10px 2px;border-bottom:1px solid var(--zx-border);align-items:start}
.ztf-row:last-child{border-bottom:0}
.ztf-label{font-weight:700;color:var(--zx-text)}
.ztf-help{display:block;font-weight:400;color:var(--zx-muted);font-size:12px;margin-top:3px;line-height:1.45}
.ztf-field input[type=text],.ztf-field input[type=number],.ztf-field input[type=date],.ztf-field select{max-width:420px;width:100%;padding:7px 9px;border:1px solid var(--zx-border);border-radius:8px;background:var(--zx-input);color:var(--zx-text);box-sizing:border-box}
.ztf-field label{font-weight:400;color:var(--zx-text)}
.ztf table{width:100%;border-collapse:collapse}
.ztf th,.ztf td{text-align:left;padding:8px;border-bottom:1px solid var(--zx-border);vertical-align:top;color:var(--zx-text)}
.ztf .ztf-off{opacity:.55}
.ztf .ztf-actions{white-space:nowrap}
.ztf .ztf-actions form{display:inline-block!important;margin:0 0 4px}
.ztf-empty{display:none}
.ztf-result{font-size:16px}
@media(max-width:760px){.ztf-row{grid-template-columns:1fr}.ztf table{display:block;overflow-x:auto}}
@media (prefers-color-scheme:dark){
.ztf{--zx-card:#232b35;--zx-text:#e8eef5;--zx-muted:#a9b8c7;--zx-border:#3d4c5e;--zx-head:#2b3644;--zx-accent:#5b9bd9;--zx-input:#1b222c}
.ztf-badge.on{background:#14301f;color:#7ee2a3;border-color:#1a9e4b}
.ztf-badge.off{background:#2b3644;color:#c3d2e0}
.ztf-badge.warn{background:#3a2a12;color:#f5c177;border-color:#d97706}
.ztf-tab.active{background:#2f6fb3;color:#fff}
.ztf-unsaved{color:#f5c177}
}
html[data-theme="dark"] .ztf,body.dark .ztf,body.zenx-dark .ztf{--zx-card:#232b35;--zx-text:#e8eef5;--zx-muted:#a9b8c7;--zx-border:#3d4c5e;--zx-head:#2b3644;--zx-accent:#5b9bd9;--zx-input:#1b222c}
html[data-theme="dark"] .ztf .ztf-badge.on,body.dark .ztf .ztf-badge.on,body.zenx-dark .ztf .ztf-badge.on{background:#14301f;color:#7ee2a3}
html[data-theme="dark"] .ztf .ztf-badge.off,body.dark .ztf .ztf-badge.off,body.zenx-dark .ztf .ztf-badge.off{background:#2b3644;color:#c3d2e0}
html[data-theme="dark"] .ztf .ztf-badge.warn,body.dark .ztf .ztf-badge.warn,body.zenx-dark .ztf .ztf-badge.warn{background:#3a2a12;color:#f5c177}
html[data-theme="dark"] .ztf .ztf-tab.active,body.dark .ztf .ztf-tab.active,body.zenx-dark .ztf .ztf-tab.active{background:#2f6fb3;color:#fff}
html[data-theme="dark"] .ztf .ztf-unsaved,body.dark .ztf .ztf-unsaved,body.zenx-dark .ztf .ztf-unsaved{color:#f5c177}
</style>
<noscript><style>.ztf-pane{display:block}</style></noscript>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<?php
$ztfOn = 0; $ztfExempt = 0;
foreach ($rules as $ztfR) { if ($ztfR['status']) $ztfOn++; if ($ztfR['is_exempt']) $ztfExempt++; }
$ztfDefaultTab = $editing ? 'edit' : ($testResult !== null ? 'test' : 'rules');
?>
<div class="container-fluid ztf" id="ztfWrap" data-default-tab="<?php echo $ztfDefaultTab; ?>">
<h1>Tariff Fee <span class="ztf-badge">v1.0.4</span></h1>
<div class="ztf-badges">
<span class="ztf-badge <?php echo $enabled ? 'on' : 'off'; ?>">Module <?php echo $enabled ? 'ON' : 'off'; ?></span>
<span class="ztf-badge"><?php echo count($rules); ?> rule<?php echo count($rules) === 1 ? '' : 's'; ?></span>
<span class="ztf-badge <?php echo $ztfOn > 0 ? 'on' : 'off'; ?>"><?php echo $ztfOn; ?> on</span>
<?php if ($ztfExempt > 0) { ?><span class="ztf-badge warn"><?php echo $ztfExempt; ?> exempt</span><?php } ?>
<a class="ztf-badge" href="<?php echo zen_href_link(FILENAME_MODULES, 'set=ordertotal&module=ot_zenx_tariff'); ?>">&larr; Back to Order Total modules</a>
</div>
<div class="ztf-card">
<p style="margin:0">Tariffs charge only on the matching products' line totals. If a product matches
several rules, the highest fee wins — rates never stack. Exemptions always win.
Module status, sort order, tax class, zone, breakdown display and cap live in
Modules &gt; Order Total &gt; Tariff Fee (currently <strong><?php echo $enabled ? 'enabled' : 'disabled'; ?></strong>).</p>
</div>

<div class="ztf-toolbar">
<nav class="ztf-tabs" role="tablist" aria-label="Tariff Fee sections">
<button type="button" class="ztf-tab" role="tab" data-ztf-tab="rules">Rules</button>
<button type="button" class="ztf-tab" role="tab" data-ztf-tab="edit"><?php echo $editing ? 'Edit Rule' : 'Add Rule'; ?></button>
<button type="button" class="ztf-tab" role="tab" data-ztf-tab="test">Test a Product</button>
<button type="button" class="ztf-tab" role="tab" data-ztf-tab="help">Help</button>
</nav>
<div class="ztf-tools">
<input type="search" id="ztfSearch" placeholder="Search rules and settings…" aria-label="Search rules and settings">
<button type="button" class="btn btn-default" id="ztfExpand">Expand all</button>
<button type="button" class="btn btn-default" id="ztfCollapse" style="display:none">Collapse to tabs</button>
<span class="ztf-unsaved" id="ztfUnsaved">Unsaved changes</span>
<button type="submit" form="ztfRuleForm" class="btn btn-primary" style="margin-left:auto"><?php echo $editing ? 'Save Rule' : 'Add Rule'; ?></button>
</div>
</div>

<section class="ztf-pane ztf-card" id="rules" role="tabpanel">
<h2 class="ztf-sec">Rules (<?php echo count($rules); ?>)</h2>
<p class="ztf-sec-help">Every tariff rule on the store. Edit one, turn it on or off, or delete it here.</p>
<?php if (empty($rules)) { ?>
<p>No rules yet. Add one on the Add Rule tab, or import the old Tariff Fee rules below.</p>
<?php } else { ?>
<table>
<tr><th>Label</th><th>Applies to</th><th>Fee</th><th>Dates</th><th>Status</th><th></th></tr>
<?php foreach ($rules as $rule) {
    if ($rule['rule_type'] === 'manufacturer') {
        $applies = 'Manufacturer: ' . ($manufacturers[$rule['manufacturers_id']] ?? '#' . $rule['manufacturers_id']);
    } elseif ($rule['rule_type'] === 'category') {
        $applies = 'Category: ' . ($categories[$rule['categories_id']] ?? '#' . $rule['categories_id']) . ' (+ subcategories)';
    } else {
        $applies = 'Name contains "' . $rule['name_contains'] . '"'
            . ($rule['manufacturers_id'] > 0
                ? ' (' . ($manufacturers[$rule['manufacturers_id']] ?? '#' . $rule['manufacturers_id']) . ' only)' : '');
    }
    $fee = $rule['is_exempt'] ? 'Exempt'
        : trim(($rule['rate_percent'] > 0 ? rtrim(rtrim(number_format($rule['rate_percent'], 3), '0'), '.') . '%' : '')
            . ($rule['flat_per_unit'] > 0 ? ' / $' . number_format($rule['flat_per_unit'], 2) . ' per unit' : ''), ' /');
?>
<tr class="ztf-searchable<?php echo $rule['status'] ? '' : ' ztf-off'; ?>">
<td><strong><?php echo ztf_e($rule['label']); ?></strong></td>
<td><?php echo ztf_e($applies); ?></td>
<td><?php echo ztf_e($fee); ?></td>
<td><?php echo ztf_e(trim(($rule['effective_from'] ?? '') . ' – ' . ($rule['effective_to'] ?? ''), ' –')); ?></td>
<td><span class="ztf-badge <?php echo $rule['status'] ? 'on' : 'off'; ?>"><?php echo $rule['status'] ? 'On' : 'Off'; ?></span></td>
<td class="ztf-actions">
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_TARIFF_FEE, 'edit=' . $rule['rule_id']); ?>#edit">Edit</a>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TARIFF_FEE, 'action=toggle'); ?>">
<input type="hidden" name="securityToken" value="<?php echo ztf_e($token); ?>">
<input type="hidden" name="rule_id" value="<?php echo (int)$rule['rule_id']; ?>">
<button class="btn btn-default" type="submit"><?php echo $rule['status'] ? 'Turn off' : 'Turn on'; ?></button>
</form>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TARIFF_FEE, 'action=delete'); ?>" onsubmit="return confirm('Delete this tariff rule?');">
<input type="hidden" name="securityToken" value="<?php echo ztf_e($token); ?>">
<input type="hidden" name="rule_id" value="<?php echo (int)$rule['rule_id']; ?>">
<button class="btn btn-danger" type="submit">Delete</button>
</form>
</td>
</tr>
<?php } ?>
</table>
<?php } ?>
<div class="ztf-row ztf-searchable"><div class="ztf-label">Export rules<span class="ztf-help">Download every rule as a CSV file.</span></div>
<div class="ztf-field"><a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_TARIFF_FEE, 'action=csv_export'); ?>">Export CSV</a></div></div>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TARIFF_FEE, 'action=import_legacy'); ?>">
<input type="hidden" name="securityToken" value="<?php echo ztf_e($token); ?>">
<div class="ztf-row ztf-searchable"><div class="ztf-label">Import old Tariff Fee rules<span class="ztf-help">Reads the old module's rule list; safe to skip if rules already imported.</span></div>
<div class="ztf-field"><button class="btn btn-default" type="submit">Import old Tariff Fee rules</button></div></div>
</form>
</section>

<section class="ztf-pane ztf-card" id="edit" role="tabpanel">
<h2 class="ztf-sec"><?php echo $editing ? 'Edit rule' : 'Add rule'; ?></h2>
<p class="ztf-sec-help">Pick what the rule matches, set the percent and/or a flat amount per unit, and give it the label customers see at checkout.</p>
<form id="ztfRuleForm" method="post" action="<?php echo zen_href_link(FILENAME_ZENX_TARIFF_FEE, 'action=save'); ?>">
<input type="hidden" name="securityToken" value="<?php echo ztf_e($token); ?>">
<input type="hidden" name="rule_id" value="<?php echo (int)$form['rule_id']; ?>">
<div class="ztf-row"><div class="ztf-label"><label for="ztf_rule_type">Rule type</label><span class="ztf-help">Manufacturer, category (subcategories included), or a word in the product name.</span></div>
<div class="ztf-field"><select id="ztf_rule_type" name="rule_type">
<option value="manufacturer"<?php echo $form['rule_type'] === 'manufacturer' ? ' selected' : ''; ?>>Manufacturer</option>
<option value="category"<?php echo $form['rule_type'] === 'category' ? ' selected' : ''; ?>>Category (+ subcategories)</option>
<option value="name"<?php echo $form['rule_type'] === 'name' ? ' selected' : ''; ?>>Product name contains</option>
</select></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_manufacturers_id">Manufacturer</label><span class="ztf-help">For manufacturer rules, and to limit a name rule to one manufacturer.</span></div>
<div class="ztf-field"><select id="ztf_manufacturers_id" name="manufacturers_id">
<option value="0">— none / any —</option>
<?php foreach ($manufacturers as $id => $name) { ?>
<option value="<?php echo (int)$id; ?>"<?php echo (int)$form['manufacturers_id'] === $id ? ' selected' : ''; ?>><?php echo ztf_e($name); ?></option>
<?php } ?>
</select></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_categories_id">Category</label><span class="ztf-help">For category rules. Subcategories are included.</span></div>
<div class="ztf-field"><select id="ztf_categories_id" name="categories_id">
<option value="0">— none —</option>
<?php foreach ($categories as $id => $name) { ?>
<option value="<?php echo (int)$id; ?>"<?php echo (int)$form['categories_id'] === $id ? ' selected' : ''; ?>><?php echo ztf_e($name); ?> (#<?php echo (int)$id; ?>)</option>
<?php } ?>
</select></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_name_contains">Name contains (name rules)</label><span class="ztf-help">A word that appears in product names, e.g. Porcelain.</span></div>
<div class="ztf-field"><input type="text" id="ztf_name_contains" name="name_contains" value="<?php echo ztf_e($form['name_contains']); ?>" placeholder="e.g. Porcelain"></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_label">Label shown at checkout</label><span class="ztf-help">Blank uses "Tariff Fee".</span></div>
<div class="ztf-field"><input type="text" id="ztf_label" name="label" value="<?php echo ztf_e($form['label']); ?>" placeholder="e.g. Vision Tariff"></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_rate_percent">Rate percent</label><span class="ztf-help">Percent of the matching line total (final price × quantity).</span></div>
<div class="ztf-field"><input type="number" step="0.001" min="0" id="ztf_rate_percent" name="rate_percent" value="<?php echo ztf_e($form['rate_percent']); ?>" placeholder="8"></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_flat_per_unit">Flat amount per unit (optional)</label><span class="ztf-help">Added per unit, on top of the percent.</span></div>
<div class="ztf-field"><input type="number" step="0.01" min="0" id="ztf_flat_per_unit" name="flat_per_unit" value="<?php echo ztf_e($form['flat_per_unit']); ?>" placeholder="0"></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_sort_order">Sort order</label></div>
<div class="ztf-field"><input type="number" id="ztf_sort_order" name="sort_order" value="<?php echo (int)$form['sort_order']; ?>"></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_effective_from">Effective from (optional)</label><span class="ztf-help">Blank means always on.</span></div>
<div class="ztf-field"><input type="date" id="ztf_effective_from" name="effective_from" value="<?php echo ztf_e($form['effective_from'] ?? ''); ?>"></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_effective_to">Effective to (optional)</label><span class="ztf-help">Blank means no end date.</span></div>
<div class="ztf-field"><input type="date" id="ztf_effective_to" name="effective_to" value="<?php echo ztf_e($form['effective_to'] ?? ''); ?>"></div></div>
<div class="ztf-row"><div class="ztf-label">Exempt<span class="ztf-help">Matching products pay no tariff. Exemptions beat fee rules.</span></div>
<div class="ztf-field"><label><input type="checkbox" name="is_exempt" value="1"<?php echo !empty($form['is_exempt']) ? ' checked' : ''; ?>> Exempt — matching products pay no tariff</label></div></div>
<div class="ztf-row"><div class="ztf-label">Enabled<span class="ztf-help">Off keeps the rule saved but not charging.</span></div>
<div class="ztf-field"><label><input type="checkbox" name="status" value="1"<?php echo !empty($form['status']) ? ' checked' : ''; ?>> Enabled</label></div></div>
<p style="margin-top:12px"><button class="btn btn-primary" type="submit"><?php echo $editing ? 'Save rule' : 'Add rule'; ?></button>
<?php if ($editing) { ?><a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_TARIFF_FEE); ?>#rules">Cancel</a><?php } ?></p>
</form>
</section>

<section class="ztf-pane ztf-card" id="test" role="tabpanel">
<h2 class="ztf-sec">Test a product</h2>
<p class="ztf-sec-help">Check the fee for any model before customers see it. Nothing is saved.</p>
<form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_TARIFF_FEE); ?>">
<input type="hidden" name="cmd" value="zenx_tariff_fee">
<div class="ztf-row"><div class="ztf-label"><label for="ztf_test">Model or product ID</label></div>
<div class="ztf-field"><input type="text" id="ztf_test" name="test" value="<?php echo ztf_e($testToken); ?>"></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_test_price">Price (blank = product price)</label></div>
<div class="ztf-field"><input type="number" step="0.01" min="0" id="ztf_test_price" name="test_price" value="<?php echo ztf_e($_GET['test_price'] ?? ''); ?>"></div></div>
<div class="ztf-row"><div class="ztf-label"><label for="ztf_test_qty">Quantity</label></div>
<div class="ztf-field"><input type="number" min="1" id="ztf_test_qty" name="test_qty" value="<?php echo ztf_e($_GET['test_qty'] ?? '1'); ?>"></div></div>
<p style="margin-top:12px"><button class="btn btn-primary" type="submit">Calculate fee</button></p>
</form>
<?php if ($testResult !== null) { ?>
<?php if (isset($testResult['error'])) { ?>
<p class="ztf-result"><strong><?php echo ztf_e($testResult['error']); ?></strong></p>
<?php } else {
    $line = $testResult['calc']['lines'][0] ?? null;
?>
<p class="ztf-result"><strong><?php echo ztf_e($testResult['name']); ?></strong>
<?php echo $testResult['model'] !== '' ? '[' . ztf_e($testResult['model']) . ']' : ''; ?> —
<?php echo (int)$testResult['qty']; ?> × $<?php echo number_format($testResult['price'], 2); ?>
= tariff <strong>$<?php echo number_format($testResult['calc']['total'], 2); ?></strong>
<?php if ($line && !empty($line['exempt'])) { ?>(exempt rule matched)<?php }
elseif ($line && $line['rule']) { ?>(rule: <?php echo ztf_e($line['rule']['label']); ?>)<?php }
else { ?>(no rule matched)<?php } ?></p>
<?php } } ?>
</section>

<section class="ztf-pane ztf-card" id="help" role="tabpanel">
<h2 class="ztf-sec">Help</h2>
<p class="ztf-sec-help">How tariff rules charge, and where the module-wide settings live.</p>
<div class="ztf-row"><div class="ztf-label">How fees charge<span class="ztf-help">Fees apply only to matching product lines, never the whole subtotal.</span></div>
<div class="ztf-field"><p style="margin:0">A product matching several rules pays only the highest fee — rates never stack.
The fee is calculated on the matching lines' totals (final price × quantity), so discounts on those lines lower the fee.
Exemption rules always win over fee rules.</p></div></div>
<div class="ztf-row"><div class="ztf-label">Rule types<span class="ztf-help">Manufacturer, category, or product-name.</span></div>
<div class="ztf-field"><p style="margin:0">Manufacturer rules match that brand. Category rules include all subcategories.
Name rules match a word in the product name and can be limited to one manufacturer.
Effective dates are optional; blank means always on.</p></div></div>
<div class="ztf-row"><div class="ztf-label">Module settings<span class="ztf-help">Enable, sort order, tax class, zone, display, cap and rounding.</span></div>
<div class="ztf-field"><p style="margin:0">Module-wide settings are in Modules &gt; Order Total &gt; Tariff Fee:
<a href="<?php echo zen_href_link(FILENAME_MODULES, 'set=ordertotal&module=ot_zenx_tariff'); ?>">open the Tariff Fee module settings</a>.</p></div></div>
<div class="ztf-row"><div class="ztf-label">Check before customers see it<span class="ztf-help">Use the tester after adding or changing a rule.</span></div>
<div class="ztf-field"><p style="margin:0">Use <strong>Test a Product</strong> on this page to check the fee for any model.</p></div></div>
</section>

<p class="ztf-empty" id="ztfNoMatch">Nothing matches that search.</p>
</div>
<script>
(function(){
  var wrap=document.getElementById('ztfWrap');
  var tabs=[].slice.call(document.querySelectorAll('.ztf-tab'));
  var panes=[].slice.call(document.querySelectorAll('.ztf-pane'));
  var search=document.getElementById('ztfSearch');
  var expandBtn=document.getElementById('ztfExpand');
  var collapseBtn=document.getElementById('ztfCollapse');
  var current=wrap.getAttribute('data-default-tab')||'rules';
  function show(id){
    if(!panes.some(function(p){return p.id===id;})) id=wrap.getAttribute('data-default-tab')||'rules';
    current=id;
    wrap.classList.remove('show-all');
    expandBtn.style.display=''; collapseBtn.style.display='none';
    panes.forEach(function(p){p.style.display='';p.classList.toggle('active',p.id===id);});
    tabs.forEach(function(t){var on=t.getAttribute('data-ztf-tab')===id;t.classList.toggle('active',on);t.setAttribute('aria-selected',on?'true':'false');});
  }
  tabs.forEach(function(t){t.addEventListener('click',function(){
    var id=t.getAttribute('data-ztf-tab');
    if(search.value){search.value='';applySearch('');}
    if(history.replaceState) history.replaceState(null,'','#'+id); else location.hash=id;
    show(id);
  });});
  expandBtn.addEventListener('click',function(){
    wrap.classList.add('show-all');
    panes.forEach(function(p){p.classList.add('active');p.style.display='';});
    expandBtn.style.display='none'; collapseBtn.style.display='';
  });
  collapseBtn.addEventListener('click',function(){show(current);});
  function applySearch(q){
    q=(q||'').trim().toLowerCase();
    var rows=[].slice.call(document.querySelectorAll('.ztf-row,.ztf-searchable'));
    if(!q){
      rows.forEach(function(r){r.style.display='';});
      document.getElementById('ztfNoMatch').style.display='none';
      show(current);
      return;
    }
    wrap.classList.add('show-all');
    expandBtn.style.display='none'; collapseBtn.style.display='';
    var any=false;
    panes.forEach(function(p){
      var hit=false;
      [].slice.call(p.querySelectorAll('.ztf-row,.ztf-searchable')).forEach(function(r){
        var m=r.textContent.toLowerCase().indexOf(q)>-1;
        r.style.display=m?'':'none';
        if(m) hit=true;
      });
      var headHit=(p.querySelector('.ztf-sec')||{textContent:''}).textContent.toLowerCase().indexOf(q)>-1;
      if(headHit){hit=true;[].slice.call(p.querySelectorAll('.ztf-row,.ztf-searchable')).forEach(function(r){r.style.display='';});}
      p.classList.toggle('active',hit);
      p.style.display=hit?'':'none';
      if(hit) any=true;
    });
    document.getElementById('ztfNoMatch').style.display=any?'none':'block';
  }
  search.addEventListener('input',function(){
    if(!search.value.trim()){panes.forEach(function(p){p.style.display='';});}
    applySearch(search.value);
  });
  var form=document.getElementById('ztfRuleForm');
  var dirty=false;
  function markDirty(){dirty=true;document.getElementById('ztfUnsaved').classList.add('show');}
  if(form){
    form.addEventListener('input',markDirty);
    form.addEventListener('change',markDirty);
    form.addEventListener('submit',function(){dirty=false;});
  }
  window.addEventListener('beforeunload',function(e){if(dirty){e.preventDefault();e.returnValue='';}});
  window.addEventListener('hashchange',function(){show(location.hash.replace('#',''));});
  show(location.hash.replace('#','')||current);
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
