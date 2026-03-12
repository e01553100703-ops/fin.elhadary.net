<?php

function api_logs_action_label(string $action): string
{
    $map = [
        'create' => 'إنشاء',
        'update' => 'تحديث',
        'delete' => 'حذف',
        'login' => 'تسجيل دخول',
        'logout' => 'تسجيل خروج',
        'transfer' => 'نقل',
        'update_status' => 'تحديث الحالة',
        'restore' => 'استعادة',
        'reset' => 'إعادة تهيئة',
        'api_create' => 'إنشاء من التطبيق',
        'api_update' => 'تحديث من التطبيق',
        'api_delete' => 'حذف من التطبيق',
    ];

    return $map[$action] ?? $action;
}

function api_logs_entity_label(string $entity): string
{
    $map = [
        'sale' => 'فاتورة بيع',
        'purchase_order' => 'فاتورة شراء',
        'product' => 'منتج',
        'client' => 'عميل',
        'supplier' => 'مورد',
        'expense' => 'مصروف',
        'cash_account' => 'صندوق نقدي',
        'cash_transaction' => 'حركة نقدية',
        'warehouse' => 'مخزن',
        'user' => 'مستخدم',
        'role' => 'صلاحية',
        'task' => 'مهمة',
        'cash' => 'نقدية',
        'database' => 'قاعدة البيانات',
        'user_password' => 'كلمة مرور',
        'user_permissions' => 'صلاحيات مستخدم',
        'employee' => 'موظف',
        'employee_payment' => 'حركة موظف',
        'employee_salary' => 'راتب موظف',
        'printing_settings' => 'إعدادات الطباعة',
    ];

    return $map[$entity] ?? $entity;
}

function api_logs_decode_details(?string $detailsJson): array
{
    if (!is_string($detailsJson) || trim($detailsJson) === '') {
        return [];
    }

    $details = json_decode($detailsJson, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($details)) {
        return ['text' => $detailsJson];
    }

    if (array_is_list($details)) {
        $normalized = [];
        foreach ($details as $index => $value) {
            $label = 'item_' . ((int) $index + 1);
            if (is_scalar($value) || $value === null) {
                $normalized[$label] = $value;
                continue;
            }

            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE);
            $normalized[$label] = $encoded !== false ? $encoded : '[complex]';
        }
        return $normalized;
    }

    return $details;
}

function api_logs_list(PDO $db, array $filters): array
{
    $pagination = $filters['pagination'] ?? api_pagination_from_request();
    $userId = (int) ($filters['user_id'] ?? 0);
    $action = trim((string) ($filters['action'] ?? ''));
    $entity = trim((string) ($filters['entity'] ?? ''));
    $dateFrom = trim((string) ($filters['date_from'] ?? ''));
    $dateTo = trim((string) ($filters['date_to'] ?? ''));
    $search = trim((string) ($filters['search'] ?? ''));

    $where = [];
    $params = [];
    if ($userId > 0) {
        $where[] = 'al.user_id = :user_id';
        $params[':user_id'] = $userId;
    }
    if ($action !== '') {
        $where[] = 'al.action = :action';
        $params[':action'] = $action;
    }
    if ($entity !== '') {
        $where[] = 'al.entity = :entity';
        $params[':entity'] = $entity;
    }
    if (api_is_valid_date($dateFrom)) {
        $where[] = 'DATE(al.created_at) >= :from';
        $params[':from'] = $dateFrom;
    }
    if (api_is_valid_date($dateTo)) {
        $where[] = 'DATE(al.created_at) <= :to';
        $params[':to'] = $dateTo;
    }
    if ($search !== '') {
        $where[] = '(al.details LIKE :q OR u.full_name LIKE :q)';
        $params[':q'] = '%' . $search . '%';
    }
    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $db->prepare("SELECT COUNT(*) FROM audit_log al LEFT JOIN users u ON u.id = al.user_id {$whereSql}");
    foreach ($params as $key => $value) {
        $countStmt->bindValue($key, $value);
    }
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT
            al.id,
            al.user_id,
            u.full_name AS user_name,
            al.action,
            al.entity,
            al.entity_id,
            al.details,
            al.created_at
        FROM audit_log al
        LEFT JOIN users u ON u.id = al.user_id
        {$whereSql}
        ORDER BY al.created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();
    $items = array_map('api_audit_log_payload', $stmt->fetchAll());

    $users = $db->query('SELECT id, username, full_name, role, created_at FROM users ORDER BY full_name ASC')->fetchAll();
    $summaryStmt = $db->prepare("
        SELECT
            COUNT(DISTINCT al.user_id) AS users_count,
            COALESCE(SUM(CASE WHEN al.action IN ('create', 'api_create') THEN 1 ELSE 0 END), 0) AS create_count,
            COALESCE(SUM(CASE WHEN al.action IN ('update', 'api_update') THEN 1 ELSE 0 END), 0) AS update_count,
            COALESCE(SUM(CASE WHEN al.action IN ('delete', 'api_delete') THEN 1 ELSE 0 END), 0) AS delete_count
        FROM audit_log al
        LEFT JOIN users u ON u.id = al.user_id
        {$whereSql}
    ");
    foreach ($params as $key => $value) {
        $summaryStmt->bindValue($key, $value);
    }
    $summaryStmt->execute();
    $summary = $summaryStmt->fetch() ?: [];

    return [
        'items' => $items,
        'pagination' => $pagination,
        'total' => $total,
        'summary' => [
            'total_logs' => $total,
            'users_count' => (int) ($summary['users_count'] ?? 0),
            'create_count' => (int) ($summary['create_count'] ?? 0),
            'update_count' => (int) ($summary['update_count'] ?? 0),
            'delete_count' => (int) ($summary['delete_count'] ?? 0),
        ],
        'filters' => [
            'users' => array_map('api_managed_user_payload', $users),
            'actions' => [
                ['key' => '', 'label' => 'الكل'],
                ['key' => 'create', 'label' => api_logs_action_label('create')],
                ['key' => 'update', 'label' => api_logs_action_label('update')],
                ['key' => 'delete', 'label' => api_logs_action_label('delete')],
                ['key' => 'login', 'label' => api_logs_action_label('login')],
                ['key' => 'logout', 'label' => api_logs_action_label('logout')],
                ['key' => 'transfer', 'label' => api_logs_action_label('transfer')],
                ['key' => 'restore', 'label' => api_logs_action_label('restore')],
                ['key' => 'reset', 'label' => api_logs_action_label('reset')],
            ],
            'entities' => [
                ['key' => '', 'label' => 'الكل'],
                ['key' => 'sale', 'label' => api_logs_entity_label('sale')],
                ['key' => 'purchase_order', 'label' => api_logs_entity_label('purchase_order')],
                ['key' => 'product', 'label' => api_logs_entity_label('product')],
                ['key' => 'client', 'label' => api_logs_entity_label('client')],
                ['key' => 'supplier', 'label' => api_logs_entity_label('supplier')],
                ['key' => 'expense', 'label' => api_logs_entity_label('expense')],
                ['key' => 'cash_account', 'label' => api_logs_entity_label('cash_account')],
                ['key' => 'cash_transaction', 'label' => api_logs_entity_label('cash_transaction')],
                ['key' => 'user', 'label' => api_logs_entity_label('user')],
                ['key' => 'employee', 'label' => api_logs_entity_label('employee')],
                ['key' => 'employee_payment', 'label' => api_logs_entity_label('employee_payment')],
                ['key' => 'printing_settings', 'label' => api_logs_entity_label('printing_settings')],
            ],
        ],
    ];
}
