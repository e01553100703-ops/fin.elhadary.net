<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('reports.view');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

require_once __DIR__ . '/includes/report_filters.php';

[$salesWhere, $salesParams] = report_sales_where($reportFilters, 's');

$costJoinSql = ''; // legacy placeholder (no join needed after correlated cost)
$costExpression = "COALESCE(SUM(si.quantity * (
    SELECT CASE WHEN SUM(pi.quantity) > 0 THEN SUM(pi.line_total) / SUM(pi.quantity) ELSE 0 END
    FROM purchase_items pi
    INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
    WHERE pi.product_id = si.product_id AND po.order_date <= s.sale_date
)), 0)";
$invoiceParams = $salesParams;

$invoiceSql = "
    SELECT s.id,
           s.sale_date,
           s.amount,
           s.amount_paid,
           c.name AS client_name,
           u.full_name AS user_name,
           COALESCE(SUM(si.line_total), 0) AS gross_revenue,
           {$costExpression} AS estimated_cost
    FROM sales s
    INNER JOIN sale_items si ON si.sale_id = s.id
    INNER JOIN products prod ON prod.id = si.product_id
    INNER JOIN clients c ON c.id = s.client_id
    INNER JOIN users u ON u.id = s.user_id
    {$costJoinSql}
    WHERE {$salesWhere}
    GROUP BY s.id
    ORDER BY s.sale_date DESC, s.id DESC
    LIMIT 150
";
$invoiceProfitStmt = $db->prepare($invoiceSql);
$invoiceProfitStmt->execute($invoiceParams);
$invoiceProfitRows = $invoiceProfitStmt->fetchAll();

$totalRevenue = 0.0;
$totalCost = 0.0;
$profitRows = [];
foreach ($invoiceProfitRows as $row) {
    $gross = (float) $row['gross_revenue'];
    $cost = (float) $row['estimated_cost'];
    $profit = $gross - $cost;
    $margin = $gross > 0 ? ($profit / $gross) * 100 : 0.0;
    $profitRows[] = $row + [
        'estimated_profit' => $profit,
        'margin' => $margin
    ];
    $totalRevenue += $gross;
    $totalCost += $cost;
}
$totalProfit = $totalRevenue - $totalCost;
$avgMargin = $totalRevenue > 0 ? ($totalProfit / $totalRevenue) * 100 : 0.0;

$profitCards = [
    [
        'title' => 'إجمالي إيرادات الفواتير',
        'value' => format_currency($totalRevenue),
        'trend' => number_format(count($profitRows)) . ' فاتورة'
    ],
    [
        'title' => 'التكلفة التقديرية',
        'value' => format_currency($totalCost),
        'trend' => 'تكلفة المشتريات حتى تاريخ الفاتورة'
    ],
    [
        'title' => 'الربح التقديري',
        'value' => format_currency($totalProfit),
        'trend' => 'هامش ' . number_format($avgMargin, 1) . '%'
    ],
    [
        'title' => 'أعلى فاتورة ربحاً',
        'value' => $profitRows ? format_currency(max(array_column($profitRows, 'estimated_profit'))) : format_currency(0),
        'trend' => $profitRows ? 'من بين أكثر ' . count($profitRows) . ' فاتورة' : 'لا توجد بيانات'
    ]
];

$pageTitle = 'ربحية فواتير البيع';
$headerTitle = 'ربحية كل فاتورة بيع';
$headerSubtitle = 'حساب الربح لكل فاتورة اعتماداً على تكلفة المشتريات حتى تاريخ إنشاء الفاتورة.';
$bodyClasses = 'reports-page';
$activePage = 'reports_invoice_profit';

include __DIR__ . '/includes/layout-start.php';
include __DIR__ . '/includes/reports_quick_nav.php';
?>

<section class="panel">
    <header class="panel-header">تصفية فواتير الربحية</header>
    <div class="panel-body">
        <form method="get" class="filters-inline">
            <div class="filter-item">
                <label for="invoice_date_from">من تاريخ</label>
                <input type="date" id="invoice_date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
            </div>
            <div class="filter-item">
                <label for="invoice_date_to">إلى تاريخ</label>
                <input type="date" id="invoice_date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
            </div>
            <div class="filter-item">
                <label for="invoice_client_id">العميل</label>
                <select id="invoice_client_id" name="client_id">
                    <option value="0">كل العملاء</option>
                    <?php foreach ($reportFilterLists['clients'] as $clientOption): ?>
                        <option value="<?= (int) $clientOption['id']; ?>" <?= $filterClient === (int) $clientOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($clientOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="invoice_user_id">المستخدم</label>
                <select id="invoice_user_id" name="user_id">
                    <option value="0">كل الفريق</option>
                    <?php foreach ($reportFilterLists['users'] as $userOption): ?>
                        <option value="<?= (int) $userOption['id']; ?>" <?= $filterUser === (int) $userOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($userOption['full_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="invoice_warehouse_id">المخزن</label>
                <select id="invoice_warehouse_id" name="warehouse_id">
                    <option value="0">كل المخازن</option>
                    <?php foreach ($reportFilterLists['warehouses'] as $warehouseOption): ?>
                        <option value="<?= (int) $warehouseOption['id']; ?>" <?= $filterWarehouse === (int) $warehouseOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($warehouseOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="primary-btn">تحديث النتائج</button>
                <a class="secondary-btn" href="<?= $baseUrl; ?>/reports_invoice_profit.php">مسح الفلاتر</a>
            </div>
        </form>
    </div>
</section>

<section class="stats-grid">
    <?php foreach ($profitCards as $card): ?>
        <article class="stat-card">
            <p class="stat-title"><?= $card['title']; ?></p>
            <p class="stat-value"><?= $card['value']; ?></p>
            <p class="stat-trend"><?= $card['trend']; ?></p>
        </article>
    <?php endforeach; ?>
</section>

<section class="panel">
    <header class="panel-header">ربحية الفواتير</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>التاريخ</th>
                        <th>العميل</th>
                        <th>المستخدم</th>
                        <th>الإيراد</th>
                        <th>التكلفة</th>
                        <th>الربح</th>
                        <th>الهامش</th>
                        <th>المتبقي</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$profitRows): ?>
                        <tr class="empty-state"><td colspan="9">لا توجد فواتير خلال الفترة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($profitRows as $row): ?>
                            <?php
                                $gross = (float) $row['gross_revenue'];
                                $cost = (float) $row['estimated_cost'];
                                $profit = (float) $row['estimated_profit'];
                                $margin = (float) $row['margin'];
                                $outstanding = (float) $row['amount'] - (float) $row['amount_paid'];
                            ?>
                            <tr>
                                <td>#<?= (int) $row['id']; ?></td>
                                <td><?= sanitize($row['sale_date']); ?></td>
                                <td><?= sanitize($row['client_name']); ?></td>
                                <td><?= sanitize($row['user_name']); ?></td>
                                <td><?= format_currency($gross); ?></td>
                                <td><?= format_currency($cost); ?></td>
                                <td><?= format_currency($profit); ?></td>
                                <td><?= $margin !== 0.0 ? number_format($margin, 1) . '%' : '—'; ?></td>
                                <td><?= format_currency($outstanding); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <p class="helper-text" style="margin-top:12px;">تُحسب التكلفة على أساس متوسط سعر شراء المنتج حتى تاريخ الفاتورة. قد تختلف النتائج إذا لم تُسجل مشتريات للمنتج مسبقاً.</p>
    </div>
</section>

<?php
include __DIR__ . '/includes/layout-end.php';
