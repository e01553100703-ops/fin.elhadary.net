<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('expenses.view');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');
$isAdmin = has_role('admin');

$priorityLabels = [
    'critical' => 'مهم جداً',
    'important' => 'متوسط الأهمية',
    'optional' => 'غير مهم'
];

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. حاول مرة أخرى.');
        redirect('expenses.php');
    }

    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'delete') {
            $expenseId = (int) ($_POST['expense_id'] ?? 0);
            if ($expenseId <= 0) {
                throw new RuntimeException('المصروف المحدد غير موجود.');
            }

            $stmt = $db->prepare('SELECT user_id, cash_transaction_id FROM expenses WHERE id = :id');
            $stmt->execute([':id' => $expenseId]);
            $expense = $stmt->fetch();

            if (!$expense) {
                throw new RuntimeException('المصروف المحدد غير موجود.');
            }

            if (!$isAdmin && !user_can('expenses.manage') && !((int) $expense['user_id'] === (int) $user['id'] && user_can('expenses.create'))) {
                throw new RuntimeException('ليست لديك صلاحية حذف هذا المصروف.');
            }

            $db->beginTransaction();
            $db->prepare('DELETE FROM expenses WHERE id = :id')->execute([':id' => $expenseId]);
            if ($expense['cash_transaction_id']) {
                $db->prepare('DELETE FROM cash_transactions WHERE id = :id')->execute([':id' => $expense['cash_transaction_id']]);
            }
            $db->commit();
            log_action($user['id'], 'delete', 'expense', $expenseId);
            set_flash('success', 'تم حذف المصروف.');
        } else {
            set_flash('error', 'إجراء غير معروف.');
        }
    } catch (RuntimeException $e) {
        set_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }
        set_flash('error', 'حدث خطأ غير متوقع: ' . $e->getMessage());
    }

    redirect('expenses.php');
}

$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$priorityFilter = $_GET['priority'] ?? '';
$userFilter = (int) ($_GET['user_id'] ?? 0);
$searchQuery = trim((string) ($_GET['q'] ?? ''));

$validDate = static function (string $value): bool {
    if ($value === '') {
        return false;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $value);
    return $dt instanceof DateTime && $dt->format('Y-m-d') === $value;
};

$invalidDateLabels = [];
if ($dateFrom !== '' && !$validDate($dateFrom)) {
    $invalidDateLabels[] = 'من تاريخ';
    $dateFrom = '';
}
if ($dateTo !== '' && !$validDate($dateTo)) {
    $invalidDateLabels[] = 'إلى تاريخ';
    $dateTo = '';
}
if ($validDate($dateFrom) && $validDate($dateTo) && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$perPage = 20;
$page = max(1, (int) ($_GET['page'] ?? 1));

$where = [];
$params = [];

if ($validDate($dateFrom) && $validDate($dateTo)) {
    $where[] = 'e.expense_date BETWEEN :date_from AND :date_to';
    $params[':date_from'] = $dateFrom;
    $params[':date_to'] = $dateTo;
} elseif ($validDate($dateFrom)) {
    $where[] = 'e.expense_date >= :date_from';
    $params[':date_from'] = $dateFrom;
} elseif ($validDate($dateTo)) {
    $where[] = 'e.expense_date <= :date_to';
    $params[':date_to'] = $dateTo;
}

if ($priorityFilter && array_key_exists($priorityFilter, $priorityLabels)) {
    $where[] = 'e.priority = :priority';
    $params[':priority'] = $priorityFilter;
}

if ($userFilter > 0) {
    $where[] = 'e.user_id = :user_id';
    $params[':user_id'] = $userFilter;
} elseif (!$isAdmin) {
    $where[] = 'e.user_id = :current_user';
    $params[':current_user'] = $user['id'];
}

if ($searchQuery !== '') {
    $where[] = '(e.title LIKE :search_term OR e.description LIKE :search_term OR u.full_name LIKE :search_term)';
    $params[':search_term'] = '%' . $searchQuery . '%';
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$countStmt = $db->prepare("
    SELECT COUNT(*)
    FROM expenses e
    INNER JOIN users u ON u.id = e.user_id
    {$whereSql}
");
foreach ($params as $key => $value) {
    $countStmt->bindValue($key, $value);
}
$countStmt->execute();
$totalRows = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$expensesStmt = $db->prepare("
    SELECT e.*, u.full_name AS user_name
    FROM expenses e
    INNER JOIN users u ON u.id = e.user_id
    {$whereSql}
    ORDER BY e.expense_date DESC, e.created_at DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $key => $value) {
    $expensesStmt->bindValue($key, $value);
}
$expensesStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$expensesStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$expensesStmt->execute();
$expenses = $expensesStmt->fetchAll();

$summaryStmt = $db->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN e.priority = 'critical' THEN e.amount END), 0) AS critical_total,
        COALESCE(SUM(CASE WHEN e.priority = 'important' THEN e.amount END), 0) AS important_total,
        COALESCE(SUM(CASE WHEN e.priority = 'optional' THEN e.amount END), 0) AS optional_total,
        COALESCE(SUM(e.amount), 0) AS total_amount
    FROM expenses e
    INNER JOIN users u ON u.id = e.user_id
    {$whereSql}
");
$summaryStmt->execute($params);
$summary = $summaryStmt->fetch() ?: [
    'critical_total' => 0,
    'important_total' => 0,
    'optional_total' => 0,
    'total_amount' => 0
];

$userSummaryStmt = $db->prepare("
    SELECT u.full_name, COALESCE(SUM(e.amount), 0) AS total_spent
    FROM expenses e
    INNER JOIN users u ON u.id = e.user_id
    {$whereSql}
    GROUP BY u.id, u.full_name
    ORDER BY total_spent DESC
");
$userSummaryStmt->execute($params);
$expensesByUser = $userSummaryStmt->fetchAll();

$usersListStmt = $db->query('SELECT id, full_name FROM users ORDER BY full_name ASC');
$usersList = $usersListStmt->fetchAll();

$paginationUserId = $isAdmin ? ($userFilter ?: null) : null;
$paginationParams = [
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'priority' => $priorityFilter,
    'user_id' => $paginationUserId,
    'q' => $searchQuery
];
$paginationParams = array_filter($paginationParams, static fn($value) => $value !== null && $value !== '' && $value !== 0);
$paginationBase = $baseUrl . '/expenses.php';
$buildPageUrl = static function (int $targetPage) use ($paginationBase, $paginationParams): string {
    $params = $paginationParams;
    $params['page'] = $targetPage;
    return $paginationBase . ($params ? '?' . http_build_query($params) : '');
};

$quickRanges = [];
$today = new DateTimeImmutable('today');
$weekStart = $today->modify('monday this week');
$weekEnd = $weekStart->modify('sunday this week');
$monthStart = $today->modify('first day of this month');
$monthEnd = $today->modify('last day of this month');
$last30Start = $today->modify('-29 days');
$yearStart = $today->modify('first day of january ' . $today->format('Y'));
$yearEnd = $today->modify('last day of december ' . $today->format('Y'));
$quickRanges = [
    'today' => ['label' => 'اليوم', 'from' => $today->format('Y-m-d'), 'to' => $today->format('Y-m-d')],
    'week' => ['label' => 'هذا الأسبوع', 'from' => $weekStart->format('Y-m-d'), 'to' => $weekEnd->format('Y-m-d')],
    'month' => ['label' => 'هذا الشهر', 'from' => $monthStart->format('Y-m-d'), 'to' => $monthEnd->format('Y-m-d')],
    'last30' => ['label' => 'آخر 30 يوم', 'from' => $last30Start->format('Y-m-d'), 'to' => $today->format('Y-m-d')],
    'year' => ['label' => 'هذا العام', 'from' => $yearStart->format('Y-m-d'), 'to' => $yearEnd->format('Y-m-d')],
    'all' => ['label' => 'كل الوقت', 'from' => null, 'to' => null]
];
$currentFrom = $dateFrom !== '' ? $dateFrom : null;
$currentTo = $dateTo !== '' ? $dateTo : null;
$activeRangeKey = null;
foreach ($quickRanges as $key => $range) {
    if (($range['from'] ?? null) === $currentFrom && ($range['to'] ?? null) === $currentTo) {
        $activeRangeKey = $key;
        break;
    }
}
$filterBaseParams = [
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'priority' => $priorityFilter,
    'user_id' => $paginationUserId,
    'q' => $searchQuery
];
$filterBaseParams = array_filter($filterBaseParams, static fn($value) => $value !== null && $value !== '' && $value !== 0);
$buildFilterUrl = static function (array $overrides) use ($baseUrl, $filterBaseParams): string {
    $params = array_merge($filterBaseParams, $overrides);
    $params = array_filter($params, static fn($value) => $value !== null && $value !== '' && $value !== 0);
    return $baseUrl . '/expenses.php' . ($params ? '?' . http_build_query($params) : '');
};

$pageTitle = 'إدارة المصاريف';
$headerTitle = 'المصاريف';
$headerSubtitle = 'متابعة المصاريف حسب الأهمية والمستخدم.';
$activePage = 'expenses';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="expenses-page">
<section class="stats-grid expenses-stats">
    <article class="stat-card stat-card--total">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">💸</span>
            <p class="stat-title">إجمالي المصاريف</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['total_amount']); ?></p>
        <p class="stat-trend">خلال الفترة المحددة</p>
    </article>
    <article class="stat-card stat-card--critical">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🚨</span>
            <p class="stat-title">مصروفات هامة جداً</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['critical_total']); ?></p>
        <p class="stat-trend">أعلى أولوية</p>
    </article>
    <article class="stat-card stat-card--important">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">⚡</span>
            <p class="stat-title">مصروفات متوسطة</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['important_total']); ?></p>
        <p class="stat-trend">متوسط الأهمية</p>
    </article>
    <article class="stat-card stat-card--optional">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">📝</span>
            <p class="stat-title">مصروفات غير مهمة</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['optional_total']); ?></p>
        <p class="stat-trend">يمكن تأجيلها</p>
    </article>
</section>

<section class="panel expenses-panel">
    <header class="panel-header expenses-panel-header">
        <span>تصفية المصاريف</span>
        <a class="primary-btn" href="<?= $baseUrl ?>/expense_create.php">إضافة مصروف</a>
    </header>
    <div class="panel-body">
        <?php if ($invalidDateLabels): ?>
            <div class="expenses-filter-warning">⚠️ تاريخ غير صحيح في: <?= sanitize(implode('، ', $invalidDateLabels)); ?>. الصيغة الصحيحة: 2024-01-31.</div>
        <?php endif; ?>
        <form method="get" class="expenses-filter-card">
            <div class="expenses-filter-row">
                <div class="expenses-filter-group expenses-filter-search">
                    <label for="q">بحث سريع (عنوان/وصف/مستخدم)</label>
                    <input
                        type="text"
                        id="q"
                        name="q"
                        value="<?= sanitize($searchQuery); ?>"
                        placeholder="ابحث بعنوان المصروف أو الوصف أو اسم المستخدم">
                </div>
                <div class="expenses-filter-group">
                    <label for="date_from">الفترة</label>
                    <div class="expenses-date-range">
                        <input type="date" id="date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
                        <span class="range-sep">—</span>
                        <input type="date" id="date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
                    </div>
                </div>
                <div class="expenses-filter-group">
                    <label for="priority">الأهمية</label>
                    <select id="priority" name="priority">
                        <option value="">كل الدرجات</option>
                        <?php foreach ($priorityLabels as $value => $label): ?>
                            <option value="<?= $value; ?>" <?= $priorityFilter === $value ? 'selected' : ''; ?>><?= $label; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="expenses-filter-group expenses-filter-actions">
                    <button type="submit" class="primary-btn">تطبيق</button>
                    <a class="secondary-btn" href="<?= $baseUrl ?>/expenses.php">مسح الكل</a>
                </div>
            </div>

            <div class="expenses-filter-row expenses-filter-row--chips">
                <div class="expenses-filter-chips">
                    <span class="chip-label">نطاق سريع</span>
                    <?php foreach ($quickRanges as $key => $range): ?>
                        <?php
                            $overrides = [
                                'date_from' => $range['from'],
                                'date_to' => $range['to']
                            ];
                            if ($key === 'all') {
                                $overrides = ['date_from' => null, 'date_to' => null];
                            }
                        ?>
                        <a class="expenses-filter-chip <?= $activeRangeKey === $key ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl($overrides); ?>">
                            <?= sanitize($range['label']); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
                <div class="expenses-filter-chips">
                    <span class="chip-label">أولوية سريعة</span>
                    <a class="expenses-filter-chip <?= $priorityFilter === '' ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['priority' => null]); ?>">الكل</a>
                    <?php foreach ($priorityLabels as $value => $label): ?>
                        <a class="expenses-filter-chip <?= $priorityFilter === $value ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['priority' => $value]); ?>">
                            <?= sanitize($label); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if ($isAdmin): ?>
                <details class="expenses-filter-advanced">
                    <summary>فلترة متقدمة</summary>
                    <div class="expenses-filter-advanced-body">
                        <div class="filter-item">
                            <label for="user_id">المستخدم</label>
                            <select id="user_id" name="user_id">
                                <option value="0">جميع المستخدمين</option>
                                <?php foreach ($usersList as $row): ?>
                                    <option value="<?= (int) $row['id']; ?>" <?= $userFilter === (int) $row['id'] ? 'selected' : ''; ?>><?= sanitize($row['full_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </details>
            <?php endif; ?>
        </form>
    </div>
</section>

<section class="panel expenses-panel">
    <header class="panel-header">المصاريف المسجلة</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table class="expenses-table">
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>العنوان</th>
                        <th>المبلغ</th>
                        <th>الأهمية</th>
                        <th>المستخدم</th>
                        <th>الوصف</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$expenses): ?>
                        <tr class="empty-state">
                            <td colspan="7">لا توجد مصاريف مطابقة للمعايير المحددة.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($expenses as $expense): ?>
                            <?php
                                $priorityKey = (string) $expense['priority'];
                                $priorityLabel = $priorityLabels[$priorityKey] ?? $priorityKey;
                                $priorityClass = 'priority-' . $priorityKey;
                            ?>
                            <tr>
                                <td class="expense-date"><?= sanitize($expense['expense_date']); ?></td>
                                <td><?= sanitize($expense['title']); ?></td>
                                <td class="expense-amount"><?= format_currency((float) $expense['amount']); ?></td>
                                <td><span class="priority-pill <?= $priorityClass; ?>"><?= sanitize($priorityLabel); ?></span></td>
                                <td><?= sanitize($expense['user_name']); ?></td>
                                <td><?= sanitize($expense['description'] ?? '—'); ?></td>
                                <td>
                                    <div class="table-actions expenses-actions">
                                        <?php if ($isAdmin || ((int) $expense['user_id'] === (int) $user['id'] && user_can('expenses.create'))): ?>
                                            <a class="action-btn action-edit" href="<?= $baseUrl ?>/expense_create.php?id=<?= (int) $expense['id']; ?>">تعديل</a>
                                            <button type="button" class="action-btn action-delete open-delete-modal"
                                                    data-expense-id="<?= (int) $expense['id']; ?>"
                                                    data-expense-title="<?= sanitize($expense['title']); ?>">حذف</button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($totalPages > 1): ?>
            <?php
                $window = 2;
                $startPage = max(1, $page - $window);
                $endPage = min($totalPages, $page + $window);
            ?>
            <div class="expenses-pagination">
                <span class="expenses-pagination-info">صفحة <?= $page; ?> من <?= $totalPages; ?> · <?= number_format($totalRows); ?> مصروف</span>
                <div class="expenses-pagination-links">
                    <?php if ($page > 1): ?>
                        <a class="secondary-btn pagination-btn" href="<?= $buildPageUrl($page - 1); ?>">السابق</a>
                    <?php else: ?>
                        <span class="secondary-btn pagination-btn is-disabled">السابق</span>
                    <?php endif; ?>

                    <?php if ($startPage > 1): ?>
                        <a class="pagination-number" href="<?= $buildPageUrl(1); ?>">1</a>
                        <?php if ($startPage > 2): ?>
                            <span class="pagination-ellipsis">...</span>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php for ($p = $startPage; $p <= $endPage; $p++): ?>
                        <?php if ($p === $page): ?>
                            <span class="pagination-number is-active" aria-current="page"><?= $p; ?></span>
                        <?php else: ?>
                            <a class="pagination-number" href="<?= $buildPageUrl($p); ?>"><?= $p; ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($endPage < $totalPages): ?>
                        <?php if ($endPage < $totalPages - 1): ?>
                            <span class="pagination-ellipsis">...</span>
                        <?php endif; ?>
                        <a class="pagination-number" href="<?= $buildPageUrl($totalPages); ?>"><?= $totalPages; ?></a>
                    <?php endif; ?>

                    <?php if ($page < $totalPages): ?>
                        <a class="secondary-btn pagination-btn" href="<?= $buildPageUrl($page + 1); ?>">التالي</a>
                    <?php else: ?>
                        <span class="secondary-btn pagination-btn is-disabled">التالي</span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- Delete Confirmation Modal -->
<div id="deleteExpenseModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>تأكيد الحذف</h2>
        </div>
        <form id="deleteExpenseForm" method="post">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="expense_id" id="deleteExpenseId">

                <p>هل أنت متأكد أنك تريد حذف المصروف التالي؟</p>
                <p><strong id="deleteExpenseTitle"></strong></p>
                <p class="helper-text">سيتم حذف الحركة المالية المرتبطة به من الصندوق أيضاً. لا يمكن التراجع عن هذا الإجراء.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn danger-btn">نعم، قم بالحذف</button>
            </div>
        </form>
    </div>
</div>

<?php if ($expensesByUser): ?>
<section class="panel expenses-panel">
    <header class="panel-header">المصاريف حسب المستخدم</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table class="expenses-table expenses-summary-table">
                <thead>
                    <tr>
                        <th>المستخدم</th>
                        <th>إجمالي المصروف</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($expensesByUser as $row): ?>
                        <tr>
                            <td><?= sanitize($row['full_name']); ?></td>
                            <td class="expense-amount"><?= format_currency((float) $row['total_spent']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php endif; ?>

</div>

<?php
include __DIR__ . '/includes/layout-end.php';
