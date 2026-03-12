<?php

require_once __DIR__ . '/auth.php';

$pageTitle = $pageTitle ?? $GLOBALS['config']['app_name'];
$headerTitle = $headerTitle ?? $GLOBALS['config']['app_name'];
$headerSubtitle = $headerSubtitle ?? null;
$activePage = $activePage ?? '';
$bodyClasses = isset($bodyClasses) ? trim((string) $bodyClasses) : '';
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');
$appCssVersion = (string) (@filemtime(__DIR__ . '/../assets/css/app.css') ?: time());
$appJsVersion = (string) (@filemtime(__DIR__ . '/../assets/js/app.js') ?: time());
$uiJsVersion = (string) (@filemtime(__DIR__ . '/../assets/js/ui.js') ?: time());
$reportsJsVersion = (string) (@filemtime(__DIR__ . '/../assets/js/reports.js') ?: time());
$hasSidebar = $user !== null;
$hasSidebar && refresh_client_last_login_if_needed();
$salesGroupActive = in_array($activePage, ['sales', 'sales_create', 'clients'], true);
$purchaseGroupActive = in_array($activePage, ['purchases', 'purchase_create'], true);
$inventoryGroupActive = in_array($activePage, ['inventory', 'clients', 'suppliers'], true);
$expensesGroupActive = in_array($activePage, ['expenses', 'expenses_create'], true);
$hrGroupActive = in_array($activePage, ['employees'], true);
$reportsPagesCodes = [
    'reports',
    'reports_products',
    'reports_sales',
    'reports_profit',
    'reports_purchases',
    'reports_expenses',
    'reports_clients',
    'reports_suppliers',
    'reports_invoice_profit'
];
$reportsGroupActive = in_array($activePage, $reportsPagesCodes, true);
$isReportsPageLayout = strpos(' ' . $bodyClasses . ' ', ' reports-page ') !== false;
$sidebarClasses = 'app-shell' . ($hasSidebar ? ' has-sidebar' : '');

// --- Subscription expiry enforcement (modal overlay) ---
$subscriptionExpired = false;
$subscriptionCompany = null;
if ($hasSidebar) {
    try {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_name($GLOBALS['config']['session_name'] ?? session_name());
            @session_start();
        }
        $clientCode = isset($_SESSION['selected_db']) && is_string($_SESSION['selected_db']) && $_SESSION['selected_db'] !== ''
            ? $_SESSION['selected_db']
            : (string) ($GLOBALS['config']['db_name'] ?? '');

        // Read master DB name from add/db_config.php without executing it
        $masterDbName = null;
        $dbCfgPath = __DIR__ . '/../add/db_config.php';
        if (is_file($dbCfgPath) && is_readable($dbCfgPath)) {
            $cfgSrc = file_get_contents($dbCfgPath);
            if (is_string($cfgSrc) && preg_match('/\$dbname\s*=\s*[\'\"]([^\'\"]+)[\'\"]/u', $cfgSrc, $m)) {
                $masterDbName = $m[1];
            }
        }
        if (!$masterDbName) { $masterDbName = 'usersels'; }

        if ($clientCode !== '') {
            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $GLOBALS['config']['db_host'], $masterDbName);
            $pdo = new PDO(
                $dsn,
                $GLOBALS['config']['db_user'],
                $GLOBALS['config']['db_pass'],
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );
            $stmt = $pdo->prepare('SELECT customer_name_ar, company_name, subscription_end_date FROM customers WHERE client_code = :code LIMIT 1');
            $stmt->execute([':code' => $clientCode]);
            if ($row = $stmt->fetch()) {
                $subscriptionCompany = trim((string) ($row['company_name'] ?? ''));
                if ($subscriptionCompany === '') { $subscriptionCompany = trim((string) ($row['customer_name_ar'] ?? '')); }
                $end = (string) ($row['subscription_end_date'] ?? '');
                if ($end !== '') {
                    try {
                        $endDt = new DateTime($end);
                        $today = new DateTime('today');
                        // Consider expired only if today is strictly after end date
                        $subscriptionExpired = ($today > $endDt);
                    } catch (Throwable $e) {
                        // If date parsing fails, do not block
                        $subscriptionExpired = false;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // Fail open to avoid locking users due to transient errors
        $subscriptionExpired = false;
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= sanitize($pageTitle); ?></title>
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/app.css?v=<?= sanitize($appCssVersion); ?>">
    <script defer src="<?= $baseUrl ?>/assets/js/app.js?v=<?= sanitize($appJsVersion); ?>"></script>
    <script defer src="<?= $baseUrl ?>/assets/js/ui.js?v=<?= sanitize($uiJsVersion); ?>"></script>
    <?php if ($isReportsPageLayout): ?>
        <script defer src="<?= $baseUrl ?>/assets/js/reports.js?v=<?= sanitize($reportsJsVersion); ?>"></script>
    <?php endif; ?>
    <script>window.APP_BASE_URL = <?= json_encode($baseUrl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php
        // Site icons (favicon / apple-touch)
        $iconDir = dirname(__DIR__) . '/assets/icons';
        $iconUrl = $baseUrl . '/assets/icons';
        if (is_dir($iconDir)) {
            $fav = null;
            $favType = null;
            if (is_file($iconDir . '/favicon.svg')) {
                $fav = 'favicon.svg';
                $favType = 'image/svg+xml';
            } elseif (is_file($iconDir . '/favicon.png')) {
                $fav = 'favicon.png';
                $favType = 'image/png';
            } elseif (is_file($iconDir . '/app-icon.png')) {
                $fav = 'app-icon.png';
                $favType = 'image/png';
            }
            if ($fav) {
                $ver = @filemtime($iconDir . '/' . $fav) ?: time();
                echo '<link rel="icon" type="' . $favType . '" href="' . $iconUrl . '/' . $fav . '?v=' . $ver . '">';
                echo '<link rel="shortcut icon" type="' . $favType . '" href="' . $iconUrl . '/' . $fav . '?v=' . $ver . '">';
            }
            if (is_file($iconDir . '/apple-touch-icon.png')) {
                $ver2 = @filemtime($iconDir . '/apple-touch-icon.png') ?: time();
                echo '<link rel="apple-touch-icon" href="' . $iconUrl . '/apple-touch-icon.png?v=' . $ver2 . '">';
            }
        }
    ?>
    <style>
        /* --- Task Status Colors --- */
        .badge.status-pending {
            background-color: #e2e8f0; /* gray-200 */
            color: #475569; /* gray-600 */
        }
        .badge.status-in_progress {
            background-color: #dbeafe; /* blue-100 */
            color: #1d4ed8; /* blue-700 */
        }
        .badge.status-completed {
            background-color: #dcfce7; /* green-100 */
            color: #15803d; /* green-700 */
        }
        .badge.status-on_hold {
            background-color: #ffedd5; /* orange-100 */
            color: #c2410c; /* orange-700 */
        }

        /* --- Task Priority Colors --- */
        .badge.priority-low {
            background-color: #f0f9ff; /* sky-50 */
            color: #0c4a6e; /* sky-800 */
        }
        .badge.priority-medium {
            background-color: #fefce8; /* yellow-50 */
            color: #854d0e; /* yellow-800 */
        }
        .badge.priority-high {
            background-color: #fff1f2; /* rose-50 */
            color: #be123c; /* rose-700 */
        }
        .badge.priority-urgent {
            background-color: #fbe2e3; /* A custom red */
            color: #dc2626; /* red-600 */
        }

        /* --- Sidebar: dark minimal style like sample --- */
        .sidebar {
            background: #2f363f;
            color: #ced4dc;
            padding: 0;
        }
        .sidebar-nav {
            display: grid;
            gap: 0;
        }
        .sidebar-nav .sidebar-link,
        .sidebar-nav .sidebar-subnav a,
        .sidebar-group summary.sidebar-link {
            position: relative;
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 16px;
            border: none;
            border-bottom: 1px solid #3b434c;
            border-radius: 0;
            color: #d9dfe6;
            background: transparent;
            font-weight: 600;
            transition: color 0.12s ease, background 0.12s ease;
            cursor: pointer;
        }
        .sidebar-nav .sidebar-link::before,
        .sidebar-nav .sidebar-subnav a::before,
        .sidebar-group summary.sidebar-link::before {
            content: '';
            position: absolute;
            inset: 0;
            border-left: 4px solid transparent;
            background: transparent;
        }
        .sidebar-nav .sidebar-link:hover,
        .sidebar-nav .sidebar-subnav a:hover {
            background: #363e47;
            color: #f0f3f7;
        }
        .sidebar-nav .sidebar-link.active,
        .sidebar-nav .sidebar-subnav a.active {
            background: #20262d;
            color: #ffffff;
        }
        .sidebar-nav .sidebar-link.active::before,
        .sidebar-nav .sidebar-subnav a.active::before {
            border-left-color: #c92a2a;
        }
        .sidebar-subnav {
            padding: 0;
            margin: 0;
            display: grid;
        }
        .sidebar-subnav a {
            padding-inline-start: 32px;
            background: #262c33;
            border-bottom: 1px solid #323a43;
            color: #d3d8df;
        }
        .sidebar-subnav a:hover {
            background: #303842;
            color: #f0f3f7;
        }
        .sidebar-subnav a.active {
            background: #1f252c;
            color: #ffffff;
        }
        .sidebar-group[open] .sidebar-subnav a {
            background: #1f252c;
            border-color: #2c343d;
        }
        .sidebar-group[open] .sidebar-subnav a:hover {
            background: #242c34;
        }
        .sidebar-group summary.sidebar-link {
            list-style: none;
        }
        .sidebar-emoji {
            width: 18px;
            text-align: center;
            opacity: 0.9;
        }
        .sidebar-label {
            flex: 1;
        }
    </style>
</head>
<body<?= $bodyClasses !== '' ? ' class="' . sanitize($bodyClasses) . '"' : ''; ?>>
<div class="<?= $sidebarClasses; ?>">
    <?php if ($user): ?>
    <aside id="sidebar" class="sidebar">
            <div class="sidebar-brand">
                <span class="brand-mark">
                    <img src="<?= $baseUrl ?>/assets/images/brand-mark.svg" alt="<?= sanitize($GLOBALS['config']['app_name']); ?> logo">
                </span>
                <div>
                    <div class="sidebar-brand-name"><?= sanitize($GLOBALS['config']['app_name']); ?></div>
                    <div class="sidebar-brand-sub">منصة الحسابات</div>
                </div>
            </div>
            <div class="sidebar-user">
                <span class="sidebar-user-greeting">مرحباً،</span>
                <strong class="sidebar-user-name"><?= sanitize($user['full_name'] ?: $user['username']); ?></strong>
            </div>
            <?php
                $canSalesCreate = user_can('sales.create');
                $canSalesView = user_can(['sales.view', 'sales.manage']);
                $canPurchaseCreate = user_can('purchases.create');
                $canPurchaseView = user_can(['purchases.view', 'purchases.manage']);
                $canInventory = user_can('inventory.manage');
                $canClients = user_can('clients.manage');
                $canSuppliers = user_can('suppliers.manage');
                $canExpensesCreate = user_can('expenses.create');
                $canExpensesView = user_can(['expenses.view', 'expenses.manage']);
                $canCash = user_can('cash.view');
                $canReports = user_can('reports.view');
                $canEmployees = user_can('employees.manage');
                $canViewLogs = user_can('system.view_logs');
            ?>
            <nav class="sidebar-nav">
                <a href="<?= $baseUrl ?>/dashboard.php" class="sidebar-link <?= $activePage === 'dashboard' ? 'active' : ''; ?>"><span class="sidebar-emoji">🏠</span><span class="sidebar-label">اللوحة الرئيسية</span></a>

                <?php if ($canSalesCreate || $canSalesView): ?>
                    <details class="sidebar-group"<?= $salesGroupActive ? ' open' : ''; ?>>
                        <summary class="sidebar-link <?= $salesGroupActive ? 'active' : ''; ?>"><span class="sidebar-emoji">🛒</span><span class="sidebar-label">المبيعات</span></summary>
                        <div class="sidebar-subnav">
                            <?php if ($canSalesCreate): ?>
                                <a href="<?= $baseUrl ?>/sale_create.php" class="<?= $activePage === 'sales_create' ? 'active' : ''; ?>"><span class="sidebar-emoji">🧾</span><span class="sidebar-label">فاتورة بيع جديدة</span></a>
                            <?php endif; ?>
                            <?php if ($canSalesView): ?>
                                <a href="<?= $baseUrl ?>/sales.php" class="<?= $activePage === 'sales' ? 'active' : ''; ?>"><span class="sidebar-emoji">📑</span><span class="sidebar-label">عرض المبيعات</span></a>
                            <?php endif; ?>
                        </div>
                    </details>
                <?php endif; ?>

                <?php if ($canPurchaseCreate || $canPurchaseView): ?>
                    <details class="sidebar-group"<?= $purchaseGroupActive ? ' open' : ''; ?>>
                        <summary class="sidebar-link <?= $purchaseGroupActive ? 'active' : ''; ?>"><span class="sidebar-emoji">📦</span><span class="sidebar-label">المشتريات</span></summary>
                        <div class="sidebar-subnav">
                            <?php if ($canPurchaseCreate): ?>
                                <a href="<?= $baseUrl ?>/purchase_create.php" class="<?= $activePage === 'purchase_create' ? 'active' : ''; ?>"><span class="sidebar-emoji">🧾</span><span class="sidebar-label">فاتورة شراء جديدة</span></a>
                            <?php endif; ?>
                            <?php if ($canPurchaseView): ?>
                                <a href="<?= $baseUrl ?>/purchases.php" class="<?= $activePage === 'purchases' ? 'active' : ''; ?>"><span class="sidebar-emoji">📃</span><span class="sidebar-label">عرض المشتريات</span></a>
                            <?php endif; ?>
                        </div>
                    </details>
                <?php endif; ?>

                <?php if ($canExpensesCreate || $canExpensesView): ?>
                    <details class="sidebar-group"<?= $expensesGroupActive ? ' open' : ''; ?>>
                        <summary class="sidebar-link <?= $expensesGroupActive ? 'active' : ''; ?>"><span class="sidebar-emoji">💸</span><span class="sidebar-label">المصروف</span></summary>
                        <div class="sidebar-subnav">
                            <?php if ($canExpensesCreate): ?>
                                <a href="<?= $baseUrl ?>/expense_create.php" class="<?= $activePage === 'expenses_create' ? 'active' : ''; ?>"><span class="sidebar-emoji">➕</span><span class="sidebar-label">إضافة مصروف</span></a>
                            <?php endif; ?>
                            <?php if ($canExpensesView): ?>
                                <a href="<?= $baseUrl ?>/expenses.php" class="<?= $activePage === 'expenses' ? 'active' : ''; ?>"><span class="sidebar-emoji">🧮</span><span class="sidebar-label">عرض المصاريف</span></a>
                            <?php endif; ?>
                        </div>
                    </details>
                <?php endif; ?>

                <?php if ($canInventory): ?>
                    <a href="<?= $baseUrl ?>/inventory.php" class="sidebar-link <?= $activePage === 'inventory' ? 'active' : ''; ?>"><span class="sidebar-emoji">🏷️</span><span class="sidebar-label">المخزون والمنتجات</span></a>
                <?php endif; ?>

                <?php if ($canClients): ?>
                    <a href="<?= $baseUrl ?>/clients.php" class="sidebar-link <?= $activePage === 'clients' ? 'active' : ''; ?>"><span class="sidebar-emoji">👥</span><span class="sidebar-label">العملاء</span></a>
                <?php endif; ?>

                <?php if ($canSuppliers): ?>
                    <a href="<?= $baseUrl ?>/suppliers.php" class="sidebar-link <?= $activePage === 'suppliers' ? 'active' : ''; ?>"><span class="sidebar-emoji">🤝</span><span class="sidebar-label">الموردون</span></a>
                <?php endif; ?>

                <?php if ($canEmployees): ?>
                    <a href="<?= $baseUrl ?>/employees.php" class="sidebar-link <?= $hrGroupActive ? 'active' : ''; ?>"><span class="sidebar-emoji">👔</span><span class="sidebar-label">الموظفون والرواتب</span></a>
                <?php endif; ?>

                <?php if ($canCash): ?>
                    <a href="<?= $baseUrl ?>/cash.php" class="sidebar-link <?= $activePage === 'cash' ? 'active' : ''; ?>"><span class="sidebar-emoji">💰</span><span class="sidebar-label">الصندوق النقدي</span></a>
                <?php endif; ?>

                <?php if ($canReports): ?>
                    <details class="sidebar-group"<?= $reportsGroupActive ? ' open' : ''; ?>>
                        <summary class="sidebar-link <?= $reportsGroupActive ? 'active' : ''; ?>"><span class="sidebar-emoji">📈</span><span class="sidebar-label">التقارير</span></summary>
                        <div class="sidebar-subnav">
                            <a href="<?= $baseUrl ?>/reports.php" class="<?= $activePage === 'reports' ? 'active' : ''; ?>"><span class="sidebar-emoji">📦</span><span class="sidebar-label">حركة المخازن</span></a>
                            <a href="<?= $baseUrl ?>/reports_products.php" class="<?= $activePage === 'reports_products' ? 'active' : ''; ?>"><span class="sidebar-emoji">🧱</span><span class="sidebar-label">تقارير المنتجات</span></a>
                            <a href="<?= $baseUrl ?>/reports_sales.php" class="<?= $activePage === 'reports_sales' ? 'active' : ''; ?>"><span class="sidebar-emoji">🛍️</span><span class="sidebar-label">تقارير المبيعات</span></a>
                            <a href="<?= $baseUrl ?>/reports_profit.php" class="<?= $activePage === 'reports_profit' ? 'active' : ''; ?>"><span class="sidebar-emoji">💹</span><span class="sidebar-label">الأرباح والتدفقات</span></a>
                            <a href="<?= $baseUrl ?>/reports_purchases.php" class="<?= $activePage === 'reports_purchases' ? 'active' : ''; ?>"><span class="sidebar-emoji">📥</span><span class="sidebar-label">تقارير المشتريات</span></a>
                            <a href="<?= $baseUrl ?>/reports_expenses.php" class="<?= $activePage === 'reports_expenses' ? 'active' : ''; ?>"><span class="sidebar-emoji">💵</span><span class="sidebar-label">تقارير المصروفات</span></a>
                            <a href="<?= $baseUrl ?>/reports_clients.php" class="<?= $activePage === 'reports_clients' ? 'active' : ''; ?>"><span class="sidebar-emoji">👤</span><span class="sidebar-label">تقارير العملاء</span></a>
                            <a href="<?= $baseUrl ?>/reports_suppliers.php" class="<?= $activePage === 'reports_suppliers' ? 'active' : ''; ?>"><span class="sidebar-emoji">🤝</span><span class="sidebar-label">تقارير الموردين</span></a>
                            <a href="<?= $baseUrl ?>/reports_invoice_profit.php" class="<?= $activePage === 'reports_invoice_profit' ? 'active' : ''; ?>"><span class="sidebar-emoji">🧾</span><span class="sidebar-label">ربحية الفواتير</span></a>
                        </div>
                    </details>
                <?php endif; ?>

                <?php if ($canViewLogs): ?>
                    <a href="<?= $baseUrl ?>/logs.php" class="sidebar-link <?= $activePage === 'logs' ? 'active' : ''; ?>"><span class="sidebar-emoji">📝</span><span class="sidebar-label">سجل النشاط</span></a>
                <?php endif; ?>

                <?php if (has_role('admin')): ?>
                    <a href="<?= $baseUrl ?>/settings.php" class="sidebar-link <?= $activePage === 'settings' ? 'active' : ''; ?>"><span class="sidebar-emoji">⚙️</span><span class="sidebar-label">الإعدادات</span></a>
                <?php endif; ?>
            </nav>
        </aside>
    <?php endif; ?>
    <div class="app-main">
        <header class="dashboard-header">
            <div class="page-header-titles">
                <div class="page-header-brand">
                    <span class="brand-mark">
                        <img src="<?= $baseUrl ?>/assets/images/brand-mark.svg" alt="<?= sanitize($GLOBALS['config']['app_name']); ?> logo">
                    </span>
                    <div class="page-header-text">
                        <h1><?= sanitize($headerTitle); ?></h1>
                        <?php if ($headerSubtitle): ?>
                            <p class="welcome-note"><?= sanitize($headerSubtitle); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php if ($user): ?>
                <div class="dashboard-header-actions">
                    <button id="sidebarToggleBtn" class="secondary-btn sidebar-toggle-btn" type="button" aria-label="فتح القائمة" aria-expanded="false" aria-controls="sidebar">☰</button>
                    <form action="<?= $baseUrl ?>/logout.php" method="post" class="logout-form">
                        <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                        <button class="logout-btn secondary-btn" type="submit">تسجيل الخروج</button>
                    </form>
                </div>
            <?php endif; ?>
        </header>
        <main class="dashboard-content">
        <div id="sidebar-overlay" style="position:fixed; inset:0; background:rgba(0,0,0,0.5); z-index:998; display:none;"></div>
        <?php if ($subscriptionExpired): ?>
            <div id="subscription-expired-overlay" style="position:fixed; inset:0; background:rgba(0,0,0,0.7); z-index: 9999; display:flex; align-items:center; justify-content:center;">
                <div class="auth-card" style="max-width:560px; width:92%; text-align:center; box-shadow: var(--shadow-lg);">
                    <h2 style="margin-bottom:8px; color:#b91c1c;">انتهى الاشتراك</h2>
                    <p class="auth-subtitle" style="margin-bottom:16px;">
                        <?php if ($subscriptionCompany): ?>
                            انتهت مدة اشتراك شركة "<?= sanitize($subscriptionCompany); ?>".
                        <?php else: ?>
                            انتهت مدة الاشتراك.
                        <?php endif; ?>
                        يرجى تجديد الاشتراك للمتابعة.
                    </p>
                    <a href="<?= $baseUrl ?>/add/pricing.php" class="primary-btn" style="width:100%;">تجديد الاشتراك</a>
                    <a href="https://chat.whatsapp.com/KD9CKsS9N9qHgy5xNyHPpC" target="_blank" rel="noopener" class="secondary-btn" style="width:100%; margin-top:8px; display:block;">الانضمام إلى جروب واتساب</a>
                </div>
            </div>
        <?php endif; ?>
        <?php foreach (get_flash('error') as $message): ?>
            <div class="flash flash-error"><?= sanitize($message); ?></div>
        <?php endforeach; ?>
        <?php foreach (get_flash('success') as $message): ?>
            <div class="flash flash-success"><?= sanitize($message); ?></div>
        <?php endforeach; ?>
        <?php foreach (get_flash('info') as $message): ?>
            <div class="flash flash-info"><?= sanitize($message); ?></div>
        <?php endforeach; ?>
        <?php if ($user && user_can('sales.create')): ?>
        <script>
            // Global barcode capture: when a scanner types and sends Enter,
            // redirect to sale_create with the scanned value as ?scan=
            (function(){
                // Disable global redirect on the actual sale page; it's handled locally there
                try {
                    var path = (window.location && window.location.pathname) ? window.location.pathname : '';
                    if (path.indexOf('/sale_create.php') !== -1) {
                        return;
                    }
                } catch (e) {}
                var buffer = '';
                var timer = null;
                document.addEventListener('keydown', function(e){
                    try {
                        var t = e.target;
                        if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable)) {
                            return; // don't interfere with focused inputs
                        }
                        if (e.ctrlKey || e.altKey || e.metaKey) return;
                        if (e.key === 'Enter') {
                            if (buffer.length >= 3) {
                                window.location.href = '<?= $baseUrl ?>/sale_create.php?scan=' + encodeURIComponent(buffer);
                            }
                            buffer = '';
                            return;
                        }
                        if (e.key === 'Escape') { buffer = ''; return; }
                        if (typeof e.key === 'string' && e.key.length === 1) {
                            if (/^[a-zA-Z0-9\-_.:/]$/.test(e.key)) {
                                buffer += e.key;
                                clearTimeout(timer);
                                timer = setTimeout(function(){ buffer = ''; }, 500);
                            }
                        }
                    } catch (err) {
                        // fail silently
                    }
                }, true);
            })();
        </script>
        <?php endif; ?>
