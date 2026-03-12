<?php

function api_reports_sales_detail(PDO $db, array $filters): array
{
    [$salesWhere, $salesParams] = api_reports_sales_where($filters, 's');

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
    $salesByClient = $salesByClientStmt->fetchAll() ?: [];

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
    $salesPerUser = $salesPerUserStmt->fetchAll() ?: [];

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
    $topOutstandingClients = $topOutstandingClientsStmt->fetchAll() ?: [];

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
    $recentSales = $recentSalesStmt->fetchAll() ?: [];

    $clientPaymentsWhere = 'cp.payment_date BETWEEN :date_from AND :date_to';
    $clientPaymentsParams = [
        ':date_from' => $filters['date_from'],
        ':date_to' => $filters['date_to'],
    ];
    if (!empty($filters['client_id'])) {
        $clientPaymentsWhere .= ' AND cp.client_id = :payment_client_id';
        $clientPaymentsParams[':payment_client_id'] = $filters['client_id'];
    }
    if (!empty($filters['user_id'])) {
        $clientPaymentsWhere .= ' AND cp.user_id = :payment_user_id';
        $clientPaymentsParams[':payment_user_id'] = $filters['user_id'];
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
    $recentClientPayments = $recentClientPaymentsStmt->fetchAll() ?: [];

    $totalSalesAmount = (float) ($salesSummary['total_amount'] ?? 0);
    $totalPaid = (float) ($salesSummary['total_paid'] ?? 0);
    $salesCount = (int) ($salesSummary['sales_count'] ?? 0);
    $avgInvoice = $salesCount > 0 ? $totalSalesAmount / $salesCount : 0.0;
    $collectionRate = $totalSalesAmount > 0 ? ($totalPaid / $totalSalesAmount) * 100 : 0.0;

    return [
        'report_key' => 'sales',
        'title' => 'تقارير المبيعات',
        'subtitle' => 'قياس أداء المبيعات والتحصيل والعملاء خلال الفترة المحددة.',
        'filters' => $filters,
        'cards' => [
            api_reports_metric_card('إجمالي المبيعات', format_currency($totalSalesAmount), number_format($salesCount) . ' فاتورة'),
            api_reports_metric_card('المبالغ المحصلة', format_currency($totalPaid), number_format($collectionRate, 1) . '% معدل التحصيل'),
            api_reports_metric_card('المبالغ المتبقية', format_currency((float) ($salesSummary['outstanding'] ?? 0)), number_format((int) ($salesSummary['clients_count'] ?? 0)) . ' عميل'),
            api_reports_metric_card('متوسط الفاتورة', format_currency($avgInvoice), number_format($salesQuantity, 2) . ' وحدات مباعة'),
        ],
        'sections' => [
            api_reports_table_section(
                'أفضل العملاء',
                [
                    ['key' => 'name', 'label' => 'العميل'],
                    ['key' => 'invoices_count', 'label' => 'عدد الفواتير'],
                    ['key' => 'total_amount', 'label' => 'الإجمالي'],
                    ['key' => 'total_paid', 'label' => 'المحصل'],
                    ['key' => 'outstanding', 'label' => 'المتبقي'],
                ],
                array_map(
                    static fn (array $row) => [
                        'name' => (string) ($row['name'] ?? ''),
                        'invoices_count' => number_format((int) ($row['invoices_count'] ?? 0)),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                        'total_paid' => format_currency((float) ($row['total_paid'] ?? 0)),
                        'outstanding' => format_currency((float) ($row['outstanding'] ?? 0)),
                    ],
                    $salesByClient
                ),
                'لا توجد بيانات مبيعات للفترة.'
            ),
            api_reports_table_section(
                'المبيعات حسب المستخدم',
                [
                    ['key' => 'full_name', 'label' => 'المستخدم'],
                    ['key' => 'sales_count', 'label' => 'عدد العمليات'],
                    ['key' => 'total_amount', 'label' => 'الإجمالي'],
                    ['key' => 'total_paid', 'label' => 'المحصل'],
                ],
                array_map(
                    static fn (array $row) => [
                        'full_name' => (string) ($row['full_name'] ?? ''),
                        'sales_count' => number_format((int) ($row['sales_count'] ?? 0)),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                        'total_paid' => format_currency((float) ($row['total_paid'] ?? 0)),
                    ],
                    $salesPerUser
                ),
                'لا توجد مبيعات مستخدمين للفترة.'
            ),
            api_reports_table_section(
                'أعلى العملاء مديونية',
                [
                    ['key' => 'name', 'label' => 'العميل'],
                    ['key' => 'outstanding', 'label' => 'المتبقي'],
                ],
                array_map(
                    static fn (array $row) => [
                        'name' => (string) ($row['name'] ?? ''),
                        'outstanding' => format_currency((float) ($row['outstanding'] ?? 0)),
                    ],
                    $topOutstandingClients
                ),
                'لا توجد ذمم مدينة خلال الفترة.'
            ),
            api_reports_table_section(
                'آخر فواتير البيع',
                [
                    ['key' => 'invoice', 'label' => 'الفاتورة'],
                    ['key' => 'sale_date', 'label' => 'التاريخ'],
                    ['key' => 'client_name', 'label' => 'العميل'],
                    ['key' => 'user_name', 'label' => 'المستخدم'],
                    ['key' => 'amount', 'label' => 'الإجمالي'],
                    ['key' => 'amount_paid', 'label' => 'المدفوع'],
                    ['key' => 'outstanding', 'label' => 'المتبقي'],
                ],
                array_map(
                    static fn (array $row) => [
                        'invoice' => '#' . (int) ($row['id'] ?? 0),
                        'sale_date' => (string) ($row['sale_date'] ?? ''),
                        'client_name' => (string) ($row['client_name'] ?? ''),
                        'user_name' => (string) ($row['user_name'] ?? ''),
                        'amount' => format_currency((float) ($row['amount'] ?? 0)),
                        'amount_paid' => format_currency((float) ($row['amount_paid'] ?? 0)),
                        'outstanding' => format_currency((float) ($row['amount'] ?? 0) - (float) ($row['amount_paid'] ?? 0)),
                    ],
                    $recentSales
                ),
                'لا توجد فواتير حديثة.'
            ),
            api_reports_table_section(
                'آخر تحصيلات العملاء',
                [
                    ['key' => 'payment_date', 'label' => 'التاريخ'],
                    ['key' => 'client_name', 'label' => 'العميل'],
                    ['key' => 'user_name', 'label' => 'المستخدم'],
                    ['key' => 'amount', 'label' => 'المبلغ'],
                    ['key' => 'notes', 'label' => 'ملاحظات'],
                ],
                array_map(
                    static fn (array $row) => [
                        'payment_date' => (string) ($row['payment_date'] ?? ''),
                        'client_name' => (string) ($row['client_name'] ?? ''),
                        'user_name' => (string) ($row['user_name'] ?? ''),
                        'amount' => format_currency((float) ($row['amount'] ?? 0)),
                        'notes' => (string) ($row['notes'] ?? ''),
                    ],
                    $recentClientPayments
                ),
                'لا توجد تحصيلات عملاء.'
            ),
        ],
    ];
}

function api_reports_purchases_detail(PDO $db, array $filters): array
{
    [$purchaseWhere, $purchaseParams] = api_reports_purchase_where($filters, 'po');

    $summaryStmt = $db->prepare("
        SELECT
            COALESCE(SUM(po.total_amount), 0) AS total_amount,
            COALESCE(SUM(po.amount_paid), 0) AS amount_paid,
            COALESCE(SUM(po.total_amount - po.amount_paid), 0) AS outstanding,
            COUNT(*) AS orders_count,
            COUNT(DISTINCT po.supplier_id) AS suppliers_count
        FROM purchase_orders po
        WHERE {$purchaseWhere}
    ");
    $summaryStmt->execute($purchaseParams);
    $summary = $summaryStmt->fetch() ?: [];

    $quantityStmt = $db->prepare("
        SELECT COALESCE(SUM(pi.quantity), 0) AS total_quantity
        FROM purchase_items pi
        INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
        WHERE {$purchaseWhere}
    ");
    $quantityStmt->execute($purchaseParams);
    $totalQuantity = (float) $quantityStmt->fetchColumn();

    $bySupplierStmt = $db->prepare("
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
    $bySupplierStmt->execute($purchaseParams);
    $bySupplier = $bySupplierStmt->fetchAll() ?: [];

    $perUserStmt = $db->prepare("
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
    $perUserStmt->execute($purchaseParams);
    $perUser = $perUserStmt->fetchAll() ?: [];

    $topProductsStmt = $db->prepare("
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
    $topProductsStmt->execute($purchaseParams);
    $topProducts = $topProductsStmt->fetchAll() ?: [];

    $recentStmt = $db->prepare("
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
    $recentStmt->execute($purchaseParams);
    $recent = $recentStmt->fetchAll() ?: [];

    $totalAmount = (float) ($summary['total_amount'] ?? 0);
    $totalPaid = (float) ($summary['amount_paid'] ?? 0);
    $ordersCount = (int) ($summary['orders_count'] ?? 0);
    $avgOrder = $ordersCount > 0 ? $totalAmount / $ordersCount : 0.0;
    $paymentRate = $totalAmount > 0 ? ($totalPaid / $totalAmount) * 100 : 0.0;

    return [
        'report_key' => 'purchases',
        'title' => 'تقارير المشتريات',
        'subtitle' => 'تحليل المشتريات والسداد للموردين وحركة الشراء.',
        'filters' => $filters,
        'cards' => [
            api_reports_metric_card('إجمالي المشتريات', format_currency($totalAmount), number_format($ordersCount) . ' فاتورة شراء'),
            api_reports_metric_card('المدفوع للموردين', format_currency($totalPaid), number_format($paymentRate, 1) . '% نسبة السداد'),
            api_reports_metric_card('المتبقي للموردين', format_currency((float) ($summary['outstanding'] ?? 0)), number_format((int) ($summary['suppliers_count'] ?? 0)) . ' مورد'),
            api_reports_metric_card('متوسط الفاتورة', format_currency($avgOrder), number_format($totalQuantity, 2) . ' وحدات مشتراة'),
        ],
        'sections' => [
            api_reports_table_section(
                'أهم الموردين',
                [
                    ['key' => 'name', 'label' => 'المورد'],
                    ['key' => 'orders_count', 'label' => 'عدد الفواتير'],
                    ['key' => 'total_amount', 'label' => 'الإجمالي'],
                    ['key' => 'total_paid', 'label' => 'المدفوع'],
                    ['key' => 'outstanding', 'label' => 'المتبقي'],
                ],
                array_map(
                    static fn (array $row) => [
                        'name' => (string) ($row['name'] ?? ''),
                        'orders_count' => number_format((int) ($row['orders_count'] ?? 0)),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                        'total_paid' => format_currency((float) ($row['total_paid'] ?? 0)),
                        'outstanding' => format_currency((float) ($row['outstanding'] ?? 0)),
                    ],
                    $bySupplier
                ),
                'لا توجد مشتريات للفترة.'
            ),
            api_reports_table_section(
                'المشتريات حسب المستخدم',
                [
                    ['key' => 'full_name', 'label' => 'المستخدم'],
                    ['key' => 'purchases_count', 'label' => 'عدد العمليات'],
                    ['key' => 'total_amount', 'label' => 'الإجمالي'],
                    ['key' => 'total_paid', 'label' => 'المدفوع'],
                ],
                array_map(
                    static fn (array $row) => [
                        'full_name' => (string) ($row['full_name'] ?? ''),
                        'purchases_count' => number_format((int) ($row['purchases_count'] ?? 0)),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                        'total_paid' => format_currency((float) ($row['total_paid'] ?? 0)),
                    ],
                    $perUser
                ),
                'لا توجد عمليات شراء للمستخدمين.'
            ),
            api_reports_table_section(
                'أكثر المنتجات شراءً',
                [
                    ['key' => 'product_name', 'label' => 'المنتج'],
                    ['key' => 'total_quantity', 'label' => 'الكمية'],
                    ['key' => 'total_cost', 'label' => 'التكلفة'],
                ],
                array_map(
                    static fn (array $row) => [
                        'product_name' => (string) ($row['product_name'] ?? ''),
                        'total_quantity' => number_format((float) ($row['total_quantity'] ?? 0), 2),
                        'total_cost' => format_currency((float) ($row['total_cost'] ?? 0)),
                    ],
                    $topProducts
                ),
                'لا توجد منتجات مشتراة خلال الفترة.'
            ),
            api_reports_table_section(
                'آخر أوامر الشراء',
                [
                    ['key' => 'order_number', 'label' => 'رقم الطلب'],
                    ['key' => 'order_date', 'label' => 'التاريخ'],
                    ['key' => 'supplier_name', 'label' => 'المورد'],
                    ['key' => 'user_name', 'label' => 'المستخدم'],
                    ['key' => 'total_amount', 'label' => 'الإجمالي'],
                    ['key' => 'amount_paid', 'label' => 'المدفوع'],
                    ['key' => 'outstanding', 'label' => 'المتبقي'],
                ],
                array_map(
                    static fn (array $row) => [
                        'order_number' => (string) ($row['order_number'] ?? ''),
                        'order_date' => (string) ($row['order_date'] ?? ''),
                        'supplier_name' => (string) ($row['supplier_name'] ?? ''),
                        'user_name' => (string) ($row['user_name'] ?? ''),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                        'amount_paid' => format_currency((float) ($row['amount_paid'] ?? 0)),
                        'outstanding' => format_currency((float) ($row['total_amount'] ?? 0) - (float) ($row['amount_paid'] ?? 0)),
                    ],
                    $recent
                ),
                'لا توجد أوامر شراء حديثة.'
            ),
        ],
    ];
}

function api_reports_expenses_detail(PDO $db, array $filters): array
{
    $priorityLabels = [
        'critical' => 'مهم جدًا',
        'important' => 'متوسط الأهمية',
        'optional' => 'غير مهم',
    ];
    if (!array_key_exists($filters['priority'], $priorityLabels)) {
        $filters['priority'] = '';
    }

    [$expenseWhere, $expenseParams] = api_reports_expense_where($filters, 'e');
    if ($filters['priority'] !== '') {
        $expenseWhere .= ' AND e.priority = :priority';
        $expenseParams[':priority'] = $filters['priority'];
    }

    $summaryStmt = $db->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN e.priority = 'critical' THEN e.amount END), 0) AS critical_total,
            COALESCE(SUM(CASE WHEN e.priority = 'important' THEN e.amount END), 0) AS important_total,
            COALESCE(SUM(CASE WHEN e.priority = 'optional' THEN e.amount END), 0) AS optional_total,
            COALESCE(SUM(e.amount), 0) AS total_amount
        FROM expenses e
        WHERE {$expenseWhere}
    ");
    $summaryStmt->execute($expenseParams);
    $summary = $summaryStmt->fetch() ?: [];

    $byUserStmt = $db->prepare("
        SELECT u.full_name,
               COALESCE(SUM(e.amount), 0) AS total_spent
        FROM expenses e
        INNER JOIN users u ON u.id = e.user_id
        WHERE {$expenseWhere}
        GROUP BY u.id
        ORDER BY total_spent DESC
    ");
    $byUserStmt->execute($expenseParams);
    $byUser = $byUserStmt->fetchAll() ?: [];

    $dailyStmt = $db->prepare("
        SELECT e.expense_date,
               COALESCE(SUM(e.amount), 0) AS total_amount
        FROM expenses e
        WHERE {$expenseWhere}
        GROUP BY e.expense_date
        ORDER BY e.expense_date DESC
        LIMIT 14
    ");
    $dailyStmt->execute($expenseParams);
    $daily = $dailyStmt->fetchAll() ?: [];

    $recentStmt = $db->prepare("
        SELECT e.expense_date,
               e.title,
               e.amount,
               e.priority,
               u.full_name AS user_name
        FROM expenses e
        INNER JOIN users u ON u.id = e.user_id
        WHERE {$expenseWhere}
        ORDER BY e.expense_date DESC, e.id DESC
        LIMIT 15
    ");
    $recentStmt->execute($expenseParams);
    $recent = $recentStmt->fetchAll() ?: [];

    return [
        'report_key' => 'expenses',
        'title' => 'تقارير المصروفات',
        'subtitle' => 'متابعة الإنفاق حسب الأولوية والمستخدم واليوم.',
        'filters' => $filters,
        'cards' => [
            api_reports_metric_card('إجمالي المصروفات', format_currency((float) ($summary['total_amount'] ?? 0)), 'خلال الفترة المحددة'),
            api_reports_metric_card('هام جدًا', format_currency((float) ($summary['critical_total'] ?? 0)), 'أعلى أولوية'),
            api_reports_metric_card('متوسط الأهمية', format_currency((float) ($summary['important_total'] ?? 0)), 'متابعة التشغيل'),
            api_reports_metric_card('غير مهم', format_currency((float) ($summary['optional_total'] ?? 0)), 'يمكن تأجيله'),
        ],
        'sections' => [
            api_reports_table_section(
                'توزيع المصروفات حسب الأولوية',
                [
                    ['key' => 'priority', 'label' => 'الفئة'],
                    ['key' => 'amount', 'label' => 'القيمة'],
                ],
                [
                    ['priority' => 'مهم جدًا', 'amount' => format_currency((float) ($summary['critical_total'] ?? 0))],
                    ['priority' => 'متوسط الأهمية', 'amount' => format_currency((float) ($summary['important_total'] ?? 0))],
                    ['priority' => 'غير مهم', 'amount' => format_currency((float) ($summary['optional_total'] ?? 0))],
                ],
                'لا توجد مصروفات للفترة.'
            ),
            api_reports_table_section(
                'المصاريف حسب المستخدم',
                [
                    ['key' => 'full_name', 'label' => 'المستخدم'],
                    ['key' => 'total_spent', 'label' => 'إجمالي الإنفاق'],
                ],
                array_map(
                    static fn (array $row) => [
                        'full_name' => (string) ($row['full_name'] ?? ''),
                        'total_spent' => format_currency((float) ($row['total_spent'] ?? 0)),
                    ],
                    $byUser
                ),
                'لا يوجد إنفاق خلال الفترة.'
            ),
            api_reports_table_section(
                'الإنفاق اليومي',
                [
                    ['key' => 'expense_date', 'label' => 'التاريخ'],
                    ['key' => 'total_amount', 'label' => 'إجمالي المصروف'],
                ],
                array_map(
                    static fn (array $row) => [
                        'expense_date' => (string) ($row['expense_date'] ?? ''),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                    ],
                    $daily
                ),
                'لا توجد بيانات يومية.'
            ),
            api_reports_table_section(
                'آخر المصروفات المسجلة',
                [
                    ['key' => 'expense_date', 'label' => 'التاريخ'],
                    ['key' => 'title', 'label' => 'العنوان'],
                    ['key' => 'priority', 'label' => 'الأولوية'],
                    ['key' => 'user_name', 'label' => 'المستخدم'],
                    ['key' => 'amount', 'label' => 'المبلغ'],
                ],
                array_map(
                    static fn (array $row) => [
                        'expense_date' => (string) ($row['expense_date'] ?? ''),
                        'title' => (string) ($row['title'] ?? ''),
                        'priority' => $priorityLabels[(string) ($row['priority'] ?? '')] ?? '—',
                        'user_name' => (string) ($row['user_name'] ?? ''),
                        'amount' => format_currency((float) ($row['amount'] ?? 0)),
                    ],
                    $recent
                ),
                'لا توجد مصروفات حديثة.'
            ),
        ],
    ];
}

function api_reports_products_detail(PDO $db, array $filters): array
{
    [$salesWhere, $salesParams] = api_reports_sales_where($filters, 's');
    [$purchaseWhere, $purchaseParams] = api_reports_purchase_where($filters, 'po');
    [$salesWhereProfit, $salesProfitParams] = api_reports_sales_where($filters, 's', 'prod_sales');
    [$purchaseWhereProfit, $purchaseProfitParams] = api_reports_purchase_where($filters, 'po', 'prod_purch');

    $salesProductCondition = '';
    $purchaseProductCondition = '';
    if (!empty($filters['product_id'])) {
        $salesProductCondition = ' AND si.product_id = :product_filter_sales';
        $salesParams[':product_filter_sales'] = $filters['product_id'];
        $salesProfitParams[':product_filter_sales_profit'] = $filters['product_id'];

        $purchaseProductCondition = ' AND pi.product_id = :product_filter_purchase';
        $purchaseParams[':product_filter_purchase'] = $filters['product_id'];
        $purchaseProfitParams[':product_filter_purchase_profit'] = $filters['product_id'];
    }

    $purchaseVolumeStmt = $db->prepare("
        SELECT COALESCE(SUM(pi.quantity), 0) AS total_quantity,
               COALESCE(SUM(pi.line_total), 0) AS total_value
        FROM purchase_items pi
        INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
        WHERE {$purchaseWhere}{$purchaseProductCondition}
    ");
    $purchaseVolumeStmt->execute($purchaseParams);
    $purchaseVolume = $purchaseVolumeStmt->fetch() ?: [];

    $salesVolumeStmt = $db->prepare("
        SELECT COALESCE(SUM(si.quantity), 0) AS total_quantity,
               COALESCE(SUM(si.line_total), 0) AS total_value
        FROM sale_items si
        INNER JOIN sales s ON s.id = si.sale_id
        WHERE {$salesWhere}{$salesProductCondition}
    ");
    $salesVolumeStmt->execute($salesParams);
    $salesVolume = $salesVolumeStmt->fetch() ?: [];

    $topSoldStmt = $db->prepare("
        SELECT prod.name AS product_name,
               COALESCE(SUM(si.quantity), 0) AS total_quantity,
               COALESCE(SUM(si.line_total), 0) AS total_revenue
        FROM sale_items si
        INNER JOIN sales s ON s.id = si.sale_id
        INNER JOIN products prod ON prod.id = si.product_id
        WHERE {$salesWhere}{$salesProductCondition}
        GROUP BY prod.id
        ORDER BY total_revenue DESC
        LIMIT 10
    ");
    $topSoldStmt->execute($salesParams);
    $topSold = $topSoldStmt->fetchAll() ?: [];

    $topPurchasedStmt = $db->prepare("
        SELECT prod.name AS product_name,
               COALESCE(SUM(pi.quantity), 0) AS total_quantity,
               COALESCE(SUM(pi.line_total), 0) AS total_cost
        FROM purchase_items pi
        INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
        INNER JOIN products prod ON prod.id = pi.product_id
        WHERE {$purchaseWhere}{$purchaseProductCondition}
        GROUP BY prod.id
        ORDER BY total_cost DESC
        LIMIT 10
    ");
    $topPurchasedStmt->execute($purchaseParams);
    $topPurchased = $topPurchasedStmt->fetchAll() ?: [];

    $salesProfitWhereClause = $salesWhereProfit;
    $purchaseProfitWhereClause = $purchaseWhereProfit;
    if (!empty($filters['product_id'])) {
        $salesProfitWhereClause .= ' AND si.product_id = :product_filter_sales_profit';
        $purchaseProfitWhereClause .= ' AND pi.product_id = :product_filter_purchase_profit';
    }

    $profitabilityStmt = $db->prepare("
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
    ");
    $profitabilityStmt->execute(array_merge($salesProfitParams, $purchaseProfitParams));
    $profitability = $profitabilityStmt->fetchAll() ?: [];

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
    $warehouseSummary = $warehouseSummaryStmt->fetchAll() ?: [];

    $purchasedQty = (float) ($purchaseVolume['total_quantity'] ?? 0);
    $soldQty = (float) ($salesVolume['total_quantity'] ?? 0);
    $netMovement = $soldQty - $purchasedQty;
    $topProductName = (string) ($topSold[0]['product_name'] ?? '');
    $topProductRevenue = (float) ($topSold[0]['total_revenue'] ?? 0);

    return [
        'report_key' => 'products',
        'title' => 'تقارير المنتجات',
        'subtitle' => 'تحليل كميات البيع والشراء وربحية المنتجات والمخزون.',
        'filters' => $filters,
        'cards' => [
            api_reports_metric_card('الكميات المشتراة', number_format($purchasedQty, 2), 'بتكلفة ' . format_currency((float) ($purchaseVolume['total_value'] ?? 0))),
            api_reports_metric_card('الكميات المباعة', number_format($soldQty, 2), 'بإيراد ' . format_currency((float) ($salesVolume['total_value'] ?? 0))),
            api_reports_metric_card('صافي حركة المخزون', number_format($netMovement, 2), $netMovement >= 0 ? 'انخفاض المخزون' : 'زيادة المخزون'),
            api_reports_metric_card('أفضل منتج', $topProductName !== '' ? $topProductName : '—', $topProductName !== '' ? format_currency($topProductRevenue) . ' مبيعات' : 'لا توجد بيانات'),
        ],
        'sections' => [
            api_reports_table_section(
                'الأكثر مبيعًا',
                [
                    ['key' => 'product_name', 'label' => 'المنتج'],
                    ['key' => 'total_quantity', 'label' => 'الكمية'],
                    ['key' => 'total_revenue', 'label' => 'إيراد المبيعات'],
                ],
                array_map(
                    static fn (array $row) => [
                        'product_name' => (string) ($row['product_name'] ?? ''),
                        'total_quantity' => number_format((float) ($row['total_quantity'] ?? 0), 2),
                        'total_revenue' => format_currency((float) ($row['total_revenue'] ?? 0)),
                    ],
                    $topSold
                ),
                'لا توجد مبيعات منتجات.'
            ),
            api_reports_table_section(
                'الأكثر شراءً',
                [
                    ['key' => 'product_name', 'label' => 'المنتج'],
                    ['key' => 'total_quantity', 'label' => 'الكمية'],
                    ['key' => 'total_cost', 'label' => 'تكلفة الشراء'],
                ],
                array_map(
                    static fn (array $row) => [
                        'product_name' => (string) ($row['product_name'] ?? ''),
                        'total_quantity' => number_format((float) ($row['total_quantity'] ?? 0), 2),
                        'total_cost' => format_currency((float) ($row['total_cost'] ?? 0)),
                    ],
                    $topPurchased
                ),
                'لا توجد مشتريات منتجات.'
            ),
            api_reports_table_section(
                'ربحية المنتجات',
                [
                    ['key' => 'name', 'label' => 'المنتج'],
                    ['key' => 'sale_qty', 'label' => 'كمية البيع'],
                    ['key' => 'sale_value', 'label' => 'قيمة البيع'],
                    ['key' => 'purchase_qty', 'label' => 'كمية الشراء'],
                    ['key' => 'purchase_value', 'label' => 'قيمة الشراء'],
                ],
                array_map(
                    static fn (array $row) => [
                        'name' => (string) ($row['name'] ?? ''),
                        'sale_qty' => number_format((float) ($row['sale_qty'] ?? 0), 2),
                        'sale_value' => format_currency((float) ($row['sale_value'] ?? 0)),
                        'purchase_qty' => number_format((float) ($row['purchase_qty'] ?? 0), 2),
                        'purchase_value' => format_currency((float) ($row['purchase_value'] ?? 0)),
                    ],
                    $profitability
                ),
                'لا توجد بيانات ربحية للمنتجات.'
            ),
            api_reports_table_section(
                'ملخص المخازن',
                [
                    ['key' => 'name', 'label' => 'المخزن'],
                    ['key' => 'products_count', 'label' => 'عدد المنتجات'],
                    ['key' => 'total_units', 'label' => 'إجمالي الوحدات'],
                    ['key' => 'stock_value', 'label' => 'قيمة المخزون'],
                ],
                array_map(
                    static fn (array $row) => [
                        'name' => (string) ($row['name'] ?? ''),
                        'products_count' => number_format((int) ($row['products_count'] ?? 0)),
                        'total_units' => number_format((float) ($row['total_units'] ?? 0), 2),
                        'stock_value' => format_currency((float) ($row['stock_value'] ?? 0)),
                    ],
                    $warehouseSummary
                ),
                'لا توجد مخازن لعرضها.'
            ),
        ],
    ];
}

function api_reports_clients_detail(PDO $db, array $filters): array
{
    [$salesWhere, $salesParams] = api_reports_sales_where($filters, 's');

    $statsStmt = $db->prepare("
        SELECT
            COUNT(DISTINCT s.client_id) AS active_clients,
            COALESCE(SUM(s.amount - s.amount_paid), 0) AS outstanding_total,
            COALESCE(SUM(s.amount), 0) AS total_amount,
            COALESCE(AVG(s.amount), 0) AS average_invoice
        FROM sales s
        WHERE {$salesWhere}
    ");
    $statsStmt->execute($salesParams);
    $stats = $statsStmt->fetch() ?: [];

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
    $salesByClient = $salesByClientStmt->fetchAll() ?: [];

    $topOutstandingStmt = $db->prepare("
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
    $topOutstandingStmt->execute($salesParams);
    $topOutstanding = $topOutstandingStmt->fetchAll() ?: [];

    $engagementStmt = $db->prepare("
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
    $engagementStmt->execute($salesParams);
    $engagement = $engagementStmt->fetchAll() ?: [];

    $agingStmt = $db->prepare("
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
    $agingStmt->execute($salesParams);
    $aging = $agingStmt->fetch() ?: [];

    $paymentsWhere = 'cp.payment_date BETWEEN :date_from AND :date_to';
    $paymentsParams = [
        ':date_from' => $filters['date_from'],
        ':date_to' => $filters['date_to'],
    ];
    if (!empty($filters['client_id'])) {
        $paymentsWhere .= ' AND cp.client_id = :payment_client_id';
        $paymentsParams[':payment_client_id'] = $filters['client_id'];
    }
    if (!empty($filters['user_id'])) {
        $paymentsWhere .= ' AND cp.user_id = :payment_user_id';
        $paymentsParams[':payment_user_id'] = $filters['user_id'];
    }
    $recentPaymentsStmt = $db->prepare("
        SELECT cp.payment_date,
               cp.amount,
               cp.notes,
               c.name AS client_name,
               u.full_name AS user_name
        FROM client_payments cp
        INNER JOIN clients c ON c.id = cp.client_id
        INNER JOIN users u ON u.id = cp.user_id
        WHERE {$paymentsWhere}
        ORDER BY cp.payment_date DESC, cp.id DESC
        LIMIT 12
    ");
    $recentPaymentsStmt->execute($paymentsParams);
    $recentPayments = $recentPaymentsStmt->fetchAll() ?: [];

    $totalAmount = (float) ($stats['total_amount'] ?? 0);
    $outstanding = (float) ($stats['outstanding_total'] ?? 0);
    $collectionRate = $totalAmount > 0 ? (($totalAmount - $outstanding) / $totalAmount) * 100 : 0.0;

    return [
        'report_key' => 'clients',
        'title' => 'تقارير العملاء',
        'subtitle' => 'تحليل نشاط العملاء والتحصيلات والذمم المدينة.',
        'filters' => $filters,
        'cards' => [
            api_reports_metric_card('العملاء النشطون', number_format((int) ($stats['active_clients'] ?? 0)), 'تعاملوا خلال الفترة'),
            api_reports_metric_card('الرصيد المستحق', format_currency($outstanding), number_format((int) ($stats['active_clients'] ?? 0)) . ' عميل'),
            api_reports_metric_card('متوسط الفاتورة', format_currency((float) ($stats['average_invoice'] ?? 0)), 'متوسط حسب المبيعات'),
            api_reports_metric_card('معدل التحصيل', number_format($collectionRate, 1) . '%', format_currency($totalAmount)),
        ],
        'sections' => [
            api_reports_table_section(
                'أفضل العملاء',
                [
                    ['key' => 'name', 'label' => 'العميل'],
                    ['key' => 'invoices_count', 'label' => 'عدد الفواتير'],
                    ['key' => 'total_amount', 'label' => 'الإجمالي'],
                    ['key' => 'total_paid', 'label' => 'المحصل'],
                    ['key' => 'outstanding', 'label' => 'المتبقي'],
                ],
                array_map(
                    static fn (array $row) => [
                        'name' => (string) ($row['name'] ?? ''),
                        'invoices_count' => number_format((int) ($row['invoices_count'] ?? 0)),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                        'total_paid' => format_currency((float) ($row['total_paid'] ?? 0)),
                        'outstanding' => format_currency((float) ($row['outstanding'] ?? 0)),
                    ],
                    $salesByClient
                ),
                'لا توجد بيانات عملاء.'
            ),
            api_reports_table_section(
                'العملاء حسب آخر تعامل',
                [
                    ['key' => 'name', 'label' => 'العميل'],
                    ['key' => 'invoices_count', 'label' => 'عدد الفواتير'],
                    ['key' => 'total_amount', 'label' => 'إجمالي المبيعات'],
                    ['key' => 'last_sale', 'label' => 'آخر فاتورة'],
                ],
                array_map(
                    static fn (array $row) => [
                        'name' => (string) ($row['name'] ?? ''),
                        'invoices_count' => number_format((int) ($row['invoices_count'] ?? 0)),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                        'last_sale' => (string) ($row['last_sale'] ?? ''),
                    ],
                    $engagement
                ),
                'لا توجد تفاعلات عملاء.'
            ),
            api_reports_table_section(
                'أعلى العملاء مديونية',
                [
                    ['key' => 'name', 'label' => 'العميل'],
                    ['key' => 'outstanding', 'label' => 'المتبقي'],
                ],
                array_map(
                    static fn (array $row) => [
                        'name' => (string) ($row['name'] ?? ''),
                        'outstanding' => format_currency((float) ($row['outstanding'] ?? 0)),
                    ],
                    $topOutstanding
                ),
                'لا توجد ذمم مدينة.'
            ),
            api_reports_table_section(
                'تصنيف الذمم',
                [
                    ['key' => 'bucket', 'label' => 'الفئة'],
                    ['key' => 'count', 'label' => 'عدد العملاء'],
                ],
                [
                    ['bucket' => 'مسدد بالكامل', 'count' => number_format((int) ($aging['settled'] ?? 0))],
                    ['bucket' => 'حتى 1,000', 'count' => number_format((int) ($aging['up_to_1k'] ?? 0))],
                    ['bucket' => 'حتى 5,000', 'count' => number_format((int) ($aging['up_to_5k'] ?? 0))],
                    ['bucket' => 'أكثر من 5,000', 'count' => number_format((int) ($aging['above_5k'] ?? 0))],
                ],
                'لا توجد ذمم لتصنيفها.'
            ),
            api_reports_table_section(
                'آخر تحصيلات العملاء',
                [
                    ['key' => 'payment_date', 'label' => 'التاريخ'],
                    ['key' => 'client_name', 'label' => 'العميل'],
                    ['key' => 'user_name', 'label' => 'المستخدم'],
                    ['key' => 'amount', 'label' => 'المبلغ'],
                    ['key' => 'notes', 'label' => 'ملاحظات'],
                ],
                array_map(
                    static fn (array $row) => [
                        'payment_date' => (string) ($row['payment_date'] ?? ''),
                        'client_name' => (string) ($row['client_name'] ?? ''),
                        'user_name' => (string) ($row['user_name'] ?? ''),
                        'amount' => format_currency((float) ($row['amount'] ?? 0)),
                        'notes' => (string) ($row['notes'] ?? ''),
                    ],
                    $recentPayments
                ),
                'لا توجد تحصيلات حديثة.'
            ),
        ],
    ];
}

function api_reports_suppliers_detail(PDO $db, array $filters): array
{
    [$purchaseWhere, $purchaseParams] = api_reports_purchase_where($filters, 'po');

    $statsStmt = $db->prepare("
        SELECT
            COUNT(DISTINCT po.supplier_id) AS suppliers_count,
            COALESCE(SUM(po.total_amount), 0) AS total_amount,
            COALESCE(SUM(po.total_amount - po.amount_paid), 0) AS outstanding,
            COALESCE(AVG(po.total_amount), 0) AS average_order
        FROM purchase_orders po
        WHERE {$purchaseWhere}
    ");
    $statsStmt->execute($purchaseParams);
    $stats = $statsStmt->fetch() ?: [];

    $bySupplierStmt = $db->prepare("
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
    $bySupplierStmt->execute($purchaseParams);
    $bySupplier = $bySupplierStmt->fetchAll() ?: [];

    $perUserStmt = $db->prepare("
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
    $perUserStmt->execute($purchaseParams);
    $perUser = $perUserStmt->fetchAll() ?: [];

    $agingStmt = $db->prepare("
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
    $agingStmt->execute($purchaseParams);
    $aging = $agingStmt->fetch() ?: [];

    $recentStmt = $db->prepare("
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
    $recentStmt->execute($purchaseParams);
    $recent = $recentStmt->fetchAll() ?: [];

    return [
        'report_key' => 'suppliers',
        'title' => 'تقارير الموردين',
        'subtitle' => 'تحليل المشتريات والالتزامات تجاه الموردين.',
        'filters' => $filters,
        'cards' => [
            api_reports_metric_card('عدد الموردين', number_format((int) ($stats['suppliers_count'] ?? 0)), 'تعاملوا خلال الفترة'),
            api_reports_metric_card('قيمة المشتريات', format_currency((float) ($stats['total_amount'] ?? 0)), 'متوسط ' . format_currency((float) ($stats['average_order'] ?? 0))),
            api_reports_metric_card('المبالغ المتبقية', format_currency((float) ($stats['outstanding'] ?? 0)), 'ذمم لصالح الموردين'),
            api_reports_metric_card('أعلى فاتورة', format_currency((float) ($bySupplier[0]['total_amount'] ?? 0)), $bySupplier ? (string) ($bySupplier[0]['name'] ?? '') : '—'),
        ],
        'sections' => [
            api_reports_table_section(
                'أفضل الموردين',
                [
                    ['key' => 'name', 'label' => 'المورد'],
                    ['key' => 'orders_count', 'label' => 'عدد الفواتير'],
                    ['key' => 'total_amount', 'label' => 'الإجمالي'],
                    ['key' => 'total_paid', 'label' => 'المدفوع'],
                    ['key' => 'outstanding', 'label' => 'المتبقي'],
                ],
                array_map(
                    static fn (array $row) => [
                        'name' => (string) ($row['name'] ?? ''),
                        'orders_count' => number_format((int) ($row['orders_count'] ?? 0)),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                        'total_paid' => format_currency((float) ($row['total_paid'] ?? 0)),
                        'outstanding' => format_currency((float) ($row['outstanding'] ?? 0)),
                    ],
                    $bySupplier
                ),
                'لا توجد بيانات موردين.'
            ),
            api_reports_table_section(
                'المشتريات حسب المستخدم',
                [
                    ['key' => 'full_name', 'label' => 'المستخدم'],
                    ['key' => 'purchases_count', 'label' => 'عدد العمليات'],
                    ['key' => 'total_amount', 'label' => 'القيمة'],
                    ['key' => 'total_paid', 'label' => 'المدفوع'],
                ],
                array_map(
                    static fn (array $row) => [
                        'full_name' => (string) ($row['full_name'] ?? ''),
                        'purchases_count' => number_format((int) ($row['purchases_count'] ?? 0)),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                        'total_paid' => format_currency((float) ($row['total_paid'] ?? 0)),
                    ],
                    $perUser
                ),
                'لا توجد عمليات شراء للمستخدمين.'
            ),
            api_reports_table_section(
                'تصنيف الذمم',
                [
                    ['key' => 'bucket', 'label' => 'الفئة'],
                    ['key' => 'count', 'label' => 'عدد الموردين'],
                ],
                [
                    ['bucket' => 'مسدد بالكامل', 'count' => number_format((int) ($aging['settled'] ?? 0))],
                    ['bucket' => 'حتى 1,000', 'count' => number_format((int) ($aging['up_to_1k'] ?? 0))],
                    ['bucket' => 'حتى 5,000', 'count' => number_format((int) ($aging['up_to_5k'] ?? 0))],
                    ['bucket' => 'أكثر من 5,000', 'count' => number_format((int) ($aging['above_5k'] ?? 0))],
                ],
                'لا توجد ذمم موردين.'
            ),
            api_reports_table_section(
                'آخر أوامر الشراء',
                [
                    ['key' => 'order_number', 'label' => 'رقم الطلب'],
                    ['key' => 'order_date', 'label' => 'التاريخ'],
                    ['key' => 'supplier_name', 'label' => 'المورد'],
                    ['key' => 'user_name', 'label' => 'المستخدم'],
                    ['key' => 'total_amount', 'label' => 'الإجمالي'],
                    ['key' => 'amount_paid', 'label' => 'المدفوع'],
                ],
                array_map(
                    static fn (array $row) => [
                        'order_number' => (string) ($row['order_number'] ?? ''),
                        'order_date' => (string) ($row['order_date'] ?? ''),
                        'supplier_name' => (string) ($row['supplier_name'] ?? ''),
                        'user_name' => (string) ($row['user_name'] ?? ''),
                        'total_amount' => format_currency((float) ($row['total_amount'] ?? 0)),
                        'amount_paid' => format_currency((float) ($row['amount_paid'] ?? 0)),
                    ],
                    $recent
                ),
                'لا توجد أوامر شراء حديثة.'
            ),
        ],
    ];
}

function api_reports_profit_detail(PDO $db, array $filters): array
{
    [$salesWhere, $salesParams] = api_reports_sales_where($filters, 's');
    [$purchaseWhere, $purchaseParams] = api_reports_purchase_where($filters, 'po');
    [$expenseWhere, $expenseParams] = api_reports_expense_where($filters, 'e');
    [$cashWhere, $cashParams] = api_reports_cash_where($filters, 'ct');

    $salesSummaryStmt = $db->prepare("
        SELECT COALESCE(SUM(s.amount), 0) AS total_amount,
               COALESCE(SUM(s.amount_paid), 0) AS amount_paid
        FROM sales s
        WHERE {$salesWhere}
    ");
    $salesSummaryStmt->execute($salesParams);
    $salesSummary = $salesSummaryStmt->fetch() ?: [];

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
    $revCost = $revCostStmt->fetch() ?: [];

    $purchasesSummaryStmt = $db->prepare("
        SELECT COALESCE(SUM(po.total_amount), 0) AS total_amount,
               COALESCE(SUM(po.amount_paid), 0) AS amount_paid
        FROM purchase_orders po
        WHERE {$purchaseWhere}
    ");
    $purchasesSummaryStmt->execute($purchaseParams);
    $purchasesSummary = $purchasesSummaryStmt->fetch() ?: [];

    $expensesStmt = $db->prepare("
        SELECT COALESCE(SUM(e.amount), 0) AS total_amount
        FROM expenses e
        WHERE {$expenseWhere}
    ");
    $expensesStmt->execute($expenseParams);
    $expensesTotal = (float) $expensesStmt->fetchColumn();

    $cashTotalsStmt = $db->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN ct.amount >= 0 THEN ct.amount END), 0) AS total_in,
            COALESCE(SUM(CASE WHEN ct.amount < 0 THEN -ct.amount END), 0) AS total_out,
            COALESCE(SUM(ct.amount), 0) AS net_flow
        FROM cash_transactions ct
        WHERE {$cashWhere}
    ");
    $cashTotalsStmt->execute($cashParams);
    $cashTotals = $cashTotalsStmt->fetch() ?: [];

    $cashAccountsStmt = $db->prepare("
        SELECT ca.name,
               COALESCE(SUM(CASE WHEN ct.amount >= 0 THEN ct.amount END), 0) AS total_in,
               COALESCE(SUM(CASE WHEN ct.amount < 0 THEN -ct.amount END), 0) AS total_out,
               COALESCE(SUM(ct.amount), 0) AS net_flow
        FROM cash_transactions ct
        INNER JOIN cash_accounts ca ON ca.id = ct.account_id
        WHERE {$cashWhere}
        GROUP BY ca.id, ca.name
        ORDER BY net_flow DESC
    ");
    $cashAccountsStmt->execute($cashParams);
    $cashAccounts = $cashAccountsStmt->fetchAll() ?: [];

    $recentCashStmt = $db->prepare("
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
    $recentCashStmt->execute($cashParams);
    $recentCash = $recentCashStmt->fetchAll() ?: [];

    $totalRevenue = (float) ($revCost['revenue'] ?? 0);
    $totalCost = (float) ($revCost['cost'] ?? 0);
    $netProfitProjected = $totalRevenue - $totalCost - $expensesTotal;
    $netProfitRealized = (float) ($salesSummary['amount_paid'] ?? 0) - $totalCost - $expensesTotal;
    $grossMargin = $totalRevenue > 0 ? ($netProfitProjected / $totalRevenue) * 100 : 0.0;
    $collectionRate = (float) ($salesSummary['total_amount'] ?? 0) > 0
        ? ((float) ($salesSummary['amount_paid'] ?? 0) / (float) ($salesSummary['total_amount'] ?? 0)) * 100
        : 0.0;
    $purchasePaymentRate = (float) ($purchasesSummary['total_amount'] ?? 0) > 0
        ? ((float) ($purchasesSummary['amount_paid'] ?? 0) / (float) ($purchasesSummary['total_amount'] ?? 0)) * 100
        : 0.0;

    return [
        'report_key' => 'profit',
        'title' => 'تقارير الأرباح والتدفقات',
        'subtitle' => 'متابعة الربحية والتدفقات النقدية للمبيعات والمشتريات والمصروفات.',
        'filters' => $filters,
        'cards' => [
            api_reports_metric_card('صافي الربح التقديري', format_currency($netProfitProjected), 'هامش ' . number_format($grossMargin, 1) . '%'),
            api_reports_metric_card('صافي الربح المتحصل', format_currency($netProfitRealized), number_format($collectionRate, 1) . '% معدل تحصيل'),
            api_reports_metric_card('التدفق الداخل', format_currency((float) ($cashTotals['total_in'] ?? 0)), 'الخارج ' . format_currency((float) ($cashTotals['total_out'] ?? 0))),
            api_reports_metric_card('صافي التدفق', format_currency((float) ($cashTotals['net_flow'] ?? 0)), (float) ($cashTotals['net_flow'] ?? 0) >= 0 ? 'زيادة في السيولة' : 'انخفاض في السيولة'),
        ],
        'sections' => [
            api_reports_table_section(
                'ملخص الأرباح',
                [
                    ['key' => 'label', 'label' => 'البند'],
                    ['key' => 'value', 'label' => 'القيمة'],
                ],
                [
                    ['label' => 'إجمالي المبيعات', 'value' => format_currency($totalRevenue)],
                    ['label' => 'تكلفة البضاعة', 'value' => format_currency($totalCost)],
                    ['label' => 'إجمالي المصروفات', 'value' => format_currency($expensesTotal)],
                    ['label' => 'صافي الربح التقديري', 'value' => format_currency($netProfitProjected)],
                    ['label' => 'صافي الربح المتحصل', 'value' => format_currency($netProfitRealized)],
                ],
                'لا توجد بيانات أرباح.'
            ),
            api_reports_table_section(
                'مؤشرات الأداء',
                [
                    ['key' => 'label', 'label' => 'المؤشر'],
                    ['key' => 'value', 'label' => 'القيمة'],
                ],
                [
                    ['label' => 'معدل تحصيل المبيعات', 'value' => number_format($collectionRate, 1) . '%'],
                    ['label' => 'معدل سداد الموردين', 'value' => number_format($purchasePaymentRate, 1) . '%'],
                    ['label' => 'التدفق الداخل', 'value' => format_currency((float) ($cashTotals['total_in'] ?? 0))],
                    ['label' => 'التدفق الخارج', 'value' => format_currency((float) ($cashTotals['total_out'] ?? 0))],
                    ['label' => 'صافي التدفق', 'value' => format_currency((float) ($cashTotals['net_flow'] ?? 0))],
                ],
                'لا توجد مؤشرات متاحة.'
            ),
            api_reports_table_section(
                'التدفق حسب الصندوق',
                [
                    ['key' => 'name', 'label' => 'الصندوق'],
                    ['key' => 'total_in', 'label' => 'الداخل'],
                    ['key' => 'total_out', 'label' => 'الخارج'],
                    ['key' => 'net_flow', 'label' => 'الصافي'],
                ],
                array_map(
                    static fn (array $row) => [
                        'name' => (string) ($row['name'] ?? ''),
                        'total_in' => format_currency((float) ($row['total_in'] ?? 0)),
                        'total_out' => format_currency((float) ($row['total_out'] ?? 0)),
                        'net_flow' => format_currency((float) ($row['net_flow'] ?? 0)),
                    ],
                    $cashAccounts
                ),
                'لا توجد حركات نقدية للصناديق.'
            ),
            api_reports_table_section(
                'آخر الحركات النقدية',
                [
                    ['key' => 'created_at', 'label' => 'التاريخ'],
                    ['key' => 'account_name', 'label' => 'الصندوق'],
                    ['key' => 'user_name', 'label' => 'المستخدم'],
                    ['key' => 'amount', 'label' => 'القيمة'],
                    ['key' => 'description', 'label' => 'الوصف'],
                ],
                array_map(
                    static fn (array $row) => [
                        'created_at' => (string) ($row['created_at'] ?? ''),
                        'account_name' => (string) ($row['account_name'] ?? ''),
                        'user_name' => (string) ($row['user_name'] ?? ''),
                        'amount' => format_currency((float) ($row['amount'] ?? 0)),
                        'description' => (string) ($row['description'] ?? ''),
                    ],
                    $recentCash
                ),
                'لا توجد حركات نقدية حديثة.'
            ),
        ],
    ];
}

function api_reports_invoice_profit_detail(PDO $db, array $filters): array
{
    [$salesWhere, $salesParams] = api_reports_sales_where($filters, 's');

    $costExpression = "COALESCE(SUM(si.quantity * (
        SELECT CASE WHEN SUM(pi.quantity) > 0 THEN SUM(pi.line_total) / SUM(pi.quantity) ELSE 0 END
        FROM purchase_items pi
        INNER JOIN purchase_orders po ON po.id = pi.purchase_order_id
        WHERE pi.product_id = si.product_id AND po.order_date <= s.sale_date
    )), 0)";

    $stmt = $db->prepare("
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
        WHERE {$salesWhere}
        GROUP BY s.id
        ORDER BY s.sale_date DESC, s.id DESC
        LIMIT 150
    ");
    $stmt->execute($salesParams);
    $rows = $stmt->fetchAll() ?: [];

    $profitRows = [];
    $totalRevenue = 0.0;
    $totalCost = 0.0;
    $maxProfit = 0.0;
    foreach ($rows as $row) {
        $gross = (float) ($row['gross_revenue'] ?? 0);
        $cost = (float) ($row['estimated_cost'] ?? 0);
        $profit = $gross - $cost;
        $margin = $gross > 0 ? ($profit / $gross) * 100 : 0.0;
        $maxProfit = max($maxProfit, $profit);
        $totalRevenue += $gross;
        $totalCost += $cost;
        $profitRows[] = [
            'invoice' => '#' . (int) ($row['id'] ?? 0),
            'sale_date' => (string) ($row['sale_date'] ?? ''),
            'client_name' => (string) ($row['client_name'] ?? ''),
            'user_name' => (string) ($row['user_name'] ?? ''),
            'gross_revenue' => format_currency($gross),
            'estimated_cost' => format_currency($cost),
            'estimated_profit' => format_currency($profit),
            'margin' => $margin !== 0.0 ? number_format($margin, 1) . '%' : '—',
            'outstanding' => format_currency((float) ($row['amount'] ?? 0) - (float) ($row['amount_paid'] ?? 0)),
        ];
    }

    $totalProfit = $totalRevenue - $totalCost;
    $avgMargin = $totalRevenue > 0 ? ($totalProfit / $totalRevenue) * 100 : 0.0;

    return [
        'report_key' => 'invoice-profit',
        'title' => 'ربحية فواتير البيع',
        'subtitle' => 'حساب الربح لكل فاتورة بيع حسب تكلفة المشتريات حتى تاريخها.',
        'filters' => $filters,
        'note' => 'تُحسب التكلفة على أساس متوسط سعر شراء المنتج حتى تاريخ الفاتورة، وقد تختلف إذا لم تُسجل مشتريات سابقة.',
        'cards' => [
            api_reports_metric_card('إجمالي إيرادات الفواتير', format_currency($totalRevenue), number_format(count($profitRows)) . ' فاتورة'),
            api_reports_metric_card('التكلفة التقديرية', format_currency($totalCost), 'حتى تاريخ الفاتورة'),
            api_reports_metric_card('الربح التقديري', format_currency($totalProfit), 'هامش ' . number_format($avgMargin, 1) . '%'),
            api_reports_metric_card('أعلى فاتورة ربحًا', format_currency($maxProfit), count($profitRows) > 0 ? 'من بين ' . count($profitRows) . ' فاتورة' : 'لا توجد بيانات'),
        ],
        'sections' => [
            api_reports_table_section(
                'ربحية الفواتير',
                [
                    ['key' => 'invoice', 'label' => '#'],
                    ['key' => 'sale_date', 'label' => 'التاريخ'],
                    ['key' => 'client_name', 'label' => 'العميل'],
                    ['key' => 'user_name', 'label' => 'المستخدم'],
                    ['key' => 'gross_revenue', 'label' => 'الإيراد'],
                    ['key' => 'estimated_cost', 'label' => 'التكلفة'],
                    ['key' => 'estimated_profit', 'label' => 'الربح'],
                    ['key' => 'margin', 'label' => 'الهامش'],
                    ['key' => 'outstanding', 'label' => 'المتبقي'],
                ],
                $profitRows,
                'لا توجد فواتير خلال الفترة.'
            ),
        ],
    ];
}

function api_reports_detail(PDO $db, string $reportKey, array $filters): array
{
    return match ($reportKey) {
        'sales' => api_reports_sales_detail($db, $filters),
        'purchases' => api_reports_purchases_detail($db, $filters),
        'expenses' => api_reports_expenses_detail($db, $filters),
        'products' => api_reports_products_detail($db, $filters),
        'clients' => api_reports_clients_detail($db, $filters),
        'suppliers' => api_reports_suppliers_detail($db, $filters),
        'profit' => api_reports_profit_detail($db, $filters),
        'invoice-profit' => api_reports_invoice_profit_detail($db, $filters),
        default => api_error('التقرير المطلوب غير موجود.', 404),
    };
}
