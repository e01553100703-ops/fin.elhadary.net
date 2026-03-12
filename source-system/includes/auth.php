<?php

require_once __DIR__ . '/helpers.php';

const AVAILABLE_PERMISSIONS = [
    'sales.create' => 'إنشاء فاتورة بيع',
    'sales.view' => 'عرض فواتير البيع',
    'sales.edit' => 'تعديل فواتير البيع',
    'sales.delete' => 'حذف فواتير البيع',
    'sales.manage' => 'إدارة فواتير البيع (تعديل وحذف)',
    'employees.manage' => 'إدارة الموظفين والرواتب',
    'purchases.create' => 'إنشاء فاتورة شراء',
    'purchases.view' => 'عرض فواتير الشراء',
    'purchases.manage' => 'إدارة فواتير الشراء',
    'inventory.manage' => 'إدارة المخزون',
    'clients.manage' => 'إدارة العملاء',
    'suppliers.manage' => 'إدارة الموردين',
    'expenses.create' => 'إنشاء مصروف',
    'expenses.view' => 'عرض المصاريف',
    'expenses.manage' => 'إدارة المصاريف',
    'cash.view' => 'عرض الصندوق النقدي',
    'reports.view' => 'عرض التقارير',
    'cash.transfer' => 'نقل الأموال بين الصناديق',
    'system.view_logs' => 'عرض سجل النشاط'
];

const DEFAULT_ROLE_PERMISSIONS = [
    'sales' => [
        'sales.create',
        'sales.view',
        'sales.edit'
    ]
];

const PERMISSION_GROUPS = [
    'sales' => [
        'label' => 'المبيعات',
        'permissions' => ['sales.create', 'sales.view', 'sales.edit', 'sales.delete', 'sales.manage']
    ],
    'purchases' => [
        'label' => 'المشتريات',
        'permissions' => ['purchases.create', 'purchases.view', 'purchases.manage']
    ],
    'inventory' => [
        'label' => 'المخزون والجهات',
        'permissions' => ['inventory.manage', 'clients.manage', 'suppliers.manage']
    ],
    'hr' => [
        'label' => 'الموظفون والرواتب',
        'permissions' => ['employees.manage']
    ],
    'general' => [
        'label' => 'عام',
        'permissions' => ['expenses.create', 'expenses.view', 'expenses.manage', 'cash.view', 'cash.transfer', 'reports.view', 'system.view_logs']
    ]
];

function fetch_user_permissions(int $userId): array
{
    $stmt = db()->prepare('SELECT permission FROM user_permissions WHERE user_id = :id');
    $stmt->execute([':id' => $userId]);
    return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'permission');
}

function resolve_user_permissions(array $userRow): array
{
    if (($userRow['role'] ?? '') === 'admin') {
        return array_keys(AVAILABLE_PERMISSIONS);
    }

    $permissions = fetch_user_permissions((int) $userRow['id']);

    if (!$permissions && isset(DEFAULT_ROLE_PERMISSIONS[$userRow['role']])) {
        $permissions = DEFAULT_ROLE_PERMISSIONS[$userRow['role']];
    }

    return array_values(array_unique($permissions));
}

function store_user_in_session(array $userRow, array $permissions): void
{
    start_session();
    $_SESSION['user'] = [
        'id' => (int) $userRow['id'],
        'username' => $userRow['username'],
        'full_name' => $userRow['full_name'],
        'role' => $userRow['role'],
        'permissions' => $permissions
    ];
}

function current_user(): ?array
{
    start_session();
    return $_SESSION['user'] ?? null;
}

function user_permissions(): array
{
    $user = current_user();
    return $user['permissions'] ?? [];
}

function user_can($permission): bool
{
    $user = current_user();
    if (!$user) {
        return false;
    }

    if ($user['role'] === 'admin') {
        return true;
    }

    $permissions = $user['permissions'] ?? [];

    if (is_array($permission)) {
        foreach ($permission as $perm) {
            if (in_array($perm, $permissions, true)) {
                return true;
            }
        }
        return false;
    }

    return in_array($permission, $permissions, true);
}

function is_authenticated(): bool
{
    return current_user() !== null;
}

function has_role(string $role): bool
{
    $user = current_user();
    return $user !== null && $user['role'] === $role;
}

function set_system_admin_session(bool $enabled): void
{
    start_session();
    if ($enabled) {
        $_SESSION['is_system_admin'] = true;
        // لوحة الإدارة تعمل على قاعدة الاشتراكات الرئيسية فقط.
        unset($_SESSION['selected_db']);
        return;
    }

    unset($_SESSION['is_system_admin']);
}

function is_system_admin_session(): bool
{
    start_session();
    $selectedDb = $_SESSION['selected_db'] ?? '';
    if (is_string($selectedDb) && trim($selectedDb) !== '') {
        return false;
    }
    return isset($_SESSION['is_system_admin']) && $_SESSION['is_system_admin'] === true;
}

function require_login(array $roles = []): void
{
    if (!is_authenticated()) {
        set_flash('error', 'يجب تسجيل الدخول للوصول إلى هذه الصفحة.');
        redirect('index.php');
    }

    if ($roles && !in_array(current_user()['role'], $roles, true)) {
        set_flash('error', 'ليست لديك الصلاحيات الكافية لتنفيذ هذا الإجراء.');
        redirect('dashboard.php');
    }
}

function require_permission($permission, string $redirectTo = 'dashboard.php'): void
{
    if (user_can($permission)) {
        return;
    }

    set_flash('error', 'ليست لديك الصلاحية لتنفيذ هذا الإجراء.');
    redirect($redirectTo);
}

function login_attempts_normalize_username(string $username): string
{
    $username = trim($username);
    $username = preg_replace('/\s+/u', ' ', $username);
    return strtolower($username);
}

function login_attempts_cleanup(PDO $db): void
{
    static $cleaned = false;
    if ($cleaned) {
        return;
    }
    $cleaned = true;
    try {
        $db->exec("DELETE FROM login_attempts WHERE last_attempt_at < DATE_SUB(NOW(), INTERVAL 2 DAY)");
    } catch (Throwable $e) {
        // Fail open: cleanup is optional.
    }
}

function login_attempts_get(PDO $db, string $username, string $ip): ?array
{
    try {
        $stmt = $db->prepare('SELECT attempts, first_attempt_at, locked_until FROM login_attempts WHERE username = :username AND ip_address = :ip LIMIT 1');
        $stmt->execute([
            ':username' => $username,
            ':ip' => $ip
        ]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function login_attempts_is_locked(PDO $db, string $username, string $ip, ?int &$retryAfterSeconds = null): bool
{
    $retryAfterSeconds = null;
    login_attempts_cleanup($db);
    $row = login_attempts_get($db, $username, $ip);
    if (!$row || empty($row['locked_until'])) {
        return false;
    }

    $lockTs = strtotime((string) $row['locked_until']);
    if ($lockTs === false) {
        return false;
    }

    $remaining = $lockTs - time();
    if ($remaining <= 0) {
        return false;
    }

    $retryAfterSeconds = $remaining;
    return true;
}

function login_attempts_register_failure(PDO $db, string $username, string $ip): void
{
    $maxAttempts = 6;
    $windowSeconds = 10 * 60;
    $lockSeconds = 15 * 60;

    login_attempts_cleanup($db);
    $row = login_attempts_get($db, $username, $ip);

    $now = time();
    $attempts = 1;
    $firstAttemptTs = $now;
    $lockedUntilTs = null;

    if ($row) {
        $previousAttempts = max(0, (int) ($row['attempts'] ?? 0));
        $previousFirstTs = strtotime((string) ($row['first_attempt_at'] ?? ''));
        $previousLockedTs = strtotime((string) ($row['locked_until'] ?? ''));

        if ($previousLockedTs !== false && $previousLockedTs > $now) {
            // Keep lock state until it expires.
            $attempts = $previousAttempts;
            $firstAttemptTs = $previousFirstTs !== false ? $previousFirstTs : $now;
            $lockedUntilTs = $previousLockedTs;
        } elseif ($previousFirstTs === false || ($now - $previousFirstTs) > $windowSeconds) {
            // Start a fresh window.
            $attempts = 1;
            $firstAttemptTs = $now;
            $lockedUntilTs = null;
        } else {
            $attempts = $previousAttempts + 1;
            $firstAttemptTs = $previousFirstTs;
            if ($attempts >= $maxAttempts) {
                $lockedUntilTs = $now + $lockSeconds;
            }
        }
    }

    $firstAttemptAt = date('Y-m-d H:i:s', $firstAttemptTs);
    $lockedUntilAt = $lockedUntilTs ? date('Y-m-d H:i:s', $lockedUntilTs) : null;

    try {
        $stmt = $db->prepare("
            INSERT INTO login_attempts (username, ip_address, attempts, first_attempt_at, last_attempt_at, locked_until)
            VALUES (:username, :ip, :attempts, :first_attempt_at, NOW(), :locked_until)
            ON DUPLICATE KEY UPDATE
                attempts = VALUES(attempts),
                first_attempt_at = VALUES(first_attempt_at),
                last_attempt_at = NOW(),
                locked_until = VALUES(locked_until)
        ");
        $stmt->execute([
            ':username' => $username,
            ':ip' => $ip,
            ':attempts' => $attempts,
            ':first_attempt_at' => $firstAttemptAt,
            ':locked_until' => $lockedUntilAt
        ]);
    } catch (Throwable $e) {
        // Fail open if tracking fails.
    }
}

function login_attempts_clear(PDO $db, string $username, string $ip): void
{
    try {
        $stmt = $db->prepare('DELETE FROM login_attempts WHERE username = :username AND ip_address = :ip');
        $stmt->execute([
            ':username' => $username,
            ':ip' => $ip
        ]);
    } catch (Throwable $e) {
        // Non-critical.
    }
}

function login_attempts_message(int $retryAfterSeconds): string
{
    $minutes = (int) ceil($retryAfterSeconds / 60);
    if ($minutes <= 1) {
        return 'تم إيقاف تسجيل الدخول مؤقتا. حاول مرة أخرى بعد دقيقة واحدة.';
    }
    return 'تم إيقاف تسجيل الدخول مؤقتا. حاول مرة أخرى بعد ' . $minutes . ' دقائق.';
}

function attempt_login(string $username, string $password, ?string &$failureReason = null): bool
{
    $failureReason = null;
    $db = db();
    $ip = request_ip_address();
    if ($ip === '') {
        $ip = '0.0.0.0';
    }
    $normalizedUsername = login_attempts_normalize_username($username);

    $retryAfterSeconds = null;
    if (login_attempts_is_locked($db, $normalizedUsername, $ip, $retryAfterSeconds)) {
        $failureReason = login_attempts_message((int) $retryAfterSeconds);
        return false;
    }

    $stmt = $db->prepare('SELECT id, username, password, full_name, role FROM users WHERE username = :username LIMIT 1');
    $stmt->bindValue(':username', $username);
    $stmt->execute();

    $user = $stmt->fetch();
    if (!$user) {
        login_attempts_register_failure($db, $normalizedUsername, $ip);
        $retryAfterSeconds = null;
        if (login_attempts_is_locked($db, $normalizedUsername, $ip, $retryAfterSeconds)) {
            $failureReason = login_attempts_message((int) $retryAfterSeconds);
        } else {
            $failureReason = 'بيانات الدخول غير صحيحة.';
        }
        return false;
    }

    // Check if the stored password is a hash or plain text
    $isHashed = preg_match('/^\$2y\$/', $user['password']);

    if ($isHashed) {
        // Stored password is a hash, verify it
        if (!password_verify($password, $user['password'])) {
            login_attempts_register_failure($db, $normalizedUsername, $ip);
            $retryAfterSeconds = null;
            if (login_attempts_is_locked($db, $normalizedUsername, $ip, $retryAfterSeconds)) {
                $failureReason = login_attempts_message((int) $retryAfterSeconds);
            } else {
                $failureReason = 'بيانات الدخول غير صحيحة.';
            }
            return false;
        }
    } else {
        // Stored password is plain text (legacy), verify and upgrade
        if ($password !== $user['password']) {
            login_attempts_register_failure($db, $normalizedUsername, $ip);
            $retryAfterSeconds = null;
            if (login_attempts_is_locked($db, $normalizedUsername, $ip, $retryAfterSeconds)) {
                $failureReason = login_attempts_message((int) $retryAfterSeconds);
            } else {
                $failureReason = 'بيانات الدخول غير صحيحة.';
            }
            return false;
        }
        // Upgrade plain text password to a hash for better security
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $updateStmt = $db->prepare('UPDATE users SET password = :password WHERE id = :id');
        $updateStmt->execute([':password' => $newHash, ':id' => $user['id']]);
        $user['password'] = $newHash; // Update the hash in the user array for the current session
    }

    login_attempts_clear($db, $normalizedUsername, $ip);

    start_session();
    session_regenerate_id(true);
    $permissions = resolve_user_permissions($user);
    store_user_in_session($user, $permissions);

    $clientCode = active_client_code();
    $ip = request_ip_address();
    if ($clientCode !== '') {
        record_client_last_login($clientCode, $ip);
        start_session();
        $_SESSION['last_login_sync_at'] = time();
    }
    $details = [];
    if ($ip !== '') {
        $details['ip'] = $ip;
    }
    if ($clientCode !== '') {
        $details['client_code'] = $clientCode;
    }
    log_action((int) $user['id'], 'login', 'user', (int) $user['id'], $details ?: null);

    return true;
}

function refresh_user_permissions(int $userId): void
{
    $user = current_user();
    if (!$user || (int) $user['id'] !== $userId) {
        return;
    }

    $stmt = db()->prepare('SELECT id, username, full_name, role FROM users WHERE id = :id');
    $stmt->execute([':id' => $userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return;
    }

    $permissions = resolve_user_permissions($row);
    store_user_in_session($row, $permissions);
}

function logout(): void
{
    start_session();
    $user = $_SESSION['user'] ?? null;
    $ip = request_ip_address();
    $clientCode = active_client_code();
    if ($user) {
        $details = [];
        if ($ip !== '') {
            $details['ip'] = $ip;
        }
        if ($clientCode !== '') {
            $details['client_code'] = $clientCode;
        }
        log_action((int) $user['id'], 'logout', 'user', (int) $user['id'], $details ?: null);
    }
    $_SESSION = [];
    unset($_SESSION['is_system_admin']);
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}
