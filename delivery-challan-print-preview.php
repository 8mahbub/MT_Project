<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';
$databaseError = false;
try { $pdo = database(); ensureSchema($pdo); ensureSecuritySchema($pdo); requirePageAccess($pdo); }
catch (Throwable $error) { $databaseError = true; }
$challanId = max(0, (int)($_GET['id'] ?? 0));
$companyProfile = appCompanyProfile($pdo ?? null);
$companyName = (string)($companyProfile['company_name'] ?? '');
$companyAddress = (string)($companyProfile['address'] ?? '');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Delivery Challan Print Preview | <?= htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261215-delivery-preview-4">
    <link rel="stylesheet" href="assets/css/document-preview-controls.css?v=1">
    <style>
        html,body.delivery-challan-preview-source{width:100%;height:100%;min-height:100%;margin:0;overflow:hidden}
        body.delivery-challan-preview-source{background:#eef1f5}
        .dc-preview-app{height:100%;display:flex;flex-direction:column}
        .dc-preview-toolbar{display:flex;align-items:flex-start;justify-content:space-between;gap:18px;padding:14px 18px;background:#fff;border-bottom:1px solid #d9e0e8;box-shadow:0 2px 8px #1822300c}
        .dc-preview-heading{min-width:180px}.dc-preview-heading h1{margin:0 0 5px;font-size:18px;color:#172b4d}.dc-preview-heading p{margin:0;color:#667085;font-size:12px}
        .dc-preview-tab{display:inline-flex;margin-top:10px;padding:7px 11px;border:1px solid #cdd6e1;border-radius:6px;background:#eef3f8;color:#172b4d;font-size:12px;font-weight:700}
        .dc-preview-controls{display:flex;align-items:flex-end;justify-content:flex-end;gap:9px;flex-wrap:wrap}
        .dc-preview-controls label{display:grid;gap:4px;color:#526176;font-size:10px;font-weight:700}
        .dc-preview-controls select,.dc-preview-controls input[type=text]{height:34px;min-width:86px;padding:0 8px;border:1px solid #cdd6e1;border-radius:6px;background:#fff;color:#1f2937;font:12px Arial,sans-serif}
        .dc-preview-controls input[data-margin]{width:120px}
        .dc-preview-scale{display:flex;align-items:center;gap:5px;height:34px;color:#526176;font-size:10px;font-weight:700}
        .dc-preview-scale button{width:30px;height:30px;border:1px solid #cdd6e1;border-radius:6px;background:#fff;font-size:18px;cursor:pointer}
        .dc-preview-scale strong{min-width:42px;text-align:center;font-size:11px}
        .dc-preview-page-toggle{display:flex!important;align-items:center;gap:6px!important;height:34px;white-space:nowrap}
        .dc-preview-status{display:block;margin-top:4px;color:#667085;font-size:10px}
        .dc-preview-stage{flex:1;overflow:auto;padding:22px;display:flex;align-items:flex-start;justify-content:center}
        .dc-preview-pages{display:flex;flex-direction:column;align-items:center;gap:18px;min-width:0}
        .dc-preview-page{position:relative;flex:none;box-sizing:border-box;background:#fff;color:#111827;box-shadow:0 3px 18px #18223024;overflow:hidden}
        .dc-preview-page-content{box-sizing:border-box;overflow:hidden;font-family:Arial,sans-serif;font-size:calc(12px * var(--dc-print-scale,1));line-height:1.35}
        .dc-preview-page-content *{font-size:inherit!important}
        .dc-print-letterhead{display:flex;align-items:center;gap:12px;padding:0 0 10px;border-bottom:2px solid #172b4d;margin-bottom:12px}
        .dc-print-brand{display:grid;place-items:center;flex:none;width:54px;height:54px}.dc-print-brand>*{max-width:100%;max-height:100%}.dc-print-brand .brand-mark{width:100%;height:100%;font-size:16px}
        .dc-print-company{display:grid;gap:4px}.dc-print-company strong{font-size:calc(16px * var(--dc-print-scale,1));color:#172b4d}.dc-print-company span{font-size:calc(10px * var(--dc-print-scale,1));color:#526176;white-space:pre-line}
        .dc-print-header{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(180px,.85fr);gap:14px;align-items:start;margin:4px 0 12px}
        .dc-print-left-info{min-width:0}.dc-print-to-date{display:flex;justify-content:space-between;gap:12px;margin:0 0 8px}
        .dc-print-to-number,.dc-print-date{display:flex;gap:7px;min-width:0;font-size:calc(11px * var(--dc-print-scale,1));line-height:1.4}.dc-print-to-number strong,.dc-print-date strong{flex:none}.dc-print-to-number span,.dc-print-date span{min-width:0;overflow-wrap:anywhere}
        .dc-print-client-details{display:grid;gap:4px;margin:0}.dc-print-client-row{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:6px;align-items:start;font-size:calc(11px * var(--dc-print-scale,1));line-height:1.4}.dc-print-client-row dt,.dc-print-client-row dd{margin:0;overflow-wrap:anywhere;white-space:pre-line}.dc-print-client-row dt{font-weight:700}.dc-print-client-row dt::after{content:":";margin-left:2px}
        .dc-preview-page-content .dc-print-title{font-size:calc(36px * var(--dc-print-scale,1))!important;font-weight:800;line-height:1.12;letter-spacing:.035em;white-space:nowrap;width:100%;box-sizing:border-box}
        .dc-print-left-info,.dc-print-right-info{min-width:0;align-self:start}
        .dc-print-recipient{display:block;white-space:normal;overflow-wrap:anywhere}
        .dc-print-attention{margin-top:1.35em}
        .dc-print-signatures>div:first-child{justify-self:start;text-align:left}
        .dc-print-signatures>div:last-child{justify-self:end;text-align:right}
        .dc-print-letterhead-space{box-sizing:border-box}
        .dc-preview-page-toggle{display:flex!important;align-items:center;gap:6px;white-space:nowrap;height:34px}
        .dc-print-title{margin:0 0 7px;text-align:right;font-size:calc(18px * var(--dc-print-scale,1));font-weight:700;letter-spacing:.035em;color:#172b4d}
        .dc-print-ref-table{display:grid;margin:0;border:1px solid #737d8b}.dc-print-ref-row{display:grid;grid-template-columns:minmax(90px,.8fr) minmax(0,1.2fr);min-height:26px}.dc-print-ref-row+ .dc-print-ref-row{border-top:1px solid #aeb8c5}.dc-print-ref-row dt,.dc-print-ref-row dd{display:flex;align-items:center;margin:0;padding:4px 6px;font-size:calc(10px * var(--dc-print-scale,1));overflow-wrap:anywhere}.dc-print-ref-row dt{border-right:1px solid #aeb8c5;font-weight:700}.dc-print-ref-row dd{min-height:20px}
        .dc-print-subject{width:100%;margin:8px 0 14px;overflow-wrap:anywhere;line-height:1.45}.dc-print-subject>strong{display:inline-block;margin-right:5px;font-size:calc(12px * var(--dc-print-scale,1));font-weight:700}.dc-print-subject>div{display:inline;min-height:22px;font-size:calc(14px * var(--dc-print-scale,1));font-weight:600;line-height:1.4;white-space:pre-wrap;overflow-wrap:anywhere;word-break:normal}
        .dc-preview-load-error{width:min(100%,210mm);padding:18px;border:1px solid #efb4b4;background:#fff6f6;color:#9b1c1c;font:14px/1.5 Arial,sans-serif}
        .dc-print-meta{display:grid;grid-template-columns:1fr 1fr;gap:5px 22px;margin:0 0 12px}
        .dc-print-meta-row{display:grid;grid-template-columns:minmax(88px,max-content) 10px minmax(0,1fr);gap:4px;align-items:start;min-width:0}
        .dc-print-meta-row dt,.dc-print-meta-row dd{margin:0;font-size:calc(11px * var(--dc-print-scale,1));overflow-wrap:anywhere}.dc-print-meta-row dt{font-weight:700}.dc-print-meta-row dd{white-space:pre-line}
        .dc-print-items{width:100%;border-collapse:collapse;table-layout:fixed;font-size:calc(11px * var(--dc-print-scale,1))}
        .dc-print-items th,.dc-print-items td{padding:5px 5px;border:1px solid #737d8b;text-align:left;vertical-align:middle;overflow-wrap:anywhere;word-break:normal}
        .dc-print-items th{font-weight:700;text-align:center;background:#fff}.dc-print-items th:nth-child(1),.dc-print-items td:nth-child(1){width:5%;text-align:center}.dc-print-items th:nth-child(2),.dc-print-items td:nth-child(2){width:18%}.dc-print-items th:nth-child(3),.dc-print-items td:nth-child(3){width:30%}.dc-print-items th:nth-child(4),.dc-print-items td:nth-child(4){width:13%}.dc-print-items th:nth-child(5),.dc-print-items td:nth-child(5){width:10%;text-align:center}.dc-print-items th:nth-child(6),.dc-print-items td:nth-child(6){width:10%;text-align:center}.dc-print-items th:nth-child(7),.dc-print-items td:nth-child(7){width:14%;text-align:center}
        .dc-print-signatures{display:grid;grid-template-columns:repeat(3,1fr);justify-items:center;gap:14px;margin:40px 0 0;break-inside:avoid}
        .dc-print-signatures div{width:min(100%,42mm);padding-top:6px;border-top:1px solid #475467;text-align:center;font-size:calc(10px * var(--dc-print-scale,1));font-weight:700}
        .dc-print-footer{margin-top:18px;color:#526176;font-size:inherit;line-height:1.4;text-align:center;white-space:pre-line}
        .dc-print-date{margin-bottom:12px}.dc-print-recipient-company{display:block;margin-bottom:2px}.dc-print-address-attention{white-space:pre-line;overflow-wrap:anywhere}
        .dc-preview-clipped{outline:2px solid #c62828!important;outline-offset:-2px}
        @media(max-width:1050px){.dc-preview-toolbar{flex-direction:column}.dc-preview-controls{justify-content:flex-start}.dc-preview-stage{justify-content:flex-start}}
        @media print{html,body.delivery-challan-preview-source{height:auto!important;min-height:0!important;overflow:visible!important;background:#fff!important}.dc-preview-toolbar{display:none!important}.dc-preview-stage{display:block!important;overflow:visible!important;padding:0!important}.dc-preview-pages{display:block!important;gap:0!important}.dc-preview-page{display:block!important;transform:none!important;margin:0!important;box-shadow:none!important;break-after:page!important;page-break-after:always!important}.dc-preview-page:last-child{break-after:auto!important;page-break-after:auto!important}}

        /* Keep column boundaries authoritative on screen and in the print snapshot. */
        .dc-print-items{width:100%!important;min-width:0!important;max-width:100%!important;table-layout:fixed!important;border-collapse:collapse!important;border-spacing:0!important}
        .dc-print-items th,.dc-print-items td{box-sizing:border-box;width:auto!important;min-width:0!important;max-width:none!important}
        .dc-print-items th{position:relative;white-space:normal!important;overflow-wrap:anywhere!important;word-break:normal!important;padding-left:5px;padding-right:7px}
        .dc-print-items td{overflow-wrap:anywhere;word-break:normal}
        .dc-print-signatures .dc-signature{width:100%;border:0;padding:0;display:grid;grid-template-rows:18px 26px auto auto auto auto;justify-items:center;text-align:center;overflow-wrap:anywhere;font-size:calc(10px * var(--dc-print-scale,1))}
        .dc-signature-line{grid-row:2;width:max-content;max-width:100%;align-self:end;border-top:1px solid #475467;color:transparent;line-height:0;white-space:nowrap;overflow:hidden;font-weight:700;user-select:none}
        .dc-print-date{display:block}
        .dc-print-signatures .dc-signature:first-child{justify-items:start;text-align:left}
        .dc-print-signatures .dc-signature:last-child{justify-items:end;text-align:right}
        .dc-signature-caption{grid-row:3;padding:4px 0 0;margin:0;font-weight:700;width:max-content;max-width:100%;box-sizing:border-box;letter-spacing:inherit;word-spacing:inherit}
        .dc-signature-assigned .dc-signature-caption{grid-row:1;padding:0}
        .dc-signature-caption:is(button){appearance:none;-webkit-appearance:none;border:0;border-radius:0;background:none;box-shadow:none;color:inherit;font:inherit;font-weight:700;letter-spacing:inherit;word-spacing:inherit;text-transform:none;cursor:pointer;text-decoration:none}
        .dc-signature-name{grid-row:3;font-weight:700}.dc-signature-designation{grid-row:4}.dc-signature-company{grid-row:5}.dc-signature-mobile{grid-row:6}
        .dc-signature-dialog{border:1px solid #cbd5e1;border-radius:10px;padding:18px;min-width:min(340px,90vw);color:#172b4d;background:white}
        .dc-signature-dialog::backdrop{background:#172b4d55}.dc-signature-dialog h2{font-size:16px;margin:0 0 12px}
        .dc-signature-dialog select{width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:5px}
        .dc-signature-dialog p{font-size:12px}.dc-signature-dialog>div{display:flex;justify-content:flex-end;gap:8px;margin-top:14px}
        @media print{button.dc-signature-caption{padding:0!important;text-decoration:none!important}}
    </style>
</head>
<body class="delivery-challan-preview-source">
    <div class="dc-preview-app">
        <header class="dc-preview-toolbar">
            <div class="dc-preview-heading">
                <h1>Delivery Challan Print Preview</h1>
                <p>Preview the page layout before printing.</p>
                <span class="dc-preview-tab">Delivery Challan</span>
                <small class="dc-preview-status" data-status>Loading saved print settings…</small>
            </div>
            <div class="dc-preview-controls">
                <label>Paper size<select data-paper><option value="a4">A4</option><option value="letter">Letter</option><option value="legal">Legal</option></select></label>
                <label>Orientation<select data-orientation><option value="portrait">Portrait</option><option value="landscape">Landscape</option></select></label>
                <label>Margins (mm)<input data-margin type="text" value="10" placeholder="10 or 10,20,5,8"></label>
                <div class="dc-preview-scale"><span>Text size</span><button type="button" data-down aria-label="Decrease text size">−</button><strong data-scale>100%</strong><button type="button" data-up aria-label="Increase text size">+</button></div>
                <label class="dc-preview-page-toggle"><input type="checkbox" data-letterhead checked> Print letterhead</label>
                <label>Letterhead space (mm)<input type="number" min="0" max="100" step="1" data-letterhead-space value="30" style="width:76px;height:34px"></label>
                <label class="dc-preview-page-toggle"><input type="checkbox" data-page-numbers checked> Page numbers</label>
                <button class="button button-secondary" type="button" data-export>Export Excel</button>
                <button class="button button-primary" type="button" data-print>Print</button>
                <button class="button button-secondary" type="button" data-close>Back</button>
            </div>
        </header>
        <main class="dc-preview-stage"><div class="dc-preview-pages" data-pages></div></main>
    </div>
    <div id="dcBrandTemplate" hidden><?= appCompanyBrand($pdo ?? null) ?></div>
    <?php if ($databaseError || $challanId < 1): ?>
        <div hidden data-load-error><?= $databaseError ? 'Database connection failed.' : 'Delivery Challan ID is missing.' ?></div>
    <?php endif; ?>
    <script>window.deliveryChallanId=<?= $challanId ?>;window.deliveryCompanyName=<?= json_encode($companyName, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE) ?>;window.deliveryCompanyAddress=<?= json_encode($companyAddress, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
    <script src="assets/js/ui-preferences.js?v=20261215-2" defer></script>
    <script src="assets/js/document-preview-controls.js?v=2" defer></script>
    <script src="assets/js/preview-xlsx.js?v=4" defer></script>
    <script src="assets/js/delivery-challan-preview-excel.js?v=3" defer></script>
    <script src="assets/js/delivery-challan-print-preview.js?v=20261228-date-alignment" defer></script>
</body>
</html>
