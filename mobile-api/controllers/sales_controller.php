<?php

function api_sales_index_controller(): void
{
    api_require_method('GET');
    $user = api_require_permission('sales.view');
    $db = db();
    $pagination = api_pagination_from_request();
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));

    $where = [];
    $params = [];
    if ($search !== '') {
        $where[] = '(c.name LIKE :search_name OR EXISTS (
            SELECT 1
            FROM sale_items si
            INNER JOIN products p ON p.id = si.product_id
            WHERE si.sale_id = s.id AND (p.name LIKE :search_product OR p.sku LIKE :search_sku)
        ))';
        $value = '%' . $search . '%';
        $params[':search_name'] = $value;
        $params[':search_product'] = $value;
        $params[':search_sku'] = $value;
    }
    if (!empty($_GET['status'])) {
        $where[] = 's.status = :status';
        $params[':status'] = (string) $_GET['status'];
    }
    if (($user['role'] ?? '') !== 'admin') {
        $where[] = 's.user_id = :current_user';
        $params[':current_user'] = $user['id'];
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $countStmt = $db->prepare("
        SELECT COUNT(DISTINCT s.id)
        FROM sales s
        INNER JOIN clients c ON c.id = s.client_id
        {$whereSql}
    ");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT s.*, c.name AS client_name, u.full_name AS user_name, COUNT(si.id) AS items_count
        FROM sales s
        INNER JOIN clients c ON c.id = s.client_id
        INNER JOIN users u ON u.id = s.user_id
        LEFT JOIN sale_items si ON si.sale_id = s.id
        {$whereSql}
        GROUP BY s.id, c.name, u.full_name
        ORDER BY s.sale_date DESC, s.created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    $items = array_map(static fn ($row) => api_sale_payload($row), $stmt->fetchAll());
    api_json(api_paginated_payload($items, $total, $pagination), 'تم تحميل فواتير البيع.');
}

function api_sales_show_controller(int $saleId): void
{
    api_require_method('GET');
    $user = api_require_permission('sales.view');
    $db = db();

    $sale = api_sales_fetch_one($db, $saleId);
    if (!$sale) {
        api_error('فاتورة البيع غير موجودة.', 404);
    }
    if (($user['role'] ?? '') !== 'admin' && (int) $sale['user_id'] !== (int) $user['id']) {
        api_error('ليست لديك الصلاحية للوصول إلى هذه الفاتورة.', 403);
    }

    api_json(api_sale_payload($sale, $sale['items'] ?? []), 'تم تحميل فاتورة البيع.');
}

function api_sales_store_controller(): void
{
    api_require_method('POST');
    $user = api_require_permission('sales.create');
    $db = db();

    $sale = api_sales_create($db, $user, api_request_body());
    api_json($sale, 'تم تسجيل فاتورة البيع بنجاح.', 201);
}

function api_sales_update_controller(int $saleId): void
{
    api_require_method('PUT', 'PATCH', 'POST');
    $user = api_require_permission(['sales.edit', 'sales.manage']);
    $db = db();

    $sale = api_sales_fetch_one($db, $saleId);
    if (!$sale) {
        api_error('فاتورة البيع غير موجودة.', 404);
    }
    if (($user['role'] ?? '') !== 'admin' && (int) $sale['user_id'] !== (int) $user['id']) {
        api_error('ليست لديك الصلاحية لتعديل هذه الفاتورة.', 403);
    }

    $updatedSale = api_sales_update($db, $user, $saleId, api_request_body());
    api_json($updatedSale, 'تم تحديث فاتورة البيع بنجاح.');
}
