<?php
require_once __DIR__ . '/includes/auth.php';

// Simple barcode lookup endpoint
header('Content-Type: application/json; charset=utf-8');

try {
    require_login();
    $db = db();

    // Ensure table exists (idempotent)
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

    $code = trim((string)($_GET['code'] ?? ''));
    if ($code === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'empty_code']);
        exit;
    }

    $stmt = $db->prepare('SELECT p.id, p.name, p.sku, p.unit_price, p.warehouse_id, c.name AS category_name
                           FROM product_barcodes b
                           INNER JOIN products p ON p.id = b.product_id
                           LEFT JOIN categories c ON c.id = p.category_id
                           WHERE b.code = :code AND b.status = "in_stock" LIMIT 1');
    $stmt->execute([':code' => $code]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'not_found']);
        exit;
    }

    echo json_encode([
        'ok' => true,
        'product' => [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'sku' => (string)($row['sku'] ?? ''),
            'unit_price' => (float)($row['unit_price'] ?? 0),
            'warehouse_id' => (int)($row['warehouse_id'] ?? 0),
            'category_name' => (string)($row['category_name'] ?? ''),
        ]
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'server_error']);
}
