<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/purchase-utils.php';

require_login(['admin', 'sales']);
require_permission('purchases.view');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة.');
        redirect('purchases.php');
    }

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'delete_order':
                if (!user_can('purchases.manage')) {
                    throw new RuntimeException('ليست لديك الصلاحية لإدارة فواتير الشراء.');
                }
                $orderId = (int) ($_POST['order_id'] ?? 0);
                if ($orderId <= 0) {
                    throw new RuntimeException('معرّف الفاتورة غير صالح.');
                }

                $db->beginTransaction();
                try {
                    // Find and delete the associated cash transaction, if any
                    $cashTxStmt = $db->prepare('SELECT id FROM cash_transactions WHERE description LIKE :desc LIMIT 1');
                    $cashTxStmt->execute([':desc' => '%فاتورة شراء #' . $orderId]);
                    $cashTransactionId = $cashTxStmt->fetchColumn();

                    if ($cashTransactionId) {
                        $db->prepare('DELETE FROM cash_transactions WHERE id = :id')->execute([':id' => $cashTransactionId]);
                        log_action($user['id'], 'delete', 'cash_transaction', $cashTransactionId, ['reason' => 'حذف فاتورة شراء مرتبطة']);
                    }

                    purchase_delete_order($db, $orderId, $user['id']);
                    $db->commit();
                    set_flash('success', 'تم حذف الفاتورة. تم تحديث كميات المخزون وإعادة المبلغ المدفوع إلى الصندوق.');
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    throw $e;
                }
                break;

            case 'update_status':
                if (!user_can('purchases.manage')) {
                    throw new RuntimeException('ليست لديك الصلاحية لتعديل حالة فواتير الشراء.');
                }
                $orderId = (int) ($_POST['order_id'] ?? 0);
                $status = $_POST['payment_status'] ?? 'pending';
                $amountPaid = (float) ($_POST['amount_paid'] ?? 0);

                if (!in_array($status, ['pending', 'partial', 'paid'], true)) {
                    throw new RuntimeException('حالة السداد غير صالحة.');
                }

                $order = purchase_fetch_order($db, $orderId);
                if (!$order) {
                    throw new RuntimeException('الفاتورة غير موجودة.');
                }

                if ($amountPaid < 0) {
                    $amountPaid = 0;
                }
                if ($amountPaid > $order['total_amount']) {
                    $amountPaid = $order['total_amount'];
                }

                if ($amountPaid === 0 && $status === 'partial') {
                    $status = 'pending';
                }
                if ($amountPaid === $order['total_amount']) {
                    $status = 'paid';
                }

                // Optional: check cash-account if paying now via a cash transaction submitted from this page
                $useCashAccount = false;
                $cashAccountId = (int) ($_POST['cash_account_id'] ?? 0);
                if ($amountPaid > 0 && $cashAccountId > 0) {
                    // load cash accounts for permission check
                    if (has_role('admin')) {
                        $cashAccounts = $db->query('SELECT id, name FROM cash_accounts ORDER BY name ASC')->fetchAll();
                    } else {
                        $stmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE manager_id = :uid ORDER BY name ASC');
                        $stmt->execute([':uid' => $user['id']]);
                        $cashAccounts = $stmt->fetchAll();
                    }
                    $cashIndex = [];
                    foreach ($cashAccounts as $c) $cashIndex[(int)$c['id']] = $c;

                    if (!isset($cashIndex[$cashAccountId])) {
                        throw new RuntimeException('الصندوق المحدد غير موجود أو ليس لديك صلاحية الوصول إليه.');
                    }
                    $useCashAccount = true;
                }

                try {
                    $db->beginTransaction();
                    $stmt = $db->prepare('UPDATE purchase_orders SET payment_status = :status, amount_paid = :amount_paid WHERE id = :id');
                    $stmt->execute([':status' => $status, ':amount_paid' => $amountPaid, ':id' => $orderId]);
                    if ($useCashAccount) {
                        $paymentDifference = $amountPaid - (float)$order['amount_paid'];
                        if ($paymentDifference != 0) {
                            $cashDescription = 'دفع لمورد - فاتورة #' . $orderId;
                            $insertCash = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
                            $insertCash->execute([':account_id' => $cashAccountId, ':user_id' => $user['id'], ':amount' => -1 * $paymentDifference, ':description' => $cashDescription]);
                            log_action($user['id'], 'create', 'cash_transaction', (int) $db->lastInsertId(), ['account_id' => $cashAccountId, 'amount' => -1 * $paymentDifference]);
                        }
                    }
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    throw $e;
                }

                log_action($user['id'], 'update', 'purchase_order_status', $orderId, ['status' => $status, 'amount_paid' => $amountPaid]);
                set_flash('success', 'تم تحديث حالة السداد.');
                break;

            default:
                set_flash('error', 'إجراء غير معروف.');
        }
    } catch (RuntimeException $e) {
        set_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        set_flash('error', 'حدث خطأ غير متوقع: ' . $e->getMessage());
    }

    redirect('purchases.php');
}

$supplierFilter = (int) ($_GET['supplier_id'] ?? 0);
$warehouseFilter = (int) ($_GET['warehouse_id'] ?? 0);
$productFilter = (int) ($_GET['product_id'] ?? 0);
$userFilter = (int) ($_GET['user_id'] ?? 0);
$filterUser = $userFilter; // alias for template readability
$cashAccounts = $db->query('SELECT id, name FROM cash_accounts ORDER BY name ASC')->fetchAll();
$statusFilter = $_GET['status'] ?? '';
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$search = $searchQuery !== '' ? $searchQuery : trim((string) ($_GET['search'] ?? ''));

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

$warehouses = $db->query('SELECT id, name FROM warehouses ORDER BY name ASC')->fetchAll();
$productsList = $db->query('SELECT id, name FROM products ORDER BY name ASC')->fetchAll();
$usersList = $db->query('SELECT id, full_name FROM users ORDER BY full_name ASC')->fetchAll();

$where = [];
$params = [];

if ($supplierFilter > 0) {
    $where[] = 'po.supplier_id = :supplier_id';
    $params[':supplier_id'] = $supplierFilter;
}
if ($warehouseFilter > 0) {
    $where[] = 'po.warehouse_id = :warehouse_id';
    $params[':warehouse_id'] = $warehouseFilter;
}
if ($productFilter > 0) {
    $where[] = 'EXISTS (SELECT 1 FROM purchase_items pi_filter WHERE pi_filter.purchase_order_id = po.id AND pi_filter.product_id = :product_filter)';
    $params[':product_filter'] = $productFilter;
}
if ($userFilter > 0) {
    $where[] = 'po.user_id = :user_id';
    $params[':user_id'] = $userFilter;
}
if (in_array($statusFilter, ['pending', 'partial', 'paid'], true)) {
    $where[] = 'po.payment_status = :status';
    $params[':status'] = $statusFilter;
}
if ($dateFrom !== '') {
    $where[] = 'po.order_date >= :date_from';
    $params[':date_from'] = $dateFrom;
}
if ($dateTo !== '') {
    $where[] = 'po.order_date <= :date_to';
    $params[':date_to'] = $dateTo;
}
if ($search !== '') {
    $where[] = '(
        po.order_number LIKE :search_order
        OR s.name LIKE :search_supplier
        OR po.notes LIKE :search_notes
        OR EXISTS (
            SELECT 1
            FROM purchase_items pi_search
            INNER JOIN products p_search ON p_search.id = pi_search.product_id
            WHERE pi_search.purchase_order_id = po.id
              AND (p_search.name LIKE :search_product OR p_search.sku LIKE :search_product)
        )
    )';
    $searchTerm = '%' . $search . '%';
    $params[':search_order'] = $searchTerm;
    $params[':search_supplier'] = $searchTerm;
    $params[':search_notes'] = $searchTerm;
    $params[':search_product'] = $searchTerm;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$perPage = 20;
$page = max(1, (int) ($_GET['page'] ?? 1));

$summaryStmt = $db->prepare("
    SELECT
        COUNT(DISTINCT po.id) AS orders_count,
        COALESCE(SUM(po.total_amount), 0) AS total_amount,
        COALESCE(SUM(po.amount_paid), 0) AS total_paid,
        COALESCE(SUM(po.total_amount - po.amount_paid), 0) AS outstanding
    FROM purchase_orders po
    INNER JOIN suppliers s ON s.id = po.supplier_id
    LEFT JOIN warehouses w ON w.id = po.warehouse_id
    {$whereSql}
");
$summaryStmt->execute($params);
$summary = $summaryStmt->fetch() ?: [
    'orders_count' => 0,
    'total_amount' => 0,
    'total_paid' => 0,
    'outstanding' => 0
];

$totalRows = (int) $summary['orders_count'];
$totalPages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$query = "
    SELECT po.*,
           s.name AS supplier_name,
           u.full_name AS user_full_name,
           w.name AS warehouse_name,
           COALESCE(SUM(pi.quantity), 0) AS items_quantity,
           COUNT(pi.id) AS items_count
    FROM purchase_orders po
    INNER JOIN suppliers s ON s.id = po.supplier_id
    INNER JOIN users u ON u.id = po.user_id
    LEFT JOIN warehouses w ON w.id = po.warehouse_id
    LEFT JOIN purchase_items pi ON pi.purchase_order_id = po.id
    {$whereSql}
    GROUP BY po.id, s.name, u.full_name, w.name
    ORDER BY po.order_date DESC, po.created_at DESC
    LIMIT :limit OFFSET :offset
";

$stmt = $db->prepare($query);
foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$orders = $stmt->fetchAll();

$suppliersStmt = $db->query('SELECT id, name FROM suppliers ORDER BY name ASC');
$suppliers = $suppliersStmt->fetchAll();

$statusLabels = [
    'pending' => 'قيد السداد',
    'partial' => 'سداد جزئي',
    'paid' => 'مدفوعة'
];

$paginationParams = [
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'status' => $statusFilter,
    'supplier_id' => $supplierFilter ?: null,
    'warehouse_id' => $warehouseFilter ?: null,
    'product_id' => $productFilter ?: null,
    'user_id' => $userFilter ?: null,
    'q' => $search
];
$paginationParams = array_filter($paginationParams, static fn($value) => $value !== null && $value !== '' && $value !== 0);
$paginationBase = $baseUrl . '/purchases.php';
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
    'status' => $statusFilter,
    'supplier_id' => $supplierFilter ?: null,
    'warehouse_id' => $warehouseFilter ?: null,
    'product_id' => $productFilter ?: null,
    'user_id' => $userFilter ?: null,
    'q' => $search
];
$filterBaseParams = array_filter($filterBaseParams, static fn($value) => $value !== null && $value !== '' && $value !== 0);
$buildFilterUrl = static function (array $overrides) use ($baseUrl, $filterBaseParams): string {
    $params = array_merge($filterBaseParams, $overrides);
    $params = array_filter($params, static fn($value) => $value !== null && $value !== '' && $value !== 0);
    return $baseUrl . '/purchases.php' . ($params ? '?' . http_build_query($params) : '');
};

$pageTitle = 'فواتير الشراء';
$headerTitle = 'إدارة فواتير الشراء';
$headerSubtitle = 'عرض، تعديل، وحذف فواتير الموردين.';
$activePage = 'purchases';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="purchases-page">
<section class="stats-grid purchases-stats">
    <article class="stat-card stat-card--count">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🧾</span>
            <p class="stat-title">عدد الفواتير</p>
        </div>
        <p class="stat-value"><?= number_format((int) $summary['orders_count']); ?></p>
        <p class="stat-trend">بعد تطبيق عوامل التصفية الحالية</p>
    </article>
    <article class="stat-card stat-card--total">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">📦</span>
            <p class="stat-title">إجمالي قيمة المشتريات</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['total_amount']); ?></p>
        <p class="stat-trend">صافي قيمة الفواتير</p>
    </article>
    <article class="stat-card stat-card--paid">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">✅</span>
            <p class="stat-title">المبالغ المدفوعة</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['total_paid']); ?></p>
        <p class="stat-trend">تشمل السداد الجزئي</p>
    </article>
    <article class="stat-card stat-card--due">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">⏳</span>
            <p class="stat-title">المتبقي على الموردين</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['outstanding']); ?></p>
        <p class="stat-trend">يستحق السداد</p>
    </article>
</section>

<section class="panel purchases-panel">
    <header class="panel-header purchases-panel-header">
        <span>تصفية فواتير الشراء</span>
    </header>
    <div class="panel-body">
        <?php if ($invalidDateLabels): ?>
            <div class="purchases-filter-warning">⚠️ تاريخ غير صحيح في: <?= sanitize(implode('، ', $invalidDateLabels)); ?>. الصيغة الصحيحة: 2024-01-31.</div>
        <?php endif; ?>
        <form method="get" class="purchases-filter-card">
            <div class="purchases-filter-row">
                <div class="purchases-filter-group purchases-filter-search">
                    <label for="q">بحث سريع (فاتورة/مورد/منتج)</label>
                    <input
                        type="text"
                        id="q"
                        name="q"
                        value="<?= sanitize($search); ?>"
                        placeholder="ابحث برقم الفاتورة، اسم المورد، أو المنتج / SKU">
                </div>
                <div class="purchases-filter-group">
                    <label for="date_from">الفترة</label>
                    <div class="purchases-date-range">
                        <input type="date" id="date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
                        <span class="range-sep">—</span>
                        <input type="date" id="date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
                    </div>
                </div>
                <div class="purchases-filter-group">
                    <label for="status">الحالة</label>
                    <select id="status" name="status">
                        <option value="">كل الحالات</option>
                        <?php foreach ($statusLabels as $key => $label): ?>
                            <option value="<?= $key; ?>" <?= $statusFilter === $key ? 'selected' : ''; ?>><?= $label; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="purchases-filter-group purchases-filter-actions">
                    <button type="submit" class="primary-btn">تطبيق</button>
                    <a class="secondary-btn" href="<?= $baseUrl ?>/purchases.php">مسح الكل</a>
                </div>
            </div>

            <div class="purchases-filter-row purchases-filter-row--chips">
                <div class="purchases-filter-chips">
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
                        <a class="purchases-filter-chip <?= $activeRangeKey === $key ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl($overrides); ?>">
                            <?= sanitize($range['label']); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
                <div class="purchases-filter-chips">
                    <span class="chip-label">حالة سريعة</span>
                    <a class="purchases-filter-chip <?= $statusFilter === '' ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['status' => null]); ?>">الكل</a>
                    <?php foreach ($statusLabels as $key => $label): ?>
                        <a class="purchases-filter-chip <?= $statusFilter === $key ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['status' => $key]); ?>">
                            <?= sanitize($label); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <details class="purchases-filter-advanced">
                <summary>فلترة متقدمة</summary>
                <div class="purchases-filter-advanced-body">
                    <div class="filter-item">
                        <label for="supplier_id">المورد</label>
                        <select id="supplier_id" name="supplier_id">
                            <option value="0">كل الموردين</option>
                            <?php foreach ($suppliers as $supplier): ?>
                                <option value="<?= (int) $supplier['id']; ?>" <?= $supplierFilter === (int) $supplier['id'] ? 'selected' : ''; ?>><?= sanitize($supplier['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-item">
                        <label for="product_id">المنتج</label>
                        <select id="product_id" name="product_id">
                            <option value="0">كل المنتجات</option>
                            <?php foreach ($productsList as $product): ?>
                                <option value="<?= (int) $product['id']; ?>" <?= $productFilter === (int) $product['id'] ? 'selected' : ''; ?>><?= sanitize($product['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-item">
                        <label for="warehouse_id">المخزن</label>
                        <select id="warehouse_id" name="warehouse_id">
                            <option value="0">كل المخازن</option>
                            <?php foreach ($warehouses as $warehouse): ?>
                                <option value="<?= (int) $warehouse['id']; ?>" <?= $warehouseFilter === (int) $warehouse['id'] ? 'selected' : ''; ?>><?= sanitize($warehouse['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-item">
                        <label for="user_id">المستخدم</label>
                        <select id="user_id" name="user_id">
                            <option value="0">كل المستخدمين</option>
                            <?php foreach ($usersList as $u): ?>
                                <option value="<?= (int) $u['id']; ?>" <?= $userFilter === (int) $u['id'] ? 'selected' : ''; ?>><?= sanitize($u['full_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </details>
        </form>
    </div>
</section>

<section class="panel purchases-panel">
    <header class="panel-header">فواتير الشراء</header>
    <div class="panel-body">
        <div class="table-wrapper purchase-table-wrapper">
            <table class="purchase-table">
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>رقم الفاتورة</th>
                        <th>المورد</th>
                        <th>المخزن</th>
                        <th>البنود</th>
                        <th>إجمالي الكمية</th>
                        <th>الإجمالي</th>
                        <th>المسدّد</th>
                        <th>المتبقي</th>
                        <th>الحالة</th>
                        <th>المسؤول</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$orders): ?>
                        <tr class="empty-state">
                            <td colspan="12">لا توجد فواتير مطابقة للمعايير المحددة.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($orders as $order): ?>
                            <?php
                                $outstanding = (float) $order['total_amount'] - (float) $order['amount_paid'];
                                if ($outstanding < 0) {
                                    $outstanding = 0;
                                }
                                $statusKey = $order['payment_status'];
                                $statusLabel = $statusLabels[$statusKey] ?? $statusKey;
                                $statusClass = 'status-' . $statusKey;
                                $outstandingClass = $outstanding > 0 ? 'amount-due' : 'amount-ok';
                            ?>
                            <tr>
                                <td data-label="التاريخ"><?= sanitize($order['order_date']); ?></td>
                                <td data-label="رقم الفاتورة"><span class="order-number"><?= sanitize($order['order_number']); ?></span></td>
                                <td data-label="المورد"><a href="<?= $baseUrl ?>/supplier.php?id=<?= (int) $order['supplier_id']; ?>"><?= sanitize($order['supplier_name']); ?></a></td>
                                <td data-label="المخزن"><?= sanitize($order['warehouse_name'] ?? '—'); ?></td>
                                <td data-label="البنود"><span class="pill"><?= number_format((int) $order['items_count']); ?></span></td>
                                <td data-label="إجمالي الكمية"><span class="pill pill-muted"><?= number_format($order['items_quantity'], 2); ?></span></td>
                                <td data-label="الإجمالي" class="cell-amount"><?= format_currency((float) $order['total_amount']); ?></td>
                                <td data-label="المسدّد" class="cell-amount"><?= format_currency((float) $order['amount_paid']); ?></td>
                                <td data-label="المتبقي" class="cell-amount <?= $outstandingClass; ?>"><?= format_currency($outstanding); ?></td>
                                <td data-label="الحالة"><span class="status-pill <?= $statusClass; ?>"><?= $statusLabel; ?></span></td>
                                <td data-label="المسؤول"><?= sanitize($order['user_full_name']); ?></td>
                                <td data-label="الإجراءات">
                                    <div class="table-actions purchases-actions">
                                        <?php if (user_can('purchases.manage')): ?>
                                        <a class="action-btn action-view" href="<?= $baseUrl ?>/purchase_edit.php?id=<?= (int) $order['id']; ?>">عرض/تعديل</a>
                                        <button type="button" class="action-btn action-edit open-payment-modal" data-order-id="<?= (int) $order['id']; ?>" data-order-number="<?= sanitize($order['order_number']); ?>" data-total-amount="<?= (float) $order['total_amount']; ?>" data-paid-amount="<?= (float) $order['amount_paid']; ?>">تسجيل سداد</button>
                                        <button type="button" class="action-btn action-delete open-delete-modal"
                                                data-delete-url="<?= $baseUrl ?>/purchases.php"
                                                data-item-id="<?= (int) $order['id'] ?>"
                                                data-item-name="فاتورة الشراء رقم <?= sanitize($order['order_number']) ?>">حذف</button>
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
            <div class="purchases-pagination">
                <span class="purchases-pagination-info">صفحة <?= $page; ?> من <?= $totalPages; ?> · <?= number_format($totalRows); ?> فاتورة</span>
                <div class="purchases-pagination-links">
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

<!-- Payment Modal -->
<div id="paymentModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2 id="paymentModalTitle">تسجيل سداد لفاتورة</h2>
        </div>
        <form id="paymentForm" method="post">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="update_status">
                <input type="hidden" name="order_id" id="paymentOrderId">

                <p><strong>إجمالي الفاتورة:</strong> <span id="modalTotalAmount"></span></p>
                <p style="margin-bottom: 20px;"><strong>المتبقي حالياً:</strong> <span id="modalDueAmount"></span></p>

                <div class="grid-two">
                    <div>
                        <label for="paymentAmountPaid">المبلغ المدفوع الجديد</label>
                        <input type="number" id="paymentAmountPaid" name="amount_paid" step="0.01" min="0" required>
                    </div>
                    <div>
                        <label for="paymentCashAccount">الدفع من صندوق</label>
                        <select id="paymentCashAccount" name="cash_account_id">
                            <option value="0">اختر صندوق (اختياري)</option>
                            <?php foreach ($cashAccounts as $account): ?>
                                <option value="<?= (int) $account['id']; ?>"><?= sanitize($account['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn">حفظ السداد</button>
            </div>
        </form>
    </div>
</div>

<!-- Generic Delete Confirmation Modal -->
<div id="deleteConfirmationModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>تأكيد الحذف</h2>
        </div>
        <form id="deleteForm" method="post">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="delete_order">
                <input type="hidden" name="order_id" id="deleteItemId">

                <p>هل أنت متأكد أنك تريد حذف العنصر التالي؟</p>
                <p><strong id="deleteItemName"></strong></p>
                <p class="helper-text">سيتم عكس تأثير الفاتورة على المخزون. لا يمكن التراجع عن هذا الإجراء.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn danger-btn">نعم، قم بالحذف</button>
            </div>
        </form>
    </div>
</div>

</div>

<?php
include __DIR__ . '/includes/layout-end.php';
