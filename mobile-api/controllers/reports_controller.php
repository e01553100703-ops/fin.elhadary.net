<?php

function api_reports_overview_controller(): void
{
    api_require_method('GET');
    api_require_permission('reports.view');

    $db = db();
    $filters = api_reports_filters_from_request();

    [$salesWhere, $salesParams] = api_reports_sales_where($filters, 's');
    [$purchaseWhere, $purchaseParams] = api_reports_purchase_where($filters, 'po');
    [$expenseWhere, $expenseParams] = api_reports_expense_where($filters, 'e');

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
    $salesSummary = $salesSummaryStmt->fetch() ?: [];

    $salesQuantityStmt = $db->prepare("
        SELECT COALESCE(SUM(si.quantity), 0) AS total_quantity
        FROM sale_items si
        INNER JOIN sales s ON s.id = si.sale_id
        WHERE {$salesWhere}
    ");
    $salesQuantityStmt->execute($salesParams);
    $salesQuantity = (float) $salesQuantityStmt->fetchColumn();

    $purchasesSummaryStmt = $db->prepare("
        SELECT
            COALESCE(SUM(po.total_amount), 0) AS total_amount,
            COALESCE(SUM(po.amount_paid), 0) AS total_paid,
            COALESCE(SUM(po.total_amount - po.amount_paid), 0) AS outstanding,
            COUNT(*) AS orders_count,
            COUNT(DISTINCT po.supplier_id) AS suppliers_count
        FROM purchase_orders po
        WHERE {$purchaseWhere}
    ");
    $purchasesSummaryStmt->execute($purchaseParams);
    $purchasesSummary = $purchasesSummaryStmt->fetch() ?: [];

    $purchasesQuantityStmt = $db->prepare("
        SELECT COALESCE(SUM(pi.quantity), 0) AS total_quantity
        FROM purchase_items pi
        INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
        WHERE {$purchaseWhere}
    ");
    $purchasesQuantityStmt->execute($purchaseParams);
    $purchasesQuantity = (float) $purchasesQuantityStmt->fetchColumn();

    $expensesSummaryStmt = $db->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN e.priority = 'critical' THEN e.amount END), 0) AS critical_total,
            COALESCE(SUM(CASE WHEN e.priority = 'important' THEN e.amount END), 0) AS important_total,
            COALESCE(SUM(CASE WHEN e.priority = 'optional' THEN e.amount END), 0) AS optional_total,
            COALESCE(SUM(e.amount), 0) AS total_amount
        FROM expenses e
        WHERE {$expenseWhere}
    ");
    $expensesSummaryStmt->execute($expenseParams);
    $expensesSummary = $expensesSummaryStmt->fetch() ?: [];

    $clientsStatsStmt = $db->prepare("
        SELECT
            COUNT(DISTINCT s.client_id) AS active_clients,
            COALESCE(SUM(s.amount - s.amount_paid), 0) AS outstanding_total,
            COALESCE(SUM(s.amount), 0) AS total_amount,
            COALESCE(AVG(s.amount), 0) AS average_invoice
        FROM sales s
        WHERE {$salesWhere}
    ");
    $clientsStatsStmt->execute($salesParams);
    $clientsStats = $clientsStatsStmt->fetch() ?: [];

    $suppliersStatsStmt = $db->prepare("
        SELECT
            COUNT(DISTINCT po.supplier_id) AS suppliers_count,
            COALESCE(SUM(po.total_amount), 0) AS total_amount,
            COALESCE(SUM(po.total_amount - po.amount_paid), 0) AS outstanding,
            COALESCE(AVG(po.total_amount), 0) AS average_order
        FROM purchase_orders po
        WHERE {$purchaseWhere}
    ");
    $suppliersStatsStmt->execute($purchaseParams);
    $suppliersStats = $suppliersStatsStmt->fetch() ?: [];

    $salesWhereProducts = $salesWhere;
    $salesParamsProducts = $salesParams;
    $purchaseWhereProducts = $purchaseWhere;
    $purchaseParamsProducts = $purchaseParams;

    $salesVolumeStmt = $db->prepare("
        SELECT
            COALESCE(SUM(si.quantity), 0) AS total_quantity,
            COALESCE(SUM(si.line_total), 0) AS total_value
        FROM sale_items si
        INNER JOIN sales s ON s.id = si.sale_id
        WHERE {$salesWhereProducts}
    ");
    $salesVolumeStmt->execute($salesParamsProducts);
    $salesVolume = $salesVolumeStmt->fetch() ?: [];

    $purchaseVolumeStmt = $db->prepare("
        SELECT
            COALESCE(SUM(pi.quantity), 0) AS total_quantity,
            COALESCE(SUM(pi.line_total), 0) AS total_value
        FROM purchase_items pi
        INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
        WHERE {$purchaseWhereProducts}
    ");
    $purchaseVolumeStmt->execute($purchaseParamsProducts);
    $purchaseVolume = $purchaseVolumeStmt->fetch() ?: [];

    $topClientsStmt = $db->prepare("
        SELECT c.name,
               COALESCE(SUM(s.amount), 0) AS total_amount,
               COALESCE(SUM(s.amount - s.amount_paid), 0) AS outstanding
        FROM sales s
        INNER JOIN clients c ON c.id = s.client_id
        WHERE {$salesWhere}
        GROUP BY c.id
        ORDER BY total_amount DESC
        LIMIT 5
    ");
    $topClientsStmt->execute($salesParams);
    $topClients = array_map(
        static fn ($row) => api_report_rank_item(
            (string) ($row['name'] ?? ''),
            (float) ($row['total_amount'] ?? 0),
            'إجمالي المبيعات',
            (float) ($row['outstanding'] ?? 0),
            'المتبقي'
        ),
        $topClientsStmt->fetchAll()
    );

    $topSuppliersStmt = $db->prepare("
        SELECT s.name,
               COALESCE(SUM(po.total_amount), 0) AS total_amount,
               COALESCE(SUM(po.total_amount - po.amount_paid), 0) AS outstanding
        FROM purchase_orders po
        INNER JOIN suppliers s ON s.id = po.supplier_id
        WHERE {$purchaseWhere}
        GROUP BY s.id
        ORDER BY total_amount DESC
        LIMIT 5
    ");
    $topSuppliersStmt->execute($purchaseParams);
    $topSuppliers = array_map(
        static fn ($row) => api_report_rank_item(
            (string) ($row['name'] ?? ''),
            (float) ($row['total_amount'] ?? 0),
            'إجمالي المشتريات',
            (float) ($row['outstanding'] ?? 0),
            'المتبقي'
        ),
        $topSuppliersStmt->fetchAll()
    );

    $topProductsStmt = $db->prepare("
        SELECT prod.name AS product_name,
               COALESCE(SUM(si.quantity), 0) AS total_quantity,
               COALESCE(SUM(si.line_total), 0) AS total_revenue
        FROM sale_items si
        INNER JOIN sales s ON s.id = si.sale_id
        INNER JOIN products prod ON prod.id = si.product_id
        WHERE {$salesWhere}
        GROUP BY prod.id
        ORDER BY total_revenue DESC
        LIMIT 5
    ");
    $topProductsStmt->execute($salesParams);
    $topProducts = array_map(
        static fn ($row) => api_report_rank_item(
            (string) ($row['product_name'] ?? ''),
            (float) ($row['total_revenue'] ?? 0),
            'إيراد المبيعات',
            (float) ($row['total_quantity'] ?? 0),
            'الكمية'
        ),
        $topProductsStmt->fetchAll()
    );

    $clientsTotalAmount = (float) ($clientsStats['total_amount'] ?? 0);
    $collectionRate = $clientsTotalAmount > 0
        ? (($clientsTotalAmount - (float) ($clientsStats['outstanding_total'] ?? 0)) / $clientsTotalAmount) * 100
        : 0.0;

    $payload = [
        'filters' => $filters,
        'sales' => [
            'total_amount' => (float) ($salesSummary['total_amount'] ?? 0),
            'total_paid' => (float) ($salesSummary['total_paid'] ?? 0),
            'outstanding' => (float) ($salesSummary['outstanding'] ?? 0),
            'sales_count' => (int) ($salesSummary['sales_count'] ?? 0),
            'clients_count' => (int) ($salesSummary['clients_count'] ?? 0),
            'total_quantity' => $salesQuantity,
        ],
        'purchases' => [
            'total_amount' => (float) ($purchasesSummary['total_amount'] ?? 0),
            'total_paid' => (float) ($purchasesSummary['total_paid'] ?? 0),
            'outstanding' => (float) ($purchasesSummary['outstanding'] ?? 0),
            'orders_count' => (int) ($purchasesSummary['orders_count'] ?? 0),
            'suppliers_count' => (int) ($purchasesSummary['suppliers_count'] ?? 0),
            'total_quantity' => $purchasesQuantity,
        ],
        'expenses' => [
            'total_amount' => (float) ($expensesSummary['total_amount'] ?? 0),
            'critical_total' => (float) ($expensesSummary['critical_total'] ?? 0),
            'important_total' => (float) ($expensesSummary['important_total'] ?? 0),
            'optional_total' => (float) ($expensesSummary['optional_total'] ?? 0),
        ],
        'clients' => [
            'active_clients' => (int) ($clientsStats['active_clients'] ?? 0),
            'outstanding_total' => (float) ($clientsStats['outstanding_total'] ?? 0),
            'average_invoice' => (float) ($clientsStats['average_invoice'] ?? 0),
            'collection_rate' => $collectionRate,
        ],
        'suppliers' => [
            'suppliers_count' => (int) ($suppliersStats['suppliers_count'] ?? 0),
            'total_amount' => (float) ($suppliersStats['total_amount'] ?? 0),
            'outstanding' => (float) ($suppliersStats['outstanding'] ?? 0),
            'average_order' => (float) ($suppliersStats['average_order'] ?? 0),
        ],
        'products' => [
            'purchased_quantity' => (float) ($purchaseVolume['total_quantity'] ?? 0),
            'purchase_value' => (float) ($purchaseVolume['total_value'] ?? 0),
            'sold_quantity' => (float) ($salesVolume['total_quantity'] ?? 0),
            'sales_value' => (float) ($salesVolume['total_value'] ?? 0),
            'net_movement' => (float) ($salesVolume['total_quantity'] ?? 0) - (float) ($purchaseVolume['total_quantity'] ?? 0),
        ],
        'top_clients' => $topClients,
        'top_suppliers' => $topSuppliers,
        'top_products' => $topProducts,
    ];

    api_json($payload, 'تم تحميل ملخص التقارير.');
}

function api_reports_meta_controller(): void
{
    api_require_method('GET');
    api_require_permission('reports.view');

    api_json(api_reports_meta(db()), 'تم تحميل بيانات فلاتر التقارير.');
}

function api_reports_detail_controller(string $reportKey): void
{
    api_require_method('GET');
    api_require_permission('reports.view');

    $filters = api_reports_filters_from_request();
    $payload = api_reports_detail(db(), $reportKey, $filters);

    api_json($payload, 'تم تحميل التقرير التفصيلي.');
}
