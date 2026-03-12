<?php

function api_purchases_sync_ensure_table(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS mobile_sync_operations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        operation_key VARCHAR(191) NOT NULL,
        entity_type VARCHAR(64) NOT NULL,
        entity_id INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_mobile_sync_operation (user_id, operation_key, entity_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
}

function api_purchases_sync_find_existing(PDO $db, int $userId, string $operationKey): ?int
{
    api_purchases_sync_ensure_table($db);

    $stmt = $db->prepare('
        SELECT entity_id
        FROM mobile_sync_operations
        WHERE user_id = :user_id AND operation_key = :operation_key AND entity_type = "purchase"
        LIMIT 1
    ');
    $stmt->execute([
        ':user_id' => $userId,
        ':operation_key' => $operationKey,
    ]);
    $purchaseId = (int) $stmt->fetchColumn();

    return $purchaseId > 0 ? $purchaseId : null;
}

function api_purchases_sync_store(PDO $db, int $userId, string $operationKey, int $purchaseId): void
{
    $stmt = $db->prepare('
        INSERT INTO mobile_sync_operations (user_id, operation_key, entity_type, entity_id)
        VALUES (:user_id, :operation_key, "purchase", :entity_id)
        ON DUPLICATE KEY UPDATE entity_id = VALUES(entity_id)
    ');
    $stmt->execute([
        ':user_id' => $userId,
        ':operation_key' => $operationKey,
        ':entity_id' => $purchaseId,
    ]);
}

function api_purchases_normalize_items(array $items): array
{
    $productIds = [];
    $quantities = [];
    $unitCosts = [];
    $descriptions = [];
    $lineTotals = [];

    foreach ($items as $item) {
        $productIds[] = $item['product_id'] ?? 0;
        $quantities[] = $item['quantity'] ?? 0;
        $unitCosts[] = $item['unit_cost'] ?? 0;
        $descriptions[] = $item['description'] ?? '';
        $lineTotals[] = $item['line_total'] ?? null;
    }

    return purchase_normalize_items($productIds, $quantities, $unitCosts, $descriptions, $lineTotals);
}

function api_purchase_fetch_one(PDO $db, int $purchaseId): ?array
{
    $purchase = purchase_fetch_order($db, $purchaseId);
    if (!$purchase) {
        return null;
    }

    $cashTransaction = api_purchases_find_cash_transaction($db, $purchaseId);
    if ($cashTransaction) {
        $purchase['cash_transaction_id'] = (int) ($cashTransaction['id'] ?? 0);
        $purchase['cash_account_id'] = (int) ($cashTransaction['account_id'] ?? 0);
        $purchase['cash_account_name'] = (string) ($cashTransaction['account_name'] ?? '');
    }

    $purchase['user_name'] = $purchase['user_full_name'] ?? '';
    $purchase['items'] = array_map('api_purchase_item_payload', $purchase['items'] ?? []);

    return $purchase;
}

function api_purchases_find_cash_transaction(PDO $db, int $purchaseId): ?array
{
    $description = 'دفع لمورد - فاتورة شراء #' . $purchaseId;
    $stmt = $db->prepare('
        SELECT ct.id, ct.account_id, ca.name AS account_name
        FROM cash_transactions ct
        LEFT JOIN cash_accounts ca ON ca.id = ct.account_id
        WHERE ct.description = :description
        ORDER BY ct.id DESC
        LIMIT 1
    ');
    $stmt->execute([':description' => $description]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function api_purchases_create(PDO $db, array $user, array $payload): array
{
    $supplierId = (int) ($payload['supplier_id'] ?? 0);
    $supplierName = trim((string) ($payload['supplier_name'] ?? ''));
    $warehouseId = (int) ($payload['warehouse_id'] ?? 0);
    $orderDate = (string) ($payload['order_date'] ?? date('Y-m-d'));
    $dueDate = trim((string) ($payload['due_date'] ?? ''));
    $amountPaid = max(0, (float) ($payload['amount_paid'] ?? 0));
    $cashAccountId = (int) ($payload['cash_account_id'] ?? 0);
    $notes = trim((string) ($payload['notes'] ?? ''));
    $clientGeneratedId = trim((string) ($payload['client_generated_id'] ?? ''));
    $items = api_purchases_normalize_items(is_array($payload['items'] ?? null) ? $payload['items'] : []);

    if (!api_is_valid_date($orderDate)) {
        api_error('تاريخ الشراء غير صالح.', 422, ['order_date' => ['تاريخ الشراء يجب أن يكون بصيغة YYYY-MM-DD.']]);
    }

    if ($dueDate !== '' && !api_is_valid_date($dueDate)) {
        api_error('تاريخ الاستحقاق غير صالح.', 422, ['due_date' => ['تاريخ الاستحقاق يجب أن يكون بصيغة YYYY-MM-DD.']]);
    }

    if ($warehouseId <= 0) {
        api_error('يرجى اختيار المخزن المستلم.', 422, ['warehouse_id' => ['يرجى اختيار المخزن المستلم.']]);
    }

    if (!$items) {
        api_error('أضف بندًا واحدًا على الأقل.', 422, ['items' => ['أضف بندًا واحدًا على الأقل.']]);
    }

    $totalAmount = round((float) array_sum(array_column($items, 'line_total')), 2);
    if ($totalAmount <= 0) {
        api_error('إجمالي الفاتورة يجب أن يكون أكبر من صفر.', 422, ['items' => ['إجمالي الفاتورة يجب أن يكون أكبر من صفر.']]);
    }

    $productIds = array_values(array_unique(array_map(static fn ($item) => (int) $item['product_id'], $items)));
    if ($productIds) {
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $stmt = $db->prepare("SELECT id, warehouse_id FROM products WHERE id IN ($placeholders)");
        $stmt->execute($productIds);
        $productWarehouses = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $productWarehouses[(int) $row['id']] = (int) $row['warehouse_id'];
        }
        foreach ($items as $item) {
            if (($productWarehouses[(int) $item['product_id']] ?? null) !== $warehouseId) {
                api_error('أحد البنود لا يرتبط بالمخزن المحدد.', 422, [
                    'items' => ['أحد البنود لا يرتبط بالمخزن المحدد.'],
                ]);
            }
        }
    }

    if ($supplierId <= 0 && $supplierName === '') {
        api_error('يرجى اختيار المورد أو إدخال مورد جديد.', 422, [
            'supplier' => ['يرجى اختيار المورد أو إدخال مورد جديد.'],
        ]);
    }

    if ($supplierId <= 0 && $supplierName !== '') {
        $normalized = normalize_name_key($supplierName);
        $lookupSupplier = $db->prepare('SELECT id FROM suppliers WHERE name_normalized = :name_normalized LIMIT 1');
        $lookupSupplier->execute([':name_normalized' => $normalized]);
        $supplierId = (int) $lookupSupplier->fetchColumn();
        if ($supplierId <= 0) {
            $insertSupplier = $db->prepare('INSERT INTO suppliers (name, name_normalized) VALUES (:name, :name_normalized)');
            $insertSupplier->execute([
                ':name' => $supplierName,
                ':name_normalized' => $normalized,
            ]);
            $supplierId = (int) $db->lastInsertId();
        }
    }

    $paymentStatus = 'pending';
    if ($amountPaid >= $totalAmount) {
        $paymentStatus = 'paid';
        $amountPaid = $totalAmount;
    } elseif ($amountPaid > 0) {
        $paymentStatus = 'partial';
    }

    $cashAccountIndex = [];
    if ($amountPaid > 0) {
        if (($user['role'] ?? '') === 'admin') {
            $cashAccounts = $db->query('SELECT id, name FROM cash_accounts ORDER BY name ASC')->fetchAll();
        } else {
            $stmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE manager_id = :uid ORDER BY name ASC');
            $stmt->execute([':uid' => $user['id']]);
            $cashAccounts = $stmt->fetchAll();
        }

        foreach ($cashAccounts as $account) {
            $cashAccountIndex[(int) $account['id']] = $account;
        }

        if ($cashAccountId <= 0 || !isset($cashAccountIndex[$cashAccountId])) {
            api_error('الصندوق المحدد غير موجود أو غير متاح لك.', 422, [
                'cash_account_id' => ['الصندوق المحدد غير موجود أو غير متاح لك.'],
            ]);
        }

        $balStmt = $db->prepare('
            SELECT COALESCE(ca.opening_balance, 0) + COALESCE(SUM(ct.amount), 0) AS balance
            FROM cash_accounts ca
            LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
            WHERE ca.id = :id
            GROUP BY ca.id
        ');
        $balStmt->execute([':id' => $cashAccountId]);
        $balance = (float) ($balStmt->fetchColumn() ?: 0);
        if ($balance < $amountPaid) {
            api_error('رصيد الصندوق المختار لا يكفي.', 422, [
                'cash_account_id' => ['رصيد الصندوق المختار لا يكفي.'],
            ]);
        }
    }

    if ($clientGeneratedId !== '') {
        $existingPurchaseId = api_purchases_sync_find_existing($db, (int) ($user['id'] ?? 0), $clientGeneratedId);
        if ($existingPurchaseId) {
            $existingPurchase = api_purchase_fetch_one($db, $existingPurchaseId);
            if ($existingPurchase) {
                return api_purchase_payload($existingPurchase, $existingPurchase['items'] ?? []);
            }
        }
    }

    $db->beginTransaction();

    try {
        $orderNumber = purchase_generate_order_number($db);
        $insertOrder = $db->prepare('
            INSERT INTO purchase_orders (supplier_id, warehouse_id, user_id, order_number, order_date, due_date, payment_status, amount_paid, total_amount, notes)
            VALUES (:supplier_id, :warehouse_id, :user_id, :order_number, :order_date, :due_date, :payment_status, :amount_paid, :total_amount, :notes)
        ');
        $insertOrder->execute([
            ':supplier_id' => $supplierId,
            ':warehouse_id' => $warehouseId,
            ':user_id' => $user['id'],
            ':order_number' => $orderNumber,
            ':order_date' => $orderDate,
            ':due_date' => $dueDate !== '' ? $dueDate : null,
            ':payment_status' => $paymentStatus,
            ':amount_paid' => $amountPaid,
            ':total_amount' => $totalAmount,
            ':notes' => $notes !== '' ? $notes : null,
        ]);
        $purchaseId = (int) $db->lastInsertId();

        $insertItem = $db->prepare('
            INSERT INTO purchase_items (purchase_order_id, product_id, description, quantity, unit_cost, line_total)
            VALUES (:order_id, :product_id, :description, :quantity, :unit_cost, :line_total)
        ');
        foreach ($items as $item) {
            $insertItem->execute([
                ':order_id' => $purchaseId,
                ':product_id' => $item['product_id'],
                ':description' => $item['description'],
                ':quantity' => $item['quantity'],
                ':unit_cost' => $item['unit_cost'],
                ':line_total' => $item['line_total'],
            ]);
        }

        purchase_apply_inventory($db, $items, +1);

        if ($amountPaid > 0) {
            $cashDesc = 'دفع لمورد - فاتورة شراء #' . $purchaseId;
            $insertCash = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
            $insertCash->execute([
                ':account_id' => $cashAccountId,
                ':user_id' => $user['id'],
                ':amount' => -1 * $amountPaid,
                ':description' => $cashDesc,
            ]);
        }

        if ($clientGeneratedId !== '') {
            api_purchases_sync_store($db, (int) ($user['id'] ?? 0), $clientGeneratedId, $purchaseId);
        }

        log_action((int) $user['id'], 'api_create', 'purchase_order', $purchaseId, [
            'order_number' => $orderNumber,
            'amount_paid' => $amountPaid,
        ]);

        $db->commit();
        $purchase = api_purchase_fetch_one($db, $purchaseId);
        return api_purchase_payload($purchase, $purchase['items'] ?? []);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error('حدث خطأ أثناء حفظ فاتورة الشراء: ' . $e->getMessage(), 500);
    }
}

function api_purchases_update(PDO $db, array $user, int $purchaseId, array $payload): array
{
    $existingPurchase = api_purchase_fetch_one($db, $purchaseId);
    if (!$existingPurchase) {
        api_error('فاتورة الشراء غير موجودة.', 404);
    }

    $supplierId = (int) ($payload['supplier_id'] ?? 0);
    $supplierName = trim((string) ($payload['supplier_name'] ?? ''));
    $warehouseId = (int) ($payload['warehouse_id'] ?? 0);
    $orderDate = (string) ($payload['order_date'] ?? date('Y-m-d'));
    $dueDate = trim((string) ($payload['due_date'] ?? ''));
    $amountPaid = max(0, (float) ($payload['amount_paid'] ?? 0));
    $cashAccountId = (int) ($payload['cash_account_id'] ?? 0);
    $notes = trim((string) ($payload['notes'] ?? ''));
    $items = api_purchases_normalize_items(is_array($payload['items'] ?? null) ? $payload['items'] : []);

    if (!api_is_valid_date($orderDate)) {
        api_error('تاريخ الشراء غير صالح.', 422, ['order_date' => ['تاريخ الشراء يجب أن يكون بصيغة YYYY-MM-DD.']]);
    }

    if ($dueDate !== '' && !api_is_valid_date($dueDate)) {
        api_error('تاريخ الاستحقاق غير صالح.', 422, ['due_date' => ['تاريخ الاستحقاق يجب أن يكون بصيغة YYYY-MM-DD.']]);
    }

    if ($warehouseId <= 0) {
        api_error('يرجى اختيار المخزن المستلم.', 422, ['warehouse_id' => ['يرجى اختيار المخزن المستلم.']]);
    }

    if (!$items) {
        api_error('أضف بندًا واحدًا على الأقل.', 422, ['items' => ['أضف بندًا واحدًا على الأقل.']]);
    }

    $totalAmount = round((float) array_sum(array_column($items, 'line_total')), 2);
    if ($totalAmount <= 0) {
        api_error('إجمالي الفاتورة يجب أن يكون أكبر من صفر.', 422, ['items' => ['إجمالي الفاتورة يجب أن يكون أكبر من صفر.']]);
    }

    $productIds = array_values(array_unique(array_map(static fn ($item) => (int) $item['product_id'], $items)));
    if ($productIds) {
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $stmt = $db->prepare("SELECT id, warehouse_id FROM products WHERE id IN ($placeholders)");
        $stmt->execute($productIds);
        $productWarehouses = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $productWarehouses[(int) $row['id']] = (int) $row['warehouse_id'];
        }

        foreach ($items as $item) {
            if (($productWarehouses[(int) $item['product_id']] ?? null) !== $warehouseId) {
                api_error('أحد البنود لا يرتبط بالمخزن المحدد.', 422, [
                    'items' => ['أحد البنود لا يرتبط بالمخزن المحدد.'],
                ]);
            }
        }
    }

    if ($supplierId <= 0 && $supplierName === '') {
        api_error('يرجى اختيار المورد أو إدخال مورد جديد.', 422, [
            'supplier' => ['يرجى اختيار المورد أو إدخال مورد جديد.'],
        ]);
    }

    if ($supplierId <= 0 && $supplierName !== '') {
        $normalized = normalize_name_key($supplierName);
        $lookupSupplier = $db->prepare('SELECT id FROM suppliers WHERE name_normalized = :name_normalized LIMIT 1');
        $lookupSupplier->execute([':name_normalized' => $normalized]);
        $supplierId = (int) $lookupSupplier->fetchColumn();
        if ($supplierId <= 0) {
            $insertSupplier = $db->prepare('INSERT INTO suppliers (name, name_normalized) VALUES (:name, :name_normalized)');
            $insertSupplier->execute([
                ':name' => $supplierName,
                ':name_normalized' => $normalized,
            ]);
            $supplierId = (int) $db->lastInsertId();
        }
    }

    if ($amountPaid > $totalAmount) {
        $amountPaid = $totalAmount;
    }

    $paymentStatus = 'pending';
    if ($amountPaid >= $totalAmount && $totalAmount > 0) {
        $paymentStatus = 'paid';
    } elseif ($amountPaid > 0 && $amountPaid < $totalAmount) {
        $paymentStatus = 'partial';
    }

    $existingCashTransaction = api_purchases_find_cash_transaction($db, $purchaseId);
    $existingCashAccountId = (int) ($existingCashTransaction['account_id'] ?? 0);

    $cashAccountMap = [];
    if (($user['role'] ?? '') === 'admin') {
        $cashAccounts = $db->query('SELECT id, name FROM cash_accounts ORDER BY name ASC')->fetchAll();
    } else {
        $stmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE manager_id = :uid ORDER BY name ASC');
        $stmt->execute([':uid' => $user['id']]);
        $cashAccounts = $stmt->fetchAll();
    }
    foreach ($cashAccounts as $account) {
        $cashAccountMap[(int) $account['id']] = $account;
    }

    if ($amountPaid > 0 && $cashAccountId <= 0 && $existingCashAccountId > 0) {
        $cashAccountId = $existingCashAccountId;
    }
    if ($amountPaid > 0 && $cashAccountId <= 0) {
        api_error('يرجى اختيار الصندوق الذي تم السداد منه.', 422, [
            'cash_account_id' => ['يرجى اختيار الصندوق الذي تم السداد منه.'],
        ]);
    }
    if ($cashAccountId > 0 && !isset($cashAccountMap[$cashAccountId]) && $cashAccountId !== $existingCashAccountId) {
        api_error('الصندوق المحدد غير متاح لك.', 422, [
            'cash_account_id' => ['الصندوق المحدد غير متاح لك.'],
        ]);
    }

    $originalItems = [];
    foreach (($existingPurchase['items'] ?? []) as $item) {
        $originalItems[] = [
            'product_id' => (int) ($item['product_id'] ?? 0),
            'quantity' => (float) ($item['quantity'] ?? 0),
            'unit_cost' => (float) ($item['unit_cost'] ?? ($item['unit_price'] ?? 0)),
            'line_total' => (float) ($item['line_total'] ?? 0),
            'description' => $item['description'] ?? null,
        ];
    }

    $db->beginTransaction();

    try {
        if ($originalItems) {
            purchase_apply_inventory($db, $originalItems, -1);
        }

        $db->prepare('DELETE FROM purchase_items WHERE purchase_order_id = :id')->execute([
            ':id' => $purchaseId,
        ]);

        $insertItem = $db->prepare('
            INSERT INTO purchase_items (purchase_order_id, product_id, description, quantity, unit_cost, line_total)
            VALUES (:order_id, :product_id, :description, :quantity, :unit_cost, :line_total)
        ');
        foreach ($items as $item) {
            $insertItem->execute([
                ':order_id' => $purchaseId,
                ':product_id' => $item['product_id'],
                ':description' => $item['description'],
                ':quantity' => $item['quantity'],
                ':unit_cost' => $item['unit_cost'],
                ':line_total' => $item['line_total'],
            ]);
        }

        purchase_apply_inventory($db, $items, +1);

        $updateOrder = $db->prepare('
            UPDATE purchase_orders
            SET supplier_id = :supplier_id,
                warehouse_id = :warehouse_id,
                order_date = :order_date,
                due_date = :due_date,
                payment_status = :payment_status,
                amount_paid = :amount_paid,
                total_amount = :total_amount,
                notes = :notes
            WHERE id = :id
        ');
        $updateOrder->execute([
            ':supplier_id' => $supplierId,
            ':warehouse_id' => $warehouseId,
            ':order_date' => $orderDate,
            ':due_date' => $dueDate !== '' ? $dueDate : null,
            ':payment_status' => $paymentStatus,
            ':amount_paid' => $amountPaid,
            ':total_amount' => $totalAmount,
            ':notes' => $notes !== '' ? $notes : null,
            ':id' => $purchaseId,
        ]);

        $cashDescription = 'دفع لمورد - فاتورة شراء #' . $purchaseId;
        if ($amountPaid > 0) {
            if ($existingCashTransaction) {
                $updateCash = $db->prepare('
                    UPDATE cash_transactions
                    SET account_id = :account_id, user_id = :user_id, amount = :amount
                    WHERE id = :id
                ');
                $updateCash->execute([
                    ':account_id' => $cashAccountId,
                    ':user_id' => $user['id'],
                    ':amount' => -1 * $amountPaid,
                    ':id' => (int) $existingCashTransaction['id'],
                ]);
            } else {
                $insertCash = $db->prepare('
                    INSERT INTO cash_transactions (account_id, user_id, amount, description)
                    VALUES (:account_id, :user_id, :amount, :description)
                ');
                $insertCash->execute([
                    ':account_id' => $cashAccountId,
                    ':user_id' => $user['id'],
                    ':amount' => -1 * $amountPaid,
                    ':description' => $cashDescription,
                ]);
            }
        } elseif ($existingCashTransaction) {
            $db->prepare('DELETE FROM cash_transactions WHERE id = :id')->execute([
                ':id' => (int) $existingCashTransaction['id'],
            ]);
        }

        log_action((int) $user['id'], 'api_update', 'purchase_order', $purchaseId, [
            'supplier_id' => $supplierId,
            'warehouse_id' => $warehouseId,
            'total_amount' => $totalAmount,
            'amount_paid' => $amountPaid,
            'status' => $paymentStatus,
        ]);

        $db->commit();
        $purchase = api_purchase_fetch_one($db, $purchaseId);
        return api_purchase_payload($purchase, $purchase['items'] ?? []);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error('حدث خطأ أثناء تحديث فاتورة الشراء: ' . $e->getMessage(), 500);
    }
}
