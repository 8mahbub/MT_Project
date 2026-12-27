<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';
$databaseError = false;
try { $pdo = database(); ensureSchema($pdo); ensureSecuritySchema($pdo); requirePageAccess($pdo); } catch (Throwable $error) { $databaseError = true; }
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Payment History | <?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261202-brand-logo-fit">
</head>
<body>
<main class="app-shell">
    <aside class="sidebar">
        <a class="brand" href="dashboard.php"><?= appCompanyBrand($pdo ?? null) ?><span class="brand-name"><?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?></span></a>
        <p class="side-label">WORKSPACE</p>
        <nav class="side-nav"><a class="nav-link" href="dashboard.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/></svg></span><span>Dashboard</span></a>
            <a class="nav-link" href="clients.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.2"/><path d="M3.5 19c.6-3.2 2.4-4.8 5.5-4.8 2.3 0 3.9 1 4.8 2.8M16 8h4M16 12h4M16 16h4"/></svg></span><span>Clients</span></a>
            <a class="nav-link" href="items.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 8 4.5v9L12 21l-8-4.5v-9L12 3Z"/><path d="m4.5 7.8 7.5 4.3 7.5-4.3M12 12v8.5"/></svg></span><span>Items</span></a>
            <a class="nav-link" href="employees.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3"/><path d="M3.5 19c.5-3.1 2.3-4.7 5.5-4.7 3.1 0 4.9 1.6 5.5 4.7M16 5.5a3 3 0 0 1 0 5.8M17 14.5c2 .5 3.2 2 3.5 4.5"/></svg></span><span>Employees</span></a>
            <a class="nav-link" href="task-orders.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3.5h8l4 4V20H6z"/><path d="M14 3.5V8h4M9 12h6M9 15.5h6"/></svg></span><span>Task Orders</span></a>
            <a class="nav-link" href="delivery-challans.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h16v12H4zM8 20h8M12 16v4M7 9h10M7 12h6"/></svg></span><span>Delivery Challans</span></a><a class="nav-link" href="bills.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3.5h12V21l-3-1.8L12 21l-3-1.8L6 21z"/><path d="M9 8h6M9 11.5h6M9 15h3"/></svg></span><span>Bills</span></a>
            <a class="nav-link active" href="payment-history.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6.5h16v13H4zM7 4.5h10M8 10h8M8 13.5h5"/><circle cx="17" cy="16.5" r="2.5"/></svg></span><span>Payment History</span></a>
        <?php if ((int)(currentAppUser()['is_admin'] ?? 0) === 1): ?><p class="side-label setting-label">SETTING</p><a class="nav-link" href="app-control.php"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.7a8 8 0 0 1-1.5.9L16 20.5h-2.8l-.4-1.8a8 8 0 0 1-1.6-.6l-1.6.8-1.8-2 1.1-1.4a7 7 0 0 1-.2-1.7l-1.6-1 1-2.6 1.9.1a7 7 0 0 1 1.3-1.1l.2-1.9 2.7-.5.9 1.7a8 8 0 0 1 1.7.4l1.5-1.2 2.1 1.7-.7 1.8c.3.5.6 1 .7 1.6l1.8.6-.5 2.7-1.9.4Z"/></svg></span><span>App Control</span></a><?php endif; ?></nav>
        <div class="sidebar-bottom"><span class="status-dot"></span> Customer Management</div>
    </aside>
    <div class="main-area">
        <header class="topbar"><span class="topbar-label"><?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?> <span class="crumb-separator">/</span> PAYMENT HISTORY</span><?= appCompanyTopbarMark($pdo ?? null) ?></header>
        <section class="intro"><h1>Payment History</h1><p class="intro-copy">Review payments received for each company and bill.</p></section>
        <?php if ($databaseError): ?><div class="notice notice-error">Database connection failed. <a href="database-check.php">Run database check</a> and review <code>config/database.php</code>.</div><?php endif; ?>
        <section class="form-card list-card payment-history-card">
            <div class="payment-history-page-actions"><a class="button button-secondary button-link" href="deleted-money-receipts.php">Deleted Receipts</a><button class="button button-primary" type="button" id="openAddPayment">+ Add Payment</button></div>
            <div class="payment-history-filters">
                <label class="search-box"><span class="search-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="10.8" cy="10.8" r="6.3"/><path d="m15.5 15.5 4.2 4.2"/></svg></span><input id="paymentSearch" type="search" placeholder="Search company, bill, project, or note"></label>
                <label class="to-status-filter"><span>Company</span><select id="paymentCompany"><option value="all">All companies</option></select></label>
                <label class="to-status-filter"><span>From</span><input id="paymentDateFrom" type="date"></label>
                <label class="to-status-filter"><span>To</span><input id="paymentDateTo" type="date"></label>
                <button class="button button-secondary" type="button" id="clearPaymentFilters">Clear filters</button>
                <span class="result-count" id="paymentCount"></span>
            </div>
            <div class="table-wrap"><table class="payment-history-table"><thead><tr><th>PAYMENT DATE</th><th>COMPANY</th><th>BILL NUMBER</th><th>BILL / PROJECT</th><th>METHOD</th><th>RECEIPT</th><th>NOTE</th><th>AMOUNT RECEIVED</th></tr></thead><tbody id="paymentRows"><tr><td colspan="8" class="empty-row">Loading payment history.</td></tr></tbody><tfoot><tr><td colspan="7">Total received</td><td id="paymentTotal">0.00</td></tr></tfoot></table></div>
        </section>
        <footer><?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?> | Payment History</footer>
    </div>
</main>
<dialog id="addPaymentDialog" class="add-payment-dialog">
    <form id="addPaymentForm" class="add-payment-form">
        <div class="dialog-header"><div><h2>Add Payment</h2><p class="muted-copy">Allocate the received amount to this client's outstanding bills.</p></div><button class="to-catalog-close" type="button" id="closePaymentDialog" aria-label="Close">×</button></div>
        <div class="dialog-grid payment-entry-grid">
            <label class="field"><span>Received from / company contact</span><select name="client_id" id="paymentClient" required><option value="">Select a client or company contact</option></select><small class="field-help">Bills from this contact's company will be available for allocation.</small></label>
            <label class="field"><span>Total payment received</span><input type="number" name="amount_total" id="paymentAmountTotal" min="0.01" step="0.01" required></label>
            <label class="field"><span>Payment method</span><select name="payment_method" id="paymentMethod" required><option value="">Select method</option><option>Cash</option><option>Bank Transfer</option><option>Cheque</option><option>Mobile Banking</option><option>Other</option></select></label>
            <label class="field"><span>Payment date</span><input type="date" name="payment_date" id="paymentDate" required></label>
            <label class="field field-wide"><span>Note</span><textarea name="note" id="paymentNote" rows="2" placeholder="Payment note"></textarea></label>
        </div>
        <div class="payment-allocation-heading"><h3>Outstanding bills</h3><span id="allocationSummary">Select a client to load bills.</span></div>
        <div class="table-wrap"><table class="payment-allocation-table"><thead><tr><th>BILL NO.</th><th>DATE</th><th>CLIENT / PROJECT</th><th>BILL TOTAL</th><th>RECEIVED</th><th>DISCOUNT</th><th>BALANCE</th><th>APPLY AMOUNT</th></tr></thead><tbody id="dueBillRows"><tr><td colspan="8" class="empty-row">Select a client to view due bills.</td></tr></tbody></table></div>
        <div class="payment-dialog-footer"><span id="paymentFormMessage" class="form-message" role="status"></span><div><button class="button button-secondary" type="button" id="cancelPayment">Cancel</button><button class="button button-primary" type="submit" id="saveClientPayment" disabled>Save & Create Receipt</button></div></div>
    </form>
</dialog>
<script src="assets/js/multi-select-filters.js?v=20261128-3" defer></script><script src="assets/js/payment-history.js?v=20261129-1" defer></script>
<script>window.appPermissions=<?= json_encode(array_combine(array_keys(appModules()), array_map(fn($module)=>currentModulePermissions($pdo,$module),array_keys(appModules()))), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;window.appModule="payments";window.canApp=(module,capability)=>{const p=window.appPermissions?.[module];return Boolean(p?.view&&(capability==="view"||p?.[capability]))};window.appUser=<?= json_encode(currentAppUser(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;</script><script src="assets/js/security-ui.js?v=20261129-3" defer></script><script src="assets/js/report-nav.js?v=20261214-nav" defer></script><script src="assets/js/reminders.js?v=20261227-resizable-todo" defer></script></body>
</html>
