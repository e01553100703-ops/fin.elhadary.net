<?php

function api_clients_index_controller(): void
{
    api_require_method('GET');
    api_require_auth();
    $db = db();
    $pagination = api_pagination_from_request();
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));

    $baseSql = "
        FROM clients c
        LEFT JOIN (
            SELECT client_id, SUM(amount) AS total_amount, SUM(amount_paid) AS paid_amount
            FROM sales
            GROUP BY client_id
        ) s ON s.client_id = c.id
        WHERE 1=1
    ";
    $params = [];

    if ($search !== '') {
        $baseSql .= " AND (
            c.name LIKE :search_name
            OR c.phone LIKE :search_phone
            OR c.email LIKE :search_email
            OR c.address LIKE :search_address
        )";
        $value = '%' . $search . '%';
        $params[':search_name'] = $value;
        $params[':search_phone'] = $value;
        $params[':search_email'] = $value;
        $params[':search_address'] = $value;
    }

    $countStmt = $db->prepare("SELECT COUNT(*) {$baseSql}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT
            c.*,
            COALESCE(s.total_amount, 0) AS total_sales,
            COALESCE(s.paid_amount, 0) AS total_paid_sales,
            COALESCE(s.total_amount, 0) - COALESCE(s.paid_amount, 0) AS outstanding
        {$baseSql}
        ORDER BY c.created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    $items = array_map('api_client_payload', $stmt->fetchAll());
    api_json(api_paginated_payload($items, $total, $pagination), 'تم تحميل العملاء.');
}

function api_clients_show_controller(int $clientId): void
{
    api_require_method('GET');
    api_require_auth();
    $db = db();

    $stmt = $db->prepare('
        SELECT
            c.*,
            COALESCE(SUM(s.amount), 0) AS total_sales,
            COALESCE(SUM(s.amount_paid), 0) AS total_paid_sales,
            COALESCE(SUM(s.amount), 0) - COALESCE(SUM(s.amount_paid), 0) AS outstanding
        FROM clients c
        LEFT JOIN sales s ON s.client_id = c.id
        WHERE c.id = :id
        GROUP BY c.id
        LIMIT 1
    ');
    $stmt->execute([':id' => $clientId]);
    $client = $stmt->fetch();
    if (!$client) {
        api_error('العميل غير موجود.', 404);
    }

    $salesStmt = $db->prepare('
        SELECT
            s.*,
            c.name AS client_name,
            u.full_name AS user_name,
            COUNT(si.id) AS items_count
        FROM sales s
        INNER JOIN clients c ON c.id = s.client_id
        INNER JOIN users u ON u.id = s.user_id
        LEFT JOIN sale_items si ON si.sale_id = s.id
        WHERE s.client_id = :client_id
        GROUP BY s.id, c.name, u.full_name
        ORDER BY s.sale_date DESC, s.created_at DESC
    ');
    $salesStmt->execute([':client_id' => $clientId]);
    $sales = array_map(
        static fn (array $row): array => api_sale_payload($row),
        $salesStmt->fetchAll()
    );

    api_json(api_client_payload($client, $sales), 'تم تحميل بيانات العميل.');
}

function api_clients_store_controller(): void
{
    api_require_method('POST');
    $user = api_require_permission('clients.manage');
    $db = db();

    $name = trim((string) api_input('name', ''));
    if ($name === '') {
        api_error('اسم العميل مطلوب.', 422, ['name' => ['اسم العميل مطلوب.']]);
    }

    $stmt = $db->prepare('INSERT INTO clients (name, phone, email, address, notes) VALUES (:name, :phone, :email, :address, :notes)');
    $stmt->execute([
        ':name' => $name,
        ':phone' => ($phone = trim((string) api_input('phone', ''))) !== '' ? $phone : null,
        ':email' => ($email = trim((string) api_input('email', ''))) !== '' ? $email : null,
        ':address' => ($address = trim((string) api_input('address', ''))) !== '' ? $address : null,
        ':notes' => ($notes = trim((string) api_input('notes', ''))) !== '' ? $notes : null,
    ]);

    $clientId = (int) $db->lastInsertId();
    log_action((int) $user['id'], 'api_create', 'client', $clientId, ['name' => $name]);
    api_clients_show_controller($clientId);
}

function api_clients_update_controller(int $clientId): void
{
    api_require_method('PUT', 'PATCH', 'POST');
    $user = api_require_permission('clients.manage');
    $db = db();

    $name = trim((string) api_input('name', ''));
    if ($name === '') {
        api_error('اسم العميل مطلوب.', 422, ['name' => ['اسم العميل مطلوب.']]);
    }

    $stmt = $db->prepare('UPDATE clients SET name = :name, phone = :phone, email = :email, address = :address, notes = :notes WHERE id = :id');
    $stmt->execute([
        ':id' => $clientId,
        ':name' => $name,
        ':phone' => ($phone = trim((string) api_input('phone', ''))) !== '' ? $phone : null,
        ':email' => ($email = trim((string) api_input('email', ''))) !== '' ? $email : null,
        ':address' => ($address = trim((string) api_input('address', ''))) !== '' ? $address : null,
        ':notes' => ($notes = trim((string) api_input('notes', ''))) !== '' ? $notes : null,
    ]);

    log_action((int) $user['id'], 'api_update', 'client', $clientId, ['name' => $name]);
    api_clients_show_controller($clientId);
}
