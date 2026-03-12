<?php

require_once __DIR__ . '/includes/auth.php';

if (!is_post() || !validate_csrf($_POST['csrf_token'] ?? '')) {
    redirect('dashboard.php');
}

logout();
set_flash('success', 'تم تسجيل الخروج بنجاح.');
redirect('index.php');
