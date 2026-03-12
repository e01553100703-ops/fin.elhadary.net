<?php
// Maintenance fragment: reset data
?>
<section class="panel">
    <header class="panel-header">إعادة تهيئة البيانات (محفوفة بالمخاطر)</header>
    <div class="panel-body">
        <p class="helper-text">استخدم هذا الخيار بحذر. سيؤدي تهيئة البيانات إلى حذف المعاملات والسجلات التشغيلية مثل الفواتير، المهام، المنتجات، والعملاء. لن يتم حذف حسابات المستخدمين.</p>
        <form method="post" onsubmit="return confirm('هل أنت متأكد من إعادة تهيئة البيانات؟ هذا الإجراء نهائي ولن يمكن التراجع عنه.');">
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" name="action" value="reset_data">
            <div style="margin-bottom:12px;">
                <label for="admin_password">للموافقة على عملية الحذف، أدخل كلمة المرور الخاصة بك</label>
                <input type="password" id="admin_password" name="admin_password" placeholder="كلمة مرور المسؤول" required>
            </div>
            <div class="form-actions">
                <button type="submit" class="primary-btn danger-btn">إعادة تهيئة البيانات</button>
            </div>
        </form>
    </div>
</section>