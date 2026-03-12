<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('reports.view');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

require_once __DIR__ . '/includes/report_filters.php';

[$salesWhere, $salesParams] = report_sales_where($reportFilters, 's');
[$purchaseWhere, $purchaseParams] = report_purchase_where($reportFilters, 'po');
[$salesWhereProfit, $salesProfitParams] = report_sales_where($reportFilters, 's', 'prod_sales');
[$purchaseWhereProfit, $purchaseProfitParams] = report_purchase_where($reportFilters, 'po', 'prod_purch');

$productId = isset($_GET['product_id']) ? (int) $_GET['product_id'] : 0;
$productsList = $db->query('SELECT id, name FROM products ORDER BY name ASC')->fetchAll();

$salesProductCondition = '';
$salesParamsWithProduct = $salesParams;
if ($productId > 0) {
    $salesProductCondition = ' AND si.product_id = :product_filter_sales';
    $salesParamsWithProduct[':product_filter_sales'] = $productId;
}

$purchaseProductCondition = '';
$purchaseParamsWithProduct = $purchaseParams;
if ($productId > 0) {
    $purchaseProductCondition = ' AND pi.product_id = :product_filter_purchase';
    $purchaseParamsWithProduct[':product_filter_purchase'] = $productId;
}

$salesProfitProductCondition = '';
$salesProfitParamsWithProduct = $salesProfitParams;
if ($productId > 0) {
    $salesProfitProductCondition = ' AND si.product_id = :product_filter_sales_profit';
    $salesProfitParamsWithProduct[':product_filter_sales_profit'] = $productId;
}

$purchaseProfitProductCondition = '';
$purchaseProfitParamsWithProduct = $purchaseProfitParams;
if ($productId > 0) {
    $purchaseProfitProductCondition = ' AND pi.product_id = :product_filter_purchase_profit';
    $purchaseProfitParamsWithProduct[':product_filter_purchase_profit'] = $productId;
}

$salesProfitWhereClause = $salesWhereProfit . ($salesProfitProductCondition !== '' ? " {$salesProfitProductCondition}" : '');
$purchaseProfitWhereClause = $purchaseWhereProfit . ($purchaseProfitProductCondition !== '' ? " {$purchaseProfitProductCondition}" : '');

$purchaseVolumeStmt = $db->prepare("
    SELECT
        COALESCE(SUM(pi.quantity), 0) AS total_quantity,
        COALESCE(SUM(pi.line_total), 0) AS total_value
    FROM purchase_items pi
    INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
    WHERE {$purchaseWhere} {$purchaseProductCondition}
");
$purchaseVolumeStmt->execute($purchaseParamsWithProduct);
$purchaseVolume = $purchaseVolumeStmt->fetch() ?: ['total_quantity' => 0, 'total_value' => 0];

$salesVolumeStmt = $db->prepare("
    SELECT
        COALESCE(SUM(si.quantity), 0) AS total_quantity,
        COALESCE(SUM(si.line_total), 0) AS total_value
    FROM sale_items si
    INNER JOIN sales s ON s.id = si.sale_id
    WHERE {$salesWhere} {$salesProductCondition}
");
$salesVolumeStmt->execute($salesParamsWithProduct);
$salesVolume = $salesVolumeStmt->fetch() ?: ['total_quantity' => 0, 'total_value' => 0];

$topSoldProductsStmt = $db->prepare("
    SELECT prod.name AS product_name,
           COALESCE(SUM(si.quantity), 0) AS total_quantity,
           COALESCE(SUM(si.line_total), 0) AS total_revenue
    FROM sale_items si
    INNER JOIN sales s ON s.id = si.sale_id
    INNER JOIN products prod ON prod.id = si.product_id
    WHERE {$salesWhere} {$salesProductCondition}
    GROUP BY prod.id
    ORDER BY total_revenue DESC
    LIMIT 10
");
$topSoldProductsStmt->execute($salesParamsWithProduct);
$topSoldProducts = $topSoldProductsStmt->fetchAll();

$topPurchasedProductsStmt = $db->prepare("
    SELECT prod.name AS product_name,
           COALESCE(SUM(pi.quantity), 0) AS total_quantity,
           COALESCE(SUM(pi.line_total), 0) AS total_cost
    FROM purchase_items pi
    INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
    INNER JOIN products prod ON prod.id = pi.product_id
    WHERE {$purchaseWhere} {$purchaseProductCondition}
    GROUP BY prod.id
    ORDER BY total_cost DESC
    LIMIT 10
");
$topPurchasedProductsStmt->execute($purchaseParamsWithProduct);
$topPurchasedProducts = $topPurchasedProductsStmt->fetchAll();

$productProfitabilitySql = "
    SELECT prod.id,
           prod.name,
           COALESCE(sa.sale_qty, 0) AS sale_qty,
           COALESCE(sa.sale_value, 0) AS sale_value,
           COALESCE(pa.purchase_qty, 0) AS purchase_qty,
           COALESCE(pa.purchase_value, 0) AS purchase_value
    FROM products prod
    LEFT JOIN (
        SELECT si.product_id,
               COALESCE(SUM(si.quantity), 0) AS sale_qty,
               COALESCE(SUM(si.line_total), 0) AS sale_value
        FROM sale_items si
        INNER JOIN sales s ON s.id = si.sale_id
        WHERE {$salesProfitWhereClause}
        GROUP BY si.product_id
    ) sa ON sa.product_id = prod.id
    LEFT JOIN (
        SELECT pi.product_id,
               COALESCE(SUM(pi.quantity), 0) AS purchase_qty,
               COALESCE(SUM(pi.line_total), 0) AS purchase_value
        FROM purchase_items pi
        INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
        WHERE {$purchaseProfitWhereClause}
        GROUP BY pi.product_id
    ) pa ON pa.product_id = prod.id
    WHERE COALESCE(sa.sale_qty, 0) > 0 OR COALESCE(pa.purchase_qty, 0) > 0
    ORDER BY COALESCE(sa.sale_value, 0) DESC
    LIMIT 25
";
$productProfitabilityStmt = $db->prepare($productProfitabilitySql);
$productProfitabilityStmt->execute(array_merge($salesProfitParamsWithProduct, $purchaseProfitParamsWithProduct));
$productProfitability = $productProfitabilityStmt->fetchAll();

$warehouseSummaryStmt = $db->query("
    SELECT w.name,
           COUNT(prod.id) AS products_count,
           COALESCE(SUM(prod.quantity), 0) AS total_units,
           COALESCE(SUM(prod.quantity * IFNULL(prod.unit_price, 0)), 0) AS stock_value
    FROM warehouses w
    LEFT JOIN products prod ON prod.warehouse_id = w.id
    GROUP BY w.id
    ORDER BY stock_value DESC
");
$warehouseSummary = $warehouseSummaryStmt->fetchAll();

$purchasedQty = (float) ($purchaseVolume['total_quantity'] ?? 0);
$soldQty = (float) ($salesVolume['total_quantity'] ?? 0);
$netMovement = $soldQty - $purchasedQty;
$topProductName = $topSoldProducts[0]['product_name'] ?? null;
$topProductRevenue = $topSoldProducts[0]['total_revenue'] ?? 0;

$productCards = [
    [
        'title' => 'الكميات المشتراة',
        'value' => number_format($purchasedQty, 2),
        'trend' => 'بتكلفة ' . format_currency((float) ($purchaseVolume['total_value'] ?? 0))
    ],
    [
        'title' => 'الكميات المباعة',
        'value' => number_format($soldQty, 2),
        'trend' => 'بإيراد ' . format_currency((float) ($salesVolume['total_value'] ?? 0))
    ],
    [
        'title' => 'صافي حركة المخزون',
        'value' => number_format($netMovement, 2),
        'trend' => $netMovement >= 0 ? 'انخفض المخزون' : 'زاد المخزون'
    ],
    [
        'title' => 'أفضل منتج',
        'value' => $topProductName ? sanitize($topProductName) : '—',
        'trend' => $topProductName ? format_currency((float) $topProductRevenue) . ' مبيعات' : 'لا يوجد بيانات'
    ]
];

$pageTitle = 'تقارير المنتجات';
$headerTitle = 'تقارير المنتجات';
$headerSubtitle = 'تحليل أداء المنتجات عبر المبيعات، والمشتريات، والمخزون.';
$bodyClasses = 'reports-page';
$activePage = 'reports_products';

include __DIR__ . '/includes/layout-start.php';
include __DIR__ . '/includes/reports_quick_nav.php';
?>

<section class="panel">
    <header class="panel-header">
        <span>تصفية بيانات المنتجات</span>
    </header>
    <div class="panel-body">
        <form method="get" class="filters-inline">
            <div class="filter-item">
                <label for="date_from">من تاريخ</label>
                <input type="date" id="date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
            </div>
            <div class="filter-item">
                <label for="date_to">إلى تاريخ</label>
                <input type="date" id="date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
            </div>
            <div class="filter-item">
                <label for="user_id">المستخدم</label>
                <select id="user_id" name="user_id">
                    <option value="0">كل المستخدمين</option>
                    <?php foreach ($reportFilterLists['users'] as $userOption): ?>
                        <option value="<?= (int) $userOption['id']; ?>" <?= $filterUser === (int) $userOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($userOption['full_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="products_product_id">المنتج</label>
                <select id="products_product_id" name="product_id">
                    <option value="0">كل المنتجات</option>
                    <?php foreach ($productsList as $productOption): ?>
                        <option value="<?= (int) $productOption['id']; ?>" <?= $productId === (int) $productOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($productOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="warehouse_id">المخزن</label>
                <select id="warehouse_id" name="warehouse_id">
                    <option value="0">كل المخازن</option>
                    <?php foreach ($reportFilterLists['warehouses'] as $warehouseOption): ?>
                        <option value="<?= (int) $warehouseOption['id']; ?>" <?= $filterWarehouse === (int) $warehouseOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($warehouseOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="products_client_id">العميل</label>
                <select id="products_client_id" name="client_id">
                    <option value="0">كل العملاء</option>
                    <?php foreach ($reportFilterLists['clients'] as $clientOption): ?>
                        <option value="<?= (int) $clientOption['id']; ?>" <?= $filterClient === (int) $clientOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($clientOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="products_supplier_id">المورد</label>
                <select id="products_supplier_id" name="supplier_id">
                    <option value="0">كل الموردين</option>
                    <?php foreach ($reportFilterLists['suppliers'] as $supplierOption): ?>
                        <option value="<?= (int) $supplierOption['id']; ?>" <?= $filterSupplier === (int) $supplierOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($supplierOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="primary-btn">تحديث البيانات</button>
                <a class="secondary-btn" href="<?= $baseUrl; ?>/reports_products.php">مسح الفلاتر</a>
            </div>
        </form>
    </div>
</section>

<section class="stats-grid">
    <?php foreach ($productCards as $card): ?>
        <article class="stat-card">
            <p class="stat-title"><?= $card['title']; ?></p>
            <p class="stat-value"><?= $card['value']; ?></p>
            <p class="stat-trend"><?= $card['trend']; ?></p>
        </article>
    <?php endforeach; ?>
</section>

<section class="panel">
    <header class="panel-header">أكثر المنتجات مبيعاً</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>المنتج</th>
                        <th>الكمية</th>
                        <th>الإيراد</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$topSoldProducts): ?>
                        <tr class="empty-state"><td colspan="3">لا توجد مبيعات في الفترة المحددة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($topSoldProducts as $row): ?>
                            <tr>
                                <td><?= sanitize($row['product_name']); ?></td>
                                <td><?= number_format((float) $row['total_quantity'], 2); ?></td>
                                <td><?= format_currency((float) $row['total_revenue']); ?></td>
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
                        <tr class="empty-state"><td colspan="3">لا توجد مشتريات للفترة.</td></tr>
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
    <header class="panel-header">تحليل الهامش وربحية المنتج</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>المنتج</th>
                        <th>متوسط سعر الشراء</th>
                        <th>متوسط سعر البيع</th>
                        <th>هامش الربح</th>
                        <th>نسبة الهامش</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$productProfitability): ?>
                        <tr class="empty-state"><td colspan="5">لا توجد بيانات لعرضها.</td></tr>
                    <?php else: ?>
                        <?php foreach ($productProfitability as $product): ?>
                            <?php
                                $avgPurchase = (float) $product['purchase_qty'] > 0
                                    ? ((float) $product['purchase_value'] / (float) $product['purchase_qty'])
                                    : 0;
                                $avgSale = (float) $product['sale_qty'] > 0
                                    ? ((float) $product['sale_value'] / (float) $product['sale_qty'])
                                    : 0;
                                $margin = $avgSale - $avgPurchase;
                                $marginPercent = $avgSale > 0 ? ($margin / $avgSale) * 100 : 0;
                            ?>
                            <tr>
                                <td><?= sanitize($product['name']); ?></td>
                                <td><?= $avgPurchase > 0 ? format_currency($avgPurchase) : '—'; ?></td>
                                <td><?= $avgSale > 0 ? format_currency($avgSale) : '—'; ?></td>
                                <td><?= $margin !== 0.0 ? format_currency($margin) : '—'; ?></td>
                                <td><?= $marginPercent !== 0.0 ? number_format($marginPercent, 1) . '%' : '—'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <p class="helper-text" style="margin-top:12px;">يتم حساب الأسعار المتوسطة بناءً على فواتير الفترة المحددة.</p>
    </div>
</section>

<section class="panel">
    <header class="panel-header">ملخص المخزون حسب المخزن</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>المخزن</th>
                        <th>عدد المنتجات</th>
                        <th>إجمالي الوحدات</th>
                        <th>قيمة المخزون</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$warehouseSummary): ?>
                        <tr class="empty-state"><td colspan="4">لا توجد مخازن مسجلة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($warehouseSummary as $warehouse): ?>
                            <tr>
                                <td><?= sanitize($warehouse['name']); ?></td>
                                <td><?= number_format((int) $warehouse['products_count']); ?></td>
                                <td><?= number_format((float) $warehouse['total_units'], 2); ?></td>
                                <td><?= format_currency((float) $warehouse['stock_value']); ?></td>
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
