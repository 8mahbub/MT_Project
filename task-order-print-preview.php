<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';
$databaseError = false;
try { $pdo = database(); ensureSchema($pdo); ensureSecuritySchema($pdo); requirePageAccess($pdo); } catch (Throwable $error) { $databaseError = true; }
$taskOrderId = max(0, (int)($_GET['task_order_id'] ?? 0));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Task Order Print Preview | <?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261215-primary-requisition-2">
    <style>
        html,body.task-order-preview-source{width:100%;height:100%;min-height:100%;margin:0;overflow:hidden}
        body.task-order-preview-source .main-area{width:100%;max-width:none;margin:0;padding:0}
        body.task-order-preview-source .to-print-preview-overlay{position:fixed;inset:0;padding:0;background:#eef1f5}
        body.task-order-preview-source .to-print-preview-window{width:100%;height:100%;border:0;border-radius:0;box-shadow:none}
        body.task-order-preview-source .to-view-assignments button{display:none!important}

        .to-margin-picker{position:relative;display:grid;gap:4px;align-self:end}
        .to-margin-caption{font:600 10px Arial,sans-serif;color:#526176}
        .to-margin-trigger{border:1px solid #cbd5e1;border-radius:6px;background:#fff;color:#172b4d;height:35px;padding:0 8px;cursor:pointer;font:12px Arial,sans-serif}
        .to-margin-panel{position:absolute;top:calc(100% + 4px);right:0;z-index:100;display:grid;grid-template-columns:1fr 1fr;gap:5px 8px;padding:8px;background:#fff;border:1px solid #cbd5e1;border-radius:7px;box-shadow:0 3px 12px #18223020}
        .to-margin-panel[hidden]{display:none}
        .to-print-preview-settings .to-margin-panel label{display:grid;gap:2px;font:11px Arial,sans-serif;color:#526176}
        .to-print-preview-settings .to-margin-panel input{box-sizing:border-box;width:48px;min-width:0;height:25px;padding:2px 4px;border:1px solid #cbd5e1;border-radius:4px;font:12px Arial,sans-serif;appearance:textfield}
        .to-margin-panel input::-webkit-inner-spin-button,.to-margin-panel input::-webkit-outer-spin-button{-webkit-appearance:none;margin:0}
        .to-margin-panel input[aria-invalid=true]{border-color:#b42318}
    </style>
</head>
<body class="task-order-page task-order-preview-source">
    <main class="main-area">
        <section class="to-company-letterhead">
            <div class="to-company-letterhead-logo"><?= appCompanyBrand($pdo ?? null) ?></div>
            <div class="to-company-letterhead-copy">
                <strong><?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                <?php if (trim((string)(appCompanyProfile($pdo ?? null)['address'] ?? '')) !== ''): ?><span><?= htmlspecialchars(appCompanyProfile($pdo ?? null)['address'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
            </div>
        </section>
        <?php if ($databaseError || $taskOrderId < 1): ?>
            <div class="notice notice-error" style="margin:16px"><?= $databaseError ? 'Database connection failed.' : 'Task Order ID is missing.' ?></div>
        <?php else: ?>
            <div id="taskOrderViewMessage" class="notice notice-error" hidden></div>
            <div id="taskOrderViewContent"></div>
        <?php endif; ?>
    </main>
    <?php if (!$databaseError && $taskOrderId > 0): ?>
        <script>window.taskOrderViewId=<?= $taskOrderId ?>;</script>
        <script>window.appPermissions=<?= json_encode(array_combine(array_keys(appModules()), array_map(fn($module)=>currentModulePermissions($pdo,$module),array_keys(appModules()))), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;window.appModule='task_orders';window.canApp=(module,capability)=>{const p=window.appPermissions?.[module];return Boolean(p?.view&&(capability==='view'||p?.[capability]))};</script>
        <script src="assets/js/preview-xlsx.js?v=4" defer></script>
        <script src="assets/js/task-order-preview-excel.js?v=4" defer></script>
        <script src="assets/js/ui-preferences.js?v=20261215-2" defer></script>
        <script src="assets/js/task-order-view.js?v=20261228-requisitions" defer></script>
    <?php endif; ?>
</body>
</html>
