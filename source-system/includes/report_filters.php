<?php

if (defined('APP_REPORT_FILTERS_LOADED')) {
    return;
}

define('APP_REPORT_FILTERS_LOADED', true);

$datePattern = '/^\d{4}-\d{2}-\d{2}$/';
$defaultFrom = date('Y-m-01');
$defaultTo = date('Y-m-t');
$dateFrom = $_GET['date_from'] ?? $defaultFrom;
$dateTo = $_GET['date_to'] ?? $defaultTo;

if (!is_string($dateFrom) || !preg_match($datePattern, $dateFrom)) {
    $dateFrom = $defaultFrom;
}
if (!is_string($dateTo) || !preg_match($datePattern, $dateTo)) {
    $dateTo = $defaultTo;
}
if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$filterUser = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
$filterClient = isset($_GET['client_id']) ? (int) $_GET['client_id'] : 0;
$filterSupplier = isset($_GET['supplier_id']) ? (int) $_GET['supplier_id'] : 0;
$filterAccount = isset($_GET['account_id']) ? (int) $_GET['account_id'] : 0;
$filterWarehouse = isset($_GET['warehouse_id']) ? (int) $_GET['warehouse_id'] : 0;

$reportFilters = [
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'user_id' => $filterUser,
    'client_id' => $filterClient,
    'supplier_id' => $filterSupplier,
    'account_id' => $filterAccount,
    'warehouse_id' => $filterWarehouse
];

$usersList = $db->query('SELECT id, full_name FROM users ORDER BY full_name ASC')->fetchAll();
$clientsList = $db->query('SELECT id, name FROM clients ORDER BY name ASC')->fetchAll();
$suppliersList = $db->query('SELECT id, name FROM suppliers ORDER BY name ASC')->fetchAll();
$accountsList = $db->query('SELECT id, name FROM cash_accounts ORDER BY name ASC')->fetchAll();
$warehousesList = $db->query('SELECT id, name FROM warehouses ORDER BY name ASC')->fetchAll();

$reportFilterLists = [
    'users' => $usersList,
    'clients' => $clientsList,
    'suppliers' => $suppliersList,
    'accounts' => $accountsList,
    'warehouses' => $warehousesList
];

// Backwards-compatible individual variables for templates
$dateFrom = $reportFilters['date_from'];
$dateTo = $reportFilters['date_to'];
$filterUser = $reportFilters['user_id'];
$filterClient = $reportFilters['client_id'];
$filterSupplier = $reportFilters['supplier_id'];
$filterAccount = $reportFilters['account_id'];
$filterWarehouse = $reportFilters['warehouse_id'];

if (!function_exists('report_param_name')) {
    function report_param_name(string $prefix, string $name): string
    {
        $prefix = $prefix !== '' ? rtrim($prefix, '_') . '_' : '';
        return ':' . $prefix . $name;
    }
}

if (!function_exists('report_sales_where')) {
    function report_sales_where(array $filters, string $alias = 's', string $prefix = ''): array
    {
        $dateFromParam = report_param_name($prefix, 'date_from');
        $dateToParam = report_param_name($prefix, 'date_to');
        $conditions = ["{$alias}.sale_date BETWEEN {$dateFromParam} AND {$dateToParam}"];
        $params = [
            $dateFromParam => $filters['date_from'],
            $dateToParam => $filters['date_to']
        ];

        if (!empty($filters['client_id'])) {
            $param = report_param_name($prefix, 'client_id');
            $conditions[] = "{$alias}.client_id = {$param}";
            $params[$param] = $filters['client_id'];
        }

        if (!empty($filters['user_id'])) {
            $param = report_param_name($prefix, 'sales_user_id');
            $conditions[] = "{$alias}.user_id = {$param}";
            $params[$param] = $filters['user_id'];
        }

        if (!empty($filters['warehouse_id'])) {
            $param = report_param_name($prefix, 'warehouse_id');
            $conditions[] = "{$alias}.warehouse_id = {$param}";
            $params[$param] = $filters['warehouse_id'];
        }

        if (!empty($filters['account_id'])) {
            static $salesHasAccountColumn = null;
            if ($salesHasAccountColumn === null) {
                $salesHasAccountColumn = db_column_exists(db(), 'sales', 'cash_account_id');
            }
            if ($salesHasAccountColumn) {
                $param = report_param_name($prefix, 'sales_account_id');
                $conditions[] = "{$alias}.cash_account_id = {$param}";
                $params[$param] = $filters['account_id'];
            }
        }

        return [implode(' AND ', $conditions), $params];
    }
}

if (!function_exists('report_purchase_where')) {
    function report_purchase_where(array $filters, string $alias = 'po', string $prefix = ''): array
    {
        $dateFromParam = report_param_name($prefix, 'date_from');
        $dateToParam = report_param_name($prefix, 'date_to');
        $conditions = ["{$alias}.order_date BETWEEN {$dateFromParam} AND {$dateToParam}"];
        $params = [
            $dateFromParam => $filters['date_from'],
            $dateToParam => $filters['date_to']
        ];

        if (!empty($filters['supplier_id'])) {
            $param = report_param_name($prefix, 'supplier_id');
            $conditions[] = "{$alias}.supplier_id = {$param}";
            $params[$param] = $filters['supplier_id'];
        }

        if (!empty($filters['user_id'])) {
            $param = report_param_name($prefix, 'purchase_user_id');
            $conditions[] = "{$alias}.user_id = {$param}";
            $params[$param] = $filters['user_id'];
        }

        if (!empty($filters['warehouse_id'])) {
            $param = report_param_name($prefix, 'warehouse_id');
            $conditions[] = "{$alias}.warehouse_id = {$param}";
            $params[$param] = $filters['warehouse_id'];
        }

        return [implode(' AND ', $conditions), $params];
    }
}

if (!function_exists('report_expense_where')) {
    function report_expense_where(array $filters, string $alias = 'e', string $prefix = ''): array
    {
        $dateFromParam = report_param_name($prefix, 'date_from');
        $dateToParam = report_param_name($prefix, 'date_to');
        $conditions = ["{$alias}.expense_date BETWEEN {$dateFromParam} AND {$dateToParam}"];
        $params = [
            $dateFromParam => $filters['date_from'],
            $dateToParam => $filters['date_to']
        ];

        if (!empty($filters['user_id'])) {
            $param = report_param_name($prefix, 'expense_user_id');
            $conditions[] = "{$alias}.user_id = {$param}";
            $params[$param] = $filters['user_id'];
        }

        return [implode(' AND ', $conditions), $params];
    }
}

if (!function_exists('report_cash_where')) {
    function report_cash_where(array $filters, string $alias = 'ct', string $prefix = ''): array
    {
        $fromParam = report_param_name($prefix, 'from_datetime');
        $toParam = report_param_name($prefix, 'to_datetime');
        $conditions = ["{$alias}.created_at BETWEEN {$fromParam} AND {$toParam}"];
        $params = [
            $fromParam => $filters['date_from'] . ' 00:00:00',
            $toParam => $filters['date_to'] . ' 23:59:59'
        ];

        if (!empty($filters['account_id'])) {
            $param = report_param_name($prefix, 'account_id');
            $conditions[] = "{$alias}.account_id = {$param}";
            $params[$param] = $filters['account_id'];
        }

        if (!empty($filters['user_id'])) {
            $param = report_param_name($prefix, 'cash_user_id');
            $conditions[] = "{$alias}.user_id = {$param}";
            $params[$param] = $filters['user_id'];
        }

        return [implode(' AND ', $conditions), $params];
    }
}
