<?php

function api_cash_sync_ensure_table(PDO $db): void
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

function api_cash_sync_find_existing(PDO $db, int $userId, string $entityType, string $operationKey): ?int
{
    api_cash_sync_ensure_table($db);

    $stmt = $db->prepare('
        SELECT entity_id
        FROM mobile_sync_operations
        WHERE user_id = :user_id AND operation_key = :operation_key AND entity_type = :entity_type
        LIMIT 1
    ');
    $stmt->execute([
        ':user_id' => $userId,
        ':operation_key' => $operationKey,
        ':entity_type' => $entityType,
    ]);
    $entityId = (int) $stmt->fetchColumn();

    return $entityId > 0 ? $entityId : null;
}

function api_cash_sync_store(PDO $db, int $userId, string $entityType, string $operationKey, int $entityId): void
{
    $stmt = $db->prepare('
        INSERT INTO mobile_sync_operations (user_id, operation_key, entity_type, entity_id)
        VALUES (:user_id, :operation_key, :entity_type, :entity_id)
        ON DUPLICATE KEY UPDATE entity_id = VALUES(entity_id)
    ');
    $stmt->execute([
        ':user_id' => $userId,
        ':operation_key' => $operationKey,
        ':entity_type' => $entityType,
        ':entity_id' => $entityId,
    ]);
}

function api_cash_accounts_rows(PDO $db, array $user): array
{
    if (($user['role'] ?? '') === 'admin') {
        $stmt = $db->query('
            SELECT ca.id, ca.name, ca.manager_id, ca.opening_balance, ca.created_at,
                   COALESCE(ca.updated_at, ca.created_at) AS updated_at,
                   u.full_name AS manager_name,
                   COALESCE(SUM(ct.amount), 0) AS transactions_total,
                   ca.opening_balance + COALESCE(SUM(ct.amount), 0) AS balance
            FROM cash_accounts ca
            LEFT JOIN users u ON u.id = ca.manager_id
            LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
            GROUP BY ca.id, ca.name, ca.manager_id, ca.opening_balance, ca.created_at, ca.updated_at, u.full_name
            ORDER BY ca.created_at DESC
        ');

        return $stmt->fetchAll();
    }

    $stmt = $db->prepare('
        SELECT ca.id, ca.name, ca.manager_id, ca.opening_balance, ca.created_at,
               COALESCE(ca.updated_at, ca.created_at) AS updated_at,
               u.full_name AS manager_name,
               COALESCE(SUM(ct.amount), 0) AS transactions_total,
               ca.opening_balance + COALESCE(SUM(ct.amount), 0) AS balance
        FROM cash_accounts ca
        LEFT JOIN users u ON u.id = ca.manager_id
        LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
        WHERE ca.manager_id = :user_id
        GROUP BY ca.id, ca.name, ca.manager_id, ca.opening_balance, ca.created_at, ca.updated_at, u.full_name
        ORDER BY ca.created_at DESC
    ');
    $stmt->execute([':user_id' => (int) ($user['id'] ?? 0)]);

    return $stmt->fetchAll();
}

function api_cash_account_row(PDO $db, array $user, int $accountId): ?array
{
    $params = [':id' => $accountId];
    $whereExtra = '';
    if (($user['role'] ?? '') !== 'admin') {
        $whereExtra = ' AND ca.manager_id = :user_id';
        $params[':user_id'] = (int) ($user['id'] ?? 0);
    }

    $stmt = $db->prepare("
        SELECT ca.id, ca.name, ca.manager_id, ca.opening_balance, ca.created_at,
               COALESCE(ca.updated_at, ca.created_at) AS updated_at,
               u.full_name AS manager_name,
               COALESCE(SUM(ct.amount), 0) AS transactions_total,
               ca.opening_balance + COALESCE(SUM(ct.amount), 0) AS balance
        FROM cash_accounts ca
        LEFT JOIN users u ON u.id = ca.manager_id
        LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
        WHERE ca.id = :id{$whereExtra}
        GROUP BY ca.id, ca.name, ca.manager_id, ca.opening_balance, ca.created_at, ca.updated_at, u.full_name
        LIMIT 1
    ");
    $stmt->execute($params);
    $row = $stmt->fetch();

    return $row ?: null;
}

function api_cash_category_condition(string $category): ?string
{
    return match ($category) {
        'sales' => "(ct.description LIKE 'تحصيل فاتورة بيع رقم #%' OR ct.description LIKE 'سداد عميل %')",
        'purchases' => "(ct.description LIKE 'دفع لمورد - فاتورة #%' OR ct.description LIKE 'دفع لمورد - فاتورة شراء #%')",
        'expenses' => "ct.description LIKE 'مصروف:%'",
        'transfer' => "(ct.description LIKE 'استلام من صندوق آخر%' OR ct.description LIKE 'نقل إلى صندوق آخر%')",
        'deposit' => "ct.amount > 0 AND (ct.description IS NULL OR (
            ct.description NOT LIKE 'تحصيل فاتورة بيع رقم #%'
            AND ct.description NOT LIKE 'سداد عميل %'
            AND ct.description NOT LIKE 'استلام من صندوق آخر%'
            AND ct.description NOT LIKE 'نقل إلى صندوق آخر%'
            AND ct.description NOT LIKE 'مصروف:%'
            AND ct.description NOT LIKE 'دفع لمورد - فاتورة #%'
            AND ct.description NOT LIKE 'دفع لمورد - فاتورة شراء #%'
        ))",
        'withdraw' => "ct.amount < 0 AND (ct.description IS NULL OR (
            ct.description NOT LIKE 'تحصيل فاتورة بيع رقم #%'
            AND ct.description NOT LIKE 'سداد عميل %'
            AND ct.description NOT LIKE 'استلام من صندوق آخر%'
            AND ct.description NOT LIKE 'نقل إلى صندوق آخر%'
            AND ct.description NOT LIKE 'مصروف:%'
            AND ct.description NOT LIKE 'دفع لمورد - فاتورة #%'
            AND ct.description NOT LIKE 'دفع لمورد - فاتورة شراء #%'
        ))",
        default => null,
    };
}

function api_cash_transaction_category(array $row): string
{
    $description = (string) ($row['description'] ?? '');
    $amount = (float) ($row['amount'] ?? 0);

    if (str_starts_with($description, 'تحصيل فاتورة بيع رقم #') || str_starts_with($description, 'سداد عميل ')) {
        return 'sales';
    }
    if (str_starts_with($description, 'دفع لمورد - فاتورة #') || str_starts_with($description, 'دفع لمورد - فاتورة شراء #')) {
        return 'purchases';
    }
    if (str_starts_with($description, 'مصروف:')) {
        return 'expenses';
    }
    if (str_starts_with($description, 'استلام من صندوق آخر') || str_starts_with($description, 'نقل إلى صندوق آخر')) {
        return 'transfer';
    }

    return $amount >= 0 ? 'deposit' : 'withdraw';
}

function api_cash_transaction_category_label(string $category): string
{
    return match ($category) {
        'sales' => 'مبيعات',
        'purchases' => 'مشتريات',
        'expenses' => 'مصروفات',
        'transfer' => 'تحويل',
        'withdraw' => 'سحب',
        default => 'إيداع',
    };
}

function api_cash_transaction_payload(array $row): array
{
    $category = api_cash_transaction_category($row);
    $amount = (float) ($row['amount'] ?? 0);

    return [
        'id' => (int) ($row['id'] ?? 0),
        'account_id' => (int) ($row['account_id'] ?? 0),
        'amount' => abs($amount),
        'signed_amount' => $amount,
        'direction' => $amount >= 0 ? 'in' : 'out',
        'category' => $category,
        'category_label' => api_cash_transaction_category_label($category),
        'description' => (string) ($row['description'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'user' => [
            'id' => (int) ($row['user_id'] ?? 0),
            'name' => (string) ($row['user_name'] ?? ''),
        ],
    ];
}

function api_cash_account_details(PDO $db, array $user, int $accountId, array $filters = []): array
{
    $account = api_cash_account_row($db, $user, $accountId);
    if (!$account) {
        api_error('الصندوق المحدد غير موجود.', 404);
    }

    $dateFrom = trim((string) ($filters['date_from'] ?? ''));
    $dateTo = trim((string) ($filters['date_to'] ?? ''));
    $search = trim((string) ($filters['search'] ?? ''));
    $category = trim((string) ($filters['category'] ?? ''));
    $limit = isset($filters['limit']) && is_numeric($filters['limit'])
        ? max(10, min(500, (int) $filters['limit']))
        : 60;

    $sql = '
        SELECT ct.*, u.full_name AS user_name
        FROM cash_transactions ct
        INNER JOIN users u ON u.id = ct.user_id
        WHERE ct.account_id = :account_id
    ';
    $params = [':account_id' => $accountId];

    if ($dateFrom !== '') {
        $sql .= ' AND DATE(ct.created_at) >= :date_from';
        $params[':date_from'] = $dateFrom;
    }
    if ($dateTo !== '') {
        $sql .= ' AND DATE(ct.created_at) <= :date_to';
        $params[':date_to'] = $dateTo;
    }
    if ($search !== '') {
        $sql .= ' AND ct.description LIKE :search';
        $params[':search'] = '%' . $search . '%';
    }
    $categorySql = api_cash_category_condition($category);
    if ($categorySql !== null) {
        $sql .= ' AND ' . $categorySql;
    }

    $sql .= ' ORDER BY ct.created_at DESC, ct.id DESC LIMIT :lim';
    $stmt = $db->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $transactions = $stmt->fetchAll();

    $totalIn = 0.0;
    $totalOut = 0.0;
    foreach ($transactions as $transaction) {
        $amount = (float) ($transaction['amount'] ?? 0);
        if ($amount >= 0) {
            $totalIn += $amount;
        } else {
            $totalOut += abs($amount);
        }
    }

    return [
        'account' => api_cash_account_payload($account),
        'summary' => [
            'transactions_count' => count($transactions),
            'total_in' => round($totalIn, 2),
            'total_out' => round($totalOut, 2),
            'net_transactions' => round($totalIn - $totalOut, 2),
        ],
        'filters' => [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'search' => $search,
            'category' => $category,
            'limit' => $limit,
        ],
        'transactions' => array_map('api_cash_transaction_payload', $transactions),
    ];
}

function api_cash_create_account(PDO $db, array $user, array $payload): array
{
    if (($user['role'] ?? '') !== 'admin') {
        api_error('صلاحياتك لا تسمح بإنشاء صناديق نقدية.', 403);
    }

    $name = trim((string) ($payload['account_name'] ?? $payload['name'] ?? ''));
    if ($name !== '') {
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        $name = trim($name);
    }
    $managerId = (int) ($payload['manager_id'] ?? 0);
    $openingBalance = normalize_numeric_input($payload['opening_balance'] ?? 0);

    $errors = [];
    if ($name === '') {
        $errors['account_name'][] = 'يرجى إدخال اسم الصندوق.';
    }
    if ($errors) {
        api_error('بيانات الصندوق غير صالحة.', 422, $errors);
    }

    $stmt = $db->prepare('
        INSERT INTO cash_accounts (name, manager_id, opening_balance)
        VALUES (:name, :manager_id, :opening_balance)
    ');
    $stmt->execute([
        ':name' => $name,
        ':manager_id' => $managerId > 0 ? $managerId : null,
        ':opening_balance' => $openingBalance,
    ]);

    $accountId = (int) $db->lastInsertId();
    log_action((int) ($user['id'] ?? 0), 'api_create', 'cash_account', $accountId, [
        'name' => $name,
        'opening_balance' => $openingBalance,
    ]);

    return api_cash_account_row($db, $user, $accountId) ?? [];
}

function api_cash_add_transaction(PDO $db, array $user, array $payload): array
{
    $accountId = (int) ($payload['account_id'] ?? 0);
    $type = trim((string) ($payload['type'] ?? 'deposit'));
    $amount = normalize_numeric_input($payload['amount'] ?? 0);
    $description = trim((string) ($payload['description'] ?? ''));
    $clientGeneratedId = trim((string) ($payload['client_generated_id'] ?? ''));

    if (!in_array($type, ['deposit', 'withdraw'], true)) {
        $type = 'deposit';
    }
    if ($accountId <= 0 || $amount <= 0) {
        api_error('بيانات الحركة النقدية غير صالحة.', 422, [
            'amount' => ['بيانات الحركة النقدية غير صالحة.'],
        ]);
    }

    $account = api_cash_account_row($db, $user, $accountId);
    if (!$account) {
        api_error('الصندوق المحدد غير موجود أو غير متاح لك.', 404);
    }

    if ($clientGeneratedId !== '') {
        $existingTransactionId = api_cash_sync_find_existing($db, (int) ($user['id'] ?? 0), 'cash_transaction', $clientGeneratedId);
        if ($existingTransactionId) {
            $fetchStmt = $db->prepare('
                SELECT ct.*, u.full_name AS user_name
                FROM cash_transactions ct
                INNER JOIN users u ON u.id = ct.user_id
                WHERE ct.id = :id
                LIMIT 1
            ');
            $fetchStmt->execute([':id' => $existingTransactionId]);
            $existingTransaction = $fetchStmt->fetch();
            if ($existingTransaction) {
                return api_cash_transaction_payload($existingTransaction);
            }
        }
    }

    $currentBalance = (float) ($account['balance'] ?? 0);
    if ($type === 'withdraw' && $currentBalance < $amount) {
        api_error('رصيد الصندوق غير كافٍ لإتمام السحب.', 422, [
            'amount' => ['رصيد الصندوق غير كافٍ لإتمام السحب.'],
        ]);
    }

    if ($type === 'withdraw') {
        $amount *= -1;
    }

    $stmt = $db->prepare('
        INSERT INTO cash_transactions (account_id, user_id, amount, description)
        VALUES (:account_id, :user_id, :amount, :description)
    ');
    $stmt->execute([
        ':account_id' => $accountId,
        ':user_id' => (int) ($user['id'] ?? 0),
        ':amount' => $amount,
        ':description' => $description !== '' ? $description : null,
    ]);

    $transactionId = (int) $db->lastInsertId();
    if ($clientGeneratedId !== '') {
        api_cash_sync_store($db, (int) ($user['id'] ?? 0), 'cash_transaction', $clientGeneratedId, $transactionId);
    }
    log_action((int) ($user['id'] ?? 0), 'api_create', 'cash_transaction', $transactionId, [
        'account_id' => $accountId,
        'amount' => $amount,
    ]);

    $fetchStmt = $db->prepare('
        SELECT ct.*, u.full_name AS user_name
        FROM cash_transactions ct
        INNER JOIN users u ON u.id = ct.user_id
        WHERE ct.id = :id
        LIMIT 1
    ');
    $fetchStmt->execute([':id' => $transactionId]);

    return api_cash_transaction_payload($fetchStmt->fetch() ?: []);
}

function api_cash_transfer_funds(PDO $db, array $user, array $payload): array
{
    if (!api_user_can($user, 'cash.transfer')) {
        api_error('ليست لديك صلاحية نقل الأموال بين الصناديق.', 403);
    }

    $fromAccountId = (int) ($payload['from_account_id'] ?? 0);
    $toAccountId = (int) ($payload['to_account_id'] ?? 0);
    $amount = normalize_numeric_input($payload['amount'] ?? $payload['transfer_amount'] ?? 0);
    $description = trim((string) ($payload['description'] ?? $payload['transfer_description'] ?? ''));
    $clientGeneratedId = trim((string) ($payload['client_generated_id'] ?? ''));

    $errors = [];
    if ($fromAccountId <= 0 || $toAccountId <= 0 || $amount <= 0) {
        $errors['amount'][] = 'يرجى تعبئة جميع حقول نموذج النقل بشكل صحيح.';
    }
    if ($fromAccountId === $toAccountId && $fromAccountId > 0) {
        $errors['to_account_id'][] = 'لا يمكن نقل الأموال إلى نفس الصندوق.';
    }
    if ($errors) {
        api_error('بيانات التحويل غير صالحة.', 422, $errors);
    }

    $fromAccount = api_cash_account_row($db, $user, $fromAccountId);
    $toAccount = api_cash_account_row($db, $user, $toAccountId);
    if (!$fromAccount || !$toAccount) {
        api_error('أحد الصندوقين غير موجود أو غير متاح لك.', 404);
    }
    if ((float) ($fromAccount['balance'] ?? 0) < $amount) {
        api_error('رصيد الصندوق المصدر غير كافٍ لتغطية المبلغ.', 422, [
            'amount' => ['رصيد الصندوق المصدر غير كافٍ لتغطية المبلغ.'],
        ]);
    }

    if ($clientGeneratedId !== '') {
        $existingWithdrawId = api_cash_sync_find_existing($db, (int) ($user['id'] ?? 0), 'cash_transfer', $clientGeneratedId);
        if ($existingWithdrawId) {
            return [
                'from_account' => api_cash_account_payload(api_cash_account_row($db, $user, $fromAccountId) ?? []),
                'to_account' => api_cash_account_payload(api_cash_account_row($db, $user, $toAccountId) ?? []),
                'amount' => $amount,
                'withdraw_transaction_id' => $existingWithdrawId,
                'deposit_transaction_id' => null,
            ];
        }
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare('
            INSERT INTO cash_transactions (account_id, user_id, amount, description)
            VALUES (:account_id, :user_id, :amount, :description)
        ');
        $withdrawDescription = 'نقل إلى صندوق آخر' . ($description !== '' ? ' - ' . $description : '');
        $stmt->execute([
            ':account_id' => $fromAccountId,
            ':user_id' => (int) ($user['id'] ?? 0),
            ':amount' => -1 * $amount,
            ':description' => $withdrawDescription,
        ]);
        $withdrawId = (int) $db->lastInsertId();

        $depositDescription = 'استلام من صندوق آخر' . ($description !== '' ? ' - ' . $description : '');
        $stmt->execute([
            ':account_id' => $toAccountId,
            ':user_id' => (int) ($user['id'] ?? 0),
            ':amount' => $amount,
            ':description' => $depositDescription,
        ]);
        $depositId = (int) $db->lastInsertId();

        if ($clientGeneratedId !== '') {
            api_cash_sync_store($db, (int) ($user['id'] ?? 0), 'cash_transfer', $clientGeneratedId, $withdrawId);
        }

        $db->commit();

        log_action((int) ($user['id'] ?? 0), 'api_transfer', 'cash', null, [
            'from' => $fromAccountId,
            'to' => $toAccountId,
            'amount' => $amount,
            'withdraw_tx' => $withdrawId,
            'deposit_tx' => $depositId,
        ]);

        return [
            'from_account' => api_cash_account_payload(api_cash_account_row($db, $user, $fromAccountId) ?? []),
            'to_account' => api_cash_account_payload(api_cash_account_row($db, $user, $toAccountId) ?? []),
            'amount' => $amount,
            'withdraw_transaction_id' => $withdrawId,
            'deposit_transaction_id' => $depositId,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error('تعذر تنفيذ التحويل: ' . $e->getMessage(), 500);
    }
}

function api_cash_delete_account(PDO $db, array $user, int $accountId): void
{
    if (($user['role'] ?? '') !== 'admin') {
        api_error('صلاحياتك لا تسمح بحذف الصندوق.', 403);
    }

    $stmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $accountId]);
    $account = $stmt->fetch();
    if (!$account) {
        api_error('الصندوق المحدد غير موجود.', 404);
    }

    $db->prepare('DELETE FROM cash_accounts WHERE id = :id')->execute([':id' => $accountId]);
    log_action((int) ($user['id'] ?? 0), 'api_delete', 'cash_account', $accountId, [
        'name' => (string) ($account['name'] ?? ''),
    ]);
}
