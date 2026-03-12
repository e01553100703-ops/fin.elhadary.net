<?php

function api_tokens_ensure_table(PDO $db): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;

    $db->exec("
        CREATE TABLE IF NOT EXISTS api_tokens (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            client_code VARCHAR(10) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            device_name VARCHAR(191) DEFAULT NULL,
            last_used_at DATETIME DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            revoked_at DATETIME DEFAULT NULL,
            UNIQUE KEY uniq_api_tokens_hash (token_hash),
            INDEX idx_api_tokens_client_code (client_code),
            INDEX idx_api_tokens_user (user_id),
            INDEX idx_api_tokens_revoked (revoked_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    try {
        if (!db_column_exists($db, 'api_tokens', 'client_code')) {
            $db->exec("ALTER TABLE api_tokens ADD COLUMN client_code VARCHAR(10) NOT NULL DEFAULT '' AFTER user_id");
        }
    } catch (Throwable $e) {
        // ignore migration failures; CREATE TABLE path above covers new installs
    }
}

function api_set_selected_db(string $clientCode): void
{
    start_session();
    $_SESSION['selected_db'] = $clientCode;
    set_system_admin_session(false);
}

function api_validate_client_code(string $code): void
{
    if (!preg_match('/^\d{3}$/', $code)) {
        api_error('الكود غير صالح.', 422, [
            'code' => ['الكود يجب أن يتكون من 3 أرقام.'],
        ]);
    }

    try {
        $master = master_db();
        api_tokens_ensure_table($master);

        $stmt = $master->prepare('SELECT client_code FROM customers WHERE client_code = :code LIMIT 1');
        $stmt->execute([':code' => $code]);
        $clientCodeExists = (bool) $stmt->fetchColumn();
        if (!$clientCodeExists) {
            api_error('الكود غير صحيح.', 422, [
                'code' => ['الكود غير صحيح.'],
            ]);
        }

        $cfg = get_master_db_config();
        $dsn = sprintf(
            'mysql:host=%s;%sdbname=%s;charset=utf8mb4',
            $cfg['host'],
            !empty($cfg['port']) ? 'port=' . (int) $cfg['port'] . ';' : '',
            $code
        );
        $testPdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $testPdo = null;
    } catch (Throwable $e) {
        api_error('قاعدة البيانات غير موجودة أو غير متاحة.', 422, [
            'code' => ['قاعدة البيانات غير موجودة أو غير متاحة.'],
        ]);
    }
}

function api_token_issue(int $userId, string $clientCode, string $deviceName = ''): string
{
    $db = master_db();
    api_tokens_ensure_table($db);

    $plain = bin2hex(random_bytes(32));
    $hash = hash('sha256', $plain);

    $stmt = $db->prepare('
        INSERT INTO api_tokens (user_id, client_code, token_hash, device_name, last_used_at)
        VALUES (:user_id, :client_code, :token_hash, :device_name, NOW())
    ');
    $stmt->execute([
        ':user_id' => $userId,
        ':client_code' => $clientCode,
        ':token_hash' => $hash,
        ':device_name' => $deviceName !== '' ? $deviceName : null,
    ]);

    return $plain;
}

function api_token_revoke(string $plainToken): void
{
    $db = master_db();
    api_tokens_ensure_table($db);

    $stmt = $db->prepare('UPDATE api_tokens SET revoked_at = NOW() WHERE token_hash = :token_hash AND revoked_at IS NULL');
    $stmt->execute([
        ':token_hash' => hash('sha256', $plainToken),
    ]);
}

function api_token_user(string $plainToken): ?array
{
    $db = master_db();
    api_tokens_ensure_table($db);

    $stmt = $db->prepare('
        SELECT t.id AS token_id, t.user_id, t.client_code
        FROM api_tokens t
        WHERE t.token_hash = :token_hash
          AND t.revoked_at IS NULL
        LIMIT 1
    ');
    $stmt->execute([
        ':token_hash' => hash('sha256', $plainToken),
    ]);
    $tokenRow = $stmt->fetch();
    if (!$tokenRow) {
        return null;
    }

    $db->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE id = :id')->execute([
        ':id' => $tokenRow['token_id'],
    ]);

    $clientCode = (string) ($tokenRow['client_code'] ?? '');
    if ($clientCode === '') {
        return null;
    }

    api_set_selected_db($clientCode);

    $userStmt = db()->prepare('SELECT id, username, full_name, role FROM users WHERE id = :id LIMIT 1');
    $userStmt->execute([':id' => (int) $tokenRow['user_id']]);
    $user = $userStmt->fetch();
    if (!$user) {
        return null;
    }

    $user['client_code'] = $clientCode;
    $user['permissions'] = resolve_user_permissions($user);

    return $user;
}

function api_attempt_login(string $code, string $username, string $password, string $deviceName = ''): array
{
    $code = trim($code);
    $username = trim($username);
    $password = (string) $password;
    if ($code === '' || $username === '' || $password === '') {
        api_error('الكود واسم المستخدم وكلمة المرور مطلوبة.', 422, [
            'credentials' => ['الكود واسم المستخدم وكلمة المرور مطلوبة.'],
        ]);
    }

    api_validate_client_code($code);
    api_set_selected_db($code);

    $db = db();
    api_tokens_ensure_table(master_db());

    $failureReason = null;
    $ip = request_ip_address();
    if ($ip === '') {
        $ip = '0.0.0.0';
    }
    $normalizedUsername = login_attempts_normalize_username($username);

    $retryAfterSeconds = null;
    if (login_attempts_is_locked($db, $normalizedUsername, $ip, $retryAfterSeconds)) {
        api_error(login_attempts_message((int) $retryAfterSeconds), 401, [
            'credentials' => [login_attempts_message((int) $retryAfterSeconds)],
        ]);
    }

    $stmt = $db->prepare('SELECT id, username, password, full_name, role FROM users WHERE username = :username LIMIT 1');
    $stmt->execute([':username' => $username]);
    $user = $stmt->fetch();
    if (!$user) {
        login_attempts_register_failure($db, $normalizedUsername, $ip);
        api_error('بيانات الدخول غير صحيحة.', 401, [
            'credentials' => ['بيانات الدخول غير صحيحة.'],
        ]);
    }

    $isHashed = preg_match('/^\$2y\$/', (string) $user['password']) === 1;
    if ($isHashed) {
        if (!password_verify($password, (string) $user['password'])) {
            login_attempts_register_failure($db, $normalizedUsername, $ip);
            api_error('بيانات الدخول غير صحيحة.', 401, [
                'credentials' => ['بيانات الدخول غير صحيحة.'],
            ]);
        }
    } else {
        if ($password !== (string) $user['password']) {
            login_attempts_register_failure($db, $normalizedUsername, $ip);
            api_error('بيانات الدخول غير صحيحة.', 401, [
                'credentials' => ['بيانات الدخول غير صحيحة.'],
            ]);
        }

        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $db->prepare('UPDATE users SET password = :password WHERE id = :id')->execute([
            ':password' => $newHash,
            ':id' => $user['id'],
        ]);
    }

    login_attempts_clear($db, $normalizedUsername, $ip);
    $permissions = resolve_user_permissions($user);

    $token = api_token_issue((int) $user['id'], $code, $deviceName);
    log_action((int) $user['id'], 'api_login', 'user', (int) $user['id'], [
        'client_code' => $code,
        'device_name' => $deviceName,
        'ip' => $ip,
    ]);

    $user['permissions'] = $permissions;
    $user['client_code'] = $code;

    return [
        'token' => $token,
        'user' => api_user_payload($user),
        'permissions' => $permissions,
    ];
}
