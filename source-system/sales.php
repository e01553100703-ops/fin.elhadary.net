<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/purchase-utils.php';

require_login();
require_permission('sales.view');

if (!function_exists('sale_inventory_payload_from_rows')) {
    function sale_inventory_payload_from_rows(array $rows): array
    {
        $payload = [];
        foreach ($rows as $row) {
            $quantity = (float) ($row['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }
            $unitPrice = (float) ($row['unit_cost'] ?? ($row['unit_price'] ?? 0));
            $payload[] = [
                'product_id' => (int) $row['product_id'],
                'quantity' => $quantity,
                'unit_cost' => $unitPrice,
                'line_total' => (float) ($row['line_total'] ?? ($quantity * $unitPrice)),
                'description' => $row['description'] ?? null
            ];
        }

        return $payload;
    }
}

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');
$isAdmin = has_role('admin');

$statusOptions = [
    'pending' => 'قيد السداد',
    'partial' => 'سداد جزئي',
    'paid' => 'مدفوعة بالكامل'
];

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. حاول مرة أخرى.');
        redirect('sales.php');
    }

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'delete':
                if (!user_can(['sales.delete', 'sales.manage'])) {
                    throw new RuntimeException('ليست لديك الصلاحية لحذف فواتير البيع.');
                }
                $saleId = (int) ($_POST['sale_id'] ?? 0);
                if ($saleId <= 0) {
                    throw new RuntimeException('فاتورة البيع المطلوبة غير موجودة.');
                }
                $stmt = $db->prepare('SELECT user_id, cash_transaction_id, inventory_applied FROM sales WHERE id = :id');
                $stmt->execute([':id' => $saleId]);
                $sale = $stmt->fetch();
                if (!$sale) {
                    throw new RuntimeException('فاتورة البيع المطلوبة غير موجودة.');
                }
                try {
                    if (!$db->inTransaction()) {
                        $db->beginTransaction();
                    }

                    if ((int) ($sale['inventory_applied'] ?? 0) === 1) {
                        $itemsStmt = $db->prepare('SELECT product_id, quantity, unit_price, line_total, description FROM sale_items WHERE sale_id = :id');
                        $itemsStmt->execute([':id' => $saleId]);
                        $itemsPayload = sale_inventory_payload_from_rows($itemsStmt->fetchAll());
                        if ($itemsPayload) {
                            purchase_apply_inventory($db, $itemsPayload, +1, [
                                'update_price_on_add' => false
                            ]);
                        }
                    }

                    if (!empty($sale['cash_transaction_id'])) {
                        $db->prepare('DELETE FROM cash_transactions WHERE id = :id')->execute([':id' => $sale['cash_transaction_id']]);
                    }

                    // Delete sale items before deleting the sale itself to avoid foreign key constraint issues
                    $db->prepare('DELETE FROM sale_items WHERE sale_id = :id')->execute([':id' => $saleId]);

                    $db->prepare('DELETE FROM sales WHERE id = :id')->execute([':id' => $saleId]);
                    $db->commit();
                } catch (Throwable $inner) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $inner;
                }
                log_action($user['id'], 'delete', 'sale', $saleId);
                set_flash('success', 'تم حذف فاتورة البيع.');
                break;

            default:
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

    redirect('sales.php');
}

$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$statusFilter = $_GET['status'] ?? '';
$clientFilter = (int) ($_GET['client_id'] ?? 0);
$userFilter = (int) ($_GET['user_id'] ?? 0);
$productIdFilter = (int) ($_GET['product_id'] ?? 0);
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$clientQuery = trim((string) ($_GET['client_query'] ?? ''));
$productQuery = trim((string) ($_GET['product_query'] ?? ''));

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

$perPage = 20;
$page = max(1, (int) ($_GET['page'] ?? 1));

$where = [];
$params = [];

if ($validDate($dateFrom) && $validDate($dateTo)) {
    if ($dateFrom > $dateTo) {
        [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
    }
    $where[] = 's.sale_date BETWEEN :date_from AND :date_to';
    $params[':date_from'] = $dateFrom;
    $params[':date_to'] = $dateTo;
} elseif ($validDate($dateFrom)) {
    $where[] = 's.sale_date >= :date_from';
    $params[':date_from'] = $dateFrom;
} elseif ($validDate($dateTo)) {
    $where[] = 's.sale_date <= :date_to';
    $params[':date_to'] = $dateTo;
}

if ($statusFilter && array_key_exists($statusFilter, $statusOptions)) {
    $where[] = 's.status = :status';
    $params[':status'] = $statusFilter;
}

if ($clientFilter > 0) {
    $where[] = 's.client_id = :client_id';
    $params[':client_id'] = $clientFilter;
}

if ($clientQuery !== '') {
    $where[] = '(c.name LIKE :client_query OR c.id = :client_query_id)';
    $params[':client_query'] = '%' . $clientQuery . '%';
    $params[':client_query_id'] = ctype_digit($clientQuery) ? (int) $clientQuery : -1;
}

if ($productQuery !== '') {
    $where[] = "EXISTS (
        SELECT 1 FROM sale_items si2
        INNER JOIN products p2 ON p2.id = si2.product_id
        WHERE si2.sale_id = s.id
          AND (p2.name LIKE :product_query_name OR p2.sku LIKE :product_query_sku)
    )";
    $params[':product_query_name'] = '%' . $productQuery . '%';
    $params[':product_query_sku'] = '%' . $productQuery . '%';
}

if ($productIdFilter > 0) {
    $where[] = "EXISTS (
        SELECT 1 FROM sale_items si3
        WHERE si3.sale_id = s.id
          AND si3.product_id = :product_id
    )";
    $params[':product_id'] = $productIdFilter;
}

if ($searchQuery !== '') {
    $where[] = "(c.name LIKE :search_query_name OR c.id = :search_query_id OR EXISTS (
        SELECT 1 FROM sale_items si4
        INNER JOIN products p4 ON p4.id = si4.product_id
        WHERE si4.sale_id = s.id
          AND (p4.name LIKE :search_query_product OR p4.sku LIKE :search_query_sku)
    ))";
    $params[':search_query_name'] = '%' . $searchQuery . '%';
    $params[':search_query_id'] = ctype_digit($searchQuery) ? (int) $searchQuery : -1;
    $params[':search_query_product'] = '%' . $searchQuery . '%';
    $params[':search_query_sku'] = '%' . $searchQuery . '%';
}

if ($userFilter > 0) {
    $where[] = 's.user_id = :user_id';
    $params[':user_id'] = $userFilter;
} elseif (!$isAdmin) {
    $where[] = 's.user_id = :current_user';
    $params[':current_user'] = $user['id'];
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$countStmt = $db->prepare("
    SELECT COUNT(DISTINCT s.id)
    FROM sales s
    INNER JOIN clients c ON c.id = s.client_id
    INNER JOIN users u ON u.id = s.user_id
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

$salesStmt = $db->prepare("
    SELECT s.*, c.name AS client_name, u.full_name AS user_name, COALESCE(COUNT(si.id), 0) AS items_count
    FROM sales s
    INNER JOIN clients c ON c.id = s.client_id
    INNER JOIN users u ON u.id = s.user_id
    LEFT JOIN sale_items si ON si.sale_id = s.id
    {$whereSql}
    GROUP BY s.id, c.name, u.full_name
    ORDER BY s.sale_date DESC, s.created_at DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $key => $value) {
    $salesStmt->bindValue($key, $value);
}
$salesStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$salesStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$salesStmt->execute();
$sales = $salesStmt->fetchAll();

$summaryStmt = $db->prepare("
    SELECT
        COALESCE(SUM(s.amount), 0) AS total_amount,
        COALESCE(SUM(s.amount_paid), 0) AS total_paid,
        COALESCE(SUM(s.amount - s.amount_paid), 0) AS outstanding
    FROM sales s
    INNER JOIN clients c ON c.id = s.client_id
    {$whereSql}
");
$summaryStmt->execute($params);
$summary = $summaryStmt->fetch() ?: [
    'total_amount' => 0,
    'total_paid' => 0,
    'outstanding' => 0
];

$clientsStmt = $db->query('SELECT id, name FROM clients ORDER BY name ASC');
$clients = $clientsStmt->fetchAll();

$usersStmt = $db->query('SELECT id, full_name FROM users ORDER BY full_name ASC');
$usersList = $usersStmt->fetchAll();
$productsList = $db->query('SELECT id, name FROM products ORDER BY name ASC')->fetchAll();

$paginationParams = [
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'status' => $statusFilter,
    'client_id' => $clientFilter ?: null,
    'user_id' => $userFilter ?: null,
    'product_id' => $productIdFilter ?: null,
    'q' => $searchQuery,
    'client_query' => $clientQuery,
    'product_query' => $productQuery
];
$paginationParams = array_filter($paginationParams, static fn($value) => $value !== null && $value !== '' && $value !== 0);
$paginationBase = $baseUrl . '/sales.php';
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
    'client_id' => $clientFilter ?: null,
    'user_id' => $userFilter ?: null,
    'product_id' => $productIdFilter ?: null,
    'q' => $searchQuery,
    'client_query' => $clientQuery,
    'product_query' => $productQuery
];
$filterBaseParams = array_filter($filterBaseParams, static fn($value) => $value !== null && $value !== '' && $value !== 0);
$buildFilterUrl = static function (array $overrides) use ($baseUrl, $filterBaseParams): string {
    $params = array_merge($filterBaseParams, $overrides);
    $params = array_filter($params, static fn($value) => $value !== null && $value !== '' && $value !== 0);
    return $baseUrl . '/sales.php' . ($params ? '?' . http_build_query($params) : '');
};

$pageTitle = 'فواتير البيع';
$headerTitle = 'إدارة فواتير البيع';
$headerSubtitle = 'متابعة الفواتير والمبالغ المستلمة والمتبقية.';
$activePage = 'sales';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="sales-page">
<section class="stats-grid sales-stats">
    <article class="stat-card stat-card--sales">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🧾</span>
            <p class="stat-title">إجمالي قيمة المبيعات</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['total_amount']); ?></p>
        <p class="stat-trend">خلال الفترة المحددة</p>
    </article>
    <article class="stat-card stat-card--paid">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">✅</span>
            <p class="stat-title">المبالغ المستلمة</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['total_paid']); ?></p>
        <p class="stat-trend">مدفوعات تم تحصيلها</p>
    </article>
    <article class="stat-card stat-card--due">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">⏳</span>
            <p class="stat-title">الرصيد المتبقي</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['outstanding']); ?></p>
        <p class="stat-trend">مبالغ مستحقة على العملاء</p>
    </article>
</section>

<section class="panel sales-panel">
    <header class="panel-header sales-panel-header">
        <span>تصفية فواتير البيع</span>
    </header>
    <div class="panel-body">
        <?php if ($invalidDateLabels): ?>
            <div class="sales-filter-warning">⚠️ تاريخ غير صحيح في: <?= sanitize(implode('، ', $invalidDateLabels)); ?>. الصيغة الصحيحة: 2024-01-31.</div>
        <?php endif; ?>
        <form method="get" class="sales-filter-card">
            <div class="sales-filter-row">
                <div class="sales-filter-group sales-filter-search">
                    <label for="q">بحث سريع (عميل/منتج/كود)</label>
                    <input
                        type="text"
                        id="q"
                        name="q"
                        value="<?= sanitize($searchQuery); ?>"
                        placeholder="ابحث باسم العميل، رقم العميل، أو اسم المنتج / SKU">
                </div>
                <div class="sales-filter-group">
                    <label for="date_from">الفترة</label>
                    <div class="sales-date-range">
                        <input type="date" id="date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
                        <span class="range-sep">—</span>
                        <input type="date" id="date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
                    </div>
                </div>
                <div class="sales-filter-group">
                    <label for="status">الحالة</label>
                    <select id="status" name="status">
                        <option value="">كل الحالات</option>
                        <?php foreach ($statusOptions as $value => $label): ?>
                            <option value="<?= $value; ?>" <?= $statusFilter === $value ? 'selected' : ''; ?>><?= $label; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="sales-filter-group sales-filter-actions">
                    <button type="submit" class="primary-btn">تطبيق</button>
                    <a class="secondary-btn" href="<?= $baseUrl ?>/sales.php">مسح الكل</a>
                </div>
            </div>

            <div class="sales-filter-row sales-filter-row--chips">
                <div class="sales-filter-chips">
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
                        <a class="sales-filter-chip <?= $activeRangeKey === $key ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl($overrides); ?>">
                            <?= sanitize($range['label']); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
                <div class="sales-filter-chips">
                    <span class="chip-label">حالة سريعة</span>
                    <a class="sales-filter-chip <?= $statusFilter === '' ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['status' => null]); ?>">الكل</a>
                    <?php foreach ($statusOptions as $value => $label): ?>
                        <a class="sales-filter-chip <?= $statusFilter === $value ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['status' => $value]); ?>">
                            <?= sanitize($label); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <details class="sales-filter-advanced">
                <summary>فلترة متقدمة</summary>
                <div class="sales-filter-advanced-body">
                    <div class="filter-item">
                        <label for="client_id">العميل</label>
                        <select id="client_id" name="client_id">
                            <option value="0">كل العملاء</option>
                            <?php foreach ($clients as $client): ?>
                                <option value="<?= (int) $client['id']; ?>" <?= $clientFilter === (int) $client['id'] ? 'selected' : ''; ?>><?= sanitize($client['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-item">
                        <label for="client_query">بحث بالاسم أو الرقم</label>
                        <input
                            type="text"
                            id="client_query"
                            name="client_query"
                            value="<?= sanitize($clientQuery); ?>"
                            placeholder="مثال: 12 أو اسم العميل">
                    </div>
                    <div class="filter-item">
                        <label for="product_query">بحث باسم المنتج أو SKU</label>
                        <input
                            type="text"
                            id="product_query"
                            name="product_query"
                            value="<?= sanitize($productQuery); ?>"
                            placeholder="مثال: لابتوب أو SKU">
                    </div>
                    <div class="filter-item">
                        <label for="product_id">اختيار منتج</label>
                        <select id="product_id" name="product_id">
                            <option value="">كل المنتجات</option>
                            <?php foreach ($productsList as $product): ?>
                                <option value="<?= (int) $product['id']; ?>" <?= $productIdFilter === (int) $product['id'] ? 'selected' : ''; ?>>
                                    <?= sanitize($product['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if ($isAdmin): ?>
                        <div class="filter-item">
                            <label for="user_id">المستخدم</label>
                            <select id="user_id" name="user_id">
                                <option value="0">جميع المستخدمين</option>
                                <?php foreach ($usersList as $row): ?>
                                    <option value="<?= (int) $row['id']; ?>" <?= $userFilter === (int) $row['id'] ? 'selected' : ''; ?>><?= sanitize($row['full_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                </div>
            </details>
        </form>
    </div>
</section>

<section class="panel sales-panel">
    <header class="panel-header">فواتير البيع</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table class="sales-table">
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>العميل</th>
                        <th>البنود</th>
                        <th>القيمة</th>
                        <th>المدفوع</th>
                        <th>المتبقي</th>
                        <th>الحالة</th>
                        <th>المستخدم</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$sales): ?>
                        <tr class="empty-state">
                            <td colspan="9">لا توجد فواتير مطابقة للمعايير المحددة.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($sales as $sale): ?>
                            <?php
                                $remaining = (float) $sale['amount'] - (float) $sale['amount_paid'];
                                $remainingClass = 'sale-remaining';
                                if ($remaining > 0.01) {
                                    $remainingClass .= ' sale-remaining--due';
                                } elseif ($remaining < -0.01) {
                                    $remainingClass .= ' sale-remaining--over';
                                }
                                $statusKey = (string) $sale['status'];
                            ?>
                            <tr>
                                <td class="sale-date"><?= sanitize($sale['sale_date']); ?></td>
                                <td><a href="<?= $baseUrl ?>/client.php?id=<?= (int) $sale['client_id']; ?>"><?= sanitize($sale['client_name']); ?></a></td>
                                <td><span class="pill"><?= number_format((int) $sale['items_count']); ?></span></td>
                                <td class="sale-amount"><?= format_currency((float) $sale['amount']); ?></td>
                                <td class="sale-paid"><?= format_currency((float) $sale['amount_paid']); ?></td>
                                <td class="<?= $remainingClass; ?>"><?= format_currency($remaining); ?></td>
                                <td><span class="status-pill status-<?= sanitize($statusKey); ?>"><?= $statusOptions[$statusKey] ?? $statusKey; ?></span></td>
                                <td><?= sanitize($sale['user_name']); ?></td>
                                <td>
                                    <div class="table-actions sales-actions">
                                        <?php if (user_can(['sales.edit', 'sales.manage'])): ?>
                                            <a class="action-btn action-view" href="<?= $baseUrl ?>/sale_edit.php?id=<?= (int) $sale['id']; ?>">تعديل</a>
                                        <?php endif; ?>
                                        <?php if (user_can(['sales.delete', 'sales.manage'])): ?>
                                            <button type="button" class="action-btn action-delete open-delete-modal"
                                                    data-delete-url="<?= $baseUrl ?>/sales.php"
                                                    data-item-id="<?= (int) $sale['id'] ?>"
                                                    data-item-name="فاتورة البيع للعميل <?= sanitize($sale['client_name']) ?>">حذف</button>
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
            <div class="sales-pagination">
                <span class="sales-pagination-info">صفحة <?= $page; ?> من <?= $totalPages; ?> · <?= number_format($totalRows); ?> فاتورة</span>
                <div class="sales-pagination-links">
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
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="sale_id" id="deleteItemId">

                <p>هل أنت متأكد أنك تريد حذف العنصر التالي؟</p>
                <p><strong id="deleteItemName"></strong></p>
                <p class="helper-text">لا يمكن التراجع عن هذا الإجراء.</p>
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

