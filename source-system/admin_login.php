<?php
require_once __DIR__ . '/includes/auth.php';

if (is_authenticated()) {
    if (has_role('admin') && is_system_admin_session()) {
        redirect('admin/index.php');
    }
    redirect('dashboard.php');
}

$error = null;
$username = '';
$password = '';

if (is_post()) {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $token = $_POST['csrf_token'] ?? '';

    if (!validate_csrf($token)) {
        $error = 'طلب غير صالح، حاول مرة أخرى.';
    } elseif ($username === '' || $password === '') {
        $error = 'يرجى إدخال اسم المستخدم وكلمة المرور.';
    } else {
        start_session();
        unset($_SESSION['selected_db']);
        set_system_admin_session(false);

        $loginError = null;
        if (!attempt_login($username, $password, $loginError)) {
            $error = $loginError ?: 'بيانات الدخول غير صحيحة.';
        } elseif (!has_role('admin')) {
            logout();
            $error = 'ليست لديك صلاحيات الدخول إلى لوحة المدير.';
        } else {
            set_system_admin_session(true);
            redirect('admin/index.php');
        }
    }
}

$config = $GLOBALS['config'];
$baseUrl = rtrim($config['base_url'], '/');
$flashErrors = get_flash('error');
$flashSuccess = get_flash('success');
$flashInfo = get_flash('info');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= sanitize($config['app_name']); ?> - دخول المدير</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Changa:wght@600;700&family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/app.css">
    <?php
        $iconDir = __DIR__ . '/assets/icons';
        $iconUrl = $baseUrl . '/assets/icons';
        if (is_file($iconDir . '/favicon.svg')) {
            $ver = @filemtime($iconDir . '/favicon.svg') ?: time();
            echo '<link rel="icon" type="image/svg+xml" href="' . $iconUrl . '/favicon.svg?v=' . $ver . '">';
        } elseif (is_file($iconDir . '/favicon.png')) {
            $ver = @filemtime($iconDir . '/favicon.png') ?: time();
            echo '<link rel="icon" type="image/png" href="' . $iconUrl . '/favicon.png?v=' . $ver . '">';
            echo '<link rel="shortcut icon" type="image/png" href="' . $iconUrl . '/favicon.png?v=' . $ver . '">';
        }
        if (is_file($iconDir . '/apple-touch-icon.png')) {
            $ver2 = @filemtime($iconDir . '/apple-touch-icon.png') ?: time();
            echo '<link rel="apple-touch-icon" href="' . $iconUrl . '/apple-touch-icon.png?v=' . $ver2 . '">';
        }
    ?>
</head>
<body class="auth-body">
    <div class="auth-shell">
        <header class="auth-topbar">
            <div class="auth-container">
                <div class="auth-brand">
                    <div class="auth-mark">
                        <img src="<?= $baseUrl ?>/assets/images/brand-mark.svg" alt="<?= sanitize($config['app_name']); ?> logo">
                    </div>
                    <div class="auth-brand-text">
                        <p class="auth-brand-name"><?= sanitize($config['app_name']); ?></p>
                        <p class="auth-brand-sub">إدارة دقيقة للأرصدة والمبيعات والمشتريات.</p>
                    </div>
                </div>
                <div class="auth-topbar-actions">
                    <a class="auth-cta-btn" href="<?= $baseUrl ?>/index.php#login">تسجيل دخول العملاء</a>
                </div>
            </div>
        </header>

        <main class="auth-main auth-main--compact">
            <section class="auth-hero-section">
                <div class="auth-container auth-hero-grid">
                    <div class="auth-hero-content auth-reveal">
                        <span class="auth-hero-badge">لوحة إدارة الاشتراكات</span>
                        <h1 class="auth-hero-title">دخول المدير لإدارة النظام.</h1>
                        <p class="auth-hero-text">
                            تحكّم في الاشتراكات، مدد التجديد، وتفاصيل العملاء من لوحة واحدة خاصة بالإدارة.
                        </p>
                        <div class="auth-admin-points auth-reveal auth-delay-1">
                            <span>👥 متابعة الاشتراكات</span>
                            <span>💳 إدارة التسعير</span>
                            <span>🛡️ صلاحيات آمنة</span>
                        </div>
                    </div>

                    <section class="auth-card auth-card--admin auth-reveal auth-delay-1" id="admin-login">
                        <div class="auth-card-head">
                            <h1>تسجيل دخول المدير</h1>
                            <p class="auth-subtitle">لوحة التحكم بإدارة اشتراكات النظام والعملاء.</p>
                        </div>
                        <?php foreach ($flashErrors as $message): ?>
                            <div class="flash flash-error"><?= sanitize($message); ?></div>
                        <?php endforeach; ?>
                        <?php foreach ($flashSuccess as $message): ?>
                            <div class="flash flash-success"><?= sanitize($message); ?></div>
                        <?php endforeach; ?>
                        <?php foreach ($flashInfo as $message): ?>
                            <div class="flash flash-info"><?= sanitize($message); ?></div>
                        <?php endforeach; ?>
                        <?php if ($error): ?>
                            <div class="flash flash-error"><?= sanitize($error); ?></div>
                        <?php endif; ?>
                        <form method="post" novalidate>
                            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                            <div class="auth-admin-note">هذا الدخول مخصص لمدير النظام فقط.</div>
                            <div class="field">
                                <label for="admin-username">اسم المستخدم</label>
                                <div class="input-wrap">
                                    <span class="input-icon" aria-hidden="true">@</span>
                                    <input type="text" id="admin-username" name="username" value="<?= sanitize($username); ?>" placeholder="مثال: elhadary" autocomplete="username" required>
                                </div>
                            </div>
                            <div class="field">
                                <label for="admin-password">كلمة المرور</label>
                                <div class="input-wrap input-wrap--action">
                                    <span class="input-icon" aria-hidden="true">*</span>
                                    <input type="password" id="admin-password" name="password" placeholder="••••••" autocomplete="current-password" required>
                                    <button type="button" class="input-action" data-toggle-password="admin-password">إظهار</button>
                                </div>
                            </div>
                            <button type="submit" class="primary-btn auth-primary">دخول لوحة المدير</button>
                            <div class="auth-secondary-actions">
                                <a href="<?= $baseUrl ?>/index.php#login" class="secondary-btn">عودة لدخول العملاء</a>
                            </div>
                        </form>
                    </section>
                </div>
            </section>
        </main>
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const toggles = document.querySelectorAll('[data-toggle-password]');
            toggles.forEach(function (toggleBtn) {
                const targetId = toggleBtn.getAttribute('data-toggle-password');
                if (!targetId) return;
                const passwordInput = document.getElementById(targetId);
                if (!passwordInput) return;
                toggleBtn.addEventListener('click', function () {
                    const isHidden = passwordInput.type === 'password';
                    passwordInput.type = isHidden ? 'text' : 'password';
                    toggleBtn.textContent = isHidden ? 'إخفاء' : 'إظهار';
                });
            });
        });
    </script>
</body>
</html>
