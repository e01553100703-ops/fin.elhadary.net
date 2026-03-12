<?php

function api_expenses_sync_ensure_table(PDO $db): void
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

function api_expenses_sync_find_existing(PDO $db, int $userId, string $operationKey): ?int
{
    api_expenses_sync_ensure_table($db);

    $stmt = $db->prepare('
        SELECT entity_id
        FROM mobile_sync_operations
        WHERE user_id = :user_id AND operation_key = :operation_key AND entity_type = "expense"
        LIMIT 1
    ');
    $stmt->execute([
        ':user_id' => $userId,
        ':operation_key' => $operationKey,
    ]);
    $expenseId = (int) $stmt->fetchColumn();

    return $expenseId > 0 ? $expenseId : null;
}

function api_expenses_sync_store(PDO $db, int $userId, string $operationKey, int $expenseId): void
{
    $stmt = $db->prepare('
        INSERT INTO mobile_sync_operations (user_id, operation_key, entity_type, entity_id)
        VALUES (:user_id, :operation_key, "expense", :entity_id)
        ON DUPLICATE KEY UPDATE entity_id = VALUES(entity_id)
    ');
    $stmt->execute([
        ':user_id' => $userId,
        ':operation_key' => $operationKey,
        ':entity_id' => $expenseId,
    ]);
}

function api_expenses_cash_accounts_for_user(PDO $db, array $user): array
{
    if (($user['role'] ?? '') === 'admin') {
        $stmt = $db->query('SELECT id, name FROM cash_accounts ORDER BY name ASC');
    } else {
        $stmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE manager_id = :uid ORDER BY name ASC');
        $stmt->execute([':uid' => $user['id']]);
    }

    return $stmt->fetchAll();
}

function api_expense_cash_balance(PDO $db, int $accountId): float
{
    $stmt = $db->prepare('
        SELECT COALESCE(ca.opening_balance, 0) + COALESCE(SUM(ct.amount), 0) AS balance
        FROM cash_accounts ca
        LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
        WHERE ca.id = :id
        GROUP BY ca.id
    ');
    $stmt->execute([':id' => $accountId]);
    return (float) ($stmt->fetchColumn() ?: 0.0);
}

function api_expenses_fetch_one(PDO $db, int $expenseId): ?array
{
    $stmt = $db->prepare('
        SELECT e.*, u.full_name AS user_name, ct.account_id AS cash_account_id, ca.name AS cash_account_name
        FROM expenses e
        INNER JOIN users u ON u.id = e.user_id
        LEFT JOIN cash_transactions ct ON ct.id = e.cash_transaction_id
        LEFT JOIN cash_accounts ca ON ca.id = ct.account_id
        WHERE e.id = :id
        LIMIT 1
    ');
    $stmt->execute([':id' => $expenseId]);
    $expense = $stmt->fetch();

    return $expense ?: null;
}

function api_expenses_ensure_access(array $user, array $expense, bool $forWrite = false): void
{
    if (($user['role'] ?? '') === 'admin') {
        return;
    }

    if (!$forWrite && api_user_can($user, 'expenses.manage')) {
        return;
    }

    if ($forWrite && api_user_can($user, 'expenses.manage')) {
        return;
    }

    if ((int) ($expense['user_id'] ?? 0) !== (int) ($user['id'] ?? 0)) {
        api_error('ليست لديك الصلاحية للوصول إلى هذا المصروف.', 403);
    }
}

function api_expenses_validate_payload(PDO $db, array $user, array $payload): array
{
    $title = trim((string) ($payload['title'] ?? ''));
    $description = trim((string) ($payload['description'] ?? ''));
    $amount = (float) ($payload['amount'] ?? 0);
    $expenseDate = trim((string) ($payload['expense_date'] ?? ''));
    $priority = trim((string) ($payload['priority'] ?? 'important'));
    $cashAccountId = (int) ($payload['cash_account_id'] ?? 0);

    $errors = [];
    if ($title === '') {
        $errors['title'][] = 'عنوان المصروف مطلوب.';
    }
    if ($amount <= 0) {
        $errors['amount'][] = 'قيمة المصروف يجب أن تكون أكبر من صفر.';
    }
    if (!api_is_valid_date($expenseDate)) {
        $errors['expense_date'][] = 'تاريخ الصرف غير صالح.';
    }
    if (!in_array($priority, ['critical', 'important', 'optional'], true)) {
        $errors['priority'][] = 'درجة الأهمية غير صالحة.';
    }

    $cashAccounts = api_expenses_cash_accounts_for_user($db, $user);
    $allowedAccounts = [];
    foreach ($cashAccounts as $account) {
        $allowedAccounts[(int) $account['id']] = $account;
    }
    if ($cashAccountId <= 0) {
        $errors['cash_account_id'][] = 'يرجى اختيار الصندوق.';
    } elseif (!isset($allowedAccounts[$cashAccountId])) {
        $errors['cash_account_id'][] = 'الصندوق المحدد غير متاح لهذا المستخدم.';
    }

    if ($errors) {
        api_error('البيانات المدخلة غير صالحة.', 422, $errors);
    }

    return [
        'title' => $title,
        'description' => $description,
        'amount' => $amount,
        'expense_date' => $expenseDate,
        'priority' => $priority,
        'cash_account_id' => $cashAccountId,
    ];
}

function api_expenses_store(PDO $db, array $user, array $payload): array
{
    $clientGeneratedId = trim((string) ($payload['client_generated_id'] ?? ''));
    $data = api_expenses_validate_payload($db, $user, $payload);
    $availableBalance = api_expense_cash_balance($db, $data['cash_account_id']);
    if ($availableBalance < $data['amount']) {
        api_error('رصيد الصندوق المختار لا يكفي لتغطية قيمة المصروف.', 422, [
            'cash_account_id' => ['رصيد الصندوق المختار لا يكفي لتغطية قيمة المصروف.'],
        ]);
    }

    if ($clientGeneratedId !== '') {
        $existingExpenseId = api_expenses_sync_find_existing($db, (int) ($user['id'] ?? 0), $clientGeneratedId);
        if ($existingExpenseId) {
            $existingExpense = api_expenses_fetch_one($db, $existingExpenseId);
            if ($existingExpense) {
                return $existingExpense;
            }
        }
    }

    try {
        $db->beginTransaction();

        $stmt = $db->prepare('
            INSERT INTO expenses (title, description, amount, expense_date, priority, user_id)
            VALUES (:title, :description, :amount, :expense_date, :priority, :user_id)
        ');
        $stmt->execute([
            ':title' => $data['title'],
            ':description' => $data['description'] !== '' ? $data['description'] : null,
            ':amount' => $data['amount'],
            ':expense_date' => $data['expense_date'],
            ':priority' => $data['priority'],
            ':user_id' => $user['id'],
        ]);

        $expenseId = (int) $db->lastInsertId();
        $cashDescription = 'مصروف: ' . $data['title'];
        $insertCash = $db->prepare('
            INSERT INTO cash_transactions (account_id, user_id, amount, description)
            VALUES (:account_id, :user_id, :amount, :description)
        ');
        $insertCash->execute([
            ':account_id' => $data['cash_account_id'],
            ':user_id' => $user['id'],
            ':amount' => -1 * $data['amount'],
            ':description' => $cashDescription,
        ]);

        $cashTxId = (int) $db->lastInsertId();
        $db->prepare('UPDATE expenses SET cash_transaction_id = :tx_id WHERE id = :id')->execute([
            ':tx_id' => $cashTxId,
            ':id' => $expenseId,
        ]);

        if ($clientGeneratedId !== '') {
            api_expenses_sync_store($db, (int) ($user['id'] ?? 0), $clientGeneratedId, $expenseId);
        }

        $db->commit();

        log_action((int) $user['id'], 'api_create', 'expense', $expenseId, [
            'title' => $data['title'],
            'amount' => $data['amount'],
            'cash_account_id' => $data['cash_account_id'],
        ]);

        return api_expenses_fetch_one($db, $expenseId) ?? [];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function api_expenses_update(PDO $db, array $user, int $expenseId, array $payload): array
{
    $expense = api_expenses_fetch_one($db, $expenseId);
    if (!$expense) {
        api_error('المصروف غير موجود.', 404);
    }
    api_expenses_ensure_access($user, $expense, true);

    $data = api_expenses_validate_payload($db, $user, $payload);
    $balance = api_expense_cash_balance($db, $data['cash_account_id']);
    $availableBalance = $balance;
    if ((int) ($expense['cash_account_id'] ?? 0) === $data['cash_account_id']) {
        $availableBalance += (float) ($expense['amount'] ?? 0);
    }
    if ($availableBalance < $data['amount']) {
        api_error('رصيد الصندوق المختار لا يكفي لتغطية قيمة المصروف.', 422, [
            'cash_account_id' => ['رصيد الصندوق المختار لا يكفي لتغطية قيمة المصروف.'],
        ]);
    }

    try {
        $db->beginTransaction();

        $stmt = $db->prepare('
            UPDATE expenses
            SET title = :title,
                description = :description,
                amount = :amount,
                expense_date = :expense_date,
                priority = :priority
            WHERE id = :id
        ');
        $stmt->execute([
            ':id' => $expenseId,
            ':title' => $data['title'],
            ':description' => $data['description'] !== '' ? $data['description'] : null,
            ':amount' => $data['amount'],
            ':expense_date' => $data['expense_date'],
            ':priority' => $data['priority'],
        ]);

        $cashDescription = 'مصروف: ' . $data['title'];
        $existingTxId = (int) ($expense['cash_transaction_id'] ?? 0);
        if ($existingTxId > 0) {
            $updateCash = $db->prepare('
                UPDATE cash_transactions
                SET account_id = :account_id,
                    amount = :amount,
                    description = :description
                WHERE id = :id
            ');
            $updateCash->execute([
                ':account_id' => $data['cash_account_id'],
                ':amount' => -1 * $data['amount'],
                ':description' => $cashDescription,
                ':id' => $existingTxId,
            ]);
        } else {
            $insertCash = $db->prepare('
                INSERT INTO cash_transactions (account_id, user_id, amount, description)
                VALUES (:account_id, :user_id, :amount, :description)
            ');
            $insertCash->execute([
                ':account_id' => $data['cash_account_id'],
                ':user_id' => $user['id'],
                ':amount' => -1 * $data['amount'],
                ':description' => $cashDescription,
            ]);
            $cashTxId = (int) $db->lastInsertId();
            $db->prepare('UPDATE expenses SET cash_transaction_id = :tx_id WHERE id = :id')->execute([
                ':tx_id' => $cashTxId,
                ':id' => $expenseId,
            ]);
        }

        $db->commit();

        log_action((int) $user['id'], 'api_update', 'expense', $expenseId, [
            'title' => $data['title'],
            'amount' => $data['amount'],
            'cash_account_id' => $data['cash_account_id'],
        ]);

        return api_expenses_fetch_one($db, $expenseId) ?? [];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function api_expenses_delete(PDO $db, array $user, int $expenseId): void
{
    $expense = api_expenses_fetch_one($db, $expenseId);
    if (!$expense) {
        api_error('المصروف غير موجود.', 404);
    }

    $canDelete = ($user['role'] ?? '') === 'admin'
        || api_user_can($user, 'expenses.manage')
        || ((int) ($expense['user_id'] ?? 0) === (int) $user['id'] && api_user_can($user, 'expenses.create'));
    if (!$canDelete) {
        api_error('ليست لديك صلاحية حذف هذا المصروف.', 403);
    }

    try {
        $db->beginTransaction();
        $db->prepare('DELETE FROM expenses WHERE id = :id')->execute([':id' => $expenseId]);
        if (!empty($expense['cash_transaction_id'])) {
            $db->prepare('DELETE FROM cash_transactions WHERE id = :id')->execute([
                ':id' => (int) $expense['cash_transaction_id'],
            ]);
        }
        $db->commit();

        log_action((int) $user['id'], 'api_delete', 'expense', $expenseId);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
