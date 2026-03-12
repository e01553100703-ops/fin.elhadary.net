<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('reports.view');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

require_once __DIR__ . '/includes/report_filters.php';

[$purchaseWhere, $purchaseParams] = report_purchase_where($reportFilters, 'po');

$purchasesSummaryStmt = $db->prepare("
    SELECT
        COALESCE(SUM(po.total_amount), 0) AS total_amount,
        COALESCE(SUM(po.amount_paid), 0) AS amount_paid,
        COALESCE(SUM(po.total_amount - po.amount_paid), 0) AS outstanding,
        COUNT(*) AS orders_count,
        COUNT(DISTINCT po.supplier_id) AS suppliers_count
    FROM purchase_orders po
    WHERE {$purchaseWhere}
");
$purchasesSummaryStmt->execute($purchaseParams);
$purchasesSummary = $purchasesSummaryStmt->fetch() ?: [
    'total_amount' => 0,
    'amount_paid' => 0,
    'outstanding' => 0,
    'orders_count' => 0,
    'suppliers_count' => 0
];

$purchasesQuantityStmt = $db->prepare("
    SELECT COALESCE(SUM(pi.quantity), 0) AS total_quantity
    FROM purchase_items pi
    INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
    WHERE {$purchaseWhere}
");
$purchasesQuantityStmt->execute($purchaseParams);
$purchasesQuantity = (float) $purchasesQuantityStmt->fetchColumn();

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

$topPurchasedProductsStmt = $db->prepare("
    SELECT prod.name AS product_name,
           COALESCE(SUM(pi.quantity), 0) AS total_quantity,
           COALESCE(SUM(pi.line_total), 0) AS total_cost
    FROM purchase_items pi
    INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
    INNER JOIN products prod ON prod.id = pi.product_id
    WHERE {$purchaseWhere}
    GROUP BY prod.id
    ORDER BY total_cost DESC
    LIMIT 10
");
$topPurchasedProductsStmt->execute($purchaseParams);
$topPurchasedProducts = $topPurchasedProductsStmt->fetchAll();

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

$totalAmount = (float) ($purchasesSummary['total_amount'] ?? 0);
$totalPaid = (float) ($purchasesSummary['amount_paid'] ?? 0);
$ordersCount = (int) ($purchasesSummary['orders_count'] ?? 0);
$avgOrder = $ordersCount > 0 ? $totalAmount / $ordersCount : 0.0;
$paymentRate = $totalAmount > 0 ? ($totalPaid / $totalAmount) * 100 : 0.0;

$purchaseCards = [
    [
        'title' => 'إجمالي المشتريات',
        'value' => format_currency($totalAmount),
        'trend' => number_format($ordersCount) . ' فاتورة شراء'
    ],
    [
        'title' => 'المدفوع للموردين',
        'value' => format_currency($totalPaid),
        'trend' => number_format($paymentRate, 1) . '% نسبة السداد'
    ],
    [
        'title' => 'المبالغ المتبقية',
        'value' => format_currency((float) $purchasesSummary['outstanding']),
        'trend' => number_format((int) $purchasesSummary['suppliers_count']) . ' مورد متأثر'
    ],
    [
        'title' => 'متوسط قيمة الفاتورة',
        'value' => format_currency($avgOrder),
        'trend' => number_format($purchasesQuantity, 2) . ' وحدات مشتراة'
    ]
];

$pageTitle = 'تقارير المشتريات';
$headerTitle = 'تقارير المشتريات';
$headerSubtitle = 'مراقبة المشتريات والالتزامات تجاه الموردين.';
$bodyClasses = 'reports-page';
$activePage = 'reports_purchases';

include __DIR__ . '/includes/layout-start.php';
include __DIR__ . '/includes/reports_quick_nav.php';
?>

<section class="panel">
    <header class="panel-header">تصفية تقارير المشتريات</header>
    <div class="panel-body">
        <form method="get" class="filters-inline">
            <div class="filter-item">
                <label for="purchase_date_from">من تاريخ</label>
                <input type="date" id="purchase_date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
            </div>
            <div class="filter-item">
                <label for="purchase_date_to">إلى تاريخ</label>
                <input type="date" id="purchase_date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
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
                <label for="purchase_user_id">المستخدم</label>
                <select id="purchase_user_id" name="user_id">
                    <option value="0">كل المستخدمين</option>
                    <?php foreach ($reportFilterLists['users'] as $userOption): ?>
                        <option value="<?= (int) $userOption['id']; ?>" <?= $filterUser === (int) $userOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($userOption['full_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="purchase_warehouse_id">المخزن</label>
                <select id="purchase_warehouse_id" name="warehouse_id">
                    <option value="0">كل المخازن</option>
                    <?php foreach ($reportFilterLists['warehouses'] as $warehouseOption): ?>
                        <option value="<?= (int) $warehouseOption['id']; ?>" <?= $filterWarehouse === (int) $warehouseOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($warehouseOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="primary-btn">تحديث التقارير</button>
                <a class="secondary-btn" href="<?= $baseUrl; ?>/reports_purchases.php">مسح الفلاتر</a>
            </div>
        </form>
    </div>
</section>

<section class="stats-grid">
    <?php foreach ($purchaseCards as $card): ?>
        <article class="stat-card">
            <p class="stat-title"><?= $card['title']; ?></p>
            <p class="stat-value"><?= $card['value']; ?></p>
            <p class="stat-trend"><?= $card['trend']; ?></p>
        </article>
    <?php endforeach; ?>
</section>

<section class="panel">
    <header class="panel-header">أهم الموردين</header>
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
                        <tr class="empty-state"><td colspan="5">لا توجد مشتريات للفترة.</td></tr>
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
                        <th>الإجمالي</th>
                        <th>المدفوع</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$purchasesPerUser): ?>
                        <tr class="empty-state"><td colspan="4">لا توجد عمليات شراء للفترة.</td></tr>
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
    <header class="panel-header">أكثر المنتجات شراءً</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>المنتج</th>
                        <th>الكمية</th>
                        <th>إجمالي التكلفة</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$topPurchasedProducts): ?>
                        <tr class="empty-state"><td colspan="3">لا توجد منتجات.</td></tr>
                    <?php else: ?>
                        <?php foreach ($topPurchasedProducts as $row): ?>
                            <tr>
                                <td><?= sanitize($row['product_name']); ?></td>
                                <td><?= number_format((float) $row['total_quantity'], 2); ?></td>
                                <td><?= format_currency((float) $row['total_cost']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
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
                        <th>الإجمالي</th>
                        <th>المدفوع</th>
                        <th>المستخدم</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$recentPurchases): ?>
                        <tr class="empty-state"><td colspan="6">لا توجد فواتير للفترة.</td></tr>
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
