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

// قيمة الباركود: استخدم SKU إن وجد، وإلا استخدم رقم المعرف
$barcodeValue = trim((string) ($product['sku'] ?? ''));
if ($barcodeValue === '') {
    $barcodeValue = (string) ((int) $product['id']);
}

// إعدادات الملصق الافتراضية من الإعدادات العامة
$labelShowCompany = (bool) get_app_setting('label_show_company_name', false);
$labelShowName = (bool) get_app_setting('label_show_product_name', true);
$labelShowSku = (bool) get_app_setting('label_show_sku', true);
$labelShowPrice = (bool) get_app_setting('label_show_price', false);
$labelPricePrefix = (string) get_app_setting('label_price_prefix', 'السعر:');
$labelCurrency = (string) get_app_setting('label_currency', 'ج.م');
$companyName = (string) get_app_setting('company_name', (string) ($GLOBALS['config']['app_name'] ?? ''));

$defaultW = (int) get_app_setting('label_default_w_mm', 40);
$defaultH = (int) get_app_setting('label_default_h_mm', 30);
$defaultBh = (int) get_app_setting('label_default_barcode_h_mm', 20);
$defaultCopies = (int) get_app_setting('label_default_copies', 1);

// عدد النسخ للطباعة (اختياري عبر ?copies=)
$copies = isset($_GET['copies']) ? (int) $_GET['copies'] : $defaultCopies;
if ($copies < 1) $copies = 1;
if ($copies > 60) $copies = 60; // حد معقول للطباعة على صفحة واحدة

$safeName = htmlspecialchars($product['name'] ?? '', ENT_QUOTES, 'UTF-8');
$safeSKU  = htmlspecialchars($product['sku'] ?? '', ENT_QUOTES, 'UTF-8');
$safeVal  = htmlspecialchars($barcodeValue, ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>باركود - <?= $safeName; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        :root {
            --label-w-mm: <?= (int)$defaultW ?>; /* العرض بالملليمتر */
            --label-h-mm: <?= (int)$defaultH ?>; /* الارتفاع بالملليمتر */
            --gap-mm: 2;      /* مسافة بين الملصقات عند الطباعة على ورق */
            --pad-mm: 2;      /* حافة داخلية */
            --barcode-h-mm: <?= (int)$defaultBh ?>; /* ارتفاع الباركود داخل الملصق */
        }
        body { background:#fff; padding: 16px; }
        .toolbar { margin-bottom: 12px; }
        .labels { display:grid; grid-template-columns: repeat(auto-fill, calc(var(--label-w-mm) * 1mm)); gap: calc(var(--gap-mm) * 1mm); }
        .label { width: calc(var(--label-w-mm) * 1mm); height: calc(var(--label-h-mm) * 1mm); border:1px dashed #e5e7eb; border-radius:6px; padding: calc(var(--pad-mm) * 1mm); text-align:center; box-sizing: border-box; display:flex; flex-direction:column; justify-content:flex-start; }
        .brand { font-weight:800; font-size:11px; line-height:1.1; margin-bottom:2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .title { font-weight:700; font-size:11px; line-height:1.1; margin-bottom:2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .sku { color:#6b7280; font-size:10px; line-height:1.1; margin-bottom:2px; min-height:12px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        svg.barcode { width:100%; height: calc(var(--barcode-h-mm) * 1mm); }
        .value { font-size:10px; color:#111827; margin-top:2px; word-break:break-all; }
        .price { font-size:10px; color:#111827; line-height:1.1; margin-top:2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        @media print {
            @page { margin: 0; }
            .no-print { display:none !important; }
            body { padding:0; }
            .label { border:none; }
        }
    </style>
    <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.5/dist/JsBarcode.all.min.js"></script>
</head>
<body>
    <div class="container">
        <div class="d-flex justify-content-between align-items-center toolbar no-print" style="gap:12px; flex-wrap:wrap;">
            <div>
                <a class="btn btn-secondary" href="<?= $baseUrl ?>/inventory.php">رجوع</a>
            </div>
            <div class="d-flex align-items-center gap-2">
                <label class="form-label m-0 me-2">عدد النسخ:</label>
                <input type="number" id="copiesInput" class="form-control" value="<?= (int)$copies; ?>" min="1" max="60" style="width:80px">
            </div>
            <div class="d-flex align-items-center gap-2">
                <label class="form-label m-0 me-2">المقاس (مم):</label>
                <input type="number" id="wInput" class="form-control" value="<?= (int)$defaultW ?>" min="20" max="100" step="1" style="width:80px" title="العرض بالملليمتر">
                ×
                <input type="number" id="hInput" class="form-control" value="<?= (int)$defaultH ?>" min="15" max="100" step="1" style="width:80px" title="الارتفاع بالملليمتر">
                <select id="preset" class="form-select" style="width:auto">
                    <option value="">مقاسات جاهزة</option>
                    <option value="40x30">40×30 مم (صغير)</option>
                    <option value="58x40">58×40 مم</option>
                    <option value="50x30">50×30 مم</option>
                    <option value="57x32">57×32 مم</option>
                </select>
            </div>
            <div class="d-flex align-items-center gap-2">
                <label class="form-label m-0 me-2">ارتفاع الباركود (مم):</label>
                <input type="number" id="bhInput" class="form-control" value="<?= (int)$defaultBh ?>" min="10" max="80" step="1" style="width:80px">
                <button id="applySettings" class="btn btn-outline-primary">تطبيق</button>
                <button id="printBtn" class="btn btn-primary">طباعة</button>
            </div>
        </div>

        <div class="labels" id="labels"></div>
    </div>

    <script>
        let copies = <?= (int)$copies; ?>;
        const value = <?= json_encode($barcodeValue, JSON_UNESCAPED_UNICODE); ?>;
        const name  = <?= json_encode($product['name'] ?? '', JSON_UNESCAPED_UNICODE); ?>;
        const sku   = <?= json_encode($product['sku'] ?? '', JSON_UNESCAPED_UNICODE); ?>;
        const company = <?= json_encode($companyName, JSON_UNESCAPED_UNICODE); ?>;
        const priceVal = <?= json_encode($product['unit_price'], JSON_UNESCAPED_UNICODE); ?>;
        const showCompany = <?= $labelShowCompany ? 'true' : 'false' ?>;
        const showName = <?= $labelShowName ? 'true' : 'false' ?>;
        const showSku = <?= $labelShowSku ? 'true' : 'false' ?>;
        const showPrice = <?= $labelShowPrice ? 'true' : 'false' ?>;
        const pricePrefix = <?= json_encode($labelPricePrefix, JSON_UNESCAPED_UNICODE); ?>;
        const currency = <?= json_encode($labelCurrency, JSON_UNESCAPED_UNICODE); ?>;

        // تحويل مم إلى بكسل تقريبي للـ JsBarcode
        const mmToPx = (mm) => Math.round(mm * 3.78);

        const esc = (s) => String(s).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;');

        function applyVars(wMm, hMm, bhMm) {
            document.documentElement.style.setProperty('--label-w-mm', String(wMm));
            document.documentElement.style.setProperty('--label-h-mm', String(hMm));
            document.documentElement.style.setProperty('--barcode-h-mm', String(bhMm));
        }

        function renderLabels(count) {
            const container = document.getElementById('labels');
            container.innerHTML = '';
            for (let i = 0; i < count; i++) {
                const wrap = document.createElement('div');
                wrap.className = 'label';
                const id = 'barcode_' + (i+1);
                let html = '';
                if (showCompany && company) html += `<div class="brand">${esc(company)}</div>`;
                if (showName && name) html += `<div class="title"></div>`;
                if (showSku && sku) html += `<div class="sku"></div>`;
                html += `<svg id="${id}" class="barcode"></svg>`;
                html += `<div class="value"></div>`;
                if (showPrice && priceVal !== null && priceVal !== undefined && String(priceVal) !== '') {
                    const p = Number(priceVal);
                    const pStr = isNaN(p) ? '' : p.toFixed(2);
                    if (pStr) html += `<div class="price">${pricePrefix ? esc(pricePrefix) + ' ' : ''}${pStr}${currency ? ' ' + esc(currency) : ''}</div>`;
                }
                wrap.innerHTML = html;
                container.appendChild(wrap);
                const titleEl = wrap.querySelector('.title'); if (titleEl) titleEl.textContent = name || '—';
                const skuEl = wrap.querySelector('.sku'); if (skuEl) skuEl.textContent = sku ? ('SKU: ' + sku) : '';
                wrap.querySelector('.value').textContent = value;

                try {
                    // نحدد ارتفاع الرسم بالبكسل حسب مم لإخراج ثابت في الطباعة
                    const bhPx = mmToPx(parseInt(getComputedStyle(document.documentElement).getPropertyValue('--barcode-h-mm')));
                    JsBarcode('#' + id, value, {
                        format: 'CODE128',
                        displayValue: false,
                        lineColor: '#111827',
                        width: 2,
                        height: bhPx,
                        margin: 2,
                        font: 'inherit'
                    });
                } catch (e) {
                    document.getElementById(id).outerHTML = '<div class="text-danger">تعذر توليد الباركود</div>';
                }
            }
        }

        // تهيئة القيم الافتراضية من الإعدادات
        applyVars(<?= (int)$defaultW ?>, <?= (int)$defaultH ?>, <?= (int)$defaultBh ?>);
        renderLabels(copies);

        document.getElementById('printBtn').addEventListener('click', function(){ window.print(); });

        document.getElementById('applySettings').addEventListener('click', function(){
            const cInp = document.getElementById('copiesInput');
            const wInp = document.getElementById('wInput');
            const hInp = document.getElementById('hInput');
            const bhInp = document.getElementById('bhInput');
            const n = Math.max(1, Math.min(60, parseInt(cInp.value || '1', 10)));
            copies = n;
            const wMm = Math.max(20, Math.min(100, parseInt(wInp.value || '40', 10)));
            const hMm = Math.max(15, Math.min(100, parseInt(hInp.value || '30', 10)));
            const bhMm = Math.max(10, Math.min(hMm - 6, parseInt(bhInp.value || '20', 10))); // اترك هامش بسيط للنص
            wInp.value = String(wMm);
            hInp.value = String(hMm);
            bhInp.value = String(bhMm);
            applyVars(wMm, hMm, bhMm);
            renderLabels(copies);
        });

        document.getElementById('preset').addEventListener('change', function(){
            const v = this.value;
            if (!v) return;
            const parts = v.split('x');
            if (parts.length === 2) {
                const w = parseInt(parts[0], 10);
                const h = parseInt(parts[1], 10);
                document.getElementById('wInput').value = String(w);
                document.getElementById('hInput').value = String(h);
                // اجعل ارتفاع الباركود أقل قليلاً من الارتفاع الكلي
                document.getElementById('bhInput').value = String(Math.max(10, h - 10));
            }
        });
    </script>
</body>
</html>
