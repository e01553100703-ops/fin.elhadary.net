<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('reports.view');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

require_once __DIR__ . '/includes/report_filters.php';

[$salesWhere, $salesParams] = report_sales_where($reportFilters, 's');

$salesSummaryStmt = $db->prepare("
    SELECT
        COALESCE(SUM(s.amount), 0) AS total_amount,
        COALESCE(SUM(s.amount_paid), 0) AS total_paid,
        COALESCE(SUM(s.amount - s.amount_paid), 0) AS outstanding,
        COUNT(*) AS sales_count,
        COUNT(DISTINCT s.client_id) AS clients_count
    FROM sales s
    WHERE {$salesWhere}
");
$salesSummaryStmt->execute($salesParams);
$salesSummary = $salesSummaryStmt->fetch() ?: [
    'total_amount' => 0,
    'total_paid' => 0,
    'outstanding' => 0,
    'sales_count' => 0,
    'clients_count' => 0
];

$salesQuantityStmt = $db->prepare("
    SELECT COALESCE(SUM(si.quantity), 0) AS total_quantity
    FROM sale_items si
    INNER JOIN sales s ON s.id = si.sale_id
    WHERE {$salesWhere}
");
$salesQuantityStmt->execute($salesParams);
$salesQuantity = (float) $salesQuantityStmt->fetchColumn();

$salesByClientStmt = $db->prepare("
    SELECT c.name,
           COUNT(s.id) AS invoices_count,
           COALESCE(SUM(s.amount), 0) AS total_amount,
           COALESCE(SUM(s.amount_paid), 0) AS total_paid,
           COALESCE(SUM(s.amount - s.amount_paid), 0) AS outstanding
    FROM sales s
    INNER JOIN clients c ON c.id = s.client_id
    WHERE {$salesWhere}
    GROUP BY c.id
    ORDER BY total_amount DESC
    LIMIT 12
");
$salesByClientStmt->execute($salesParams);
$salesByClient = $salesByClientStmt->fetchAll();

$salesPerUserStmt = $db->prepare("
    SELECT u.full_name,
           COUNT(s.id) AS sales_count,
           COALESCE(SUM(s.amount), 0) AS total_amount,
           COALESCE(SUM(s.amount_paid), 0) AS total_paid
    FROM sales s
    INNER JOIN users u ON u.id = s.user_id
    WHERE {$salesWhere}
    GROUP BY u.id
    ORDER BY total_amount DESC
    LIMIT 10
");
$salesPerUserStmt->execute($salesParams);
$salesPerUser = $salesPerUserStmt->fetchAll();

$topOutstandingClientsStmt = $db->prepare("
    SELECT c.name,
           COALESCE(SUM(s.amount - s.amount_paid), 0) AS outstanding
    FROM sales s
    INNER JOIN clients c ON c.id = s.client_id
    WHERE {$salesWhere}
    GROUP BY c.id
    HAVING outstanding > 0
    ORDER BY outstanding DESC
    LIMIT 10
");
$topOutstandingClientsStmt->execute($salesParams);
$topOutstandingClients = $topOutstandingClientsStmt->fetchAll();

$recentSalesStmt = $db->prepare("
    SELECT s.id,
           s.sale_date,
           s.amount,
           s.amount_paid,
           c.name AS client_name,
           u.full_name AS user_name
    FROM sales s
    INNER JOIN clients c ON c.id = s.client_id
    INNER JOIN users u ON u.id = s.user_id
    WHERE {$salesWhere}
    ORDER BY s.sale_date DESC, s.id DESC
    LIMIT 12
");
$recentSalesStmt->execute($salesParams);
$recentSales = $recentSalesStmt->fetchAll();

$clientPaymentsWhere = 'cp.payment_date BETWEEN :date_from AND :date_to';
$clientPaymentsParams = [
    ':date_from' => $dateFrom,
    ':date_to' => $dateTo
];
if ($filterClient) {
    $clientPaymentsWhere .= ' AND cp.client_id = :payment_client_id';
    $clientPaymentsParams[':payment_client_id'] = $filterClient;
}
if ($filterUser) {
    $clientPaymentsWhere .= ' AND cp.user_id = :payment_user_id';
    $clientPaymentsParams[':payment_user_id'] = $filterUser;
}
$recentClientPaymentsStmt = $db->prepare("
    SELECT cp.payment_date,
           cp.amount,
           cp.notes,
           c.name AS client_name,
           u.full_name AS user_name
    FROM client_payments cp
    INNER JOIN clients c ON c.id = cp.client_id
    INNER JOIN users u ON u.id = cp.user_id
    WHERE {$clientPaymentsWhere}
    ORDER BY cp.payment_date DESC, cp.id DESC
    LIMIT 12
");
$recentClientPaymentsStmt->execute($clientPaymentsParams);
$recentClientPayments = $recentClientPaymentsStmt->fetchAll();

$totalSalesAmount = (float) ($salesSummary['total_amount'] ?? 0);
$totalPaid = (float) ($salesSummary['total_paid'] ?? 0);
$salesCount = (int) ($salesSummary['sales_count'] ?? 0);
$avgInvoice = $salesCount > 0 ? $totalSalesAmount / $salesCount : 0.0;
$collectionRate = $totalSalesAmount > 0 ? ($totalPaid / $totalSalesAmount) * 100 : 0.0;
$salesCards = [
    [
        'title' => 'إجمالي المبيعات',
        'value' => format_currency($totalSalesAmount),
        'trend' => number_format($salesCount) . ' فاتورة'
    ],
    [
        'title' => 'المبالغ المحصلة',
        'value' => format_currency($totalPaid),
        'trend' => number_format($collectionRate, 1) . '% معدل التحصيل'
    ],
    [
        'title' => 'المبالغ المتبقية',
        'value' => format_currency((float) $salesSummary['outstanding']),
        'trend' => number_format((int) $salesSummary['clients_count']) . ' عميل مدين'
    ],
    [
        'title' => 'متوسط قيمة الفاتورة',
        'value' => format_currency($avgInvoice),
        'trend' => number_format($salesQuantity, 2) . ' وحدات مباعة'
    ]
];

$pageTitle = 'تقارير المبيعات';
$headerTitle = 'تقارير المبيعات';
$headerSubtitle = 'قياس أداء فريق المبيعات والذمم المدينة خلال الفترة المحددة.';
$bodyClasses = 'reports-page';
$activePage = 'reports_sales';

include __DIR__ . '/includes/layout-start.php';
include __DIR__ . '/includes/reports_quick_nav.php';
?>

<section class="panel">
    <header class="panel-header">تصفية تقارير المبيعات</header>
    <div class="panel-body">
        <form method="get" class="filters-inline">
            <div class="filter-item">
                <label for="sales_date_from">من تاريخ</label>
                <input type="date" id="sales_date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
            </div>
            <div class="filter-item">
                <label for="sales_date_to">إلى تاريخ</label>
                <input type="date" id="sales_date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
            </div>
            <div class="filter-item">
                <label for="client_id">العميل</label>
                <select id="client_id" name="client_id">
                    <option value="0">كل العملاء</option>
                    <?php foreach ($reportFilterLists['clients'] as $clientOption): ?>
                        <option value="<?= (int) $clientOption['id']; ?>" <?= $filterClient === (int) $clientOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($clientOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="sales_user_id">المستخدم</label>
                <select id="sales_user_id" name="user_id">
                    <option value="0">كل المستخدمين</option>
                    <?php foreach ($reportFilterLists['users'] as $userOption): ?>
                        <option value="<?= (int) $userOption['id']; ?>" <?= $filterUser === (int) $userOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($userOption['full_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="sales_warehouse_id">المخزن</label>
                <select id="sales_warehouse_id" name="warehouse_id">
                    <option value="0">كل المخازن</option>
                    <?php foreach ($reportFilterLists['warehouses'] as $warehouseOption): ?>
                        <option value="<?= (int) $warehouseOption['id']; ?>" <?= $filterWarehouse === (int) $warehouseOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($warehouseOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="sales_account_id">الحساب النقدي</label>
                <select id="sales_account_id" name="account_id">
                    <option value="0">كل الحسابات</option>
                    <?php foreach ($reportFilterLists['accounts'] as $accountOption): ?>
                        <option value="<?= (int) $accountOption['id']; ?>" <?= $filterAccount === (int) $accountOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($accountOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="primary-btn">تحديث التقارير</button>
                <a class="secondary-btn" href="<?= $baseUrl; ?>/reports_sales.php">مسح الفلاتر</a>
            </div>
        </form>
    </div>
</section>

<section class="stats-grid">
    <?php foreach ($salesCards as $card): ?>
        <article class="stat-card">
            <p class="stat-title"><?= $card['title']; ?></p>
            <p class="stat-value"><?= $card['value']; ?></p>
            <p class="stat-trend"><?= $card['trend']; ?></p>
        </article>
    <?php endforeach; ?>
</section>

<section class="panel">
    <header class="panel-header">أفضل العملاء</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>العميل</th>
                        <th>عدد الفواتير</th>
                        <th>الإجمالي</th>
                        <th>المحصل</th>
                        <th>المتبقي</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$salesByClient): ?>
                        <tr class="empty-state"><td colspan="5">لا توجد بيانات عملاء للفترة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($salesByClient as $row): ?>
                            <tr>
                                <td><?= sanitize($row['name']); ?></td>
                                <td><?= number_format((int) $row['invoices_count']); ?></td>
                                <td><?= format_currency((float) $row['total_amount']); ?></td>
                                <td><?= format_currency((float) $row['total_paid']); ?></td>
                                <td><?= format_currency((float) $row['outstanding']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">أداء فريق المبيعات</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>المستخدم</th>
                        <th>عدد الصفقات</th>
                        <th>الإجمالي</th>
                        <th>المحصل</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$salesPerUser): ?>
                        <tr class="empty-state"><td colspan="4">لا توجد عمليات بيع للفترة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($salesPerUser as $row): ?>
                            <tr>
                                <td><?= sanitize($row['full_name']); ?></td>
                                <td><?= number_format((int) $row['sales_count']); ?></td>
                                <td><?= format_currency((float) $row['total_amount']); ?></td>
                                <td><?= format_currency((float) $row['total_paid']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">أعلى العملاء مديونية</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>العميل</th>
                        <th>الرصيد المتبقي</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$topOutstandingClients): ?>
                        <tr class="empty-state"><td colspan="2">لا توجد أرصدة مدينة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($topOutstandingClients as $row): ?>
                            <tr>
                                <td><?= sanitize($row['name']); ?></td>
                                <td><?= format_currency((float) $row['outstanding']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">سدادات العملاء الأخيرة</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>العميل</th>
                        <th>المبلغ</th>
                        <th>الملاحظات</th>
                        <th>المستخدم</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$recentClientPayments): ?>
                        <tr class="empty-state"><td colspan="5">لا توجد سدادات خلال الفترة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentClientPayments as $payment): ?>
                            <tr>
                                <td><?= sanitize($payment['payment_date']); ?></td>
                                <td><?= sanitize($payment['client_name']); ?></td>
                                <td><?= format_currency((float) $payment['amount']); ?></td>
                                <td><?= sanitize($payment['notes'] ?? '—'); ?></td>
                                <td><?= sanitize($payment['user_name']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">أحدث فواتير البيع</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>التاريخ</th>
                        <th>العميل</th>
                        <th>القيمة</th>
                        <th>المحصل</th>
                        <th>المستخدم</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$recentSales): ?>
                        <tr class="empty-state"><td colspan="6">لا توجد فواتير خلال الفترة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentSales as $sale): ?>
                            <tr>
                                <td>#<?= (int) $sale['id']; ?></td>
                                <td><?= sanitize($sale['sale_date']); ?></td>
                                <td><?= sanitize($sale['client_name']); ?></td>
                                <td><?= format_currency((float) $sale['amount']); ?></td>
                                <td><?= format_currency((float) $sale['amount_paid']); ?></td>
                                <td><?= sanitize($sale['user_name']); ?></td>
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
