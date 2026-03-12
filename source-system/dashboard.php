<?php

require_once __DIR__ . '/includes/auth.php';

require_login();

$db = db();
$user = current_user();

// --- Client subscription card data (based on selected client code / DB name) ---
$clientCard = null;
try {
    // Determine client code from session (selected DB) or configured DB name
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_name($GLOBALS['config']['session_name'] ?? session_name());
        @session_start();
    }
    $clientCode = isset($_SESSION['selected_db']) && is_string($_SESSION['selected_db']) && $_SESSION['selected_db'] !== ''
        ? $_SESSION['selected_db']
        : (string) ($GLOBALS['config']['db_name'] ?? '');

    // Extract master/provisioning DB name from add/db_config.php (without executing it)
    $masterDbName = null;
    $dbCfgPath = __DIR__ . '/add/db_config.php';
    if (is_file($dbCfgPath) && is_readable($dbCfgPath)) {
        $cfgSrc = file_get_contents($dbCfgPath);
        if (is_string($cfgSrc) && preg_match('/\$dbname\s*=\s*[\'\"]([^\'\"]+)[\'\"]/u', $cfgSrc, $m)) {
            $masterDbName = $m[1];
        }
    }
    if (!$masterDbName) {
        $masterDbName = 'usersels'; // sensible fallback
    }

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
        $stmt = $pdo->prepare('SELECT customer_name_ar, company_name, phone_number, subscription_start_date, subscription_end_date FROM customers WHERE client_code = :code LIMIT 1');
        $stmt->execute([':code' => $clientCode]);
        if ($row = $stmt->fetch()) {
            $company = trim((string) ($row['company_name'] ?? ''));
            if ($company === '') {
                $company = trim((string) ($row['customer_name_ar'] ?? ''));
            }
            $phone = (string) ($row['phone_number'] ?? '');
            $start = (string) ($row['subscription_start_date'] ?? '');
            $end   = (string) ($row['subscription_end_date'] ?? '');
            $totalDays = null;
            $remaining = null;
            try {
                $startDt = new DateTime($start);
                $endDt   = new DateTime($end);
                $today   = new DateTime('today');
                $totalDays = (int) $startDt->diff($endDt)->days;
                $remInt = $today->diff($endDt);
                $remaining = $remInt->invert ? 0 : (int) $remInt->days;
            } catch (Throwable $e) {
                $totalDays = null;
                $remaining = null;
            }
            $clientCard = [
                'company' => $company,
                'phone' => $phone,
                'code' => $clientCode,
                'start' => $start,
                'end' => $end,
                'total' => $totalDays,
                'remaining' => $remaining
            ];
        }
    }
} catch (Throwable $e) {
    // fail silently; dashboard should remain usable
}

if (has_role('admin')) {
    // Admin Dashboard Data
    $stockValue = (float) $db->query('SELECT COALESCE(SUM(quantity * IFNULL(unit_price, 0)), 0) FROM products')->fetchColumn();
    $purchasesThisMonth = (float) $db->query('SELECT COALESCE(SUM(total_amount), 0) FROM purchase_orders WHERE YEAR(order_date) = YEAR(CURDATE()) AND MONTH(order_date) = MONTH(CURDATE())')->fetchColumn();
    $salesThisMonth = (float) $db->query('SELECT COALESCE(SUM(amount), 0) FROM sales WHERE YEAR(sale_date) = YEAR(CURDATE()) AND MONTH(sale_date) = MONTH(CURDATE())')->fetchColumn();
    $outstandingPayables = (float) $db->query("SELECT COALESCE(SUM(total_amount - amount_paid), 0) FROM purchase_orders WHERE payment_status <> 'paid'")->fetchColumn();
    $cashAccountsStmt = $db->query('
        SELECT ca.id, ca.name, ca.manager_id, u.full_name AS manager_name, ca.opening_balance,
               COALESCE(SUM(ct.amount), 0) AS transactions_total,
               ca.opening_balance + COALESCE(SUM(ct.amount), 0) AS balance
        FROM cash_accounts ca
        LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
        LEFT JOIN users u ON u.id = ca.manager_id
        GROUP BY ca.id, ca.name, ca.manager_id, u.full_name, ca.opening_balance
        ORDER BY balance DESC
    ');
    $cashAccounts = $cashAccountsStmt->fetchAll();
    $totalCash = array_reduce($cashAccounts, fn($carry, $account) => $carry + (float) $account['balance'], 0.0);
    $topCashAccounts = array_slice($cashAccounts, 0, 4);
    $monthlyExpenses = (float) $db->query("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE YEAR(expense_date) = YEAR(CURDATE()) AND MONTH(expense_date) = MONTH(CURDATE())")->fetchColumn();
    // Revenue and cost of goods sold for current month (correlated average cost up to sale date)
    $revCostStmt = $db->query("
        SELECT
            COALESCE(SUM(si.line_total), 0) AS revenue,
            COALESCE(SUM(si.quantity * (
                SELECT CASE WHEN SUM(pi.quantity) > 0
                            THEN SUM(pi.line_total) / SUM(pi.quantity)
                            ELSE 0 END
                FROM purchase_items pi
                INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
                WHERE pi.product_id = si.product_id
                  AND po.order_date <= s.sale_date
            )), 0) AS cost
        FROM sales s
        INNER JOIN sale_items si ON si.sale_id = s.id
        WHERE YEAR(s.sale_date) = YEAR(CURDATE()) AND MONTH(s.sale_date) = MONTH(CURDATE())
    ");
    $revCostRow = $revCostStmt->fetch(PDO::FETCH_ASSOC) ?: ['revenue' => 0, 'cost' => 0];
    $monthlyRevenueRealized = (float) $revCostRow['revenue'];
    $monthlyCost = (float) $revCostRow['cost'];
    $monthlyProfit = $monthlyRevenueRealized - $monthlyCost - $monthlyExpenses;
    // Clients receivables (debts on clients)
    $outstandingReceivables = (float) $db->query("SELECT COALESCE(SUM(amount - amount_paid), 0) FROM sales WHERE (amount - amount_paid) > 0")->fetchColumn();
    $topDebtorStmt = $db->query(
        'SELECT c.id, c.name, COALESCE(SUM(s.amount - s.amount_paid), 0) AS outstanding
         FROM sales s
         INNER JOIN clients c ON c.id = s.client_id
         GROUP BY c.id, c.name
         HAVING outstanding > 0
         ORDER BY outstanding DESC
         LIMIT 1'
    );
    $topDebtor = $topDebtorStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $lowStockCount = (int) $db->query(
        'SELECT COUNT(*) FROM products WHERE low_stock_threshold IS NOT NULL AND quantity <= low_stock_threshold'
    )->fetchColumn();
    $lowStockTopStmt = $db->query(
        'SELECT pr.id, pr.name, pr.quantity, pr.low_stock_threshold, w.name AS warehouse_name
         FROM products pr INNER JOIN warehouses w ON w.id = pr.warehouse_id
         WHERE pr.low_stock_threshold IS NOT NULL AND pr.quantity <= pr.low_stock_threshold
         ORDER BY pr.quantity ASC, pr.name ASC LIMIT 1'
    );
    $lowStockTop = $lowStockTopStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} else {
    // Sales User Dashboard Data
    $userId = $user['id'];

    // Sales stats for the current user
    $salesTodayStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM sales WHERE user_id = :user_id AND sale_date = CURDATE()');
    $salesTodayStmt->execute([':user_id' => $userId]);
    $salesToday = (float) $salesTodayStmt->fetchColumn();

    $salesWeekStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM sales WHERE user_id = :user_id AND YEARWEEK(sale_date, 1) = YEARWEEK(CURDATE(), 1)');
    $salesWeekStmt->execute([':user_id' => $userId]);
    $salesThisWeek = (float) $salesWeekStmt->fetchColumn();

    $salesMonthStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM sales WHERE user_id = :user_id AND YEAR(sale_date) = YEAR(CURDATE()) AND MONTH(sale_date) = MONTH(CURDATE())');
    $salesMonthStmt->execute([':user_id' => $userId]);
    $salesThisMonth = (float) $salesMonthStmt->fetchColumn();

    // Managed cash account balance
    $managedAccountStmt = $db->prepare('
        SELECT ca.name, ca.opening_balance + COALESCE(SUM(ct.amount), 0) AS balance
        FROM cash_accounts ca
        LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
        WHERE ca.manager_id = :user_id
        GROUP BY ca.id, ca.name, ca.opening_balance
        LIMIT 1
    ');
    $managedAccountStmt->execute([':user_id' => $userId]);
    $managedAccount = $managedAccountStmt->fetch();
}

$pageTitle = 'لوحة التحكم';
$headerTitle = 'لوحة التحكم';
$headerSubtitle = has_role('admin') ? 'نظرة عامة على المخزون والمشتريات.' : 'مرحباً بك في لوحة التحكم الخاصة بك.';
$activePage = 'dashboard';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="dashboard-page">
<?php if ($clientCard): ?>
    <section class="panel dashboard-panel subscription-card">
        <header class="panel-header">اشتراك العميل (كود: <?= sanitize($clientCard['code']); ?>)</header>
        <div class="panel-body">
            <div class="subscription-row">
                <div class="subscription-row-details">
                    <div class="subscription-row-item">
                        <span class="subscription-label">الشركة</span>
                        <span class="subscription-text"><?= sanitize($clientCard['company'] ?: '—'); ?></span>
                    </div>
                    <div class="subscription-row-item">
                        <span class="subscription-label">الهاتف</span>
                        <span class="subscription-text"><?= sanitize($clientCard['phone'] ?: '—'); ?></span>
                    </div>
                    <div class="subscription-row-item">
                        <span class="subscription-label">الفترة</span>
                        <span class="subscription-text"><?= sanitize($clientCard['start'] ?: '—'); ?></span>
                        <span class="subscription-separator">-</span>
                        <span class="subscription-text"><?= sanitize($clientCard['end'] ?: '—'); ?></span>
                    </div>
                    <div class="subscription-row-item">
                        <span class="subscription-label">المتبقي</span>
                        <span class="badge badge--success subscription-badge">
                            <?= is_null($clientCard['remaining']) ? '—' : (int) $clientCard['remaining']; ?> يوم
                        </span>
                    </div>
                </div>
                <div class="subscription-actions">
                    <a href="<?= $baseUrl ?>/add/pricing.php" class="primary-btn">تجديد الاشتراك</a>
                    <a href="https://chat.whatsapp.com/KD9CKsS9N9qHgy5xNyHPpC" target="_blank" rel="noopener" class="secondary-btn">الانضمام إلى جروب واتساب</a>
                </div>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php
$canSalesCreate = user_can('sales.create');
$canPurchaseCreate = user_can('purchases.create');
$canExpensesCreate = user_can('expenses.create');
?>

<?php if ($canSalesCreate || $canPurchaseCreate || $canExpensesCreate): ?>
    <section class="dashboard-section">
        <div class="dashboard-section-heading">
            <h2>إجراءات سريعة</h2>
            <p>ابدأ عملية جديدة بنقرة واحدة.</p>
        </div>
        <div class="dashboard-actions">
            <?php if ($canSalesCreate): ?>
                <a class="dashboard-action action-sale" href="<?= $baseUrl ?>/sale_create.php">
                    <span class="action-emoji">🧾</span>
                    <span class="action-content">
                        <span class="action-title">فاتورة بيع</span>
                        <span class="action-subtitle">إنشاء فاتورة بيع جديدة</span>
                    </span>
                    <span class="action-arrow">↗</span>
                </a>
            <?php endif; ?>
            <?php if ($canPurchaseCreate): ?>
                <a class="dashboard-action action-purchase" href="<?= $baseUrl ?>/purchase_create.php">
                    <span class="action-emoji">📦</span>
                    <span class="action-content">
                        <span class="action-title">فاتورة شراء</span>
                        <span class="action-subtitle">إضافة فاتورة شراء جديدة</span>
                    </span>
                    <span class="action-arrow">↗</span>
                </a>
            <?php endif; ?>
            <?php if ($canExpensesCreate): ?>
                <a class="dashboard-action action-expense" href="<?= $baseUrl ?>/expense_create.php">
                    <span class="action-emoji">💸</span>
                    <span class="action-content">
                        <span class="action-title">مصروف</span>
                        <span class="action-subtitle">تسجيل مصروف جديد</span>
                    </span>
                    <span class="action-arrow">↗</span>
                </a>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if (has_role('admin')): ?>
    <?php // Admin Dashboard View ?>
    <section class="dashboard-section">
        <div class="dashboard-section-heading">
            <h2>ملخص الأداء</h2>
            <p>أهم الأرقام لهذا الشهر.</p>
        </div>
        <div class="stats-grid">
            <article class="stat-card stat-card--teal">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">📦</span>
                    <p class="stat-title">قيمة المخزون الحالية</p>
                </div>
                <p class="stat-value"><?= format_currency($stockValue); ?></p>
                <p class="stat-trend">إجمالي (سعر الوحدة × الكمية)</p>
            </article>
            <article class="stat-card stat-card--amber">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">🛒</span>
                    <p class="stat-title">مشتريات الشهر الحالي</p>
                </div>
                <p class="stat-value"><?= format_currency($purchasesThisMonth); ?></p>
                <p class="stat-trend">جميع عمليات الشراء المسجلة هذا الشهر</p>
            </article>
            <article class="stat-card stat-card--emerald">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">💹</span>
                    <p class="stat-title">صافي أرباح الشهر</p>
                </div>
                <p class="stat-value"><?= format_currency($monthlyProfit); ?></p>
                <p class="stat-trend">الإيراد - تكلفة المبيعات - المصروفات</p>
            </article>
            <article class="stat-card stat-card--sky">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">🛍️</span>
                    <p class="stat-title">مبيعات الشهر الحالي</p>
                </div>
                <p class="stat-value"><?= format_currency($salesThisMonth); ?></p>
                <p class="stat-trend">إجمالي المبيعات المسجلة هذا الشهر</p>
            </article>
            <article class="stat-card stat-card--orange">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">💸</span>
                    <p class="stat-title">مصروفات الشهر الحالي</p>
                </div>
                <p class="stat-value"><?= format_currency($monthlyExpenses); ?></p>
                <p class="stat-trend">إجمالي المصاريف خلال شهر جاري</p>
            </article>
            <article class="stat-card stat-card--rose">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">👥</span>
                    <p class="stat-title">ديون العملاء</p>
                </div>
                <p class="stat-value"><?= format_currency($outstandingReceivables); ?></p>
                <p class="stat-trend">إجمالي المبالغ غير المسددة</p>
            </article>
            <article class="stat-card stat-card--slate">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">🤝</span>
                    <p class="stat-title">أرصدة مستحقة على الموردين</p>
                </div>
                <p class="stat-value"><?= format_currency($outstandingPayables); ?></p>
                <p class="stat-trend">مبالغ لم تُسدّد بعد</p>
            </article>
            <article class="stat-card stat-card--emerald">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">💰</span>
                    <p class="stat-title">إجمالي النقد المتاح</p>
                </div>
                <p class="stat-value"><?= format_currency($totalCash); ?></p>
                <p class="stat-trend"><?= number_format(count($cashAccounts)); ?> صندوق نقدي</p>
            </article>
        </div>
    </section>

    <section class="dashboard-section">
        <div class="dashboard-mini-cards">
            <?php if ($cashAccounts): ?>
                <a class="mini-card mini-card--cash" href="<?= $baseUrl ?>/cash.php" aria-label="عرض أرصدة الصناديق">
                    <div class="mini-card-head">
                        <span class="mini-emoji" aria-hidden="true">💼</span>
                        <span class="mini-title">أرصدة الصناديق</span>
                    </div>
                    <div class="mini-card-body">
                        <span class="mini-main"><?= number_format(count($cashAccounts)); ?> صندوق</span>
                        <span class="mini-amount"><?= format_currency($totalCash); ?></span>
                    </div>
                    <span class="mini-link">فتح الصناديق</span>
                </a>
            <?php endif; ?>
            <?php if ($topDebtor): ?>
                <a class="mini-card" href="<?= $baseUrl ?>/clients.php?due=with" aria-label="عرض كل ديون العملاء">
                    <div class="mini-card-head">
                        <span class="mini-emoji" aria-hidden="true">👥</span>
                        <span class="mini-title">أكبر ديون على العملاء</span>
                    </div>
                    <div class="mini-card-body">
                        <span class="mini-main"><?= sanitize($topDebtor['name']); ?></span>
                        <span class="mini-amount"><?= format_currency((float) $topDebtor['outstanding']); ?></span>
                    </div>
                    <span class="mini-link">عرض كل الديون</span>
                </a>
            <?php endif; ?>
            <a class="mini-card mini-card--warning" href="<?= $baseUrl ?>/inventory.php?low_stock=1" aria-label="عرض تنبيهات المخزون المنخفض">
                <div class="mini-card-head">
                    <span class="mini-emoji" aria-hidden="true">⚠️</span>
                    <span class="mini-title">تنبيه انخفاض المخزون</span>
                </div>
                <div class="mini-card-body">
                    <span class="mini-main"><?= $lowStockCount > 0 ? 'منتجات منخفضة' : 'لا توجد تنبيهات'; ?></span>
                    <span class="mini-amount"><?= number_format($lowStockCount); ?></span>
                </div>
                <span class="mini-sub">
                    <?php if ($lowStockTop): ?>
                        <?= sanitize($lowStockTop['name']); ?> · <?= number_format($lowStockTop['quantity']); ?>
                    <?php else: ?>
                        كل المنتجات ضمن الحد
                    <?php endif; ?>
                </span>
                <span class="mini-link">عرض كل التنبيهات</span>
            </a>
        </div>
    </section>


<?php else: ?>
    <?php // Sales User Dashboard View ?>
    <section class="dashboard-section">
        <div class="dashboard-section-heading">
            <h2>ملخص الأداء</h2>
            <p>متابعة نشاطك الحالي.</p>
        </div>
        <div class="stats-grid">
            <article class="stat-card stat-card--emerald">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">☀️</span>
                    <p class="stat-title">مبيعاتك اليوم</p>
                </div>
                <p class="stat-value"><?= format_currency($salesToday); ?></p>
                <p class="stat-trend">إجمالي الفواتير المسجلة اليوم</p>
            </article>
            <article class="stat-card stat-card--blue">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">📆</span>
                    <p class="stat-title">مبيعاتك هذا الأسبوع</p>
                </div>
                <p class="stat-value"><?= format_currency($salesThisWeek); ?></p>
                <p class="stat-trend">إجمالي الفواتير المسجلة في الأسبوع الحالي</p>
            </article>
            <article class="stat-card stat-card--indigo">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">🗓️</span>
                    <p class="stat-title">مبيعاتك هذا الشهر</p>
                </div>
                <p class="stat-value"><?= format_currency($salesThisMonth); ?></p>
                <p class="stat-trend">إجمالي الفواتير المسجلة في الشهر الحالي</p>
            </article>
            <?php if ($managedAccount): ?>
                <article class="stat-card stat-card--teal">
                    <div class="stat-head">
                        <span class="stat-emoji" aria-hidden="true">💰</span>
                        <p class="stat-title">رصيد صندوقك</p>
                    </div>
                    <p class="stat-value"><?= format_currency((float) $managedAccount['balance']); ?></p>
                    <p class="stat-trend">الرصيد الحالي في صندوق "<?= sanitize($managedAccount['name']); ?>"</p>
                </article>
            <?php endif; ?>
        </div>
    </section>

    <div class="panel dashboard-panel welcome-panel">
        <div class="panel-body">
            <h2>مرحباً بك، <?= sanitize($user['full_name']); ?>!</h2>
            <p>هذه هي لوحة التحكم الخاصة بك. يمكنك استخدام القائمة الجانبية للوصول إلى الصلاحيات المتاحة لك مثل إنشاء فواتير البيع أو عرضها.</p>
        </div>
    </div>
<?php endif; ?>

</div>

<?php
include __DIR__ . '/includes/layout-end.php';
