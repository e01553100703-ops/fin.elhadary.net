<?php

require_once __DIR__ . '/auth.php';

function purchase_generate_order_number(PDO $db): string
{
    do {
        $number = 'PO-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $stmt = $db->prepare('SELECT COUNT(*) FROM purchase_orders WHERE order_number = :number');
        $stmt->execute([':number' => $number]);
    } while ((int) $stmt->fetchColumn() > 0);

    return $number;
}

function purchase_normalize_items(array $productIds, array $quantities, array $unitCosts, array $descriptions, array $lineTotals = []): array
{
    $items = [];
    $count = max(count($productIds), count($quantities), count($unitCosts), count($lineTotals));

    for ($i = 0; $i < $count; $i++) {
        $productId = (int) ($productIds[$i] ?? 0);
        $quantity = (float) ($quantities[$i] ?? 0);
        $unitCost = (float) ($unitCosts[$i] ?? 0);
        $description = trim($descriptions[$i] ?? '');
        $lineTotalInput = isset($lineTotals[$i]) ? (float) $lineTotals[$i] : null;

        if ($productId <= 0 || $quantity <= 0 || $unitCost < 0) {
            continue;
        }

        $quantity = round($quantity, 2);
        $unitCost = round($unitCost, 2);

        if ($lineTotalInput !== null && $lineTotalInput > 0) {
            $lineTotal = round($lineTotalInput, 2);
            if ($quantity > 0) {
                $unitCost = round($lineTotal / $quantity, 2);
            }
        } else {
            $lineTotal = round($quantity * $unitCost, 2);
        }

        $items[] = [
            'product_id' => $productId,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'line_total' => $lineTotal,
            'description' => $description !== '' ? $description : null
        ];
    }

    return $items;
}

function purchase_apply_inventory(PDO $db, array $items, int $direction, array $options = []): void
{
    $allowNegative = $options['allow_negative'] ?? true;
    $updatePriceOnAdd = $options['update_price_on_add'] ?? true;

    foreach ($items as $item) {
        $productStmt = $db->prepare('SELECT id, name, quantity FROM products WHERE id = :id FOR UPDATE');
        $productStmt->execute([':id' => $item['product_id']]);
        $product = $productStmt->fetch();

        if (!$product) {
            throw new RuntimeException('أحد المنتجات غير موجود (المعرف: ' . $item['product_id'] . ').');
        }

        $currentQuantity = (float) $product['quantity'];
        $newQuantity = $currentQuantity + ($direction * $item['quantity']);
        if ($direction < 0 && !$allowNegative && $newQuantity < 0) {
            $productName = isset($product['name']) ? trim((string) $product['name']) : '';
            $label = $productName !== '' ? $productName . ' (المعرف: ' . $item['product_id'] . ')' : 'المعرف: ' . $item['product_id'];
            throw new RuntimeException('الكمية غير كافية للمنتج ' . $label . '. المتاح: ' . $currentQuantity . '، المطلوب: ' . $item['quantity'] . '.');
        }
        if ($newQuantity < 0) {
            $newQuantity = 0;
        }
        $newQuantityInt = (int) round($newQuantity);

        if ($direction > 0 && $updatePriceOnAdd) {
            $updateStmt = $db->prepare('UPDATE products SET quantity = :quantity, unit_price = :unit_cost WHERE id = :id');
            $updateStmt->execute([
                ':quantity' => $newQuantityInt,
                ':unit_cost' => $item['unit_cost'],
                ':id' => $item['product_id']
            ]);
        } else {
            $updateStmt = $db->prepare('UPDATE products SET quantity = :quantity WHERE id = :id');
            $updateStmt->execute([
                ':quantity' => $newQuantityInt,
                ':id' => $item['product_id']
            ]);
        }
    }
}

function purchase_fetch_order(PDO $db, int $orderId): ?array
{
    $stmt = $db->prepare('
        SELECT po.*, s.name AS supplier_name, u.full_name AS user_full_name, w.name AS warehouse_name
        FROM purchase_orders po
        INNER JOIN suppliers s ON s.id = po.supplier_id
        INNER JOIN users u ON u.id = po.user_id
        LEFT JOIN warehouses w ON w.id = po.warehouse_id
        WHERE po.id = :id
    ');
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();

    if (!$order) {
        return null;
    }

    $itemsStmt = $db->prepare('
        SELECT pi.*, p.name AS product_name, p.sku
        FROM purchase_items pi
        LEFT JOIN products p ON p.id = pi.product_id
        WHERE pi.purchase_order_id = :id
        ORDER BY pi.id
    ');
    $itemsStmt->execute([':id' => $orderId]);
    $order['items'] = $itemsStmt->fetchAll();

    return $order;
}

function purchase_delete_order(PDO $db, int $orderId, int $userId): void
{
    $order = purchase_fetch_order($db, $orderId);
    if (!$order) {
        throw new RuntimeException('لم يتم العثور على الفاتورة المطلوبة.');
    }

    // The logic is now wrapped in a transaction in the calling file (purchases.php)
    // 1. Reverse inventory
    purchase_apply_inventory($db, $order['items'], -1);

    // 2. Delete the order itself (items are deleted by cascade or in the calling function)
    $db->prepare('DELETE FROM purchase_orders WHERE id = :id')->execute([':id' => $orderId]);

    // 3. Log the action
    log_action($userId, 'delete', 'purchase_order', $orderId, ['order_number' => $order['order_number']]);
}
