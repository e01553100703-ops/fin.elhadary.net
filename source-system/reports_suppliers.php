<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('reports.view');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

require_once __DIR__ . '/includes/report_filters.php';

[$purchaseWhere, $purchaseParams] = report_purchase_where($reportFilters, 'po');

$supplierStatsStmt = $db->prepare("
    SELECT
        COUNT(DISTINCT po.supplier_id) AS suppliers_count,
        COALESCE(SUM(po.total_amount), 0) AS total_amount,
        COALESCE(SUM(po.total_amount - po.amount_paid), 0) AS outstanding,
        COALESCE(AVG(po.total_amount), 0) AS average_order
    FROM purchase_orders po
    WHERE {$purchaseWhere}
");
$supplierStatsStmt->execute($purchaseParams);
$supplierStats = $supplierStatsStmt->fetch() ?: [
    'suppliers_count' => 0,
    'total_amount' => 0,
    'outstanding' => 0,
    'average_order' => 0
];

$purchasesBySupplierStmt = $db->prepare("
    SELECT s.name,
           COUNT(po.id) AS orders_count,
           COALESCE(SUM(po.total_amount), 0) AS total_amount,
           COALESCE(SUM(po.amount_paid), 0) AS total_paid,
           COALESCE(SUM(po.total_amount - po.amount_paid), 0) AS outstanding
    FROM purchase_orders po
    INNER JOIN suppliers s ON s.id = po.supplier_id
    WHERE {$purchaseWhere}
    GROUP BY s.id
    ORDER BY total_amount DESC
    LIMIT 12
");
$purchasesBySupplierStmt->execute($purchaseParams);
$purchasesBySupplier = $purchasesBySupplierStmt->fetchAll();

$purchasesPerUserStmt = $db->prepare("
    SELECT u.full_name,
           COUNT(po.id) AS purchases_count,
           COALESCE(SUM(po.total_amount), 0) AS total_amount,
           COALESCE(SUM(po.amount_paid), 0) AS total_paid
    FROM purchase_orders po
    INNER JOIN users u ON u.id = po.user_id
    WHERE {$purchaseWhere}
    GROUP BY u.id
    ORDER BY total_amount DESC
    LIMIT 10
");
$purchasesPerUserStmt->execute($purchaseParams);
$purchasesPerUser = $purchasesPerUserStmt->fetchAll();

$supplierAgingStmt = $db->prepare("
    SELECT
        SUM(CASE WHEN outstanding <= 0 THEN 1 ELSE 0 END) AS settled,
        SUM(CASE WHEN outstanding BETWEEN 0.01 AND 1000 THEN 1 ELSE 0 END) AS up_to_1k,
        SUM(CASE WHEN outstanding BETWEEN 1000.01 AND 5000 THEN 1 ELSE 0 END) AS up_to_5k,
        SUM(CASE WHEN outstanding > 5000 THEN 1 ELSE 0 END) AS above_5k
    FROM (
        SELECT po.supplier_id,
               SUM(po.total_amount - po.amount_paid) AS outstanding
        FROM purchase_orders po
        WHERE {$purchaseWhere}
        GROUP BY po.supplier_id
    ) agg
");
$supplierAgingStmt->execute($purchaseParams);
$supplierAging = $supplierAgingStmt->fetch() ?: [
    'settled' => 0,
    'up_to_1k' => 0,
    'up_to_5k' => 0,
    'above_5k' => 0
];

$recentPurchasesStmt = $db->prepare("
    SELECT po.id,
           po.order_number,
           po.order_date,
           po.total_amount,
           po.amount_paid,
           s.name AS supplier_name,
           u.full_name AS user_name
    FROM purchase_orders po
    INNER JOIN suppliers s ON s.id = po.supplier_id
    INNER JOIN users u ON u.id = po.user_id
    WHERE {$purchaseWhere}
    ORDER BY po.order_date DESC, po.id DESC
    LIMIT 12
");
$recentPurchasesStmt->execute($purchaseParams);
$recentPurchases = $recentPurchasesStmt->fetchAll();

$supplierCards = [
    [
        'title' => 'عدد الموردين',
        'value' => number_format((int) $supplierStats['suppliers_count']),
        'trend' => 'تعاملوا خلال الفترة'
    ],
    [
        'title' => 'قيمة المشتريات',
        'value' => format_currency((float) $supplierStats['total_amount']),
        'trend' => 'متوسط ' . format_currency((float) $supplierStats['average_order'])
    ],
    [
        'title' => 'المبالغ المتبقية',
        'value' => format_currency((float) $supplierStats['outstanding']),
        'trend' => 'ذمم لصالح الموردين'
    ],
    [
        'title' => 'أعلى فاتورة',
        'value' => format_currency((float) ($purchasesBySupplier[0]['total_amount'] ?? 0)),
        'trend' => $purchasesBySupplier ? sanitize($purchasesBySupplier[0]['name']) : '—'
    ]
];

$pageTitle = 'تقارير الموردين';
$headerTitle = 'تقارير الموردين';
$headerSubtitle = 'تحليل التزامات الموردين وحجم التعامل.';
$bodyClasses = 'reports-page';
$activePage = 'reports_suppliers';

include __DIR__ . '/includes/layout-start.php';
include __DIR__ . '/includes/reports_quick_nav.php';
?>

<section class="panel">
    <header class="panel-header">تصفية بيانات الموردين</header>
    <div class="panel-body">
        <form method="get" class="filters-inline">
            <div class="filter-item">
                <label for="suppliers_date_from">من تاريخ</label>
                <input type="date" id="suppliers_date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
            </div>
            <div class="filter-item">
                <label for="suppliers_date_to">إلى تاريخ</label>
                <input type="date" id="suppliers_date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
            </div>
            <div class="filter-item">
                <label for="supplier_id">المورد</label>
                <select id="supplier_id" name="supplier_id">
                    <option value="0">كل الموردين</option>
                    <?php foreach ($reportFilterLists['suppliers'] as $supplierOption): ?>
                        <option value="<?= (int) $supplierOption['id']; ?>" <?= $filterSupplier === (int) $supplierOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($supplierOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="suppliers_user_id">المستخدم</label>
                <select id="suppliers_user_id" name="user_id">
                    <option value="0">كل المستخدمين</option>
                    <?php foreach ($reportFilterLists['users'] as $userOption): ?>
                        <option value="<?= (int) $userOption['id']; ?>" <?= $filterUser === (int) $userOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($userOption['full_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="suppliers_warehouse_id">المخزن</label>
                <select id="suppliers_warehouse_id" name="warehouse_id">
                    <option value="0">كل المخازن</option>
                    <?php foreach ($reportFilterLists['warehouses'] as $warehouseOption): ?>
                        <option value="<?= (int) $warehouseOption['id']; ?>" <?= $filterWarehouse === (int) $warehouseOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($warehouseOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="primary-btn">تحديث البيانات</button>
                <a class="secondary-btn" href="<?= $baseUrl; ?>/reports_suppliers.php">مسح الفلاتر</a>
            </div>
        </form>
    </div>
</section>

<section class="stats-grid">
    <?php foreach ($supplierCards as $card): ?>
        <article class="stat-card">
            <p class="stat-title"><?= $card['title']; ?></p>
            <p class="stat-value"><?= $card['value']; ?></p>
            <p class="stat-trend"><?= $card['trend']; ?></p>
        </article>
    <?php endforeach; ?>
</section>

<section class="panel">
    <header class="panel-header">أفضل الموردين</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>المورد</th>
                        <th>عدد الفواتير</th>
                        <th>الإجمالي</th>
                        <th>المدفوع</th>
                        <th>المتبقي</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$purchasesBySupplier): ?>
                        <tr class="empty-state"><td colspan="5">لا توجد بيانات.</td></tr>
                    <?php else: ?>
                        <?php foreach ($purchasesBySupplier as $row): ?>
                            <tr>
                                <td><?= sanitize($row['name']); ?></td>
                                <td><?= number_format((int) $row['orders_count']); ?></td>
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
    <header class="panel-header">المشتريات حسب المستخدم</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>المستخدم</th>
                        <th>عدد العمليات</th>
                        <th>القيمة</th>
                        <th>المدفوع</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$purchasesPerUser): ?>
                        <tr class="empty-state"><td colspan="4">لا توجد بيانات.</td></tr>
                    <?php else: ?>
                        <?php foreach ($purchasesPerUser as $row): ?>
                            <tr>
                                <td><?= sanitize($row['full_name']); ?></td>
                                <td><?= number_format((int) $row['purchases_count']); ?></td>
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
    <header class="panel-header">تصنيف الذمم للموردين</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>الفئة</th>
                        <th>عدد الموردين</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>مسدد بالكامل</td>
                        <td><?= number_format((int) $supplierAging['settled']); ?></td>
                    </tr>
                    <tr>
                        <td>حتى 1,000</td>
                        <td><?= number_format((int) $supplierAging['up_to_1k']); ?></td>
                    </tr>
                    <tr>
                        <td>حتى 5,000</td>
                        <td><?= number_format((int) $supplierAging['up_to_5k']); ?></td>
                    </tr>
                    <tr>
                        <td>أكثر من 5,000</td>
                        <td><?= number_format((int) $supplierAging['above_5k']); ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">أحدث فواتير الشراء</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>التاريخ</th>
                        <th>المورد</th>
                        <th>القيمة</th>
                        <th>المدفوع</th>
                        <th>المستخدم</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$recentPurchases): ?>
                        <tr class="empty-state"><td colspan="6">لا توجد بيانات.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentPurchases as $purchase): ?>
                            <tr>
                                <td><?= $purchase['order_number'] ? sanitize($purchase['order_number']) : '#' . (int) $purchase['id']; ?></td>
                                <td><?= sanitize($purchase['order_date']); ?></td>
                                <td><?= sanitize($purchase['supplier_name']); ?></td>
                                <td><?= format_currency((float) $purchase['total_amount']); ?></td>
                                <td><?= format_currency((float) $purchase['amount_paid']); ?></td>
                                <td><?= sanitize($purchase['user_name']); ?></td>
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
