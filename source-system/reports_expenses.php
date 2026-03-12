<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('reports.view');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

require_once __DIR__ . '/includes/report_filters.php';

$priorityLabels = [
    'critical' => 'مهم جداً',
    'important' => 'متوسط الأهمية',
    'optional' => 'غير مهم'
];
$priorityFilter = $_GET['priority'] ?? '';
if (!array_key_exists($priorityFilter, $priorityLabels)) {
    $priorityFilter = '';
}

[$expenseWhere, $expenseParams] = report_expense_where($reportFilters, 'e');
$priorityClause = '';
if ($priorityFilter !== '') {
    $priorityClause = ' AND e.priority = :priority';
    $expenseParams[':priority'] = $priorityFilter;
}
$expenseWhereFull = $expenseWhere . $priorityClause;

$summaryStmt = $db->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN e.priority = 'critical' THEN e.amount END), 0) AS critical_total,
        COALESCE(SUM(CASE WHEN e.priority = 'important' THEN e.amount END), 0) AS important_total,
        COALESCE(SUM(CASE WHEN e.priority = 'optional' THEN e.amount END), 0) AS optional_total,
        COALESCE(SUM(e.amount), 0) AS total_amount
    FROM expenses e
    WHERE {$expenseWhereFull}
");
$summaryStmt->execute($expenseParams);
$summary = $summaryStmt->fetch() ?: [
    'critical_total' => 0,
    'important_total' => 0,
    'optional_total' => 0,
    'total_amount' => 0
];

$expensesByUserStmt = $db->prepare("
    SELECT u.full_name,
           COALESCE(SUM(e.amount), 0) AS total_spent
    FROM expenses e
    INNER JOIN users u ON u.id = e.user_id
    WHERE {$expenseWhereFull}
    GROUP BY u.id
    ORDER BY total_spent DESC
");
$expensesByUserStmt->execute($expenseParams);
$expensesByUser = $expensesByUserStmt->fetchAll();

$dailyExpensesStmt = $db->prepare("
    SELECT e.expense_date,
           COALESCE(SUM(e.amount), 0) AS total_amount
    FROM expenses e
    WHERE {$expenseWhereFull}
    GROUP BY e.expense_date
    ORDER BY e.expense_date DESC
    LIMIT 14
");
$dailyExpensesStmt->execute($expenseParams);
$dailyExpenses = $dailyExpensesStmt->fetchAll();

$recentExpensesStmt = $db->prepare("
    SELECT e.expense_date,
           e.title,
           e.amount,
           e.priority,
           u.full_name AS user_name
    FROM expenses e
    INNER JOIN users u ON u.id = e.user_id
    WHERE {$expenseWhereFull}
    ORDER BY e.expense_date DESC, e.id DESC
    LIMIT 15
");
$recentExpensesStmt->execute($expenseParams);
$recentExpenses = $recentExpensesStmt->fetchAll();

$expenseCards = [
    [
        'title' => 'إجمالي المصروفات',
        'value' => format_currency((float) $summary['total_amount']),
        'trend' => 'خلال الفترة المحددة'
    ],
    [
        'title' => 'مصروفات هامة جداً',
        'value' => format_currency((float) $summary['critical_total']),
        'trend' => 'أعلى أولوية'
    ],
    [
        'title' => 'مصروفات متوسطة',
        'value' => format_currency((float) $summary['important_total']),
        'trend' => 'متوسط الأهمية'
    ],
    [
        'title' => 'مصروفات غير مهمة',
        'value' => format_currency((float) $summary['optional_total']),
        'trend' => 'يمكن تأجيلها'
    ]
];

$pageTitle = 'تقارير المصروفات';
$headerTitle = 'تقارير المصروفات';
$headerSubtitle = 'متابعة مصروفات الشركة حسب الأولوية والمستخدم والزمن.';
$bodyClasses = 'reports-page';
$activePage = 'reports_expenses';

include __DIR__ . '/includes/layout-start.php';
include __DIR__ . '/includes/reports_quick_nav.php';
?>

<section class="panel">
    <header class="panel-header">تصفية المصروفات</header>
    <div class="panel-body">
        <form method="get" class="filters-inline">
            <div class="filter-item">
                <label for="expense_date_from">من تاريخ</label>
                <input type="date" id="expense_date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
            </div>
            <div class="filter-item">
                <label for="expense_date_to">إلى تاريخ</label>
                <input type="date" id="expense_date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
            </div>
            <div class="filter-item">
                <label for="priority">الأولوية</label>
                <select id="priority" name="priority">
                    <option value="">كل الدرجات</option>
                    <?php foreach ($priorityLabels as $value => $label): ?>
                        <option value="<?= $value; ?>" <?= $priorityFilter === $value ? 'selected' : ''; ?>><?= $label; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="expense_user_id">المستخدم</label>
                <select id="expense_user_id" name="user_id">
                    <option value="0">كل المستخدمين</option>
                    <?php foreach ($reportFilterLists['users'] as $userOption): ?>
                        <option value="<?= (int) $userOption['id']; ?>" <?= $filterUser === (int) $userOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($userOption['full_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="primary-btn">تحديث التقرير</button>
                <a class="secondary-btn" href="<?= $baseUrl; ?>/reports_expenses.php">مسح الفلاتر</a>
            </div>
        </form>
    </div>
</section>

<section class="stats-grid">
    <?php foreach ($expenseCards as $card): ?>
        <article class="stat-card">
            <p class="stat-title"><?= $card['title']; ?></p>
            <p class="stat-value"><?= $card['value']; ?></p>
            <p class="stat-trend"><?= $card['trend']; ?></p>
        </article>
    <?php endforeach; ?>
</section>

<section class="panel">
    <header class="panel-header">توزيع المصروفات حسب الأولوية</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>الفئة</th>
                        <th>القيمة</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>مهم جداً</td>
                        <td><?= format_currency((float) $summary['critical_total']); ?></td>
                    </tr>
                    <tr>
                        <td>متوسط الأهمية</td>
                        <td><?= format_currency((float) $summary['important_total']); ?></td>
                    </tr>
                    <tr>
                        <td>غير مهم</td>
                        <td><?= format_currency((float) $summary['optional_total']); ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">المصاريف حسب المستخدم</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>المستخدم</th>
                        <th>إجمالي الإنفاق</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$expensesByUser): ?>
                        <tr class="empty-state"><td colspan="2">لا يوجد إنفاق للفترة المحددة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($expensesByUser as $row): ?>
                            <tr>
                                <td><?= sanitize($row['full_name']); ?></td>
                                <td><?= format_currency((float) $row['total_spent']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">الإنفاق اليومي (آخر 14 يوماً)</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>إجمالي المصروف</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$dailyExpenses): ?>
                        <tr class="empty-state"><td colspan="2">لا توجد بيانات.</td></tr>
                    <?php else: ?>
                        <?php foreach ($dailyExpenses as $row): ?>
                            <tr>
                                <td><?= sanitize($row['expense_date']); ?></td>
                                <td><?= format_currency((float) $row['total_amount']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">آخر المصروفات المسجلة</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>العنوان</th>
                        <th>النوع</th>
                        <th>القيمة</th>
                        <th>المستخدم</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$recentExpenses): ?>
                        <tr class="empty-state"><td colspan="5">لا توجد مصروفات.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentExpenses as $expense): ?>
                            <tr>
                                <td><?= sanitize($expense['expense_date']); ?></td>
                                <td><?= sanitize($expense['title']); ?></td>
                                <td><?= sanitize($priorityLabels[$expense['priority']] ?? $expense['priority']); ?></td>
                                <td><?= format_currency((float) $expense['amount']); ?></td>
                                <td><?= sanitize($expense['user_name']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<?php
include __DIR__ . '/includes/layout-end.php';
