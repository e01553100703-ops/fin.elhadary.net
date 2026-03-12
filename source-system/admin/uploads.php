<?php
require_once __DIR__ . '/../includes/auth.php';

if (!is_authenticated()) {
    set_flash('error', 'يرجى تسجيل الدخول أولاً.');
    redirect('admin_login.php');
}

if (!has_role('admin')) {
    set_flash('error', 'ليست لديك صلاحية للوصول إلى إدارة النسخ.');
    redirect('dashboard.php');
}

if (!is_system_admin_session()) {
    set_flash('info', 'استخدم صفحة دخول المدير للوصول لإدارة النسخ.');
    redirect('admin_login.php');
}

redirect('admin/mobile_updates.php?platform=android');
