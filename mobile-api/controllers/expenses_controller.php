<?php

function api_expenses_index_controller(): void
{
    api_require_method('GET');
    $user = api_require_permission('expenses.view');
    $db = db();
    $pagination = api_pagination_from_request();
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));
    $priority = trim((string) ($_GET['priority'] ?? ''));
    $dateFrom = trim((string) ($_GET['date_from'] ?? ''));
    $dateTo = trim((string) ($_GET['date_to'] ?? ''));

    $where = [];
    $params = [];

    if ($search !== '') {
        $where[] = '(e.title LIKE :search OR e.description LIKE :search OR u.full_name LIKE :search)';
        $params[':search'] = '%' . $search . '%';
    }
    if (in_array($priority, ['critical', 'important', 'optional'], true)) {
        $where[] = 'e.priority = :priority';
        $params[':priority'] = $priority;
    }
    if (api_is_valid_date($dateFrom) && api_is_valid_date($dateTo)) {
        if ($dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }
        $where[] = 'e.expense_date BETWEEN :date_from AND :date_to';
        $params[':date_from'] = $dateFrom;
        $params[':date_to'] = $dateTo;
    } elseif (api_is_valid_date($dateFrom)) {
        $where[] = 'e.expense_date >= :date_from';
        $params[':date_from'] = $dateFrom;
    } elseif (api_is_valid_date($dateTo)) {
        $where[] = 'e.expense_date <= :date_to';
        $params[':date_to'] = $dateTo;
    }

    if (($user['role'] ?? '') !== 'admin') {
        $where[] = 'e.user_id = :current_user';
        $params[':current_user'] = $user['id'];
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $countStmt = $db->prepare("
        SELECT COUNT(*)
        FROM expenses e
        INNER JOIN users u ON u.id = e.user_id
        {$whereSql}
    ");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $summaryStmt = $db->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN e.priority = 'critical' THEN e.amount END), 0) AS critical_total,
            COALESCE(SUM(CASE WHEN e.priority = 'important' THEN e.amount END), 0) AS important_total,
            COALESCE(SUM(CASE WHEN e.priority = 'optional' THEN e.amount END), 0) AS optional_total,
            COALESCE(SUM(e.amount), 0) AS total_amount
        FROM expenses e
        INNER JOIN users u ON u.id = e.user_id
        {$whereSql}
    ");
    $summaryStmt->execute($params);
    $summary = $summaryStmt->fetch() ?: [];

    $stmt = $db->prepare("
        SELECT e.*, u.full_name AS user_name, ct.account_id AS cash_account_id, ca.name AS cash_account_name
        FROM expenses e
        INNER JOIN users u ON u.id = e.user_id
        LEFT JOIN cash_transactions ct ON ct.id = e.cash_transaction_id
        LEFT JOIN cash_accounts ca ON ca.id = ct.account_id
        {$whereSql}
        ORDER BY e.expense_date DESC, e.created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    $payload = api_paginated_payload(array_map('api_expense_payload', $stmt->fetchAll()), $total, $pagination);
    $payload['summary'] = [
        'critical_total' => (float) ($summary['critical_total'] ?? 0),
        'important_total' => (float) ($summary['important_total'] ?? 0),
        'optional_total' => (float) ($summary['optional_total'] ?? 0),
        'total_amount' => (float) ($summary['total_amount'] ?? 0),
    ];

    api_json($payload, 'تم تحميل المصروفات.');
}

function api_expenses_show_controller(int $expenseId): void
{
    api_require_method('GET');
    $user = api_require_permission('expenses.view');
    $db = db();

    $expense = api_expenses_fetch_one($db, $expenseId);
    if (!$expense) {
        api_error('المصروف غير موجود.', 404);
    }
    api_expenses_ensure_access($user, $expense);

    api_json(api_expense_payload($expense), 'تم تحميل بيانات المصروف.');
}

function api_expenses_store_controller(): void
{
    api_require_method('POST');
    $user = api_require_permission('expenses.create');
    $db = db();

    $expense = api_expenses_store($db, $user, api_request_body());
    api_json(api_expense_payload($expense), 'تم تسجيل المصروف بنجاح.', 201);
}

function api_expenses_update_controller(int $expenseId): void
{
    api_require_method('PUT', 'PATCH', 'POST');
    $user = api_require_permission('expenses.create');
    $db = db();

    $expense = api_expenses_update($db, $user, $expenseId, api_request_body());
    api_json(api_expense_payload($expense), 'تم تحديث المصروف بنجاح.');
}

function api_expenses_delete_controller(int $expenseId): void
{
    api_require_method('DELETE', 'POST');
    $user = api_require_auth();
    $db = db();

    api_expenses_delete($db, $user, $expenseId);
    api_json(null, 'تم حذف المصروف.');
}
