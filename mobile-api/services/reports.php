<?php

function api_reports_filters_from_request(): array
{
    $defaultFrom = date('Y-m-01');
    $defaultTo = date('Y-m-t');

    $dateFrom = trim((string) ($_GET['date_from'] ?? $defaultFrom));
    $dateTo = trim((string) ($_GET['date_to'] ?? $defaultTo));

    if (!api_is_valid_date($dateFrom)) {
        $dateFrom = $defaultFrom;
    }
    if (!api_is_valid_date($dateTo)) {
        $dateTo = $defaultTo;
    }
    if ($dateFrom > $dateTo) {
        [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
    }

    return [
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'user_id' => max(0, (int) ($_GET['user_id'] ?? 0)),
        'client_id' => max(0, (int) ($_GET['client_id'] ?? 0)),
        'supplier_id' => max(0, (int) ($_GET['supplier_id'] ?? 0)),
        'account_id' => max(0, (int) ($_GET['account_id'] ?? 0)),
        'warehouse_id' => max(0, (int) ($_GET['warehouse_id'] ?? 0)),
        'product_id' => max(0, (int) ($_GET['product_id'] ?? 0)),
        'priority' => trim((string) ($_GET['priority'] ?? '')),
    ];
}

function api_reports_param_name(string $prefix, string $name): string
{
    $prefix = $prefix !== '' ? rtrim($prefix, '_') . '_' : '';

    return ':' . $prefix . $name;
}

function api_reports_sales_where(array $filters, string $alias = 's', string $prefix = ''): array
{
    $dateFromParam = api_reports_param_name($prefix, 'sales_date_from');
    $dateToParam = api_reports_param_name($prefix, 'sales_date_to');
    $conditions = ["{$alias}.sale_date BETWEEN {$dateFromParam} AND {$dateToParam}"];
    $params = [
        $dateFromParam => $filters['date_from'],
        $dateToParam => $filters['date_to'],
    ];

    if (!empty($filters['client_id'])) {
        $param = api_reports_param_name($prefix, 'sales_client_id');
        $conditions[] = "{$alias}.client_id = {$param}";
        $params[$param] = $filters['client_id'];
    }
    if (!empty($filters['user_id'])) {
        $param = api_reports_param_name($prefix, 'sales_user_id');
        $conditions[] = "{$alias}.user_id = {$param}";
        $params[$param] = $filters['user_id'];
    }
    if (!empty($filters['warehouse_id'])) {
        $param = api_reports_param_name($prefix, 'sales_warehouse_id');
        $conditions[] = "{$alias}.warehouse_id = {$param}";
        $params[$param] = $filters['warehouse_id'];
    }
    if (!empty($filters['account_id']) && db_column_exists(db(), 'sales', 'cash_account_id')) {
        $param = api_reports_param_name($prefix, 'sales_account_id');
        $conditions[] = "{$alias}.cash_account_id = {$param}";
        $params[$param] = $filters['account_id'];
    }

    return [implode(' AND ', $conditions), $params];
}

function api_reports_purchase_where(array $filters, string $alias = 'po', string $prefix = ''): array
{
    $dateFromParam = api_reports_param_name($prefix, 'purchase_date_from');
    $dateToParam = api_reports_param_name($prefix, 'purchase_date_to');
    $conditions = ["{$alias}.order_date BETWEEN {$dateFromParam} AND {$dateToParam}"];
    $params = [
        $dateFromParam => $filters['date_from'],
        $dateToParam => $filters['date_to'],
    ];

    if (!empty($filters['supplier_id'])) {
        $param = api_reports_param_name($prefix, 'purchase_supplier_id');
        $conditions[] = "{$alias}.supplier_id = {$param}";
        $params[$param] = $filters['supplier_id'];
    }
    if (!empty($filters['user_id'])) {
        $param = api_reports_param_name($prefix, 'purchase_user_id');
        $conditions[] = "{$alias}.user_id = {$param}";
        $params[$param] = $filters['user_id'];
    }
    if (!empty($filters['warehouse_id'])) {
        $param = api_reports_param_name($prefix, 'purchase_warehouse_id');
        $conditions[] = "{$alias}.warehouse_id = {$param}";
        $params[$param] = $filters['warehouse_id'];
    }

    return [implode(' AND ', $conditions), $params];
}

function api_reports_expense_where(array $filters, string $alias = 'e', string $prefix = ''): array
{
    $dateFromParam = api_reports_param_name($prefix, 'expense_date_from');
    $dateToParam = api_reports_param_name($prefix, 'expense_date_to');
    $conditions = ["{$alias}.expense_date BETWEEN {$dateFromParam} AND {$dateToParam}"];
    $params = [
        $dateFromParam => $filters['date_from'],
        $dateToParam => $filters['date_to'],
    ];

    if (!empty($filters['user_id'])) {
        $param = api_reports_param_name($prefix, 'expense_user_id');
        $conditions[] = "{$alias}.user_id = {$param}";
        $params[$param] = $filters['user_id'];
    }

    return [implode(' AND ', $conditions), $params];
}

function api_report_rank_item(string $name, float|int $primaryValue, string $primaryLabel, float|int $secondaryValue = 0, string $secondaryLabel = ''): array
{
    return [
        'name' => $name,
        'primary_value' => (float) $primaryValue,
        'primary_label' => $primaryLabel,
        'secondary_value' => (float) $secondaryValue,
        'secondary_label' => $secondaryLabel,
    ];
}

function api_reports_cash_where(array $filters, string $alias = 'ct', string $prefix = ''): array
{
    $dateFromParam = api_reports_param_name($prefix, 'cash_date_from');
    $dateToParam = api_reports_param_name($prefix, 'cash_date_to');
    $conditions = ["{$alias}.created_at BETWEEN {$dateFromParam} AND {$dateToParam}"];
    $params = [
        $dateFromParam => $filters['date_from'] . ' 00:00:00',
        $dateToParam => $filters['date_to'] . ' 23:59:59',
    ];

    if (!empty($filters['account_id'])) {
        $param = api_reports_param_name($prefix, 'cash_account_id');
        $conditions[] = "{$alias}.account_id = {$param}";
        $params[$param] = $filters['account_id'];
    }
    if (!empty($filters['user_id'])) {
        $param = api_reports_param_name($prefix, 'cash_user_id');
        $conditions[] = "{$alias}.user_id = {$param}";
        $params[$param] = $filters['user_id'];
    }

    return [implode(' AND ', $conditions), $params];
}

function api_reports_metric_card(string $title, string $value, string $trend = ''): array
{
    return [
        'title' => $title,
        'value' => $value,
        'trend' => $trend,
    ];
}

function api_reports_table_section(
    string $title,
    array $columns,
    array $rows,
    string $emptyMessage
): array {
    return [
        'kind' => 'table',
        'title' => $title,
        'columns' => $columns,
        'rows' => array_values($rows),
        'empty_message' => $emptyMessage,
    ];
}

function api_reports_option_rows(PDO $db, string $table, string $labelColumn = 'name'): array
{
    $stmt = $db->query("SELECT id, {$labelColumn} AS label FROM {$table} ORDER BY {$labelColumn} ASC");

    return array_map(
        static fn (array $row) => [
            'id' => (int) ($row['id'] ?? 0),
            'label' => (string) ($row['label'] ?? ''),
        ],
        $stmt->fetchAll() ?: []
    );
}

function api_reports_meta(PDO $db): array
{
    return [
        'users' => api_reports_option_rows($db, 'users', 'full_name'),
        'clients' => api_reports_option_rows($db, 'clients'),
        'suppliers' => api_reports_option_rows($db, 'suppliers'),
        'accounts' => api_reports_option_rows($db, 'cash_accounts'),
        'warehouses' => api_reports_option_rows($db, 'warehouses'),
        'products' => api_reports_option_rows($db, 'products'),
        'priorities' => [
            ['key' => 'critical', 'label' => 'مهم جدًا'],
            ['key' => 'important', 'label' => 'متوسط الأهمية'],
            ['key' => 'optional', 'label' => 'غير مهم'],
        ],
    ];
}
