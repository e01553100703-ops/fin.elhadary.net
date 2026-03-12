<?php

function api_sales_sync_ensure_table(PDO $db): void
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

function api_sales_sync_find_existing(PDO $db, int $userId, string $operationKey): ?int
{
    api_sales_sync_ensure_table($db);

    $stmt = $db->prepare('
        SELECT entity_id
        FROM mobile_sync_operations
        WHERE user_id = :user_id AND operation_key = :operation_key AND entity_type = "sale"
        LIMIT 1
    ');
    $stmt->execute([
        ':user_id' => $userId,
        ':operation_key' => $operationKey,
    ]);
    $saleId = (int) $stmt->fetchColumn();

    return $saleId > 0 ? $saleId : null;
}

function api_sales_sync_store(PDO $db, int $userId, string $operationKey, int $saleId): void
{
    $stmt = $db->prepare('
        INSERT INTO mobile_sync_operations (user_id, operation_key, entity_type, entity_id)
        VALUES (:user_id, :operation_key, "sale", :entity_id)
        ON DUPLICATE KEY UPDATE entity_id = VALUES(entity_id)
    ');
    $stmt->execute([
        ':user_id' => $userId,
        ':operation_key' => $operationKey,
        ':entity_id' => $saleId,
    ]);
}

function api_sales_normalize_items(array $items): array
{
    $productIds = [];
    $quantities = [];
    $unitPrices = [];
    $descriptions = [];
    $lineTotals = [];

    foreach ($items as $item) {
        $productIds[] = $item['product_id'] ?? 0;
        $quantities[] = $item['quantity'] ?? 0;
        $unitPrices[] = $item['unit_price'] ?? 0;
        $descriptions[] = $item['description'] ?? '';
        $lineTotals[] = $item['line_total'] ?? null;
    }

    return purchase_normalize_items($productIds, $quantities, $unitPrices, $descriptions, $lineTotals);
}

function api_sales_fetch_one(PDO $db, int $saleId): ?array
{
    $stmt = $db->prepare('
        SELECT s.*, c.name AS client_name, c.phone AS client_phone, c.address AS client_address, u.full_name AS user_name
        FROM sales s
        INNER JOIN clients c ON c.id = s.client_id
        INNER JOIN users u ON u.id = s.user_id
        WHERE s.id = :id
        LIMIT 1
    ');
    $stmt->execute([':id' => $saleId]);
    $sale = $stmt->fetch();
    if (!$sale) {
        return null;
    }

    $itemsStmt = $db->prepare('
        SELECT si.*, p.name AS product_name, p.sku
        FROM sale_items si
        INNER JOIN products p ON p.id = si.product_id
        WHERE si.sale_id = :id
        ORDER BY si.id ASC
    ');
    $itemsStmt->execute([':id' => $saleId]);
    $sale['items'] = array_map('api_sale_item_payload', $itemsStmt->fetchAll());

    return $sale;
}

function api_sales_inventory_payload_from_rows(array $rows): array
{
    $payload = [];

    foreach ($rows as $row) {
        $quantity = (float) ($row['quantity'] ?? 0);
        if ($quantity <= 0) {
            continue;
        }

        $unitPrice = (float) ($row['unit_price'] ?? ($row['unit_cost'] ?? 0));
        $payload[] = [
            'product_id' => (int) ($row['product_id'] ?? 0),
            'quantity' => $quantity,
            'unit_cost' => $unitPrice,
            'line_total' => (float) ($row['line_total'] ?? ($quantity * $unitPrice)),
            'description' => $row['description'] ?? null,
        ];
    }

    return $payload;
}

function api_sales_create(PDO $db, array $user, array $payload): array
{
    $clientId = (int) ($payload['client_id'] ?? 0);
    $clientName = trim((string) ($payload['client_name'] ?? ''));
    $amountPaid = max(0, (float) ($payload['amount_paid'] ?? 0));
    $saleDate = (string) ($payload['sale_date'] ?? date('Y-m-d'));
    $notes = trim((string) ($payload['notes'] ?? ''));
    $cashAccountId = (int) ($payload['cash_account_id'] ?? 0);
    $clientGeneratedId = trim((string) ($payload['client_generated_id'] ?? ''));
    $items = api_sales_normalize_items(is_array($payload['items'] ?? null) ? $payload['items'] : []);

    if (!api_is_valid_date($saleDate)) {
        api_error('تاريخ البيع غير صالح.', 422, ['sale_date' => ['تاريخ البيع يجب أن يكون بصيغة YYYY-MM-DD.']]);
    }

    if (!$items) {
        api_error('أضف بندًا واحدًا على الأقل.', 422, ['items' => ['أضف بندًا واحدًا على الأقل.']]);
    }

    $totalAmount = round((float) array_sum(array_column($items, 'line_total')), 2);
    if ($totalAmount <= 0) {
        api_error('إجمالي الفاتورة يجب أن يكون أكبر من صفر.', 422, ['items' => ['إجمالي الفاتورة يجب أن يكون أكبر من صفر.']]);
    }

    if ($clientId <= 0) {
        if ($clientName === '') {
            $clientName = 'عميل بدون اسم';
        }

        $findClient = $db->prepare('SELECT id FROM clients WHERE name = :name LIMIT 1');
        $findClient->execute([':name' => $clientName]);
        $clientId = (int) $findClient->fetchColumn();
        if ($clientId <= 0) {
            $insertClient = $db->prepare('INSERT INTO clients (name) VALUES (:name)');
            $insertClient->execute([':name' => $clientName]);
            $clientId = (int) $db->lastInsertId();
        }
    }

    $status = 'pending';
    if ($amountPaid >= $totalAmount) {
        $status = 'paid';
        $amountPaid = $totalAmount;
    } elseif ($amountPaid > 0) {
        $status = 'partial';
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
    } else {
        $cashAccountId = 0;
    }

    if ($clientGeneratedId !== '') {
        $existingSaleId = api_sales_sync_find_existing($db, (int) ($user['id'] ?? 0), $clientGeneratedId);
        if ($existingSaleId) {
            $existingSale = api_sales_fetch_one($db, $existingSaleId);
            if ($existingSale) {
                return api_sale_payload($existingSale, $existingSale['items'] ?? []);
            }
        }
    }

    $db->beginTransaction();

    try {
        $insertSale = $db->prepare('
            INSERT INTO sales (client_id, user_id, cash_account_id, amount, amount_paid, sale_date, status, notes, inventory_applied)
            VALUES (:client_id, :user_id, :cash_account_id, :amount, :amount_paid, :sale_date, :status, :notes, 0)
        ');
        $insertSale->execute([
            ':client_id' => $clientId,
            ':user_id' => $user['id'],
            ':cash_account_id' => $cashAccountId > 0 ? $cashAccountId : null,
            ':amount' => $totalAmount,
            ':amount_paid' => $amountPaid,
            ':sale_date' => $saleDate,
            ':status' => $status,
            ':notes' => $notes !== '' ? $notes : null,
        ]);
        $saleId = (int) $db->lastInsertId();

        $insertItem = $db->prepare('
            INSERT INTO sale_items (sale_id, product_id, description, quantity, unit_price, line_total)
            VALUES (:sale_id, :product_id, :description, :quantity, :unit_price, :line_total)
        ');
        foreach ($items as $item) {
            $insertItem->execute([
                ':sale_id' => $saleId,
                ':product_id' => $item['product_id'],
                ':description' => $item['description'],
                ':quantity' => $item['quantity'],
                ':unit_price' => $item['unit_cost'],
                ':line_total' => $item['line_total'],
            ]);
        }

        purchase_apply_inventory($db, $items, -1, [
            'allow_negative' => false,
            'update_price_on_add' => false,
        ]);

        $cashTransactionId = null;
        if ($amountPaid > 0) {
            $cashDescription = 'تحصيل فاتورة بيع رقم #' . $saleId;
            $insertCash = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
            $insertCash->execute([
                ':account_id' => $cashAccountId,
                ':user_id' => $user['id'],
                ':amount' => $amountPaid,
                ':description' => $cashDescription,
            ]);
            $cashTransactionId = (int) $db->lastInsertId();
        }

        $db->prepare('
            UPDATE sales
            SET cash_transaction_id = :cash_transaction_id, inventory_applied = 1
            WHERE id = :id
        ')->execute([
            ':cash_transaction_id' => $cashTransactionId,
            ':id' => $saleId,
        ]);

        if ($clientGeneratedId !== '') {
            api_sales_sync_store($db, (int) ($user['id'] ?? 0), $clientGeneratedId, $saleId);
        }

        log_action((int) $user['id'], 'api_create', 'sale', $saleId, [
            'amount' => $totalAmount,
            'amount_paid' => $amountPaid,
            'cash_account_id' => $cashAccountId > 0 ? $cashAccountId : null,
        ]);

        $db->commit();
        $sale = api_sales_fetch_one($db, $saleId);
        return api_sale_payload($sale, $sale['items'] ?? []);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $message = trim($e->getMessage());
        if (str_contains($message, 'الكمية غير كافية للمنتج')) {
            api_error($message, 409);
        }
        api_error('حدث خطأ أثناء حفظ فاتورة البيع: ' . $message, 500);
    }
}

function api_sales_update(PDO $db, array $user, int $saleId, array $payload): array
{
    $existingSale = api_sales_fetch_one($db, $saleId);
    if (!$existingSale) {
        api_error('فاتورة البيع غير موجودة.', 404);
    }

    $clientId = (int) ($payload['client_id'] ?? 0);
    $clientName = trim((string) ($payload['client_name'] ?? ''));
    $amountPaid = max(0, (float) ($payload['amount_paid'] ?? 0));
    $saleDate = (string) ($payload['sale_date'] ?? date('Y-m-d'));
    $notes = trim((string) ($payload['notes'] ?? ''));
    $cashAccountId = (int) ($payload['cash_account_id'] ?? 0);
    $items = api_sales_normalize_items(is_array($payload['items'] ?? null) ? $payload['items'] : []);

    if (!api_is_valid_date($saleDate)) {
        api_error('تاريخ البيع غير صالح.', 422, ['sale_date' => ['تاريخ البيع يجب أن يكون بصيغة YYYY-MM-DD.']]);
    }

    if (!$items) {
        api_error('أضف بندًا واحدًا على الأقل.', 422, ['items' => ['أضف بندًا واحدًا على الأقل.']]);
    }

    $totalAmount = round((float) array_sum(array_column($items, 'line_total')), 2);
    if ($totalAmount <= 0) {
        api_error('إجمالي الفاتورة يجب أن يكون أكبر من صفر.', 422, ['items' => ['إجمالي الفاتورة يجب أن يكون أكبر من صفر.']]);
    }

    if ($clientId <= 0) {
        if ($clientName === '') {
            $clientName = 'عميل بدون اسم';
        }

        $findClient = $db->prepare('SELECT id FROM clients WHERE name = :name LIMIT 1');
        $findClient->execute([':name' => $clientName]);
        $clientId = (int) $findClient->fetchColumn();
        if ($clientId <= 0) {
            $insertClient = $db->prepare('INSERT INTO clients (name) VALUES (:name)');
            $insertClient->execute([':name' => $clientName]);
            $clientId = (int) $db->lastInsertId();
        }
    }

    $status = 'pending';
    if ($amountPaid >= $totalAmount) {
        $status = 'paid';
        $amountPaid = $totalAmount;
    } elseif ($amountPaid > 0) {
        $status = 'partial';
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
    } else {
        $cashAccountId = 0;
    }

    $existingCashTransactionId = (int) ($existingSale['cash_transaction_id'] ?? 0);
    $existingInventoryApplied = (int) ($existingSale['inventory_applied'] ?? 0);
    $existingItemsPayload = api_sales_inventory_payload_from_rows($existingSale['items'] ?? []);

    $db->beginTransaction();

    try {
        if ($existingItemsPayload && $existingInventoryApplied === 1) {
            purchase_apply_inventory($db, $existingItemsPayload, +1, [
                'update_price_on_add' => false,
            ]);
        }

        $db->prepare('DELETE FROM sale_items WHERE sale_id = :sale_id')->execute([
            ':sale_id' => $saleId,
        ]);

        $insertItem = $db->prepare('
            INSERT INTO sale_items (sale_id, product_id, description, quantity, unit_price, line_total)
            VALUES (:sale_id, :product_id, :description, :quantity, :unit_price, :line_total)
        ');
        foreach ($items as $item) {
            $insertItem->execute([
                ':sale_id' => $saleId,
                ':product_id' => $item['product_id'],
                ':description' => $item['description'],
                ':quantity' => $item['quantity'],
                ':unit_price' => $item['unit_cost'],
                ':line_total' => $item['line_total'],
            ]);
        }

        purchase_apply_inventory($db, $items, -1, [
            'allow_negative' => false,
            'update_price_on_add' => false,
        ]);

        $cashTransactionId = $existingCashTransactionId > 0 ? $existingCashTransactionId : null;
        if ($amountPaid > 0) {
            $cashDescription = 'تحصيل فاتورة بيع رقم #' . $saleId;
            if ($existingCashTransactionId > 0) {
                $updateCash = $db->prepare('
                    UPDATE cash_transactions
                    SET account_id = :account_id, user_id = :user_id, amount = :amount, description = :description
                    WHERE id = :id
                ');
                $updateCash->execute([
                    ':account_id' => $cashAccountId,
                    ':user_id' => $user['id'],
                    ':amount' => $amountPaid,
                    ':description' => $cashDescription,
                    ':id' => $existingCashTransactionId,
                ]);
            } else {
                $insertCash = $db->prepare('
                    INSERT INTO cash_transactions (account_id, user_id, amount, description)
                    VALUES (:account_id, :user_id, :amount, :description)
                ');
                $insertCash->execute([
                    ':account_id' => $cashAccountId,
                    ':user_id' => $user['id'],
                    ':amount' => $amountPaid,
                    ':description' => $cashDescription,
                ]);
                $cashTransactionId = (int) $db->lastInsertId();
            }
        } elseif ($existingCashTransactionId > 0) {
            $db->prepare('DELETE FROM cash_transactions WHERE id = :id')->execute([
                ':id' => $existingCashTransactionId,
            ]);
            $cashTransactionId = null;
        }

        $updateSale = $db->prepare('
            UPDATE sales
            SET client_id = :client_id,
                amount = :amount,
                amount_paid = :amount_paid,
                sale_date = :sale_date,
                status = :status,
                notes = :notes,
                cash_account_id = :cash_account_id,
                cash_transaction_id = :cash_transaction_id,
                inventory_applied = :inventory_applied
            WHERE id = :id
        ');
        $updateSale->execute([
            ':client_id' => $clientId,
            ':amount' => $totalAmount,
            ':amount_paid' => $amountPaid,
            ':sale_date' => $saleDate,
            ':status' => $status,
            ':notes' => $notes !== '' ? $notes : null,
            ':cash_account_id' => $cashAccountId > 0 ? $cashAccountId : null,
            ':cash_transaction_id' => $cashTransactionId,
            ':inventory_applied' => 1,
            ':id' => $saleId,
        ]);

        log_action((int) $user['id'], 'api_update', 'sale', $saleId, [
            'amount' => $totalAmount,
            'amount_paid' => $amountPaid,
            'cash_account_id' => $cashAccountId > 0 ? $cashAccountId : null,
        ]);

        $db->commit();
        $sale = api_sales_fetch_one($db, $saleId);
        return api_sale_payload($sale, $sale['items'] ?? []);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $message = trim($e->getMessage());
        if (str_contains($message, 'الكمية غير كافية للمنتج')) {
            api_error($message, 409);
        }
        api_error('حدث خطأ أثناء تحديث فاتورة البيع: ' . $message, 500);
    }
}
