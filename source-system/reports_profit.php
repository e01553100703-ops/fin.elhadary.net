<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('reports.view');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

require_once __DIR__ . '/includes/report_filters.php';

[$salesWhere, $salesParams] = report_sales_where($reportFilters, 's');
[$purchaseWhere, $purchaseParams] = report_purchase_where($reportFilters, 'po');
[$expenseWhere, $expenseParams] = report_expense_where($reportFilters, 'e');
[$cashWhere, $cashParams] = report_cash_where($reportFilters, 'ct');

$salesSummaryStmt = $db->prepare("
    SELECT
        COALESCE(SUM(s.amount), 0) AS total_amount,
        COALESCE(SUM(s.amount_paid), 0) AS amount_paid
    FROM sales s
    WHERE {$salesWhere}
");
$salesSummaryStmt->execute($salesParams);
$salesSummary = $salesSummaryStmt->fetch() ?: ['total_amount' => 0, 'amount_paid' => 0];

// Revenue and cost of goods sold (COGS) based on purchase prices up to invoice date
$revCostStmt = $db->prepare("
    SELECT
        COALESCE(SUM(si.line_total), 0) AS revenue,
        COALESCE(SUM(si.quantity * (
            SELECT CASE WHEN SUM(pi.quantity) > 0 THEN SUM(pi.line_total) / SUM(pi.quantity) ELSE 0 END
            FROM purchase_items pi
            INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
            WHERE pi.product_id = si.product_id
              AND po.order_date <= s.sale_date
        )), 0) AS cost
    FROM sales s
    INNER JOIN sale_items si ON si.sale_id = s.id
    WHERE {$salesWhere}
");
$revCostStmt->execute($salesParams);
$revCostRow = $revCostStmt->fetch(PDO::FETCH_ASSOC) ?: ['revenue' => 0, 'cost' => 0];
$totalRevenue = (float) $revCostRow['revenue'];
$totalCost = (float) $revCostRow['cost'];

$purchasesSummaryStmt = $db->prepare("
    SELECT
        COALESCE(SUM(po.total_amount), 0) AS total_amount,
        COALESCE(SUM(po.amount_paid), 0) AS amount_paid
    FROM purchase_orders po
    WHERE {$purchaseWhere}
");
$purchasesSummaryStmt->execute($purchaseParams);
$purchasesSummary = $purchasesSummaryStmt->fetch() ?: ['total_amount' => 0, 'amount_paid' => 0];

$expensesStmt = $db->prepare("
    SELECT COALESCE(SUM(e.amount), 0) AS total_amount
    FROM expenses e
    WHERE {$expenseWhere}
");
$expensesStmt->execute($expenseParams);
$expensesTotal = (float) $expensesStmt->fetchColumn();

$cashFlowTotalsStmt = $db->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN ct.amount >= 0 THEN ct.amount END), 0) AS total_in,
        COALESCE(SUM(CASE WHEN ct.amount < 0 THEN -ct.amount END), 0) AS total_out,
        COALESCE(SUM(ct.amount), 0) AS net_flow
    FROM cash_transactions ct
    WHERE {$cashWhere}
");
$cashFlowTotalsStmt->execute($cashParams);
$cashFlowTotals = $cashFlowTotalsStmt->fetch() ?: ['total_in' => 0, 'total_out' => 0, 'net_flow' => 0];

$cashFlowAccountsStmt = $db->prepare("
    SELECT ca.name,
           ca.id,
           COALESCE(SUM(CASE WHEN ct.amount >= 0 THEN ct.amount END), 0) AS total_in,
           COALESCE(SUM(CASE WHEN ct.amount < 0 THEN -ct.amount END), 0) AS total_out,
           COALESCE(SUM(ct.amount), 0) AS net_flow
    FROM cash_transactions ct
    INNER JOIN cash_accounts ca ON ca.id = ct.account_id
    WHERE {$cashWhere}
    GROUP BY ca.id, ca.name
    ORDER BY net_flow DESC
");
$cashFlowAccountsStmt->execute($cashParams);
$cashFlowAccounts = $cashFlowAccountsStmt->fetchAll();

$recentCashMovementsStmt = $db->prepare("
    SELECT ct.created_at,
           ct.amount,
           ct.description,
           ca.name AS account_name,
           u.full_name AS user_name
    FROM cash_transactions ct
    INNER JOIN cash_accounts ca ON ca.id = ct.account_id
    INNER JOIN users u ON u.id = ct.user_id
    WHERE {$cashWhere}
    ORDER BY ct.created_at DESC
    LIMIT 15
");
$recentCashMovementsStmt->execute($cashParams);
$recentCashMovements = $recentCashMovementsStmt->fetchAll();

$netProfitProjected = $totalRevenue - $totalCost - $expensesTotal;
$netProfitRealized = ((float) $salesSummary['amount_paid']) - $totalCost - $expensesTotal;
$grossMargin = $totalRevenue > 0
    ? ($netProfitProjected / $totalRevenue) * 100
    : 0.0;
$collectionRate = (float) $salesSummary['total_amount'] > 0
    ? ((float) $salesSummary['amount_paid'] / (float) $salesSummary['total_amount']) * 100
    : 0.0;
$purchasePaymentRate = (float) $purchasesSummary['total_amount'] > 0
    ? ((float) $purchasesSummary['amount_paid'] / (float) $purchasesSummary['total_amount']) * 100
    : 0.0;

$profitCards = [
    [
        'title' => 'صافي الربح (تقديري)',
        'value' => format_currency($netProfitProjected),
        'trend' => 'هامش ' . number_format($grossMargin, 1) . '%'
    ],
    [
        'title' => 'صافي الربح (تحصل)',
        'value' => format_currency($netProfitRealized),
        'trend' => number_format($collectionRate, 1) . '% معدل تحصيل'
    ],
    [
        'title' => 'التدفق النقدي الداخل',
        'value' => format_currency((float) $cashFlowTotals['total_in']),
        'trend' => 'الخارج ' . format_currency((float) $cashFlowTotals['total_out'])
    ],
    [
        'title' => 'صافي التدفق النقدي',
        'value' => format_currency((float) $cashFlowTotals['net_flow']),
        'trend' => $cashFlowTotals['net_flow'] >= 0 ? 'زيادة في السيولة' : 'انخفاض في السيولة'
    ]
];

$profitBreakdown = [
    'إجمالي المبيعات' => $totalRevenue,
    'تكلفة البضاعة (حتى تاريخ الفاتورة)' => $totalCost,
    'إجمالي المصروفات' => $expensesTotal,
    'صافي الربح (تقديري)' => $netProfitProjected,
    'صافي الربح (تحصل)' => $netProfitRealized
];

$profitMetrics = [
    'معدل تحصيل المبيعات' => number_format($collectionRate, 1) . '%',
    'معدل سداد الموردين' => number_format($purchasePaymentRate, 1) . '%',
    'التدفق النقدي الداخل' => format_currency((float) $cashFlowTotals['total_in']),
    'التدفق النقدي الخارج' => format_currency((float) $cashFlowTotals['total_out']),
    'صافي التدفق النقدي' => format_currency((float) $cashFlowTotals['net_flow'])
];

$pageTitle = 'تقارير الأرباح والتدفقات';
$headerTitle = 'تقارير الأرباح';
$headerSubtitle = 'متابعة الربحية والتدفقات النقدية لكل من المبيعات والمشتريات والمصروفات.';
$bodyClasses = 'reports-page';
$activePage = 'reports_profit';

include __DIR__ . '/includes/layout-start.php';
include __DIR__ . '/includes/reports_quick_nav.php';
?>

<section class="panel">
    <header class="panel-header">تصفية التقارير المالية</header>
    <div class="panel-body">
        <form method="get" class="filters-inline">
            <div class="filter-item">
                <label for="profit_date_from">من تاريخ</label>
                <input type="date" id="profit_date_from" name="date_from" value="<?= sanitize($dateFrom); ?>">
            </div>
            <div class="filter-item">
                <label for="profit_date_to">إلى تاريخ</label>
                <input type="date" id="profit_date_to" name="date_to" value="<?= sanitize($dateTo); ?>">
            </div>
            <div class="filter-item">
                <label for="profit_user_id">المستخدم</label>
                <select id="profit_user_id" name="user_id">
                    <option value="0">كل المستخدمين</option>
                    <?php foreach ($reportFilterLists['users'] as $userOption): ?>
                        <option value="<?= (int) $userOption['id']; ?>" <?= $filterUser === (int) $userOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($userOption['full_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="profit_client_id">العميل</label>
                <select id="profit_client_id" name="client_id">
                    <option value="0">كل العملاء</option>
                    <?php foreach ($reportFilterLists['clients'] as $clientOption): ?>
                        <option value="<?= (int) $clientOption['id']; ?>" <?= $filterClient === (int) $clientOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($clientOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="profit_supplier_id">المورد</label>
                <select id="profit_supplier_id" name="supplier_id">
                    <option value="0">كل الموردين</option>
                    <?php foreach ($reportFilterLists['suppliers'] as $supplierOption): ?>
                        <option value="<?= (int) $supplierOption['id']; ?>" <?= $filterSupplier === (int) $supplierOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($supplierOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="profit_warehouse_id">المخزن</label>
                <select id="profit_warehouse_id" name="warehouse_id">
                    <option value="0">كل المخازن</option>
                    <?php foreach ($reportFilterLists['warehouses'] as $warehouseOption): ?>
                        <option value="<?= (int) $warehouseOption['id']; ?>" <?= $filterWarehouse === (int) $warehouseOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($warehouseOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="account_id">الحساب النقدي</label>
                <select id="account_id" name="account_id">
                    <option value="0">كل الحسابات</option>
                    <?php foreach ($reportFilterLists['accounts'] as $accountOption): ?>
                        <option value="<?= (int) $accountOption['id']; ?>" <?= $filterAccount === (int) $accountOption['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($accountOption['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="primary-btn">تحديث التقرير</button>
                <a class="secondary-btn" href="<?= $baseUrl; ?>/reports_profit.php">مسح الفلاتر</a>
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
    <header class="panel-header">ملخص الأرباح</header>
    <div class="panel-body">
        <div class="grid-two">
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>البند</th>
                            <th>القيمة</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($profitBreakdown as $label => $value): ?>
                            <tr>
                                <td><?= sanitize($label); ?></td>
                                <td><?= format_currency((float) $value); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>المؤشر</th>
                            <th>القيمة</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($profitMetrics as $label => $value): ?>
                            <tr>
                                <td><?= sanitize($label); ?></td>
                                <td><?= sanitize($value); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="helper-text" style="margin-top:12px;">صافي التدفق النقدي = الداخل - الخارج خلال الفترة.</p>
            </div>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">التدفق النقدي حسب الحساب</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>الصندوق</th>
                        <th>الداخل</th>
                        <th>الخارج</th>
                        <th>الصافي</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$cashFlowAccounts): ?>
                        <tr class="empty-state"><td colspan="4">لا توجد حركات نقدية للفترة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($cashFlowAccounts as $row): ?>
                            <tr>
                                <td><?= sanitize($row['name']); ?></td>
                                <td><?= format_currency((float) $row['total_in']); ?></td>
                                <td><?= format_currency((float) $row['total_out']); ?></td>
                                <td><?= format_currency((float) $row['net_flow']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel">
    <header class="panel-header">أحدث الحركات النقدية</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>الحساب</th>
                        <th>المبلغ</th>
                        <th>الوصف</th>
                        <th>المستخدم</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$recentCashMovements): ?>
                        <tr class="empty-state"><td colspan="5">لا يوجد سجلات خلال الفترة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentCashMovements as $movement): ?>
                            <tr>
                                <td><?= sanitize(substr($movement['created_at'], 0, 16)); ?></td>
                                <td><?= sanitize($movement['account_name']); ?></td>
                                <td><?= format_currency((float) $movement['amount']); ?></td>
                                <td><?= sanitize($movement['description'] ?? '—'); ?></td>
                                <td><?= sanitize($movement['user_name']); ?></td>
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
