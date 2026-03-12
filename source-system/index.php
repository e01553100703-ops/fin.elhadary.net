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
$code = '';
if (is_post()) {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $code = trim($_POST['code'] ?? '');
    $token = $_POST['csrf_token'] ?? '';

    if (!validate_csrf($token)) {
        $error = 'طلب غير صالح، حاول مرة أخرى.';
    } elseif ($username === '' || $password === '') {
        $error = 'يرجى إدخال اسم المستخدم وكلمة المرور.';
    } elseif ($code === '') {
        $error = 'يرجى إدخال الكود.';
    } else {
        // الكود يجب أن يكون من 3 أرقام فقط ومسجلا فعليا ضمن العملاء.
        if (!preg_match('/^\d{3}$/', $code)) {
            $error = 'الكود غير صالح.';
        } else {
            try {
                $master = master_db();
                $stmt = $master->prepare('SELECT client_code FROM customers WHERE client_code = :code LIMIT 1');
                $stmt->execute([':code' => $code]);
                $clientCodeExists = (bool) $stmt->fetchColumn();
                if (!$clientCodeExists) {
                    $error = 'الكود غير صحيح.';
                }
            } catch (Throwable $e) {
                $error = 'تعذر التحقق من الكود حاليا. حاول مرة أخرى.';
            }

            if (!$error) {
                try {
                    $cfg = get_master_db_config();
                    $dsn  = sprintf(
                        'mysql:host=%s;%sdbname=%s;charset=utf8mb4',
                        $cfg['host'],
                        !empty($cfg['port']) ? 'port=' . (int) $cfg['port'] . ';' : '',
                        $code
                    );
                    $testPdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false
                    ]);
                    $testPdo = null; // إغلاق اتصال الاختبار
                    // تخزين القاعدة المختارة في الجلسة لاستخدامها في جميع الصفحات
                    start_session();
                    $_SESSION['selected_db'] = $code;
                } catch (Throwable $e) {
                    $error = 'قاعدة البيانات غير موجودة أو غير متاحة.';
                }
            }
        }

        if (!$error) {
            set_system_admin_session(false);
            $loginError = null;
            if (!attempt_login($username, $password, $loginError)) {
                $error = $loginError ?: 'بيانات الدخول غير صحيحة.';
            } else {
                redirect('dashboard.php');
            }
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
    <title><?= sanitize($config['app_name']); ?> - تسجيل الدخول</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Changa:wght@600;700&family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/app.css">
    <?php
        // Favicon for login page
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
                <nav class="auth-nav" aria-label="التنقل">
                    <a href="#features">الميزات</a>
                    <a href="#workflow">طريقة العمل</a>
                    <a href="#security">الأمان</a>
                    <a href="#support">الدعم</a>
                </nav>
                <div class="auth-topbar-actions">
                    <a class="auth-cta-btn" href="#login">تسجيل الدخول</a>
                </div>
            </div>
        </header>

        <main class="auth-main">
            <div class="auth-page-grid">
                <div class="auth-page-content">
                    <section class="auth-hero-section" id="home">
                <div class="auth-container auth-hero-grid">
                    <div class="auth-hero-content auth-reveal">
                        <span class="auth-hero-badge">✨ منصة مالية متكاملة</span>
                        <h1 class="auth-hero-title">كل بياناتك المالية أمامك، لحظة بلحظة.</h1>
                        <p class="auth-hero-text">
                            منصة <?= sanitize($config['app_name']); ?> توحّد المبيعات والمشتريات والمخزون والصناديق في لوحة واحدة واضحة وسهلة.
                        </p>
                        <div class="auth-hero-actions">
                            <a href="#login" class="primary-btn auth-hero-primary">ابدأ الآن</a>
                            <a href="#features" class="secondary-btn auth-hero-secondary">استكشف المزايا</a>
                        </div>
                        <div class="auth-hero-media auth-reveal auth-delay-2">
                            <div class="auth-hero-media-card">
                                <img src="<?= $baseUrl ?>/assets/images/login-hero.svg" alt="لوحة متابعة مالية حديثة">
                            </div>
                            <div class="auth-hero-badges">
                                <span>📊 تقارير فورية</span>
                                <span>🔔 تنبيهات ذكية</span>
                                <span>🧾 فواتير منظمة</span>
                            </div>
                        </div>
                        <div class="auth-metrics">
                            <div class="auth-metric auth-reveal auth-delay-1">
                                <span class="auth-metric-label">📈 إغلاق اليوم</span>
                                <strong class="auth-metric-value">ملخص فوري</strong>
                                <span class="auth-metric-note">قراءة سريعة للتدفق اليومي.</span>
                            </div>
                            <div class="auth-metric auth-reveal auth-delay-2">
                                <span class="auth-metric-label">💳 ديون العملاء</span>
                                <strong class="auth-metric-value">تنبيهات ذكية</strong>
                                <span class="auth-metric-note">تحكم في الاستحقاقات بدقة.</span>
                            </div>
                            <div class="auth-metric auth-reveal auth-delay-3">
                                <span class="auth-metric-label">📦 المخزون</span>
                                <strong class="auth-metric-value">متابعة حية</strong>
                                <span class="auth-metric-note">مستويات واضحة مع إشعارات.</span>
                            </div>
                        </div>
                    </div>

                </div>
            </section>

            <section class="auth-section auth-features-section" id="features">
                <div class="auth-container">
                    <div class="auth-section-head auth-reveal">
                        <p class="auth-section-kicker">الميزات الأساسية</p>
                        <h2>كل ما تحتاجه لإدارة مالية واضحة ومترابطة.</h2>
                        <p>هيكلة مرنة تساعدك على متابعة الأداء اليومي دون تشتت بين الصفحات.</p>
                    </div>
                    <div class="auth-feature-grid">
                        <div class="auth-feature-card auth-reveal auth-delay-1">
                            <div class="auth-feature-icon" aria-hidden="true">🧾</div>
                            <h3>مبيعات منظمة</h3>
                            <p>إنشاء الفواتير وتحصيل المدفوعات مع متابعة الأرباح بدقة.</p>
                        </div>
                        <div class="auth-feature-card auth-reveal auth-delay-2">
                            <div class="auth-feature-icon" aria-hidden="true">🛒</div>
                            <h3>مشتريات واضحة</h3>
                            <p>سجل الموردين والديون وتابع الدفعات دون ازدواجية.</p>
                        </div>
                        <div class="auth-feature-card auth-reveal auth-delay-3">
                            <div class="auth-feature-icon" aria-hidden="true">📦</div>
                            <h3>تنبيهات المخزون</h3>
                            <p>رصد الحدود الدنيا مع إشعارات تظهر فور انخفاض الأصناف.</p>
                        </div>
                        <div class="auth-feature-card auth-reveal auth-delay-1">
                            <div class="auth-feature-icon" aria-hidden="true">💰</div>
                            <h3>إدارة الصناديق</h3>
                            <p>حركة نقدية محدثة مع توثيق كامل للسحب والإيداع.</p>
                        </div>
                        <div class="auth-feature-card auth-reveal auth-delay-2">
                            <div class="auth-feature-icon" aria-hidden="true">🛡️</div>
                            <h3>صلاحيات دقيقة</h3>
                            <p>وزع الأدوار وحدد من يرى ومن يعدل كل جزء في النظام.</p>
                        </div>
                        <div class="auth-feature-card auth-reveal auth-delay-3">
                            <div class="auth-feature-icon" aria-hidden="true">🤝</div>
                            <h3>عملاء وموردون</h3>
                            <p>كشف حساب شامل لكل طرف مع سجل عمليات واضح.</p>
                        </div>
                    </div>
                </div>
            </section>

            <section class="auth-section auth-steps-section" id="workflow">
                <div class="auth-container">
                    <div class="auth-section-head auth-reveal">
                        <p class="auth-section-kicker">طريقة العمل</p>
                        <h2>خطوات بسيطة للوصول إلى بياناتك بسرعة.</h2>
                        <p>ابدأ خلال دقائق ثم اترك النظام يرتب كل عملياتك تلقائيًا.</p>
                    </div>
                    <div class="auth-steps-grid">
                        <div class="auth-step-card auth-reveal auth-delay-1">
                            <span class="auth-step-number">1</span>
                            <h3>أدخل الكود</h3>
                            <p>حدد كود الاشتراك لاختيار قاعدة البيانات الصحيحة.</p>
                        </div>
                        <div class="auth-step-card auth-reveal auth-delay-2">
                            <span class="auth-step-number">2</span>
                            <h3>سجل العمليات</h3>
                            <p>أضف المبيعات والمشتريات والصناديق في واجهة واحدة.</p>
                        </div>
                        <div class="auth-step-card auth-reveal auth-delay-3">
                            <span class="auth-step-number">3</span>
                            <h3>تابع التقارير</h3>
                            <p>استعرض الأداء الفوري والتنبيهات دون انتظار.</p>
                        </div>
                    </div>
                </div>
            </section>

            <section class="auth-section auth-security-section" id="security">
                <div class="auth-container">
                    <div class="auth-callout auth-reveal">
                        <div class="auth-callout-content">
                            <p class="auth-section-kicker">الأمان</p>
                            <h2>بياناتك مؤمنة مع صلاحيات واضحة ومسارات تدقيق.</h2>
                            <p>نظام يحافظ على سرية البيانات ويمنحك تحكمًا تفصيليًا في الوصول لكل شاشة.</p>
                        </div>
                        <div class="auth-callout-list">
                            <div class="auth-callout-item">سجلات تدقيق لكل عملية</div>
                            <div class="auth-callout-item">نسخ احتياطي منظم</div>
                            <div class="auth-callout-item">تحكم في الأدوار والصلاحيات</div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="auth-section auth-support-section" id="support">
                <div class="auth-container auth-support-grid">
                    <div class="auth-support-content auth-reveal">
                        <p class="auth-section-kicker">الدعم</p>
                        <h2>فريقك سيجد كل شيء واضح من أول استخدام.</h2>
                        <p>تصميم عصري ولوحات مرتبة تساعد الموظفين على العمل بسرعة ودون أخطاء.</p>
                        <div class="auth-support-actions">
                            <a href="#login" class="primary-btn auth-support-primary">جرّب الآن</a>
                            <a href="https://chat.whatsapp.com/KD9CKsS9N9qHgy5xNyHPpC" target="_blank" rel="noopener" class="ghost-btn">الدعم عبر واتساب</a>
                        </div>
                    </div>
                    <div class="auth-support-card auth-reveal auth-delay-1">
                        <p class="auth-support-title">لوحات واضحة ومركزة</p>
                        <p class="auth-support-text">كل قسم مصمم ليعرض أهم البيانات مع ترتيب يساعد على اتخاذ القرار.</p>
                        <div class="auth-support-tags">
                            <span>تحديثات دورية</span>
                            <span>واجهات حديثة</span>
                            <span>تقارير جاهزة</span>
                        </div>
                    </div>
                </div>
            </section>
                </div>

                <aside class="auth-login-aside">
                    <div class="auth-login-stack">
                        <section class="auth-card auth-card--client auth-reveal auth-delay-1" id="login">
                            <div class="auth-card-head">
                                <h1>تسجيل دخول العملاء</h1>
                                <p class="auth-subtitle">سجّل الدخول للوصول إلى لوحة متابعة الحسابات وإدارة القوائم المالية.</p>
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
                            <form method="post" novalidate autocomplete="on">
                                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                                <div class="field field--code">
                                    <label for="client-code">الكود</label>
                                    <div class="input-wrap">
                                        <span class="input-icon" aria-hidden="true">#</span>
                                        <input type="text" id="client-code" name="code" value="<?= sanitize($code); ?>" placeholder="أدخل كود الاشتراك" autocomplete="one-time-code" required>
                                    </div>
                                    <p class="field-help">الكود المرسل لك عند الاشتراك أو من إدارة الشركة.</p>
                                </div>
                                <div class="field">
                                    <label for="client-username">اسم المستخدم</label>
                                    <div class="input-wrap">
                                        <span class="input-icon" aria-hidden="true">@</span>
                                        <input type="text" id="client-username" name="username" value="<?= sanitize($username); ?>" placeholder="admin أو اسم مستخدم مخصص" autocomplete="username" required>
                                    </div>
                                    <p class="field-help">الحساب الأساسي يكون غالبًا admin، والمستخدمون المضافون يدخلون بأسمائهم.</p>
                                </div>
                                <div class="field">
                                    <label for="client-password">كلمة المرور</label>
                                    <div class="input-wrap input-wrap--action">
                                        <span class="input-icon" aria-hidden="true">*</span>
                                        <input type="password" id="client-password" name="password" placeholder="••••••" autocomplete="current-password" required>
                                        <button type="button" class="input-action" data-toggle-password="client-password">إظهار</button>
                                    </div>
                                </div>
                                <div class="field auth-remember">
                                    <label for="rememberLogin">
                                        <input type="checkbox" id="rememberLogin" name="remember_login" value="1">
                                        <span>تذكرني على هذا الجهاز (يحفظ الكود واسم المستخدم)</span>
                                    </label>
                                </div>
                                <button type="submit" class="primary-btn auth-primary">دخول إلى النظام</button>
                                <div class="auth-secondary-actions">
                                    <a href="<?= $baseUrl ?>/add/register.php" class="secondary-btn">إنشاء حساب</a>
                                    <a href="https://chat.whatsapp.com/KD9CKsS9N9qHgy5xNyHPpC" target="_blank" rel="noopener" class="ghost-btn">الانضمام إلى جروب واتساب</a>
                                </div>
                            </form>
                        </section>
                    </div>
                </aside>
            </div>
        </main>

        <footer class="auth-footer">
            <div class="auth-container">
                <p>&copy; <?= date('Y'); ?> <?= sanitize($config['app_name']); ?>. جميع الحقوق محفوظة.</p>
                <div class="auth-footer-links">
                    <span>نظام الإدارة المالية المتكامل.</span>
                </div>
            </div>
        </footer>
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

            const rememberKey = 'elh_fin_login';
            const rememberCheckbox = document.getElementById('rememberLogin');
            const codeInput = document.getElementById('client-code');
            const userInput = document.getElementById('client-username');
            const loginForm = document.querySelector('#login form');

            if (rememberCheckbox && codeInput && userInput) {
                try {
                    const saved = JSON.parse(localStorage.getItem(rememberKey) || '{}');
                    if (saved && typeof saved === 'object') {
                        if (!codeInput.value && saved.code) {
                            codeInput.value = saved.code;
                        }
                        if (!userInput.value && saved.username) {
                            userInput.value = saved.username;
                        }
                        if (saved.code || saved.username) {
                            rememberCheckbox.checked = true;
                        }
                    }
                } catch (err) {
                    localStorage.removeItem(rememberKey);
                }

                if (loginForm) {
                    loginForm.addEventListener('submit', function () {
                        if (rememberCheckbox.checked) {
                            const payload = {
                                code: codeInput.value.trim(),
                                username: userInput.value.trim()
                            };
                            if (payload.code || payload.username) {
                                localStorage.setItem(rememberKey, JSON.stringify(payload));
                            } else {
                                localStorage.removeItem(rememberKey);
                            }
                        } else {
                            localStorage.removeItem(rememberKey);
                        }
                    });
                }
            }
        });
    </script>
</body>
</html>
