<?php

function api_supplier_base_sql(): string
{
    return "
        FROM suppliers s
        LEFT JOIN (
            SELECT supplier_id,
                   COALESCE(SUM(total_amount), 0) AS total_purchases,
                   COALESCE(SUM(amount_paid), 0) AS total_paid,
                   COALESCE(SUM(total_amount - amount_paid), 0) AS outstanding,
                   COUNT(*) AS orders_count,
                   MAX(order_date) AS last_order_date
            FROM purchase_orders
            GROUP BY supplier_id
        ) po ON po.supplier_id = s.id
        WHERE 1=1
    ";
}

function api_suppliers_fetch_one(PDO $db, int $supplierId): ?array
{
    $stmt = $db->prepare("
        SELECT
            s.*,
            COALESCE(po.total_purchases, 0) AS total_purchases,
            COALESCE(po.total_paid, 0) AS total_paid,
            COALESCE(po.outstanding, 0) AS outstanding,
            COALESCE(po.orders_count, 0) AS orders_count,
            po.last_order_date
        " . api_supplier_base_sql() . "
        AND s.id = :id
        LIMIT 1
    ");
    $stmt->execute([':id' => $supplierId]);
    $supplier = $stmt->fetch();
    if (!$supplier) {
        return null;
    }

    $ordersStmt = $db->prepare('
        SELECT po.*, u.full_name AS user_name, w.name AS warehouse_name, COUNT(pi.id) AS items_count
        FROM purchase_orders po
        INNER JOIN users u ON u.id = po.user_id
        LEFT JOIN warehouses w ON w.id = po.warehouse_id
        LEFT JOIN purchase_items pi ON pi.purchase_order_id = po.id
        WHERE po.supplier_id = :id
        GROUP BY po.id, u.full_name, w.name
        ORDER BY po.order_date DESC, po.created_at DESC
    ');
    $ordersStmt->execute([':id' => $supplierId]);
    $supplier['orders'] = array_map('api_supplier_purchase_payload', $ordersStmt->fetchAll());

    return $supplier;
}

function api_suppliers_validate_name(PDO $db, string $name, ?int $ignoreId = null): string
{
    $name = preg_replace('/\s+/u', ' ', trim($name));
    if ($name === '') {
        api_error('اسم المورد مطلوب.', 422, ['name' => ['اسم المورد مطلوب.']]);
    }

    $normalized = normalize_name_key($name);
    $sql = 'SELECT id FROM suppliers WHERE name_normalized = :name_normalized';
    if ($ignoreId !== null) {
        $sql .= ' AND id <> :id';
    }
    $sql .= ' LIMIT 1';

    $stmt = $db->prepare($sql);
    $stmt->bindValue(':name_normalized', $normalized);
    if ($ignoreId !== null) {
        $stmt->bindValue(':id', $ignoreId, PDO::PARAM_INT);
    }
    $stmt->execute();
    if ($stmt->fetchColumn()) {
        api_error($ignoreId === null ? 'هذا المورد مسجل بالفعل.' : 'اسم المورد مستخدم بالفعل.', 422, [
            'name' => ['اسم المورد مستخدم بالفعل.'],
        ]);
    }

    return $normalized;
}

function api_suppliers_store(PDO $db, array $user, array $payload): array
{
    $name = trim((string) ($payload['name'] ?? ''));
    $nameNormalized = api_suppliers_validate_name($db, $name);
    $contact = trim((string) ($payload['contact_name'] ?? ''));
    $phone = trim((string) ($payload['phone'] ?? ''));
    $email = trim((string) ($payload['email'] ?? ''));
    $address = trim((string) ($payload['address'] ?? ''));
    $notes = trim((string) ($payload['notes'] ?? ''));

    $stmt = $db->prepare('
        INSERT INTO suppliers (name, name_normalized, contact_name, phone, email, address, notes)
        VALUES (:name, :name_normalized, :contact_name, :phone, :email, :address, :notes)
    ');
    $stmt->execute([
        ':name' => preg_replace('/\s+/u', ' ', trim($name)),
        ':name_normalized' => $nameNormalized,
        ':contact_name' => $contact !== '' ? $contact : null,
        ':phone' => $phone !== '' ? $phone : null,
        ':email' => $email !== '' ? $email : null,
        ':address' => $address !== '' ? $address : null,
        ':notes' => $notes !== '' ? $notes : null,
    ]);

    $supplierId = (int) $db->lastInsertId();
    log_action((int) $user['id'], 'api_create', 'supplier', $supplierId, ['name' => $name]);

    return api_suppliers_fetch_one($db, $supplierId) ?? [];
}

function api_suppliers_update(PDO $db, array $user, int $supplierId, array $payload): array
{
    $existing = api_suppliers_fetch_one($db, $supplierId);
    if (!$existing) {
        api_error('المورد غير موجود.', 404);
    }

    $name = trim((string) ($payload['name'] ?? ''));
    $nameNormalized = api_suppliers_validate_name($db, $name, $supplierId);
    $contact = trim((string) ($payload['contact_name'] ?? ''));
    $phone = trim((string) ($payload['phone'] ?? ''));
    $email = trim((string) ($payload['email'] ?? ''));
    $address = trim((string) ($payload['address'] ?? ''));
    $notes = trim((string) ($payload['notes'] ?? ''));

    $stmt = $db->prepare('
        UPDATE suppliers
        SET name = :name,
            name_normalized = :name_normalized,
            contact_name = :contact_name,
            phone = :phone,
            email = :email,
            address = :address,
            notes = :notes
        WHERE id = :id
    ');
    $stmt->execute([
        ':id' => $supplierId,
        ':name' => preg_replace('/\s+/u', ' ', trim($name)),
        ':name_normalized' => $nameNormalized,
        ':contact_name' => $contact !== '' ? $contact : null,
        ':phone' => $phone !== '' ? $phone : null,
        ':email' => $email !== '' ? $email : null,
        ':address' => $address !== '' ? $address : null,
        ':notes' => $notes !== '' ? $notes : null,
    ]);

    log_action((int) $user['id'], 'api_update', 'supplier', $supplierId, ['name' => $name]);

    return api_suppliers_fetch_one($db, $supplierId) ?? [];
}

function api_suppliers_delete(PDO $db, array $user, int $supplierId): void
{
    $existing = api_suppliers_fetch_one($db, $supplierId);
    if (!$existing) {
        api_error('المورد غير موجود.', 404);
    }

    $countStmt = $db->prepare('SELECT COUNT(*) FROM purchase_orders WHERE supplier_id = :id');
    $countStmt->execute([':id' => $supplierId]);
    $ordersCount = (int) $countStmt->fetchColumn();
    if ($ordersCount > 0) {
        api_error('لا يمكن حذف المورد لارتباطه بفواتير شراء.', 422, [
            'supplier' => ['لا يمكن حذف المورد لارتباطه بفواتير شراء.'],
        ]);
    }

    $db->prepare('DELETE FROM suppliers WHERE id = :id')->execute([':id' => $supplierId]);
    log_action((int) $user['id'], 'api_delete', 'supplier', $supplierId, ['name' => $existing['name'] ?? '']);
}
