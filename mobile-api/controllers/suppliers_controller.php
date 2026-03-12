<?php

function api_suppliers_index_controller(): void
{
    api_require_method('GET');
    api_require_permission('suppliers.manage');
    $db = db();
    $pagination = api_pagination_from_request();
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));

    $baseSql = api_supplier_base_sql();
    $params = [];
    if ($search !== '') {
        $baseSql .= ' AND (
            s.name LIKE :search_name
            OR s.contact_name LIKE :search_contact
            OR s.phone LIKE :search_phone
            OR s.email LIKE :search_email
            OR s.address LIKE :search_address
        )';
        $value = '%' . $search . '%';
        $params[':search_name'] = $value;
        $params[':search_contact'] = $value;
        $params[':search_phone'] = $value;
        $params[':search_email'] = $value;
        $params[':search_address'] = $value;
    }

    $countStmt = $db->prepare("SELECT COUNT(*) {$baseSql}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT
            s.*,
            COALESCE(po.total_purchases, 0) AS total_purchases,
            COALESCE(po.total_paid, 0) AS total_paid,
            COALESCE(po.outstanding, 0) AS outstanding,
            COALESCE(po.orders_count, 0) AS orders_count,
            po.last_order_date
        {$baseSql}
        ORDER BY s.name ASC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    $items = array_map('api_supplier_payload', $stmt->fetchAll());
    api_json(api_paginated_payload($items, $total, $pagination), 'تم تحميل الموردين.');
}

function api_suppliers_show_controller(int $supplierId): void
{
    api_require_method('GET');
    api_require_permission('suppliers.manage');
    $db = db();

    $supplier = api_suppliers_fetch_one($db, $supplierId);
    if (!$supplier) {
        api_error('المورد غير موجود.', 404);
    }

    api_json(
        api_supplier_payload($supplier, $supplier['orders'] ?? []),
        'تم تحميل بيانات المورد.'
    );
}

function api_suppliers_store_controller(): void
{
    api_require_method('POST');
    $user = api_require_permission('suppliers.manage');
    $db = db();

    $supplier = api_suppliers_store($db, $user, api_request_body());
    api_json(api_supplier_payload($supplier, $supplier['orders'] ?? []), 'تم إضافة المورد بنجاح.', 201);
}

function api_suppliers_update_controller(int $supplierId): void
{
    api_require_method('PUT', 'PATCH', 'POST');
    $user = api_require_permission('suppliers.manage');
    $db = db();

    $supplier = api_suppliers_update($db, $user, $supplierId, api_request_body());
    api_json(api_supplier_payload($supplier, $supplier['orders'] ?? []), 'تم تحديث بيانات المورد.');
}

function api_suppliers_delete_controller(int $supplierId): void
{
    api_require_method('DELETE', 'POST');
    $user = api_require_permission('suppliers.manage');
    $db = db();

    api_suppliers_delete($db, $user, $supplierId);
    api_json(null, 'تم حذف المورد.');
}
