<?php
// Account settings fragment (Change password)
?>
<section class="panel">
    <header class="panel-header">تغيير كلمة المرور الخاصة بك</header>
    <div class="panel-body">
        <form method="post" class="grid-two">
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" name="action" value="change_password">
            <div>
                <label for="newPassword">كلمة المرور الجديدة</label>
                <input type="password" id="newPassword" name="new_password" minlength="6" required>
            </div>
            <div>
                <label for="confirmPassword">تأكيد كلمة المرور الجديدة</label>
                <input type="password" id="confirmPassword" name="confirm_password" minlength="6" required>
            </div>
            <div class="form-actions">
                <button type="submit" class="primary-btn">تحديث كلمة المرور</button>
            </div>
        </form>
    </div>
</section>
