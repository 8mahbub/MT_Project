<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';
$databaseError = false;
try { $pdo = database(); ensureSchema($pdo); ensureSecuritySchema($pdo); requirePageAccess($pdo); }
catch (Throwable $error) { $databaseError = true; }
$billId = max(0, (int)($_GET['id'] ?? 0));
$companyProfile = appCompanyProfile($pdo ?? null);
$companyName = (string)($companyProfile['company_name'] ?? '');
$companyAddress = (string)($companyProfile['address'] ?? '');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Bill Print Preview | <?= htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261215-delivery-preview-4">
    <link rel="stylesheet" href="assets/css/document-preview-controls.css?v=1">
    <style>
        html,body.bill-preview-source{width:100%;height:100%;min-height:100%;margin:0;overflow:hidden}
        body.bill-preview-source{background:#eef1f5}
        .bp-preview-app{height:100%;display:flex;flex-direction:column}
        .bp-preview-toolbar{display:flex;align-items:flex-start;justify-content:space-between;gap:18px;padding:14px 18px;background:#fff;border-bottom:1px solid #d9e0e8;box-shadow:0 2px 8px #1822300c}
        .bp-preview-heading{min-width:180px}.bp-preview-heading h1{margin:0 0 5px;font-size:18px;color:#172b4d}.bp-preview-heading p{margin:0;color:#667085;font-size:12px}
        .bp-preview-tab{display:inline-flex;margin-top:10px;padding:7px 11px;border:1px solid #cdd6e1;border-radius:6px;background:#eef3f8;color:#172b4d;font-size:12px;font-weight:700}
        .bp-preview-controls{display:flex;align-items:flex-end;justify-content:flex-end;gap:9px;flex-wrap:wrap}
        .bp-preview-controls label{display:grid;gap:4px;color:#526176;font-size:10px;font-weight:700}
        .bp-preview-controls select,.bp-preview-controls input[type=text]{height:34px;min-width:86px;padding:0 8px;border:1px solid #cdd6e1;border-radius:6px;background:#fff;color:#1f2937;font:12px Arial,sans-serif}
        .bp-preview-controls input[data-margin]{width:120px}
        .bp-preview-scale{display:flex;align-items:center;gap:5px;height:34px;color:#526176;font-size:10px;font-weight:700}
        .bp-preview-scale button{width:30px;height:30px;border:1px solid #cdd6e1;border-radius:6px;background:#fff;font-size:18px;cursor:pointer}
        .bp-preview-scale strong{min-width:42px;text-align:center;font-size:11px}
        .bp-preview-page-toggle{display:flex!important;align-items:center;gap:6px!important;height:34px;white-space:nowrap}
        .bp-preview-status{display:block;margin-top:4px;color:#667085;font-size:10px}
        .bp-preview-stage{flex:1;overflow:auto;padding:22px;display:flex;align-items:flex-start;justify-content:center}
        .bp-preview-pages{display:flex;flex-direction:column;align-items:center;gap:18px;min-width:0}
        .bp-preview-page{position:relative;flex:none;box-sizing:border-box;background:#fff;color:#111827;box-shadow:0 3px 18px #18223024;overflow:hidden}
        .bp-preview-page-content{box-sizing:border-box;overflow:hidden;font-family:Arial,sans-serif;font-size:calc(12px * var(--bp-print-scale,1));line-height:1.35}
        .bp-preview-page-content *{font-size:inherit!important}
        .bp-print-letterhead{display:flex;align-items:center;gap:12px;padding:0 0 10px;border-bottom:2px solid #172b4d;margin-bottom:12px}
        .bp-print-brand{display:grid;place-items:center;flex:none;width:54px;height:54px}.bp-print-brand>*{max-width:100%;max-height:100%}.bp-print-brand .brand-mark{width:100%;height:100%;font-size:16px}
        .bp-print-company{display:grid;gap:4px}.bp-print-company strong{font-size:calc(16px * var(--bp-print-scale,1));color:#172b4d}.bp-print-company span{font-size:calc(10px * var(--bp-print-scale,1));color:#526176;white-space:pre-line}
        .bp-print-header{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(180px,.85fr);gap:14px;align-items:start;margin:4px 0 12px}
        .bp-print-left-info{min-width:0}.bp-print-to-date{display:flex;justify-content:space-between;gap:12px;margin:0 0 8px}
        .bp-print-to-number,.bp-print-date{display:flex;gap:7px;min-width:0;font-size:calc(11px * var(--bp-print-scale,1));line-height:1.4}.bp-print-to-number strong,.bp-print-date strong{flex:none}.bp-print-to-number span,.bp-print-date span{min-width:0;overflow-wrap:anywhere}
        .bp-print-client-details{display:grid;gap:4px;margin:0}.bp-print-client-row{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:6px;align-items:start;font-size:calc(11px * var(--bp-print-scale,1));line-height:1.4}.bp-print-client-row dt,.bp-print-client-row dd{margin:0;overflow-wrap:anywhere;white-space:pre-line}.bp-print-client-row dt{font-weight:700}.bp-print-client-row dt::after{content:":";margin-left:2px}
        .bp-print-title{margin:0 0 7px;text-align:right;font-size:calc(18px * var(--bp-print-scale,1));font-weight:700;letter-spacing:.035em;color:#172b4d}
        .bp-print-ref-table{display:grid;margin:0;border:1px solid #737d8b}.bp-print-ref-row{display:grid;grid-template-columns:minmax(90px,.8fr) minmax(0,1.2fr);min-height:26px}.bp-print-ref-row+ .bp-print-ref-row{border-top:1px solid #aeb8c5}.bp-print-ref-row dt,.bp-print-ref-row dd{display:flex;align-items:center;margin:0;padding:4px 6px;font-size:calc(10px * var(--bp-print-scale,1));overflow-wrap:anywhere}.bp-print-ref-row dt{border-right:1px solid #aeb8c5;font-weight:700}.bp-print-ref-row dd{min-height:20px}
        .bp-print-subject{width:100%;margin:8px 0 14px;overflow-wrap:anywhere;line-height:1.45}.bp-print-subject>strong{display:inline-block;margin-right:5px;font-size:calc(12px * var(--bp-print-scale,1));font-weight:700}.bp-print-subject>div{display:inline;min-height:22px;font-size:calc(14px * var(--bp-print-scale,1));font-weight:600;line-height:1.4;white-space:pre-wrap;overflow-wrap:anywhere;word-break:normal}
        .bp-preview-load-error{width:min(100%,210mm);padding:18px;border:1px solid #efb4b4;background:#fff6f6;color:#9b1c1c;font:14px/1.5 Arial,sans-serif}
        .bp-print-meta{display:grid;grid-template-columns:1fr 1fr;gap:5px 22px;margin:0 0 12px}
        .bp-print-meta-row{display:grid;grid-template-columns:minmax(88px,max-content) 10px minmax(0,1fr);gap:4px;align-items:start;min-width:0}
        .bp-print-meta-row dt,.bp-print-meta-row dd{margin:0;font-size:calc(11px * var(--bp-print-scale,1));overflow-wrap:anywhere}.bp-print-meta-row dt{font-weight:700}.bp-print-meta-row dd{white-space:pre-line}
        .bp-print-items{width:100%;border-collapse:collapse;table-layout:fixed;font-size:calc(11px * var(--bp-print-scale,1))}
        .bp-print-items th,.bp-print-items td{padding:5px 5px;border:1px solid #737d8b;text-align:left;vertical-align:middle;overflow-wrap:anywhere;word-break:normal}
        .bp-print-items th{font-weight:700;text-align:center;background:#fff}
        .bp-print-items td:nth-child(1),.bp-print-items td:nth-child(5),.bp-print-items td:nth-child(6),.bp-print-items td:nth-child(7){text-align:center}
        .bp-print-items td:nth-child(8),.bp-print-items td:nth-child(9){text-align:right;white-space:nowrap;overflow-wrap:normal}
        .bp-print-total{display:flex;justify-content:flex-end;gap:12px;padding:8px 0;font-weight:700;border-bottom:1px solid #737d8b}
        .bp-print-signatures{display:grid;grid-template-columns:repeat(3,1fr);justify-items:center;gap:14px;margin:40px 0 0;break-inside:avoid}
        .bp-print-signatures div{width:min(100%,42mm);padding-top:6px;border-top:1px solid #475467;text-align:center;font-size:calc(10px * var(--bp-print-scale,1));font-weight:700}
        .bp-print-footer{margin-top:18px;color:#526176;font-size:inherit;line-height:1.4;text-align:center;white-space:pre-line}
        .bp-print-date{margin-bottom:12px}.bp-print-recipient-company{display:block;margin-bottom:2px}.bp-print-address-attention{white-space:pre-line;overflow-wrap:anywhere}
        .bp-preview-clipped{outline:2px solid #c62828!important;outline-offset:-2px}
        @media(max-width:1050px){.bp-preview-toolbar{flex-direction:column}.bp-preview-controls{justify-content:flex-start}.bp-preview-stage{justify-content:flex-start}}
        @media print{html,body.bill-preview-source{height:auto!important;min-height:0!important;overflow:visible!important;background:#fff!important}.bp-preview-toolbar{display:none!important}.bp-preview-stage{display:block!important;overflow:visible!important;padding:0!important}.bp-preview-pages{display:block!important;gap:0!important}.bp-preview-page{display:block!important;transform:none!important;margin:0!important;box-shadow:none!important;break-after:page!important;page-break-after:always!important}.bp-preview-page:last-child{break-after:auto!important;page-break-after:auto!important}}

        /* Keep column boundaries authoritative on screen and in the print snapshot. */
        .bp-print-items{width:100%!important;min-width:0!important;max-width:100%!important;table-layout:fixed!important;border-collapse:collapse!important;border-spacing:0!important}
        .bp-print-items th,.bp-print-items td{box-sizing:border-box;width:auto!important;min-width:0!important;max-width:none!important}
        .bp-print-items th{position:relative;white-space:normal!important;overflow-wrap:anywhere!important;word-break:normal!important;padding-left:5px;padding-right:7px}
        .bp-print-items td{overflow-wrap:anywhere;word-break:normal}
        .bp-vat-toggle[hidden]{display:none!important}.bp-vat-toggle{display:flex;align-items:center;gap:5px;white-space:nowrap}
        .bp-print-items tfoot td{font-weight:700;text-align:right;white-space:nowrap;overflow-wrap:normal;padding:5px;border:1px solid #737d8b}
        .bp-print-items tfoot{break-inside:avoid}
        .bp-print-summary{break-inside:avoid;margin-top:8px;text-align:left}
        .bp-print-words{overflow-wrap:anywhere}
        .bp-print-note-label{font-weight:700;margin-top:8px}
        .bp-print-vat-note{text-align:left;font-style:normal}
        .bp-print-items tfoot td:first-child,.bp-print-items tfoot td:last-child{text-align:right;white-space:nowrap;overflow-wrap:normal}
        .bp-print-letterhead-space{box-sizing:border-box}
        .bp-bill-signatures{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-top:28px;break-inside:avoid}
        .bp-bill-signature{display:flex;min-width:0}
        .bp-signature-0{justify-content:flex-start}.bp-signature-1{justify-content:center}.bp-signature-2{justify-content:flex-end}
        .bp-bill-signature-line{display:grid;border-top:1px solid #475467;padding-top:4px;text-align:center}
        .bp-signature-size{grid-area:1/1;visibility:hidden}
        .bp-signature-caption{grid-area:1/1}

        .bp-preview-page-content .bp-print-bill-title{font-size:calc(26px * var(--bp-print-scale,1))!important}
        .bp-print-bill-title{margin:4px 0 12px;text-align:center;font-size:calc(18px * var(--bp-print-scale,1));font-weight:700;text-decoration:underline;text-underline-offset:3px;color:#172b4d;overflow-wrap:anywhere}
        .bp-print-header{grid-template-columns:minmax(0,1.7fr) minmax(0,1fr);gap:14px}
        .bp-print-left-info,.bp-print-right-info{min-width:0;overflow-wrap:anywhere}
        .bp-print-left-info{font-size:calc(11px * var(--bp-print-scale,1));line-height:1.4}
        .bp-bill-date{margin-bottom:10px}.bp-bill-to{margin-bottom:3px}.bp-bill-address{white-space:pre-line}
        .bp-bill-attention,.bp-bill-subject{margin-top:10px;white-space:pre-line}
        .bp-print-ref-table{display:grid;margin:0;border:1px solid #737d8b}
        .bp-print-ref-row{display:grid;grid-template-columns:minmax(0,.9fr) minmax(0,1.1fr);min-height:0}
        .bp-print-ref-row+ .bp-print-ref-row{border-top:1px solid #aeb8c5}
        .bp-print-ref-row dt,.bp-print-ref-row dd{margin:0;padding:4px 5px;font-size:calc(10px * var(--bp-print-scale,1));overflow-wrap:anywhere}
        .bp-print-ref-row dt{border-right:1px solid #aeb8c5;font-weight:700}
        .bp-print-payment-methods{margin-top:0;text-align:left;font-size:calc(11px * var(--bp-print-scale,1));overflow-wrap:anywhere}
        .bp-print-payment-method>div:not(.bp-payment-name){display:inline}.bp-print-payment-method>div:not(.bp-payment-name):not(:last-child)::after{content:"; "}.bp-payment-name{font-weight:600}.bp-payment-row{display:block;margin-top:5px;border:1px solid #737d8b!important}.bp-payment-cell{padding:5px 6px}.bp-print-payment-methods>strong{display:block}.bp-print-payment-method{overflow-wrap:anywhere}
        .bp-print-payment-method{margin-top:5px;line-height:1.35}
        .bp-print-payment-instructions{white-space:pre-line}
        .bp-bill-signatures{align-items:start}
        .bp-bill-signature{display:grid;grid-template-rows:18px 26px auto auto auto auto;justify-items:center;text-align:center;overflow-wrap:anywhere}
        .bp-signature-0{justify-items:start}.bp-signature-1{justify-items:center}.bp-signature-2{justify-items:end}
        .bp-signature-signline{grid-row:2;width:min(100%,42mm);align-self:end;border-top:1px solid #475467}
        .bp-signature-caption{grid-row:3;padding-top:4px}
        .bp-signature-assigned .bp-signature-caption{grid-row:1;padding-top:0}
        .bp-signature-name{grid-row:3;font-weight:600}.bp-signature-designation{grid-row:4}.bp-signature-company{grid-row:5}.bp-signature-mobile{grid-row:6}
        .bp-signature-caption-button{border:0;background:none;color:inherit;font:inherit;padding:4px 0 0;cursor:pointer;text-decoration:none}
        .bp-signature-assigned .bp-signature-caption-button{padding:0}
        .bp-signature-dialog{border:1px solid #cbd5e1;border-radius:10px;padding:18px;min-width:min(340px,90vw);color:#172b4d;background:white}
        .bp-signature-dialog::backdrop{background:#172b4d55}
        .bp-signature-dialog h2{font-size:16px;margin:0 0 12px}.bp-signature-dialog select{width:100%;padding:8px;border:1px solid #cbd5e1;border-radius:5px}
        .bp-signature-dialog-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:14px}
        .bp-signature-error{color:#a32626;font-size:12px}
        @media print{.bp-signature-caption-button{padding:0!important;text-decoration:none!important}}
    </style>
</head>
<body class="bill-preview-source">
    <div class="bp-preview-app">
        <header class="bp-preview-toolbar">
            <div class="bp-preview-heading">
                <h1>Bill Print Preview</h1>
                <p>Preview the page layout before printing.</p>
                <span class="bp-preview-tab">Bill</span>
                <small class="bp-preview-status" data-status>Loading saved print settings…</small>
            </div>
            <div class="bp-preview-controls">
                <label>Paper size<select data-paper><option value="a4">A4</option><option value="letter">Letter</option><option value="legal">Legal</option></select></label>
                <label>Orientation<select data-orientation><option value="portrait">Portrait</option><option value="landscape">Landscape</option></select></label>
                <label>Margins (mm)<input data-margin type="text" value="10" placeholder="10 or 10,20,5,8"></label>
                <label class="bp-preview-page-toggle"><input type="checkbox" data-letterhead checked> Print letterhead</label>
                <label>Letterhead space (mm)<input type="number" min="0" max="100" step="1" data-letterhead-space value="30" style="width:76px;height:34px"></label>
                <label class="bp-preview-page-toggle"><input type="checkbox" data-signatures checked> Signatures</label>
                <label class="bp-preview-page-toggle"><input type="checkbox" data-payment-method checked> Payment method</label>
                <label class="bp-vat-toggle" hidden><input type="checkbox" data-apply-vat> Include VAT (15%)</label>
                <label class="bp-vat-toggle" hidden><input type="checkbox" data-vat-breakdown> VAT breakdown</label>
                <div class="bp-preview-scale"><span>Text size</span><button type="button" data-down aria-label="Decrease text size">−</button><strong data-scale>100%</strong><button type="button" data-up aria-label="Increase text size">+</button></div>
                <label class="bp-preview-page-toggle"><input type="checkbox" data-page-numbers checked> Page numbers</label>
                <button class="button button-primary" type="button" data-print>Print</button>
                <button class="button button-secondary" type="button" data-export-excel disabled>Export Excel</button>
                <button class="button button-secondary" type="button" data-close>Back</button>
            </div>
        </header>
        <main class="bp-preview-stage"><div class="bp-preview-pages" data-pages></div></main>
    </div>
    <div id="bpBrandTemplate" hidden><?= appCompanyBrand($pdo ?? null) ?></div>
    <?php if ($databaseError || $billId < 1): ?>
        <div hidden data-load-error><?= $databaseError ? 'Database connection failed.' : 'Bill ID is missing.' ?></div>
    <?php endif; ?>
    <script>window.billPreviewId=<?= $billId ?>;window.billCompanyName=<?= json_encode($companyName, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE) ?>;window.billCompanyAddress=<?= json_encode($companyAddress, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
    <script src="assets/js/ui-preferences.js?v=20261215-2" defer></script>
    <script src="assets/js/document-preview-controls.js?v=2" defer></script>
    <script src="assets/js/preview-xlsx.js?v=3" defer></script>
    <script src="assets/js/bill-preview-excel.js?v=3" defer></script>
    <script src="assets/js/bill-print-preview.js?v=18-excel-grid" defer></script>
</body>
</html>
