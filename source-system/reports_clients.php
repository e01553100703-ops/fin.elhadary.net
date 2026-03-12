<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('reports.view');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

require_once __DIR__ . '/includes/report_filters.php';

[$salesWhere, $salesParams] = report_sales_where($reportFilters, 's');

$clientStatsStmt = $db->prepare("
    SELECT
        COUNT(DISTINCT s.client_id) AS active_clients,
        COALESCE(SUM(s.amount - s.amount_paid), 0) AS outstanding_total,
        COALESCE(SUM(s.amount), 0) AS total_amount,
        COALESCE(AVG(s.amount), 0) AS average_invoice
    FROM sales s
    WHERE {$salesWhere}
");
$clientStatsStmt->execute($salesParams);
$clientStats = $clientStatsStmt->fetch() ?: [
    'active_clients' => 0,
    'outstanding_total' => 0,
    'total_amount' => 0,
    'average_invoice' => 0
];

$collectionRate = (float) ($clientStats['total_amount'] ?? 0) > 0
    ? ((float) $clientStats['total_amount'] - (float) $clientStats['outstanding_total']) / (float) $clientStats['total_amount'] * 100
    : 0.0;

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

$clientEngagementStmt = $db->prepare("
    SELECT c.name,
           COUNT(s.id) AS invoices_count,
           COALESCE(SUM(s.amount), 0) AS total_amount,
           MAX(s.sale_date) AS last_sale
    FROM sales s
    INNER JOIN clients c ON c.id = s.client_id
    WHERE {$salesWhere}
    GROUP BY c.id
    ORDER BY last_sale DESC
    LIMIT 15
");
$clientEngagementStmt->execute($salesParams);
$clientEngagement = $clientEngagementStmt->fetchAll();

$clientAgingStmt = $db->prepare("
    SELECT
        SUM(CASE WHEN outstanding <= 0 THEN 1 ELSE 0 END) AS settled,
        SUM(CASE WHEN outstanding BETWEEN 0.01 AND 1000 THEN 1 ELSE 0 END) AS up_to_1k,
        SUM(CASE WHEN outstanding BETWEEN 1000.01 AND 5000 THEN 1 ELSE 0 END) AS up_to_5k,
        SUM(CASE WHEN outstanding > 5000 THEN 1 ELSE 0 END) AS above_5k
    FROM (
        SELECT s.client_id,
               SUM(s.amount - s.amount_paid) AS outstanding
        FROM sales s
        WHERE {$salesWhere}
        GROUP BY s.client_id
    ) agg
");
$clientAgingStmt->execute($salesParams);
$clientAging = $clientAgingStmt->fetch() ?: [
    'settled' => 0,
    'up_to_1k' => 0,
    'up_to_5k' => 0,
    'above_5k' => 0
];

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

$clientCards = [
    [
        'title' => 'العملاء النشطون',
        'value' => number_format((int) $clientStats['active_clients']),
        'trend' => 'تعاملوا خلال الفترة'
    ],
    [
        'title' => 'الرصيد المستحق',
        'value' => format_currency((float) $clientStats['outstanding_total']),
        'trend' => number_format((int) ($clientStats['active_clients'] ?? 0)) . ' عميل مدين'
    ],
    [
        'title' => 'متوسط الفاتورة',
        'value' => format_currency((float) $clientStats['average_invoice']),
        'trend' => 'متوسط حسب المبيعات'
    ],
    [
        'title' => 'معدل التحصيل',
        'value' => number_format($collectionRate, 1) . '%',
        'trend' => format_currency((float) $clientStats['total_amount'])
    ]
];

$pageTitle = 'تقارير العملاء';
$headerTitle = 'تقارير العملاء';
$headerSubtitle = 'تحليل نشاط العملاء والتحصيلات والذمم.';
$bodyClasses = 'reports-page';
$activePage = 'reports_clients';

include __DIR__ . '/includes/layout-start.php';
include __DIR__ . '/includes/reports_quick_nav.php';
?>

<section class="panel">
    <header class="panel-header">تصفية بيانات العملاء</header>
    <div class="panel-body">
        <form method="get" class="filters-inline">
            <div class="filter-item">
                <label for="clients_date_from">من تاريخ</label>
                <input type="date" id="clients_date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
            </div>
            <div class="filter-item">
                <label for="clients_date_to">إلى تاريخ</label>
                <input type="date" id="clients_date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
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
                <label for="clients_user_id">المستخدم</label>
                <select id="clients_user_id" name="user_id">
                    <option value="0">كل الفريق</option>
                    <?php foreach ($reportFilterLists['users'] as $userOption): ?>
                        <option value="<?= (int) $userOption['id']; ?>" <?= $filterUser === (int) $userOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($userOption['full_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="primary-btn">تحديث البيانات</button>
                <a class="secondary-btn" href="<?= $baseUrl; ?>/reports_clients.php">مسح الفلاتر</a>
            </div>
        </form>
    </div>
</section>

<section class="stats-grid">
    <?php foreach ($clientCards as $card): ?>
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
                        <tr class="empty-state"><td colspan="5">لا توجد بيانات.</td></tr>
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
    <header class="panel-header">العملاء حسب آخر تعامل</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>العميل</th>
                        <th>عدد الفواتير</th>
                        <th>الإجمالي</th>
                        <th>آخر عملية</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$clientEngagement): ?>
                        <tr class="empty-state"><td colspan="4">لا توجد بيانات.</td></tr>
                    <?php else: ?>
                        <?php foreach ($clientEngagement as $row): ?>
                            <tr>
                                <td><?= sanitize($row['name']); ?></td>
                                <td><?= number_format((int) $row['invoices_count']); ?></td>
                                <td><?= format_currency((float) $row['total_amount']); ?></td>
                                <td><?= sanitize($row['last_sale']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">تصنيف الذمم</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>الفئة</th>
                        <th>عدد العملاء</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>مسدد بالكامل</td>
                        <td><?= number_format((int) $clientAging['settled']); ?></td>
                    </tr>
                    <tr>
                        <td>حتى 1,000</td>
                        <td><?= number_format((int) $clientAging['up_to_1k']); ?></td>
                    </tr>
                    <tr>
                        <td>حتى 5,000</td>
                        <td><?= number_format((int) $clientAging['up_to_5k']); ?></td>
                    </tr>
                    <tr>
                        <td>أكثر من 5,000</td>
                        <td><?= number_format((int) $clientAging['above_5k']); ?></td>
                    </tr>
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
                        <tr class="empty-state"><td colspan="5">لا توجد سدادات.</td></tr>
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

<?php
include __DIR__ . '/includes/layout-end.php';
