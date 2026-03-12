<?php
require_once __DIR__ . '/includes/auth.php';

require_login();

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit('معرّف المنتج غير صالح.');
}

$stmt = $db->prepare('SELECT id, name, sku, unit_price FROM products WHERE id = :id LIMIT 1');
$stmt->execute([':id' => $id]);
$product = $stmt->fetch();
if (!$product) {
    http_response_code(404);
    exit('المنتج غير موجود.');
}

$codeData = !empty($product['sku']) ? ('SKU:' . $product['sku']) : ('PRD:' . (int)$product['id']);

// إعدادات الملصق من الإعدادات العامة
$labelShowCompany = (bool) get_app_setting('label_show_company_name', false);
$labelShowName = (bool) get_app_setting('label_show_product_name', true);
$labelShowSku = (bool) get_app_setting('label_show_sku', true);
$labelShowPrice = (bool) get_app_setting('label_show_price', false);
$labelPricePrefix = (string) get_app_setting('label_price_prefix', 'السعر:');
$labelCurrency = (string) get_app_setting('label_currency', 'ج.م');
$companyName = (string) get_app_setting('company_name', (string) ($GLOBALS['config']['app_name'] ?? ''));

// Sanitize for HTML and JS context
$safeName = htmlspecialchars($product['name'] ?? '', ENT_QUOTES, 'UTF-8');
$safeSKU  = htmlspecialchars($product['sku'] ?? '', ENT_QUOTES, 'UTF-8');
$safeData = htmlspecialchars($codeData, ENT_QUOTES, 'UTF-8');

?><!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR - <?= $safeName; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background:#fff; padding: 16px; }
        .label { width: 58mm; min-height: 35mm; border:1px dashed #e5e7eb; padding:8px; border-radius:8px; margin: 0 auto; }
        .brand { font-weight:800; font-size:13px; margin-bottom:4px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .title { font-weight:700; font-size:14px; margin-bottom:6px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .sku { color:#6b7280; font-size:12px; margin-bottom:8px; }
        .qr { display:flex; gap:8px; align-items:center; }
        .qr-box { width:120px; height:120px; }
        .meta { font-size:12px; }
        .price { font-size:12px; color:#111827; margin-top:4px; }
        @media print {
            .no-print { display:none !important; }
            body { padding:0; }
            .label { border:none; }
        }
    </style>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function(){
            var el = document.getElementById('qrcode');
            try {
                new QRCode(el, {
                    text: <?= json_encode($codeData, JSON_UNESCAPED_UNICODE); ?>,
                    width: 120,
                    height: 120,
                    correctLevel: QRCode.CorrectLevel.M
                });
            } catch (e) {
                el.innerHTML = '<div class="text-danger">فشل توليد QR</div>';
            }
            document.getElementById('printBtn').addEventListener('click', function(){ window.print(); });
        });
    </script>
    </head>
<body>
    <div class="container">
        <div class="d-flex justify-content-between align-items-center mb-3 no-print">
            <h1 class="h5 m-0">بطاقة QR للمنتج</h1>
            <div>
                <a class="btn btn-secondary" href="<?= $baseUrl ?>/inventory.php">رجوع</a>
                <button id="printBtn" class="btn btn-primary">طباعة</button>
            </div>
        </div>

        <div class="label">
            <?php if ($labelShowCompany && $companyName !== ''): ?>
                <div class="brand"><?= sanitize($companyName); ?></div>
            <?php endif; ?>
            <?php if ($labelShowName): ?>
                <div class="title"><?= $safeName; ?></div>
            <?php endif; ?>
            <?php if ($labelShowSku): ?>
                <div class="sku"><?= $safeSKU !== '' ? ('SKU: ' . $safeSKU) : ('ID: ' . (int)$product['id']); ?></div>
            <?php endif; ?>
            <div class="qr">
                <div id="qrcode" class="qr-box"></div>
                <div class="meta">
                    <div>امسح الكود لإضافة المنتج في البيع</div>
                    <div style="word-wrap:break-word; max-width:180px;">البيانات: <?= $safeData; ?></div>
                    <?php if ($labelShowPrice && $product['unit_price'] !== null): ?>
                        <div class="price"><?= sanitize($labelPricePrefix); ?> <?= number_format((float)$product['unit_price'], 2); ?> <?= sanitize($labelCurrency); ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
