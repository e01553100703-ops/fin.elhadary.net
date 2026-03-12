<?php

function api_product_codes_base_url(): string
{
    return rtrim((string) ($GLOBALS['config']['base_url'] ?? ''), '/');
}

function api_product_codes_ensure_table(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS product_barcodes (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        product_id INT UNSIGNED NOT NULL,
        code VARCHAR(191) NOT NULL UNIQUE,
        warehouse_id INT UNSIGNED DEFAULT NULL,
        status ENUM('in_stock','sold') NOT NULL DEFAULT 'in_stock',
        sold_at DATETIME NULL,
        sale_id INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_pb_product (product_id),
        INDEX idx_pb_wh (warehouse_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    try {
        $db->exec('ALTER TABLE product_barcodes ADD COLUMN sold_at DATETIME NULL AFTER status');
    } catch (Throwable $e) {
    }
    try {
        $db->exec('ALTER TABLE product_barcodes ADD COLUMN sale_id INT UNSIGNED NULL AFTER sold_at');
    } catch (Throwable $e) {
    }
}

function api_product_codes_fetch_product(PDO $db, int $productId): ?array
{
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

    return $product ?: null;
}

function api_product_codes_barcode_value(array $product): string
{
    $barcodeValue = trim((string) ($product['sku'] ?? ''));
    if ($barcodeValue === '') {
        $barcodeValue = (string) ((int) ($product['id'] ?? 0));
    }

    return $barcodeValue;
}

function api_product_codes_qr_value(array $product): string
{
    $sku = trim((string) ($product['sku'] ?? ''));
    if ($sku !== '') {
        return 'SKU:' . $sku;
    }

    return 'PRD:' . (int) ($product['id'] ?? 0);
}

function api_product_codes_label_settings(): array
{
    return [
        'show_company_name' => (bool) get_app_setting('label_show_company_name', false),
        'show_product_name' => (bool) get_app_setting('label_show_product_name', true),
        'show_sku' => (bool) get_app_setting('label_show_sku', true),
        'show_price' => (bool) get_app_setting('label_show_price', false),
        'price_prefix' => (string) get_app_setting('label_price_prefix', 'السعر:'),
        'currency' => (string) get_app_setting('label_currency', 'ج.م'),
        'company_name' => (string) get_app_setting('company_name', (string) ($GLOBALS['config']['app_name'] ?? '')),
        'default_w_mm' => (int) get_app_setting('label_default_w_mm', 40),
        'default_h_mm' => (int) get_app_setting('label_default_h_mm', 30),
        'default_barcode_h_mm' => (int) get_app_setting('label_default_barcode_h_mm', 20),
        'default_copies' => (int) get_app_setting('label_default_copies', 1),
    ];
}

function api_product_codes_barcode_payload(array $product): array
{
    $baseUrl = api_product_codes_base_url();

    return [
        'product' => api_product_payload($product),
        'value' => api_product_codes_barcode_value($product),
        'label_settings' => api_product_label_settings_payload(api_product_codes_label_settings()),
        'print_url' => $baseUrl !== ''
            ? $baseUrl . '/product_barcode.php?id=' . (int) ($product['id'] ?? 0)
            : '',
    ];
}

function api_product_codes_qr_payload(array $product): array
{
    $baseUrl = api_product_codes_base_url();

    return [
        'product' => api_product_payload($product),
        'value' => api_product_codes_qr_value($product),
        'label_settings' => api_product_label_settings_payload(api_product_codes_label_settings()),
        'print_url' => $baseUrl !== ''
            ? $baseUrl . '/product_qr.php?id=' . (int) ($product['id'] ?? 0)
            : '',
    ];
}

function api_product_serials_list(PDO $db, int $productId, array $filters): array
{
    api_product_codes_ensure_table($db);

    $product = api_product_codes_fetch_product($db, $productId);
    if (!$product) {
        api_error('المنتج غير موجود.', 404);
    }

    $search = trim((string) ($filters['search'] ?? ''));
    $status = trim((string) ($filters['status'] ?? ''));
    $pagination = $filters['pagination'] ?? api_pagination_from_request();

    $where = ['b.product_id = :pid'];
    $params = [':pid' => $productId];
    if ($search !== '') {
        $where[] = 'b.code LIKE :q';
        $params[':q'] = '%' . $search . '%';
    }
    if (in_array($status, ['in_stock', 'sold'], true)) {
        $where[] = 'b.status = :st';
        $params[':st'] = $status;
    }
    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM product_barcodes b {$whereSql}");
    foreach ($params as $key => $value) {
        $countStmt->bindValue($key, $value);
    }
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT b.*, w.name AS warehouse_name, s.sale_date
        FROM product_barcodes b
        LEFT JOIN warehouses w ON w.id = b.warehouse_id
        LEFT JOIN sales s ON s.id = b.sale_id
        {$whereSql}
        ORDER BY b.created_at DESC, b.id DESC
        LIMIT :limit OFFSET :offset
    ");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $pagination['per_page'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    $statsStmt = $db->prepare('
        SELECT
            COUNT(*) AS total,
            COALESCE(SUM(status = "in_stock"), 0) AS in_stock,
            COALESCE(SUM(status = "sold"), 0) AS sold
        FROM product_barcodes
        WHERE product_id = :pid
    ');
    $statsStmt->execute([':pid' => $productId]);
    $summary = $statsStmt->fetch() ?: [];

    return [
        'product' => api_product_payload($product),
        'items' => array_map('api_product_serial_payload', $stmt->fetchAll()),
        'summary' => [
            'total' => (int) ($summary['total'] ?? 0),
            'in_stock' => (int) ($summary['in_stock'] ?? 0),
            'sold' => (int) ($summary['sold'] ?? 0),
        ],
        'total' => $total,
        'pagination' => $pagination,
    ];
}

function api_product_serials_fetch_one(PDO $db, int $productId, int $serialId): ?array
{
    api_product_codes_ensure_table($db);
    $stmt = $db->prepare('
        SELECT b.*, w.name AS warehouse_name, s.sale_date
        FROM product_barcodes b
        LEFT JOIN warehouses w ON w.id = b.warehouse_id
        LEFT JOIN sales s ON s.id = b.sale_id
        WHERE b.id = :id AND b.product_id = :pid
        LIMIT 1
    ');
    $stmt->execute([
        ':id' => $serialId,
        ':pid' => $productId,
    ]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function api_product_serials_store(PDO $db, array $user, int $productId, array $payload): array
{
    api_product_codes_ensure_table($db);

    $product = api_product_codes_fetch_product($db, $productId);
    if (!$product) {
        api_error('المنتج غير موجود.', 404);
    }

    $code = trim((string) ($payload['code'] ?? ''));
    if ($code === '') {
        api_error('يرجى إدخال كود الباركود.', 422, [
            'code' => ['يرجى إدخال كود الباركود.'],
        ]);
    }

    $stmt = $db->prepare('
        INSERT INTO product_barcodes (product_id, code, warehouse_id)
        VALUES (:pid, :code, :warehouse_id)
    ');

    try {
        $stmt->execute([
            ':pid' => $productId,
            ':code' => $code,
            ':warehouse_id' => !empty($product['warehouse_id']) ? (int) $product['warehouse_id'] : null,
        ]);
    } catch (Throwable $e) {
        api_error('هذا الكود مستخدم بالفعل.', 422, [
            'code' => ['هذا الكود مستخدم بالفعل.'],
        ]);
    }

    $serialId = (int) $db->lastInsertId();
    log_action((int) ($user['id'] ?? 0), 'api_create', 'product_barcode', $serialId, [
        'product_id' => $productId,
        'code' => $code,
    ]);

    return api_product_serials_fetch_one($db, $productId, $serialId) ?? [];
}

function api_product_serials_update(PDO $db, array $user, int $productId, int $serialId, array $payload): array
{
    $existing = api_product_serials_fetch_one($db, $productId, $serialId);
    if (!$existing) {
        api_error('السيريال المطلوب غير موجود.', 404);
    }

    $code = trim((string) ($payload['code'] ?? ''));
    if ($code === '') {
        api_error('يرجى إدخال كود صحيح.', 422, [
            'code' => ['يرجى إدخال كود صحيح.'],
        ]);
    }

    try {
        $stmt = $db->prepare('
            UPDATE product_barcodes
            SET code = :code
            WHERE id = :id AND product_id = :pid
            LIMIT 1
        ');
        $stmt->execute([
            ':code' => $code,
            ':id' => $serialId,
            ':pid' => $productId,
        ]);
    } catch (Throwable $e) {
        api_error('هذا الكود مستخدم بالفعل.', 422, [
            'code' => ['هذا الكود مستخدم بالفعل.'],
        ]);
    }

    log_action((int) ($user['id'] ?? 0), 'api_update', 'product_barcode', $serialId, [
        'product_id' => $productId,
        'code' => $code,
    ]);

    return api_product_serials_fetch_one($db, $productId, $serialId) ?? [];
}

function api_product_serials_delete(PDO $db, array $user, int $productId, int $serialId): void
{
    $existing = api_product_serials_fetch_one($db, $productId, $serialId);
    if (!$existing) {
        api_error('السيريال المطلوب غير موجود.', 404);
    }

    $db->prepare('DELETE FROM product_barcodes WHERE id = :id AND product_id = :pid')->execute([
        ':id' => $serialId,
        ':pid' => $productId,
    ]);

    log_action((int) ($user['id'] ?? 0), 'api_delete', 'product_barcode', $serialId, [
        'product_id' => $productId,
        'code' => (string) ($existing['code'] ?? ''),
    ]);
}

function api_product_barcode_lookup(PDO $db, string $code): ?array
{
    api_product_codes_ensure_table($db);

    $stmt = $db->prepare('
        SELECT p.*, c.name AS category_name, w.name AS warehouse_name
        FROM product_barcodes b
        INNER JOIN products p ON p.id = b.product_id
        LEFT JOIN categories c ON c.id = p.category_id
        INNER JOIN warehouses w ON w.id = p.warehouse_id
        WHERE b.code = :code AND b.status = "in_stock"
        LIMIT 1
    ');
    $stmt->execute([':code' => $code]);
    $row = $stmt->fetch();

    return $row ?: null;
}
