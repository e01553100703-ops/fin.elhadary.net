<?php
// Printing settings fragment
$companyName = get_app_setting('company_name', (string) ($GLOBALS['config']['app_name'] ?? ''));
$companyPhone = get_app_setting('company_phone', '');
$companyAddress = get_app_setting('company_address', '');

// Extended print settings (persisted in DB via app_settings)
$printLogoUrl = (string) get_app_setting('print_logo_url', '');
$printThermalWidth = (int) get_app_setting('print_thermal_width_mm', 80);
$printDefaultMode = (string) get_app_setting('print_default_mode', 'a4'); // 'a4' or 'thermal'
$printAuto = (bool) get_app_setting('print_autoprint', false);
$printCopies = (int) get_app_setting('print_copies', 1);
if ($printCopies < 1) $printCopies = 1; if ($printCopies > 5) $printCopies = 5;
$printPageMargin = (int) get_app_setting('print_page_margin_mm', 10);

$showName = (bool) get_app_setting('print_show_company_name', true);
$showPhone = (bool) get_app_setting('print_show_company_phone', false);
$showAddress = (bool) get_app_setting('print_show_company_address', false);
$showThanks = (bool) get_app_setting('print_show_thanks', true);

?>

<section class="panel">
    <header class="panel-header">إعدادات الطباعة</header>
    <div class="panel-body">
        <form method="post" class="grid-two">
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" name="action" value="save_printing">

            <div class="card" style="grid-column: 1 / -1;">
                <h3 style="margin-top:0;">بيانات المتجر على الإيصال</h3>
                <div class="grid-two">
                    <div>
                        <label for="companyName">اسم الشركة/المتجر</label>
                        <input type="text" id="companyName" name="company_name" value="<?= sanitize($companyName); ?>">
                        <label style="display:inline-flex; gap:6px; align-items:center; margin-top:6px;">
                            <input type="checkbox" name="print_show_company_name" value="1" <?= $showName ? 'checked' : ''; ?>> إظهار الاسم في الإيصال
                        </label>
                    </div>
                    <div>
                        <label for="companyPhone">رقم الموبايل</label>
                        <input type="text" id="companyPhone" name="company_phone" value="<?= sanitize($companyPhone); ?>">
                        <label style="display:inline-flex; gap:6px; align-items:center; margin-top:6px;">
                            <input type="checkbox" name="print_show_company_phone" value="1" <?= $showPhone ? 'checked' : ''; ?>> إظهار الهاتف في الإيصال
                        </label>
                    </div>
                    <div style="grid-column: 1 / -1;">
                        <label for="companyAddress">العنوان</label>
                        <input type="text" id="companyAddress" name="company_address" value="<?= sanitize($companyAddress); ?>">
                        <label style="display:inline-flex; gap:6px; align-items:center; margin-top:6px;">
                            <input type="checkbox" name="print_show_company_address" value="1" <?= $showAddress ? 'checked' : ''; ?>> إظهار العنوان في الإيصال
                        </label>
                    </div>
                    <div style="grid-column: 1 / -1;">
                        <label style="display:inline-flex; gap:6px; align-items:center;">
                            <input type="checkbox" name="print_show_thanks" value="1" <?= $showThanks ? 'checked' : ''; ?>> إظهار عبارة الشكر أسفل الإيصال
                        </label>
                    </div>
                </div>
            </div>

            <div class="card" style="grid-column: 1 / -1;">
                <h3 style="margin-top:0;">خيارات الطباعة العامة</h3>
                <div class="grid-two">
                    <div>
                        <label for="printLogoUrl">رابط شعار للطباعة (اختياري)</label>
                        <input type="text" id="printLogoUrl" name="print_logo_url" placeholder="https://example.com/logo.png" value="<?= sanitize($printLogoUrl); ?>">
                        <?php if ($printLogoUrl): ?>
                            <div style="margin-top:6px;"><img src="<?= sanitize($printLogoUrl); ?>" alt="Logo" style="max-width:180px; height:auto; border:1px solid #eee; padding:4px; background:#fff;"></div>
                        <?php endif; ?>
                    </div>
                    <div>
                        <label for="printDefaultMode">الوضع الافتراضي للفواتير</label>
                        <select id="printDefaultMode" name="print_default_mode">
                            <option value="a4" <?= $printDefaultMode === 'a4' ? 'selected' : ''; ?>>A4</option>
                            <option value="thermal" <?= $printDefaultMode === 'thermal' ? 'selected' : ''; ?>>حراري</option>
                        </select>
                    </div>
                    <div>
                        <label for="printCopies">عدد النسخ عند الطباعة</label>
                        <input type="number" id="printCopies" name="print_copies" value="<?= (int)$printCopies; ?>" min="1" max="5" step="1">
                    </div>
                    <div>
                        <label for="printPageMargin">هوامش الصفحة (مم)</label>
                        <input type="number" id="printPageMargin" name="print_page_margin_mm" value="<?= (int)$printPageMargin; ?>" min="0" max="25" step="1">
                    </div>
                    <div>
                        <label for="printThermalWidth">عرض الورق الحراري (مم)</label>
                        <input type="number" id="printThermalWidth" name="print_thermal_width_mm" value="<?= (int)$printThermalWidth; ?>" min="48" max="90" step="1">
                    </div>
                    <div style="display:flex; align-items:flex-end; gap:8px;">
                        <label style="display:inline-flex; gap:6px; align-items:center;">
                            <input type="checkbox" name="print_autoprint" value="1" <?= $printAuto ? 'checked' : ''; ?>> الطباعة تلقائياً عند فتح الصفحة
                        </label>
                    </div>
                </div>
            </div>

            

            <div class="form-actions" style="grid-column: 1 / -1; justify-content:flex-end;">
                <button type="submit" class="primary-btn">حفظ الإعدادات</button>
            </div>
        </form>
    </div>
</section>

<?php
// Defaults for product barcode labels
$labelShowCompany = (bool) get_app_setting('label_show_company_name', false);
$labelShowName = (bool) get_app_setting('label_show_product_name', true);
$labelShowSku = (bool) get_app_setting('label_show_sku', true);
$labelShowPrice = (bool) get_app_setting('label_show_price', false);
$labelPricePrefix = (string) get_app_setting('label_price_prefix', 'السعر:');
$labelCurrency = (string) get_app_setting('label_currency', 'ج.م');
$labelW = (int) get_app_setting('label_default_w_mm', 40);
$labelH = (int) get_app_setting('label_default_h_mm', 30);
$labelBh = (int) get_app_setting('label_default_barcode_h_mm', 20);
$labelCopies = (int) get_app_setting('label_default_copies', 1);
?>

<section class="panel">
    <header class="panel-header">ملصقات باركود المنتجات</header>
    <div class="panel-body">
        <form method="post" class="grid-two">
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" name="action" value="save_printing">

            <div class="card" style="grid-column: 1 / -1;">
                <h3 style="margin-top:0;">المحتوى الظاهر على الملصق</h3>
                <label style="display:inline-flex; gap:6px; align-items:center; margin:4px 0;">
                    <input type="checkbox" name="label_show_company_name" value="1" <?= $labelShowCompany ? 'checked' : '' ?>> اسم الشركة أعلى الملصق
                </label>
                <label style="display:inline-flex; gap:6px; align-items:center; margin:4px 0;">
                    <input type="checkbox" name="label_show_product_name" value="1" <?= $labelShowName ? 'checked' : '' ?>> اسم المنتج
                </label>
                <label style="display:inline-flex; gap:6px; align-items:center; margin:4px 0;">
                    <input type="checkbox" name="label_show_sku" value="1" <?= $labelShowSku ? 'checked' : '' ?>> SKU/الكود
                </label>
                <label style="display:inline-flex; gap:6px; align-items:center; margin:4px 0;">
                    <input type="checkbox" name="label_show_price" value="1" <?= $labelShowPrice ? 'checked' : '' ?>> السعر
                </label>
                <div class="grid-two">
                    <div>
                        <label for="labelPricePrefix">بادئة السعر</label>
                        <input type="text" id="labelPricePrefix" name="label_price_prefix" value="<?= sanitize($labelPricePrefix); ?>" placeholder="مثال: السعر:">
                    </div>
                    <div>
                        <label for="labelCurrency">العملة</label>
                        <input type="text" id="labelCurrency" name="label_currency" value="<?= sanitize($labelCurrency); ?>" placeholder="مثال: ج.م">
                    </div>
                </div>
            </div>

            <div class="card" style="grid-column: 1 / -1;">
                <h3 style="margin-top:0;">المقاسات الافتراضية للملصق</h3>
                <div class="grid-two">
                    <div>
                        <label for="labelW">العرض (مم)</label>
                        <input type="number" id="labelW" name="label_default_w_mm" value="<?= (int)$labelW; ?>" min="20" max="100" step="1">
                    </div>
                    <div>
                        <label for="labelH">الارتفاع (مم)</label>
                        <input type="number" id="labelH" name="label_default_h_mm" value="<?= (int)$labelH; ?>" min="15" max="100" step="1">
                    </div>
                    <div>
                        <label for="labelBh">ارتفاع الباركود (مم)</label>
                        <input type="number" id="labelBh" name="label_default_barcode_h_mm" value="<?= (int)$labelBh; ?>" min="10" max="80" step="1">
                    </div>
                    <div>
                        <label for="labelCopies">عدد النسخ الافتراضي</label>
                        <input type="number" id="labelCopies" name="label_default_copies" value="<?= (int)$labelCopies; ?>" min="1" max="60" step="1">
                    </div>
                </div>
            </div>

            <div class="form-actions" style="grid-column: 1 / -1; justify-content:flex-end;">
                <button type="submit" class="primary-btn">حفظ الإعدادات</button>
            </div>
        </form>
    </div>
</section>
