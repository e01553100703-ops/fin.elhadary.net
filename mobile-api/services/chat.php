<?php

function api_chat_ensure_table(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS chat_messages (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        message TEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_chat_created (created_at),
        INDEX idx_chat_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
}

function api_chat_message_payload(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'message' => (string) ($row['message'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'user' => [
            'id' => (int) ($row['user_id'] ?? 0),
            'name' => (string) ($row['user_name'] ?? $row['full_name'] ?? ''),
            'username' => (string) ($row['username'] ?? ''),
            'role' => (string) ($row['role'] ?? ''),
        ],
    ];
}

function api_chat_overview(PDO $db, array $currentUser, array $filters = []): array
{
    api_chat_ensure_table($db);

    $limit = isset($filters['limit']) && is_numeric($filters['limit'])
        ? max(10, min(100, (int) $filters['limit']))
        : 60;
    $afterId = isset($filters['after_id']) && is_numeric($filters['after_id'])
        ? max(0, (int) $filters['after_id'])
        : 0;

    $where = '';
    $params = [];
    if ($afterId > 0) {
        $where = 'WHERE cm.id > :after_id';
        $params[':after_id'] = $afterId;
    }

    $stmt = $db->prepare("
        SELECT cm.*, u.full_name AS user_name, u.username, u.role
        FROM chat_messages cm
        INNER JOIN users u ON u.id = cm.user_id
        {$where}
        ORDER BY cm.id DESC
        LIMIT :limit
    ");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, PDO::PARAM_INT);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $items = array_reverse(array_map('api_chat_message_payload', $stmt->fetchAll()));
    $summaryRow = $db->query('SELECT COUNT(*) AS total_messages, MAX(created_at) AS last_message_at FROM chat_messages')->fetch()
        ?: [];

    return [
        'current_user' => api_user_payload($currentUser),
        'summary' => [
            'total_messages' => (int) ($summaryRow['total_messages'] ?? 0),
            'last_message_at' => (string) ($summaryRow['last_message_at'] ?? ''),
        ],
        'items' => $items,
    ];
}

function api_chat_store_message(PDO $db, array $user, array $payload): array
{
    api_chat_ensure_table($db);

    $message = trim((string) ($payload['message'] ?? ''));
    if ($message === '') {
        api_error('نص الرسالة مطلوب.', 422, [
            'message' => ['نص الرسالة مطلوب.'],
        ]);
    }
    if (mb_strlen($message) > 4000) {
        api_error('الرسالة طويلة جدًا.', 422, [
            'message' => ['الحد الأقصى للرسالة هو 4000 حرف.'],
        ]);
    }

    $stmt = $db->prepare('
        INSERT INTO chat_messages (user_id, message)
        VALUES (:user_id, :message)
    ');
    $stmt->execute([
        ':user_id' => (int) ($user['id'] ?? 0),
        ':message' => $message,
    ]);

    $messageId = (int) $db->lastInsertId();
    log_action((int) ($user['id'] ?? 0), 'api_create', 'chat_message', $messageId);

    $fetchStmt = $db->prepare('
        SELECT cm.*, u.full_name AS user_name, u.username, u.role
        FROM chat_messages cm
        INNER JOIN users u ON u.id = cm.user_id
        WHERE cm.id = :id
        LIMIT 1
    ');
    $fetchStmt->execute([':id' => $messageId]);
    $row = $fetchStmt->fetch();

    return api_chat_message_payload($row ?: []);
}
