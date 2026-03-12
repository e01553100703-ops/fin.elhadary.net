<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('reports.view');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

$productId = (int) ($_GET['product_id'] ?? 0);
$warehouseId = (int) ($_GET['warehouse_id'] ?? 0);
$typeFilter = $_GET['type'] ?? '';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
$usersList = $db->query('SELECT id, full_name FROM users ORDER BY full_name ASC')->fetchAll();
$productsList = $db->query('SELECT id, name FROM products ORDER BY name ASC')->fetchAll();
$warehouses = $db->query('SELECT id, name FROM warehouses ORDER BY name ASC')->fetchAll();

$wherePurchase = [];
$paramsPurchase = [];
$whereSale = [];
$paramsSale = [];

if ($productId > 0) {
    $wherePurchase[] = 'pi.product_id = :product_id';
    $whereSale[] = 'si.product_id = :product_id';
    $paramsPurchase[':product_id'] = $productId;
    $paramsSale[':product_id'] = $productId;
}
if ($warehouseId > 0) {
    $wherePurchase[] = 'po.warehouse_id = :warehouse_id';
    $whereSale[] = 'p.warehouse_id = :warehouse_id';
    $paramsPurchase[':warehouse_id'] = $warehouseId;
    $paramsSale[':warehouse_id'] = $warehouseId;
}
if ($dateFrom !== '') {
    $wherePurchase[] = 'po.order_date >= :date_from';
    $whereSale[] = 's.sale_date >= :date_from';
    $paramsPurchase[':date_from'] = $dateFrom;
    $paramsSale[':date_from'] = $dateFrom;
}
if ($dateTo !== '') {
    $wherePurchase[] = 'po.order_date <= :date_to';
    $whereSale[] = 's.sale_date <= :date_to';
    $paramsPurchase[':date_to'] = $dateTo;
    $paramsSale[':date_to'] = $dateTo;
}

$wherePurchaseSql = $wherePurchase ? ('WHERE ' . implode(' AND ', $wherePurchase)) : '';
$whereSaleSql = $whereSale ? ('WHERE ' . implode(' AND ', $whereSale)) : '';

$purchaseMovementsStmt = $db->prepare("
    SELECT po.order_date AS movement_date,
           'purchase' AS movement_type,
           po.order_number AS reference,
           w.name AS warehouse_name,
           p.name AS product_name,
           pi.quantity AS quantity,
           pi.unit_cost AS unit_price,
           pi.line_total AS line_total,
           u.full_name AS user_name
    FROM purchase_items pi
    INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
    INNER JOIN products p ON p.id = pi.product_id
    LEFT JOIN warehouses w ON w.id = po.warehouse_id
    INNER JOIN users u ON u.id = po.user_id
    {$wherePurchaseSql}
");
$purchaseMovementsStmt->execute($paramsPurchase);
$purchaseMovements = $purchaseMovementsStmt->fetchAll();

$saleMovementsStmt = $db->prepare("
    SELECT s.sale_date AS movement_date,
           'sale' AS movement_type,
           CONCAT('#', s.id) AS reference,
           w.name AS warehouse_name,
           p.name AS product_name,
           -1 * si.quantity AS quantity,
           si.unit_price AS unit_price,
           si.line_total AS line_total,
           u.full_name AS user_name
    FROM sale_items si
    INNER JOIN sales s ON s.id = si.sale_id
    INNER JOIN products p ON p.id = si.product_id
    LEFT JOIN warehouses w ON w.id = p.warehouse_id
    INNER JOIN users u ON u.id = s.user_id
    {$whereSaleSql}
");
$saleMovementsStmt->execute($paramsSale);
$saleMovements = $saleMovementsStmt->fetchAll();

$movements = array_merge($purchaseMovements, $saleMovements);

// Apply type filter post-merge if needed
if (in_array($typeFilter, ['purchase', 'sale'], true)) {
    $movements = array_values(array_filter($movements, fn($row) => $row['movement_type'] === $typeFilter));
}

usort($movements, function ($a, $b) {
    return strcmp($b['movement_date'], $a['movement_date']);
});

$totalIn = 0.0;
$totalOut = 0.0;
foreach ($movements as $mv) {
    $qty = (float) $mv['quantity'];
    if ($qty > 0) {
        $totalIn += $qty;
    } else {
        $totalOut += abs($qty);
    }
}

$pageTitle = 'حركة المخازن';
$headerTitle = 'حركة المخازن والمنتجات';
$headerSubtitle = 'تتبع كل دخول وخروج للمنتجات بين المشتريات والمبيعات.';
$bodyClasses = 'reports-page';
$activePage = 'reports';

include __DIR__ . '/includes/layout-start.php';
include __DIR__ . '/includes/reports_quick_nav.php';
?>

<section class="panel">
    <header class="panel-header">تصفية حركة المخزون</header>
    <div class="panel-body">
        <form method="get" class="filters-inline">
            <div class="filter-item">
                <label for="product_id">المنتج</label>
                <select id="product_id" name="product_id">
                    <option value="0">كل المنتجات</option>
                    <?php foreach ($productsList as $prod): ?>
                        <option value="<?= (int) $prod['id']; ?>" <?= $productId === (int) $prod['id'] ? 'selected' : ''; ?>><?= sanitize($prod['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="warehouse_id">المخزن</label>
                <select id="warehouse_id" name="warehouse_id">
                    <option value="0">كل المخازن</option>
                    <?php foreach ($warehouses as $w): ?>
                        <option value="<?= (int) $w['id']; ?>" <?= $warehouseId === (int) $w['id'] ? 'selected' : ''; ?>><?= sanitize($w['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="type">نوع الحركة</label>
                <select id="type" name="type">
                    <option value="">الكل</option>
                    <option value="purchase" <?= $typeFilter === 'purchase' ? 'selected' : ''; ?>>وارد (شراء)</option>
                    <option value="sale" <?= $typeFilter === 'sale' ? 'selected' : ''; ?>>صادر (بيع)</option>
                </select>
            </div>
            <div class="filter-item">
                <label for="date_from">من تاريخ</label>
                <input type="date" id="date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
            </div>
            <div class="filter-item">
                <label for="date_to">إلى تاريخ</label>
                <input type="date" id="date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
            </div>
            <div class="filter-actions">
                <button type="submit" class="primary-btn">تطبيق</button>
                <a class="secondary-btn" href="<?= $baseUrl ?>/reports.php">إعادة التعيين</a>
            </div>
        </form>
    </div>
</section>

<section class="stats-grid">
    <article class="stat-card">
        <p class="stat-title">إجمالي الوارد</p>
        <p class="stat-value"><?= number_format($totalIn, 2); ?></p>
        <p class="stat-trend">كميات داخلة (شراء)</p>
    </article>
    <article class="stat-card">
        <p class="stat-title">إجمالي الصادر</p>
        <p class="stat-value"><?= number_format($totalOut, 2); ?></p>
        <p class="stat-trend">كميات خارجة (بيع)</p>
    </article>
</section>

<section class="panel">
    <header class="panel-header">حركة المخزون</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>النوع</th>
                        <th>المرجع</th>
                        <th>المنتج</th>
                        <th>المخزن</th>
                        <th>الكمية</th>
                        <th>سعر الوحدة</th>
                        <th>الإجمالي</th>
                        <th>المستخدم</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$movements): ?>
                        <tr class="empty-state"><td colspan="9">لا توجد حركات مطابقة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($movements as $row): ?>
                            <?php
                                $qty = (float) $row['quantity'];
                                $isIn = $qty > 0;
                                $badgeClass = $isIn ? 'status-completed' : 'status-on_hold';
                                $typeLabel = $row['movement_type'] === 'purchase' ? 'وارد / شراء' : 'صادر / بيع';
                            ?>
                            <tr>
                                <td><?= sanitize($row['movement_date']); ?></td>
                                <td><span class="badge <?= $badgeClass; ?>"><?= $typeLabel; ?></span></td>
                                <td><?= sanitize($row['reference'] ?? '—'); ?></td>
                                <td><?= sanitize($row['product_name']); ?></td>
                                <td><?= sanitize($row['warehouse_name'] ?? '—'); ?></td>
                                <td><?= ($qty > 0 ? '+' : '') . number_format($qty, 2); ?></td>
                                <td><?= format_currency((float) $row['unit_price']); ?></td>
                                <td><?= format_currency((float) $row['line_total']); ?></td>
                                <td><?= sanitize($row['user_name'] ?? '—'); ?></td>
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
