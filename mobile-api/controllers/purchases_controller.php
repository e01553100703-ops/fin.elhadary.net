<?php

function api_purchases_index_controller(): void
{
    api_require_method('GET');
    $user = api_require_permission('purchases.view');
    $db = db();
    $pagination = api_pagination_from_request();
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));

    $where = [];
    $params = [];
    if ($search !== '') {
        $where[] = '(
            po.order_number LIKE :search_order
            OR s.name LIKE :search_supplier
            OR EXISTS (
                SELECT 1
                FROM purchase_items pi
                INNER JOIN products p ON p.id = pi.product_id
                WHERE pi.purchase_order_id = po.id
                  AND (p.name LIKE :search_product OR p.sku LIKE :search_product)
            )
        )';
        $value = '%' . $search . '%';
        $params[':search_order'] = $value;
        $params[':search_supplier'] = $value;
        $params[':search_product'] = $value;
    }
    if (!empty($_GET['status'])) {
        $where[] = 'po.payment_status = :status';
        $params[':status'] = (string) $_GET['status'];
    }
    if (($user['role'] ?? '') !== 'admin') {
        $where[] = 'po.user_id = :current_user';
        $params[':current_user'] = $user['id'];
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $countStmt = $db->prepare("
        SELECT COUNT(DISTINCT po.id)
        FROM purchase_orders po
        INNER JOIN suppliers s ON s.id = po.supplier_id
        {$whereSql}
    ");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT po.*, s.name AS supplier_name, u.full_name AS user_name, w.name AS warehouse_name
        FROM purchase_orders po
        INNER JOIN suppliers s ON s.id = po.supplier_id
        INNER JOIN users u ON u.id = po.user_id
        LEFT JOIN warehouses w ON w.id = po.warehouse_id
        {$whereSql}
        ORDER BY po.order_date DESC, po.created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    $items = array_map(static fn ($row) => api_purchase_payload($row), $stmt->fetchAll());
    api_json(api_paginated_payload($items, $total, $pagination), 'تم تحميل فواتير الشراء.');
}

function api_purchases_show_controller(int $purchaseId): void
{
    api_require_method('GET');
    $user = api_require_permission('purchases.view');
    $db = db();

    $purchase = api_purchase_fetch_one($db, $purchaseId);
    if (!$purchase) {
        api_error('فاتورة الشراء غير موجودة.', 404);
    }
    if (($user['role'] ?? '') !== 'admin' && (int) $purchase['user_id'] !== (int) $user['id']) {
        api_error('ليست لديك الصلاحية للوصول إلى هذه الفاتورة.', 403);
    }

    api_json(api_purchase_payload($purchase, $purchase['items'] ?? []), 'تم تحميل فاتورة الشراء.');
}

function api_purchases_store_controller(): void
{
    api_require_method('POST');
    $user = api_require_permission('purchases.create');
    $db = db();

    $purchase = api_purchases_create($db, $user, api_request_body());
    api_json($purchase, 'تم إنشاء فاتورة الشراء بنجاح.', 201);
}

function api_purchases_update_controller(int $purchaseId): void
{
    api_require_method('PUT', 'PATCH', 'POST');
    $user = api_require_permission('purchases.manage');
    $db = db();

    $purchase = api_purchase_fetch_one($db, $purchaseId);
    if (!$purchase) {
        api_error('فاتورة الشراء غير موجودة.', 404);
    }
    if (($user['role'] ?? '') !== 'admin' && (int) $purchase['user_id'] !== (int) $user['id']) {
        api_error('ليست لديك الصلاحية لتعديل هذه الفاتورة.', 403);
    }

    $updatedPurchase = api_purchases_update($db, $user, $purchaseId, api_request_body());
    api_json($updatedPurchase, 'تم تحديث فاتورة الشراء بنجاح.');
}
