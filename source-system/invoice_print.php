<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/purchase-utils.php';

require_login();

$type = $_GET['type'] ?? '';
$id = (int)($_GET['id'] ?? 0);
// Thermal print flag (supports: ?mode=thermal or ?format=thermal or ?thermal=1)
$mode = $_GET['mode'] ?? ($_GET['format'] ?? '');
$thermal = ($mode === 'thermal') || isset($_GET['thermal']);
// Orientation (portrait default for thermal). Allow override via ?o=portrait|landscape
$o = $_GET['o'] ?? ($_GET['orientation'] ?? 'portrait');
$portrait = ($o !== 'landscape');

if (!in_array($type, ['purchase', 'sale']) || $id <= 0) {
    http_response_code(400);
    die('فاتورة غير صالحة.');
}

$db = db();
$invoice = null;
$items = [];
$party = []; // client or supplier
$party_type_label = '';
$invoice_title = '';
$invoice_number_label = '';
$invoice_number = '';
$invoice_date_label = '';
$invoice_date = '';

if ($type === 'purchase') {
    require_permission('purchases.view');
    $invoice = purchase_fetch_order($db, $id);
    if ($invoice) {
        $items = $invoice['items'];
        $party_type_label = 'المورد';
        $party['name'] = $invoice['supplier_name'];
        $invoice_title = 'فاتورة شراء';
        $invoice_number_label = 'رقم الفاتورة';
        $invoice_number = $invoice['order_number'];
        $invoice_date_label = 'تاريخ الفاتورة';
        $invoice_date = $invoice['order_date'];
    }
} elseif ($type === 'sale') {
    require_permission('sales.view');
    $stmt = $db->prepare('
        SELECT s.*, c.name as client_name, c.phone as client_phone, c.address as client_address
        FROM sales s
        INNER JOIN clients c ON c.id = s.client_id
        WHERE s.id = :id
    ');
    $stmt->execute([':id' => $id]);
    $invoice = $stmt->fetch();

    if ($invoice) {
        $itemsStmt = $db->prepare('SELECT * FROM sale_items WHERE sale_id = :id');
        $itemsStmt->execute([':id' => $id]);
        $items = $itemsStmt->fetchAll();

        $party_type_label = 'العميل';
        $party['name'] = $invoice['client_name'];
        $party['phone'] = $invoice['client_phone'];
        $party['address'] = $invoice['client_address'];
        $invoice_title = 'فاتورة بيع';
        $invoice_number_label = 'رقم الفاتورة';
        $invoice_number = 'SALE-' . $invoice['id'];
        $invoice_date_label = 'تاريخ البيع';
        $invoice_date = $invoice['sale_date'];
    }
}

if (!$invoice) {
    http_response_code(404);
    die('لم يتم العثور على الفاتورة.');
}

$total_amount = (float) ($invoice['total_amount'] ?? $invoice['amount']);
$amount_paid = (float) ($invoice['amount_paid'] ?? 0);
$due_amount = $total_amount - $amount_paid;

// Receipt header info (editable via app settings)
$company_name = get_app_setting('company_name', (string) ($GLOBALS['config']['app_name'] ?? ''));
$company_phone = get_app_setting('company_phone', '');
$company_address = get_app_setting('company_address', '');
$show_company_name = (bool) get_app_setting('print_show_company_name', true);
$show_company_phone = (bool) get_app_setting('print_show_company_phone', false);
$show_company_address = (bool) get_app_setting('print_show_company_address', false);
$show_thanks = (bool) get_app_setting('print_show_thanks', true);

// Extended print settings (DB-backed)
$default_mode = (string) get_app_setting('print_default_mode', 'a4');
if ($mode === '') { $thermal = ($default_mode === 'thermal'); }
$thermal_width_mm = (int) get_app_setting('print_thermal_width_mm', 80);
if ($thermal_width_mm < 48) $thermal_width_mm = 48; if ($thermal_width_mm > 90) $thermal_width_mm = 90;
$print_logo_url = trim((string) get_app_setting('print_logo_url', ''));
$print_copies = (int) get_app_setting('print_copies', 1);
if ($print_copies < 1) $print_copies = 1; if ($print_copies > 5) $print_copies = 5;
$page_margin_mm = (int) get_app_setting('print_page_margin_mm', 10);
if ($page_margin_mm < 0) $page_margin_mm = 0; if ($page_margin_mm > 25) $page_margin_mm = 25;
$auto_print = (bool) get_app_setting('print_autoprint', false);

?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= sanitize($invoice_title . ' ' . $invoice_number); ?></title>
    <link rel="stylesheet" href="<?= rtrim($GLOBALS['config']['base_url'], '/') ?>/assets/css/app.css">
    <style>
        @media print { @page { margin: <?= (int)$page_margin_mm; ?>mm; } }
        /* Base styles (A4/default) */
        body {
            background-color: #fff;
            color: #000;
        }
        .print-container {
            max-width: 800px;
            margin: 20px auto;
            padding: 20px;
            border: 1px solid #ccc;
        }
        .print-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 30px;
            padding-bottom: 20px;
            border-bottom: 1px solid #eee;
        }
        .print-header h1 {
            margin: 0;
        }
        .print-details, .party-details {
            font-size: 14px;
            line-height: 1.7;
        }
        .print-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
        }
        .print-table th, .print-table td {
            border: 1px solid #ddd;
            padding: 8px;
            text-align: right;
        }
        .print-table th {
            background-color: #f2f2f2;
        }
        .print-summary {
            margin-top: 20px;
            width: 50%;
            margin-right: auto;
            border-collapse: collapse;
        }
        .print-summary td {
            padding: 8px;
            border: 1px solid #ddd;
        }
        .print-actions {
            text-align: center;
            margin-top: 30px;
        }
         @media print {
             body {
                 border: none;
                 margin: 0;
                 padding: 0;
             }
             .print-container {
                 border: none;
                 box-shadow: none;
                 margin: 0;
                 max-width: 100%;
             }
             .print-actions {
                 display: none;
             }
            .thermal-actions { display: none !important; }
         }

        /* Thermal 80mm-specific overrides */
        <?php if ($thermal): ?>
        @page {
            size: <?= $portrait ? '80mm auto' : 'auto 80mm' ?>;
            margin: 0;
        }
        html, body.thermal {
            width: 80mm;
            max-width: 80mm;
            margin: 0 auto;
            background: #fff;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
            font-family: Tahoma, Arial, sans-serif;
        }
        body.thermal .print-container {
            width: <?= (int)$thermal_width_mm; ?>mm;
            max-width: <?= (int)$thermal_width_mm; ?>mm;
            padding: 8px 8px 12px;
            border: none;
        }
        body.thermal .receipt-brand { text-align:center; margin-bottom:6px; }
        body.thermal .receipt-brand .name { font-size: 16px; font-weight: 800; }
        body.thermal .receipt-brand .meta { font-size: 10px; color:#444; line-height:1.3; }
        body.thermal .print-header {
            display: block;
            text-align: center;
            margin: 0 0 8px;
            padding: 0 0 8px;
            border-bottom: 1px dashed #999;
        }
        body.thermal .print-header h1 {
            font-size: 14px;
            margin: 0 0 6px;
        }
        body.thermal .print-details, body.thermal .party-details {
            font-size: 11px;
            line-height: 1.4;
            margin: 0;
        }
        body.thermal .party-details { text-align: right; }

        body.thermal .print-table {
            margin-top: 6px;
            border-collapse: collapse;
        }
        body.thermal .print-table th, body.thermal .print-table td {
            border: none;
            padding: 4px 0;
            font-size: 11px;
            line-height: 1.3;
            word-break: break-word;
        }
        body.thermal .print-table thead th {
            border-bottom: 1px dashed #999;
            background: none;
            font-weight: bold;
        }
        body.thermal .print-table tbody tr td { border-bottom: 1px dashed #eee; }

        /* Narrow columns for 80mm receipts */
        body.thermal .print-table th:nth-child(1),
        body.thermal .print-table td:nth-child(1) { width: 8%; }
        body.thermal .print-table th:nth-child(3),
        body.thermal .print-table td:nth-child(3) { width: 14%; }
        body.thermal .print-table th:nth-child(4),
        body.thermal .print-table td:nth-child(4) { width: 22%; }
        body.thermal .print-table th:nth-child(5),
        body.thermal .print-table td:nth-child(5) { width: 24%; }

        body.thermal .print-summary { width: 100%; margin-top: 8px; }
        body.thermal .print-summary td { border: none; padding: 4px 0; font-size: 11px; }
        body.thermal .print-summary td:nth-child(2) { text-align: left; }
        body.thermal .print-summary tr td:first-child { color: #333; }
        body.thermal .print-summary tr { border-bottom: 1px dashed #eee; }
        body.thermal .print-summary tr.total-row td { font-size:12px; font-weight:700; }

        body.thermal .print-actions { display: none; }
        body.thermal .items-thermal .item { border-bottom: 1px dashed #eee; padding: 4px 0; page-break-inside: avoid; }
        body.thermal .items-thermal .item:last-child { border-bottom: none; }
        body.thermal .items-thermal .line1 .total bdi { font-weight:800; }
        body.thermal .items-thermal bdi { unicode-bidi: isolate; }
        body.thermal bdi { unicode-bidi: isolate; }
        body.thermal .summary-thermal { width:100%; margin-top:8px; }
        body.thermal .summary-thermal .row { display:flex; justify-content:space-between; padding:4px 0; border-bottom:1px dashed #eee; }
        body.thermal .summary-thermal .row.total { font-weight:800; }
        body.thermal .thermal-actions { position: fixed; left: 0; right: 0; bottom: 0; display: flex; gap: 8px; padding: 8px; background: rgba(255,255,255,0.96); border-top: 1px solid #ddd; box-shadow: 0 -4px 10px rgba(0,0,0,0.06); z-index: 999; }
        body.thermal .thermal-actions .primary-btn,
        body.thermal .thermal-actions .secondary-btn { flex: 1; }
        <?php endif; ?>
    </style>
</head>
<body class="<?= $thermal ? 'thermal' : '' ?>">

<div class="print-container">
    <div class="print-header">
        <?php if ($thermal): ?>
            <?php if ($show_company_name || $show_company_phone || $show_company_address): ?>
                <div class="receipt-brand">
                    <?php if ($print_logo_url !== ''): ?>
                        <div style="margin-bottom:4px;"><img src="<?= sanitize($print_logo_url); ?>" alt="Logo" style="max-width: 100%; height:auto;"></div>
                    <?php endif; ?>
                    <?php if ($show_company_name && $company_name !== ''): ?>
                        <div class="name"><?= sanitize($company_name); ?></div>
                    <?php endif; ?>
                    <?php if ($show_company_phone || $show_company_address): ?>
                        <div class="meta">
                            <?php if ($show_company_phone && $company_phone): ?>هاتف: <bdi><?= sanitize($company_phone); ?></bdi><?php endif; ?>
                            <?php if (($show_company_phone && $company_phone) && ($show_company_address && $company_address)): ?> • <?php endif; ?>
                            <?php if ($show_company_address && $company_address): ?><?= sanitize($company_address); ?><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="print-details">
                <div><strong><?= sanitize($invoice_title); ?></strong></div>
                <div><strong><?= sanitize($invoice_number_label); ?>:</strong> <bdi><?= sanitize($invoice_number); ?></bdi></div>
                <div><strong><?= sanitize($invoice_date_label); ?>:</strong> <bdi><?= sanitize($invoice_date); ?></bdi></div>
            </div>
            <div class="party-details" style="margin-top:6px; text-align:right;">
                <strong><?= sanitize($party_type_label); ?>:</strong>
                <?= sanitize($party['name']); ?>
                <?php if (!empty($party['phone'])): ?> - <bdi><?= sanitize($party['phone']); ?></bdi><?php endif; ?>
                <?php if (!empty($party['address'])): ?> - <?= sanitize($party['address']); ?><?php endif; ?>
            </div>
        <?php else: ?>
            <div>
                <h1><?= sanitize($invoice_title); ?></h1>
                <div class="print-details">
                    <div><strong><?= sanitize($invoice_number_label); ?>:</strong> <bdi><?= sanitize($invoice_number); ?></bdi></div>
                    <div><strong><?= sanitize($invoice_date_label); ?>:</strong> <bdi><?= sanitize($invoice_date); ?></bdi></div>
                </div>
            </div>
            <div class="party-details">
                <?php if ($print_logo_url !== ''): ?>
                    <div style="margin-bottom:10px;"><img src="<?= sanitize($print_logo_url); ?>" alt="Logo" style="max-width:180px; height:auto;"></div>
                <?php endif; ?>
                <strong><?= sanitize($party_type_label); ?>:</strong><br>
                <?= sanitize($party['name']); ?><br>
                <?php if (!empty($party['phone'])): ?>
                    <bdi><?= sanitize($party['phone']); ?></bdi><br>
                <?php endif; ?>
                <?php if (!empty($party['address'])): ?>
                    <?= sanitize($party['address']); ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($thermal): ?>
        <div class="items-thermal">
            <?php foreach ($items as $index => $item): ?>
                <?php $qty = (float) ($item['quantity'] ?? 0); $unit = (float) ($item['unit_cost'] ?? ($item['unit_price'] ?? 0)); $desc = trim((string) ($item['description'] ?? '')); ?>
                <div class="item">
                    <div class="line1" style="display:flex; justify-content:space-between; gap:8px;">
                        <div class="desc" style="flex:1; font-weight:600;">
                            <?= $desc !== '' ? sanitize($desc) : ('بند #' . ($index + 1)); ?>
                        </div>
                        <div class="total" style="min-width:72px; text-align:left; font-weight:700;">
                            <bdi><?= format_currency((float) ($item['line_total'] ?? ($qty * $unit))); ?></bdi>
                        </div>
                    </div>
                    <div class="line2" style="display:flex; justify-content:space-between; color:#555; font-size:10px;">
                        <div class="meta">الكمية <bdi><?= $qty; ?></bdi> × <bdi><?= format_currency($unit); ?></bdi></div>
                        <div class="idx">#<?= $index + 1; ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <table class="print-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>الوصف</th>
                    <th>الكمية</th>
                    <th>سعر الوحدة</th>
                    <th>الإجمالي</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $index => $item): ?>
                <tr>
                    <td><?= $index + 1; ?></td>
                    <td><?= sanitize($item['description']); ?></td>
                    <td><bdi><?= (float) $item['quantity']; ?></bdi></td>
                    <td><bdi><?= format_currency((float) ($item['unit_cost'] ?? $item['unit_price'])); ?></bdi></td>
                    <td><bdi><?= format_currency((float) $item['line_total']); ?></bdi></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php if ($thermal): ?>
        <div class="summary-thermal">
            <div class="row"><div class="label">الإجمالي</div><div class="value"><bdi><?= format_currency($total_amount); ?></bdi></div></div>
            <div class="row"><div class="label">المدفوع</div><div class="value"><bdi><?= format_currency($amount_paid); ?></bdi></div></div>
            <div class="row total"><div class="label">المتبقي</div><div class="value"><bdi><?= format_currency($due_amount); ?></bdi></div></div>
        </div>
        <?php if ($show_thanks): ?>
            <div class="receipt-footer" style="text-align:center; margin-top:8px; padding-top:6px; border-top:1px dashed #999; font-size:10px; color:#444;">
                شكراً لتعاملكم معنا
            </div>
        <?php endif; ?>
        <div class="thermal-actions">
            <button onclick="window.print()" class="primary-btn">طباعة</button>
            <a href="javascript:history.back()" class="secondary-btn">رجوع</a>
        </div>
    <?php else: ?>
        <table class="print-summary">
            <tr>
                <td><strong>الإجمالي</strong></td>
                <td><bdi><?= format_currency($total_amount); ?></bdi></td>
            </tr>
            <tr>
                <td><strong>المدفوع</strong></td>
                <td><bdi><?= format_currency($amount_paid); ?></bdi></td>
            </tr>
            <tr class="total-row">
                <td><strong>المتبقي</strong></td>
                <td><bdi><?= format_currency($due_amount); ?></bdi></td>
            </tr>
        </table>
    <?php endif; ?>

    <div class="print-actions">
        <button onclick="window.print()" class="primary-btn">طباعة الفاتورة</button>
        <a href="javascript:history.back()" class="secondary-btn">رجوع</a>
    </div>
</div>

<?php if ($thermal && ($auto_print || isset($_GET['autoprint']))): ?>
<script>
    window.addEventListener('load', function(){
        try { window.print(); } catch (e) {}
        setTimeout(function(){ window.close && window.close(); }, 500);
    });
</script>
<?php endif; ?>

<?php if ($print_copies > 1): ?>
<script>
    // Duplicate the receipt in the DOM for printing only (without cluttering the screen)
    (function(){
        var copies = <?= (int)$print_copies ?>;
        function beforePrint(){
            try {
                var cont = document.querySelector('.print-container');
                if (!cont) return;
                // Remove previous clones if any
                document.querySelectorAll('.print-clone').forEach(function(n){ n.parentNode && n.parentNode.removeChild(n); });
                for (var i=1;i<copies;i++){
                    var clone = cont.cloneNode(true);
                    clone.classList.add('print-clone');
                    clone.style.pageBreakAfter = (i === copies-1) ? 'auto' : 'always';
                    document.body.appendChild(clone);
                }
            } catch (e) {}
        }
        function afterPrint(){
            try { document.querySelectorAll('.print-clone').forEach(function(n){ n.remove(); }); } catch(e){}
        }
        if (window.matchMedia) {
            var mediaQueryList = window.matchMedia('print');
            mediaQueryList.addListener(function(mql){ if (mql.matches) beforePrint(); else afterPrint(); });
        }
        window.addEventListener('beforeprint', beforePrint);
        window.addEventListener('afterprint', afterPrint);
    })();
    </script>
<?php endif; ?>



</body>
</html>
