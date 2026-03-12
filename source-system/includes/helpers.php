<?php

require_once __DIR__ . '/db.php';

// App settings are now per-client DB only (no file fallback)
// Simple in-memory cache for current request
if (!isset($GLOBALS['app_settings_cache'])) {
    $GLOBALS['app_settings_cache'] = [];
}

function request_is_secure_connection(): bool
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        return false;
    }

    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }

    $forwardedProto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    if ($forwardedProto === 'https') {
        return true;
    }

    $cfVisitor = (string) ($_SERVER['HTTP_CF_VISITOR'] ?? '');
    if ($cfVisitor !== '' && stripos($cfVisitor, '"https"') !== false) {
        return true;
    }

    return false;
}

function request_host_without_port(): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '') {
        return '';
    }
    return preg_replace('/:\d+$/', '', $host);
}

function configured_base_host(): string
{
    $baseUrl = (string) ($GLOBALS['config']['base_url'] ?? '');
    if ($baseUrl === '') {
        return '';
    }
    $host = (string) parse_url($baseUrl, PHP_URL_HOST);
    return trim($host);
}

function request_is_local_host(): bool
{
    $host = trim(request_host_without_port(), '[]');
    return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
}

function apply_transport_security(): void
{
    static $applied = false;
    if ($applied) {
        return;
    }
    $applied = true;

    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        return;
    }

    $config = $GLOBALS['config'] ?? [];
    $forceHttps = array_key_exists('force_https', $config) ? (bool) $config['force_https'] : true;
    $hstsEnabled = array_key_exists('hsts_enabled', $config) ? (bool) $config['hsts_enabled'] : true;

    if (request_is_local_host()) {
        $forceHttps = false;
        $hstsEnabled = false;
    }

    $isSecure = request_is_secure_connection();

    if (!headers_sent()) {
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=(), camera=(), microphone=()');
    }

    if ($forceHttps && !$isSecure && !headers_sent()) {
        $host = configured_base_host();
        if ($host === '') {
            $host = request_host_without_port();
        }
        if ($host !== '') {
            $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
            if ($requestUri === '' || $requestUri[0] !== '/') {
                $requestUri = '/';
            }
            header('Location: https://' . $host . $requestUri, true, 302);
            exit;
        }
    }

    if ($hstsEnabled && $isSecure && !headers_sent()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

apply_transport_security();

/**
 * Check that the app_settings table exists in the current client DB.
 */
function app_settings_use_db(): bool
{
    try {
        $pdo = db();
        return db_table_exists($pdo, 'app_settings');
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Get an app-level setting from the current client database.
 *
 * @param string $key
 * @param mixed $default
 * @return mixed
 */
function get_app_setting(string $key, $default = null)
{
    if ($key === '') return $default;
    if (isset($GLOBALS['app_settings_cache'][$key])) {
        return $GLOBALS['app_settings_cache'][$key];
    }
    try {
        $stmt = db()->prepare('SELECT `value` FROM app_settings WHERE `key` = :k LIMIT 1');
        $stmt->execute([':k' => $key]);
        $raw = $stmt->fetchColumn();
        if ($raw === false || $raw === null) return $default;
        $decoded = json_decode((string)$raw, true);
        $val = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $raw;
        $GLOBALS['app_settings_cache'][$key] = $val;
        return $val;
    } catch (Throwable $e) {
        return $default;
    }
}

/**
 * Set an app-level setting in the current client database.
 *
 * @param string $key
 * @param mixed $value
 * @return bool
 */
function set_app_setting(string $key, $value): bool
{
    if ($key === '') return false;
    try {
        $stmt = db()->prepare('INSERT INTO app_settings(`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updated_at = CURRENT_TIMESTAMP');
        $stmt->execute([':k' => $key, ':v' => json_encode($value, JSON_UNESCAPED_UNICODE)]);
        $GLOBALS['app_settings_cache'][$key] = $value;
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function start_session(): void
{
    static $started = false;

    if ($started || session_status() === PHP_SESSION_ACTIVE) {
        $started = true;
        return;
    }

    apply_transport_security();

    $config = $GLOBALS['config'];
    $lifetime = isset($config['session_lifetime']) ? (int) $config['session_lifetime'] : 0;
    if ($lifetime > 0) {
        ini_set('session.gc_maxlifetime', (string) $lifetime);
    }

    if (!headers_sent()) {
        $params = session_get_cookie_params();
        $secure = request_is_secure_connection();
        session_set_cookie_params([
            'lifetime' => $params['lifetime'] ?? 0,
            'path' => $params['path'] ?? '/',
            'domain' => $params['domain'] ?? '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        if (!empty($config['session_name'])) {
            session_name($config['session_name']);
        }
    }

    session_start();

    $started = true;
}

function redirect(string $path): void
{
    $config = $GLOBALS['config'];
    $baseUrl = rtrim($config['base_url'], '/');
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Location: ' . $baseUrl . '/' . ltrim($path, '/'));
    exit;
}

function is_post(): bool
{
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}

function csrf_token(): string
{
    start_session();

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function validate_csrf(string $token): bool
{
    start_session();
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function sanitize(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function format_currency(?float $amount): string
{
    if ($amount === null) {
        return '—';
    }

    return number_format($amount, 2, '.', ',') . ' ج.م';
}

function normalize_numeric_input($value): float
{
    if ($value === null) {
        return 0.0;
    }
    $raw = trim((string) $value);
    if ($raw === '') {
        return 0.0;
    }

    $raw = strtr($raw, [
        '٠' => '0',
        '١' => '1',
        '٢' => '2',
        '٣' => '3',
        '٤' => '4',
        '٥' => '5',
        '٦' => '6',
        '٧' => '7',
        '٨' => '8',
        '٩' => '9',
        '۰' => '0',
        '۱' => '1',
        '۲' => '2',
        '۳' => '3',
        '۴' => '4',
        '۵' => '5',
        '۶' => '6',
        '۷' => '7',
        '۸' => '8',
        '۹' => '9'
    ]);
    $raw = str_replace(['٬', ' '], '', $raw);
    $raw = str_replace('٫', '.', $raw);
    if (strpos($raw, ',') !== false) {
        $raw = strpos($raw, '.') !== false ? str_replace(',', '', $raw) : str_replace(',', '.', $raw);
    }
    $raw = preg_replace('/[^0-9.\-]/', '', $raw);
    if ($raw === '' || $raw === '-' || $raw === '.') {
        return 0.0;
    }

    return (float) $raw;
}

function normalize_name_key(string $value): string
{
    $value = trim((string) $value);
    if ($value === '') {
        return '';
    }
    $value = preg_replace('/\s+/u', ' ', $value);
    $value = trim((string) $value);
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($value, 'UTF-8');
    }
    return strtolower($value);
}

function set_flash(string $type, string $message): void
{
    start_session();
    $_SESSION['flash'][$type][] = $message;
}

function get_flash(string $type): array
{
    start_session();
    $messages = $_SESSION['flash'][$type] ?? [];
    unset($_SESSION['flash'][$type]);
    return $messages;
}

function has_flash(string $type): bool
{
    start_session();
    return !empty($_SESSION['flash'][$type]);
}

function request_ip_address(): string
{
    $keys = [
        'HTTP_CLIENT_IP',
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_REAL_IP',
        'HTTP_CF_CONNECTING_IP',
        'REMOTE_ADDR'
    ];
    foreach ($keys as $key) {
        if (!isset($_SERVER[$key]) || $_SERVER[$key] === '') {
            continue;
        }
        $raw = $_SERVER[$key];
        if ($key === 'HTTP_X_FORWARDED_FOR') {
            $parts = array_map('trim', explode(',', $raw));
            $raw = $parts[0] ?? '';
        }
        if (filter_var($raw, FILTER_VALIDATE_IP)) {
            return $raw;
        }
    }
    return '';
}

function active_client_code(): string
{
    start_session();
    $selected = $_SESSION['selected_db'] ?? '';
    if (is_string($selected) && $selected !== '') {
        return preg_replace('/[^A-Za-z0-9_]/', '', $selected);
    }
    $configured = $GLOBALS['config']['db_name'] ?? '';
    return is_string($configured) ? preg_replace('/[^A-Za-z0-9_]/', '', $configured) : '';
}

function log_action(?int $userId, string $action, string $entity, ?int $entityId = null, ?array $details = null): void
{
    try {
        $stmt = db()->prepare('INSERT INTO audit_log (user_id, action, entity, entity_id, details) VALUES (:user_id, :action, :entity, :entity_id, :details)');
        $stmt->execute([
            ':user_id' => $userId,
            ':action' => $action,
            ':entity' => $entity,
            ':entity_id' => $entityId,
            ':details' => $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null
        ]);
    } catch (Throwable $e) {
        // Avoid breaking main flow if logging fails.
    }
}

function record_client_last_login(string $clientCode, ?string $ip = null): void
{
    $clientCode = trim($clientCode);
    if ($clientCode === '') {
        return;
    }
    try {
        $pdo = master_db();
        ensure_master_customer_tracking($pdo);
        $stmt = $pdo->prepare('UPDATE customers SET last_login_at = NOW(), last_login_ip = :ip WHERE client_code = :code LIMIT 1');
        $stmt->execute([
            ':ip' => $ip !== '' ? $ip : null,
            ':code' => $clientCode
        ]);
    } catch (Throwable $e) {
        // best-effort only
    }
}

function refresh_client_last_login_if_needed(int $intervalSeconds = 600): void
{
    $clientCode = active_client_code();
    if ($clientCode === '') {
        return;
    }
    start_session();
    $lastSync = $_SESSION['last_login_sync_at'] ?? 0;
    $lastSync = is_numeric($lastSync) ? (int) $lastSync : 0;
    $now = time();
    if ($lastSync > 0 && ($now - $lastSync) < $intervalSeconds) {
        return;
    }
    record_client_last_login($clientCode, request_ip_address());
    $_SESSION['last_login_sync_at'] = $now;
}
