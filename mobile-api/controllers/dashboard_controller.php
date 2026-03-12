<?php

function api_dashboard_company_name(): string
{
    try {
        $clientCode = active_client_code();
        if ($clientCode !== '') {
            $stmt = master_db()->prepare('
                SELECT company_name, customer_name_ar
                FROM customers
                WHERE client_code = :code
                LIMIT 1
            ');
            $stmt->execute([':code' => $clientCode]);
            $row = $stmt->fetch();
            if ($row) {
                $companyName = trim((string) ($row['company_name'] ?? ''));
                if ($companyName === '') {
                    $companyName = trim((string) ($row['customer_name_ar'] ?? ''));
                }
                if ($companyName !== '') {
                    return $companyName;
                }
            }
        }
    } catch (Throwable $e) {
        // Keep dashboard available even if customer lookup fails.
    }

    $companyName = trim((string) get_app_setting('company_name', ''));
    if ($companyName !== '') {
        return $companyName;
    }

    return (string) ($GLOBALS['config']['app_name'] ?? 'النظام المحاسبي');
}

function api_dashboard_controller(): void
{
    api_require_method('GET');
    $user = api_require_auth();
    $db = db();
    $companyName = api_dashboard_company_name();

    if (($user['role'] ?? '') === 'admin') {
        $stockValue = (float) $db->query('SELECT COALESCE(SUM(quantity * IFNULL(unit_price, 0)), 0) FROM products')->fetchColumn();
        $purchasesThisMonth = (float) $db->query('SELECT COALESCE(SUM(total_amount), 0) FROM purchase_orders WHERE YEAR(order_date) = YEAR(CURDATE()) AND MONTH(order_date) = MONTH(CURDATE())')->fetchColumn();
        $salesThisMonth = (float) $db->query('SELECT COALESCE(SUM(amount), 0) FROM sales WHERE YEAR(sale_date) = YEAR(CURDATE()) AND MONTH(sale_date) = MONTH(CURDATE())')->fetchColumn();
        $monthlyExpenses = (float) $db->query("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE YEAR(expense_date) = YEAR(CURDATE()) AND MONTH(expense_date) = MONTH(CURDATE())")->fetchColumn();
        $outstandingReceivables = (float) $db->query('SELECT COALESCE(SUM(amount - amount_paid), 0) FROM sales WHERE amount > amount_paid')->fetchColumn();
        $outstandingPayables = (float) $db->query("SELECT COALESCE(SUM(total_amount - amount_paid), 0) FROM purchase_orders WHERE payment_status <> 'paid'")->fetchColumn();
        $totalCash = (float) $db->query('
            SELECT COALESCE(SUM(balance), 0)
            FROM (
                SELECT ca.opening_balance + COALESCE(SUM(ct.amount), 0) AS balance
                FROM cash_accounts ca
                LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
                GROUP BY ca.id, ca.opening_balance
            ) balances
        ')->fetchColumn();

        api_json([
            'role' => 'admin',
            'company_name' => $companyName,
            'cards' => [
                'stock_value' => $stockValue,
                'purchases_this_month' => $purchasesThisMonth,
                'sales_this_month' => $salesThisMonth,
                'monthly_expenses' => $monthlyExpenses,
                'outstanding_receivables' => $outstandingReceivables,
                'outstanding_payables' => $outstandingPayables,
                'total_cash' => $totalCash,
            ],
        ], 'تم تحميل لوحة التحكم.');
    }

    $salesTodayStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM sales WHERE user_id = :user_id AND sale_date = CURDATE()');
    $salesTodayStmt->execute([':user_id' => $user['id']]);
    $salesWeekStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM sales WHERE user_id = :user_id AND YEARWEEK(sale_date, 1) = YEARWEEK(CURDATE(), 1)');
    $salesWeekStmt->execute([':user_id' => $user['id']]);
    $salesMonthStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM sales WHERE user_id = :user_id AND YEAR(sale_date) = YEAR(CURDATE()) AND MONTH(sale_date) = MONTH(CURDATE())');
    $salesMonthStmt->execute([':user_id' => $user['id']]);
    $managedAccountStmt = $db->prepare('
        SELECT ca.name, ca.opening_balance + COALESCE(SUM(ct.amount), 0) AS balance
        FROM cash_accounts ca
        LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
        WHERE ca.manager_id = :user_id
        GROUP BY ca.id, ca.name, ca.opening_balance
        LIMIT 1
    ');
    $managedAccountStmt->execute([':user_id' => $user['id']]);
    $managedAccount = $managedAccountStmt->fetch() ?: ['name' => '', 'balance' => 0];

    api_json([
        'role' => (string) $user['role'],
        'company_name' => $companyName,
        'cards' => [
            'sales_today' => (float) $salesTodayStmt->fetchColumn(),
            'sales_this_week' => (float) $salesWeekStmt->fetchColumn(),
            'sales_this_month' => (float) $salesMonthStmt->fetchColumn(),
            'managed_cash_account' => [
                'name' => (string) ($managedAccount['name'] ?? ''),
                'balance' => (float) ($managedAccount['balance'] ?? 0),
            ],
        ],
    ], 'تم تحميل لوحة التحكم.');
}
