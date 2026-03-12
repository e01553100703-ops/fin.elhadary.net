<?php
// Backup and restore fragment
?>
<section class="panel">
    <header class="panel-header">إنشاء نسخة احتياطية وتنزيلها</header>
    <div class="panel-body">
        <p class="helper-text">سيتم إنشاء ملف SQL لكل الجداول والبيانات الحالية. احتفظ به في مكان آمن.</p>
        <form method="post" onsubmit="return confirm('تنزيل نسخة احتياطية الآن؟');">
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" name="action" value="download_backup">
            <div class="form-actions">
                <button type="submit" class="primary-btn">تحميل النسخة الاحتياطية</button>
            </div>
        </form>
    </div>
</section>

<section class="panel">
    <header class="panel-header">استعادة من نسخة احتياطية</header>
    <div class="panel-body">
        <p class="helper-text">تحميل ملف النسخة الاحتياطية بصيغة SQL لاستعادة البيانات. سيجري استبدال الجداول الحالية، لذا تأكد من وجود نسخة احتياطية حديثة قبل الاستعادة.</p>
        <form method="post" enctype="multipart/form-data" onsubmit="return confirm('سيتم استبدال البيانات الحالية. المتابعة؟');">
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" name="action" value="restore_backup">
            <div style="margin-bottom:12px;">
                <label for="backup_file">ملف النسخة الاحتياطية (SQL، حد 5 ميجابايت)</label>
                <input type="file" id="backup_file" name="backup_file" accept=".sql" required>
            </div>
            <div class="form-actions">
                <button type="submit" class="primary-btn danger-btn">استعادة النسخة الاحتياطية</button>
            </div>
        </form>
    </div>
</section>
