<?php

function api_products_index_controller(): void
{
    api_require_method('GET');
    api_require_auth();
    $db = db();
    $pagination = api_pagination_from_request();
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));

    $where = [];
    $params = [];
    if ($search !== '') {
        $where[] = '(p.name LIKE :search_name OR p.sku LIKE :search_sku OR cat.name LIKE :search_category OR w.name LIKE :search_warehouse)';
        $value = '%' . $search . '%';
        $params[':search_name'] = $value;
        $params[':search_sku'] = $value;
        $params[':search_category'] = $value;
        $params[':search_warehouse'] = $value;
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $countStmt = $db->prepare("
        SELECT COUNT(*)
        FROM products p
        LEFT JOIN categories cat ON cat.id = p.category_id
        INNER JOIN warehouses w ON w.id = p.warehouse_id
        {$whereSql}
    ");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT p.*, cat.name AS category_name, w.name AS warehouse_name
        FROM products p
        LEFT JOIN categories cat ON cat.id = p.category_id
        INNER JOIN warehouses w ON w.id = p.warehouse_id
        {$whereSql}
        ORDER BY p.created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    $items = array_map('api_product_payload', $stmt->fetchAll());
    api_json(api_paginated_payload($items, $total, $pagination), 'تم تحميل المنتجات.');
}

function api_products_show_controller(int $productId): void
{
    api_require_method('GET');
    api_require_auth();
    $db = db();

    $stmt = $db->prepare('
        SELECT p.*, cat.name AS category_name, w.name AS warehouse_name
        FROM products p
        LEFT JOIN categories cat ON cat.id = p.category_id
        INNER JOIN warehouses w ON w.id = p.warehouse_id
        WHERE p.id = :id
        LIMIT 1
    ');
    $stmt->execute([':id' => $productId]);
    $product = $stmt->fetch();
    if (!$product) {
        api_error('المنتج غير موجود.', 404);
    }

    api_json(api_product_payload($product), 'تم تحميل بيانات المنتج.');
}
