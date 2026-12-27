<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';
$databaseError=false;$billId=max(0,(int)($_GET['id']??0));
try{$pdo=database();ensureSchema($pdo);ensureSecuritySchema($pdo);requirePageAccess($pdo);}catch(Throwable $error){$databaseError=true;}
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Correct Bill | <?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?></title><link rel="stylesheet" href="assets/css/app.css?v=20261202-brand-logo-fit"><style>
.bill-add-dialog{width:min(960px,calc(100vw - 28px));max-width:none;max-height:88vh;padding:0;border:1px solid #dce2e9;border-radius:14px;background:#fff;color:#243247;box-shadow:0 20px 65px #18283d35}
.bill-add-dialog::backdrop{background:#18283d66}
.ba-shell{display:flex;flex-direction:column;max-height:86vh}
.ba-header,.ba-footer{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:16px 20px}
.ba-header h2,.ba-header p,.ba-help{margin:0}.ba-header h2{font-size:20px}.ba-header p,.ba-help,.ba-table small{color:#687689;font-size:12px}
.ba-close{border:0;background:#eef1f5;border-radius:8px;width:32px;height:32px;font-size:22px;cursor:pointer}
.ba-tabs{display:flex;gap:8px;padding:0 20px;border-bottom:1px solid #dce2e9}
.ba-tabs button{border:0;border-bottom:2px solid transparent;background:transparent;padding:10px 12px;color:#64748b;cursor:pointer;font-weight:600}
.ba-tabs button[aria-selected=true]{border-bottom-color:#d52035;color:#b91c30}
.ba-body{padding:16px 20px;overflow:auto}.ba-label{display:grid;gap:5px;font-size:12px;font-weight:600;margin-bottom:12px}
.bill-add-dialog input:not([type=checkbox]),.bill-add-dialog select,.bill-add-dialog textarea{border:1px solid #d4dce5;border-radius:6px;background:#fff;color:#243247;padding:7px 9px;box-sizing:border-box;min-width:0;font:inherit}
.ba-table-wrap{overflow:auto;margin-top:10px;border:1px solid #dce2e9;border-radius:8px}
.ba-table{border-collapse:collapse;width:100%;font-size:12px;min-width:700px}
.ba-table th,.ba-table td{padding:9px 7px;border-bottom:1px solid #e3e8ee;text-align:left;vertical-align:middle}
.ba-table th{background:#f3f5f8;color:#526176;font-weight:600}.ba-table tr:last-child td{border-bottom:0}
.ba-table small{display:block;white-space:normal}.ba-table input[type=number]{width:76px}.ba-table select{width:112px}
.ba-help{margin-top:8px}.ba-fields{display:grid;grid-template-columns:1fr 1fr;gap:4px 14px}
.ba-error{color:#a32c38;font-size:12px;margin:8px 0 0}.ba-footer{justify-content:flex-end;border-top:1px solid #dce2e9}
.bill-correction-card .bill-add-trigger{display:inline-flex;align-items:center;gap:6px;margin-bottom:12px}
.bill-edit-details{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px 16px;margin:16px 0}
.bill-edit-details .field{display:grid;gap:5px;min-width:0}
.bill-edit-details .field input,.bill-edit-details .field select,.bill-correction-table [data-item-field],.bill-correction-table .correction-units{box-sizing:border-box;min-width:0;border:1px solid #cbd5e1;border-radius:5px;padding:6px 8px;background:#fff;color:inherit;font:inherit}
.bill-edit-vat{display:flex!important;align-items:center;gap:8px!important}
.bill-correction-table [data-item-field]{width:100%;min-width:85px}
.bill-correction-table textarea[data-item-field]{min-width:160px;resize:vertical}
.bill-correction-table .correction-units{width:85px}
@media(max-width:800px){.bill-edit-details{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:520px){.bill-edit-details{grid-template-columns:1fr}}
@media(max-width:520px){.ba-fields{grid-template-columns:1fr}.ba-body,.ba-header,.ba-footer{padding:12px}}
</style></head>
<body><main class="app-shell"><aside class="sidebar"><a class="brand" href="dashboard.php"><?= appCompanyBrand($pdo ?? null) ?><span class="brand-name"><?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?></span></a><p class="side-label">WORKSPACE</p><nav class="side-nav"><a class="nav-link" href="dashboard.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/></svg></span><span>Dashboard</span></a>
<a class="nav-link" href="clients.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 19c.6-3.2 2.4-4.8 5.5-4.8 2.3 0 3.9 1 4.8 2.8M16 8h4M16 12h4M16 16h4"/></svg></span><span>Clients</span></a>
<a class="nav-link" href="items.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m4.5 7.8 7.5 4.3 7.5-4.3M12 12v8.5"/></svg></span><span>Items</span></a>
<a class="nav-link" href="employees.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3"/><path d="M3.5 19c.5-3.1 2.3-4.7 5.5-4.7 3.1 0 4.9 1.6 5.5 4.7M16 5.5a3 3 0 0 1 0 5.8M17 14.5c2 .5 3.2 2 3.5 4.5"/></svg></span><span>Employees</span></a>
<a class="nav-link" href="task-orders.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3.5h8l4 4V20H6z"/><path d="M14 3.5V8h4M9 12h6M9 15.5h6"/></svg></span><span>Task Orders</span></a>
<a class="nav-link" href="delivery-challans.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h16v12H4zM8 20h8M12 16v4M7 9h10M7 12h6"/></svg></span><span>Delivery Challans</span></a><a class="nav-link active" href="bills.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3.5h12V21l-3-1.8L12 21l-3-1.8L6 21z"/><path d="M9 8h6M9 11.5h6M9 15h3"/></svg></span><span>Bills</span></a>

<?php if ((int)(currentAppUser()['is_admin'] ?? 0) === 1): ?><p class="side-label setting-label">SETTING</p><a class="nav-link" href="app-control.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.7a8 8 0 0 1-1.5.9L16 20.5h-2.8l-.4-1.8a8 8 0 0 1-1.6-.6l-1.6.8-1.8-2 1.1-1.4a7 7 0 0 1-.2-1.7l-1.6-1 1-2.6 1.9.1a7 7 0 0 1 1.3-1.1l.2-1.9 2.7-.5.9 1.7a8 8 0 0 1 1.7.4l1.5-1.2 2.1 1.7-.7 1.8c.3.5.6 1 .7 1.6l1.8.6-.5 2.7-1.9.4Z"/></svg></span><span>App Control</span></a><?php endif; ?></nav><div class="sidebar-bottom"><span class="status-dot"></span> Customer Management</div></aside>
<div class="main-area"><header class="topbar"><span class="topbar-label"><?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?> <span class="crumb-separator">/</span> <a href="bills.php">BILLS</a> <span class="crumb-separator">/</span> CORRECT BILL</span><?= appCompanyTopbarMark($pdo ?? null) ?></header>
<section class="intro"><h1>Edit Bill</h1><p class="intro-copy">Edit bill details and items. Linked Task Order quantities and payment limits are checked when saving.</p></section>
<?php if($databaseError): ?><div class="notice notice-error">Database connection failed. <a href="database-check.php">Run database check</a> and review <code>config/database.php</code>.</div><?php endif; ?>
<div id="billEditMessage" class="notice notice-error" hidden></div><div id="billEditContent"><div class="notice">Loading bill details.</div></div><footer><?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?> | Bill Correction</footer></div></main>
<script>window.billEditId=<?= $billId ?>;</script><script src="assets/js/bill-edit.js?v=20261228-full-edit" defer></script><script>window.appPermissions=<?= json_encode(array_combine(array_keys(appModules()), array_map(fn($module)=>currentModulePermissions($pdo,$module),array_keys(appModules()))), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;window.appModule="bills";window.canApp=(module,capability)=>{const p=window.appPermissions?.[module];return Boolean(p?.view&&(capability==="view"||p?.[capability]))};window.appUser=<?= json_encode(currentAppUser(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;</script><script src="assets/js/security-ui.js?v=20261129-3" defer></script><script src="assets/js/report-nav.js?v=20261214-nav" defer></script><script src="assets/js/reminders.js?v=20261227-resizable-todo" defer></script></body></html>
