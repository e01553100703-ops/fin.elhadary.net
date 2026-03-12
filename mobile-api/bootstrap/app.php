<?php

$apiConfig = require __DIR__ . '/../config/app.php';
$sourceSystemPath = $apiConfig['source_system_path'] ?? null;

if (!is_string($sourceSystemPath) || $sourceSystemPath === '' || !is_dir($sourceSystemPath)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'تعذر العثور على ملفات النظام المصدر.',
        'data' => null,
        'errors' => ['source_system' => ['Invalid source system path.']],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

define('MOBILE_API_ROOT', dirname(__DIR__));
define('SOURCE_SYSTEM_ROOT', $sourceSystemPath);

require_once SOURCE_SYSTEM_ROOT . '/includes/helpers.php';
require_once SOURCE_SYSTEM_ROOT . '/includes/auth.php';
require_once SOURCE_SYSTEM_ROOT . '/includes/purchase-utils.php';
require_once SOURCE_SYSTEM_ROOT . '/includes/mobile_app_updates.php';
require_once MOBILE_API_ROOT . '/responses/json.php';
require_once MOBILE_API_ROOT . '/services/pagination.php';
require_once MOBILE_API_ROOT . '/services/serializers.php';
require_once MOBILE_API_ROOT . '/services/api_tokens.php';
require_once MOBILE_API_ROOT . '/services/sales.php';
require_once MOBILE_API_ROOT . '/services/purchases.php';
require_once MOBILE_API_ROOT . '/services/suppliers.php';
require_once MOBILE_API_ROOT . '/services/expenses.php';
require_once MOBILE_API_ROOT . '/services/reports.php';
require_once MOBILE_API_ROOT . '/services/reports_details.php';
require_once MOBILE_API_ROOT . '/services/employees.php';
require_once MOBILE_API_ROOT . '/services/product_codes.php';
require_once MOBILE_API_ROOT . '/services/invoices.php';
require_once MOBILE_API_ROOT . '/services/cash.php';
require_once MOBILE_API_ROOT . '/services/settings.php';
require_once MOBILE_API_ROOT . '/services/logs.php';
require_once MOBILE_API_ROOT . '/services/chat.php';
require_once MOBILE_API_ROOT . '/middleware/auth.php';
require_once MOBILE_API_ROOT . '/controllers/auth_controller.php';
require_once MOBILE_API_ROOT . '/controllers/app_updates_controller.php';
require_once MOBILE_API_ROOT . '/controllers/dashboard_controller.php';
require_once MOBILE_API_ROOT . '/controllers/clients_controller.php';
require_once MOBILE_API_ROOT . '/controllers/products_controller.php';
require_once MOBILE_API_ROOT . '/controllers/product_codes_controller.php';
require_once MOBILE_API_ROOT . '/controllers/invoices_controller.php';
require_once MOBILE_API_ROOT . '/controllers/cash_accounts_controller.php';
require_once MOBILE_API_ROOT . '/controllers/sales_controller.php';
require_once MOBILE_API_ROOT . '/controllers/purchases_controller.php';
require_once MOBILE_API_ROOT . '/controllers/suppliers_controller.php';
require_once MOBILE_API_ROOT . '/controllers/expenses_controller.php';
require_once MOBILE_API_ROOT . '/controllers/reports_controller.php';
require_once MOBILE_API_ROOT . '/controllers/employees_controller.php';
require_once MOBILE_API_ROOT . '/controllers/settings_controller.php';
require_once MOBILE_API_ROOT . '/controllers/logs_controller.php';
require_once MOBILE_API_ROOT . '/controllers/chat_controller.php';

function api_config(string $key, mixed $default = null): mixed
{
    global $apiConfig;

    return $apiConfig[$key] ?? $default;
}

function api_request_method(): string
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

function api_request_path(): string
{
    $path = '';

    if (!empty($_SERVER['PATH_INFO'])) {
        $path = (string) $_SERVER['PATH_INFO'];
    } elseif (!empty($_SERVER['REQUEST_URI'])) {
        $uri = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (is_string($uri)) {
            $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
            if ($scriptName !== '' && str_starts_with($uri, $scriptName)) {
                $path = substr($uri, strlen($scriptName));
            } else {
                $path = $uri;
            }
        }
    }

    $path = trim($path, '/');
    if ($path === '') {
        $path = trim((string) ($_GET['route'] ?? ''), '/');
    }

    return $path;
}

function api_request_segments(): array
{
    $path = api_request_path();
    if ($path === '') {
        return [];
    }

    return array_values(array_filter(explode('/', $path), static fn ($segment) => $segment !== ''));
}

function api_request_body(): array
{
    static $payload;

    if (is_array($payload)) {
        return $payload;
    }

    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        return $payload = [];
    }

    $decoded = json_decode($raw, true);
    return $payload = is_array($decoded) ? $decoded : [];
}

function api_input(string $key, mixed $default = null): mixed
{
    $body = api_request_body();
    if (array_key_exists($key, $body)) {
        return $body[$key];
    }

    if (array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }

    if (array_key_exists($key, $_GET)) {
        return $_GET[$key];
    }

    return $default;
}

function api_bearer_token(): ?string
{
    $header = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $header = (string) $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        $header = (string) ($headers['Authorization'] ?? $headers['authorization'] ?? '');
    }

    if (preg_match('/Bearer\s+(.+)/i', $header, $matches)) {
        return trim($matches[1]);
    }

    return null;
}

function api_is_valid_date(?string $date): bool
{
    if (!is_string($date) || $date === '') {
        return false;
    }

    $dt = DateTime::createFromFormat('Y-m-d', $date);
    return $dt instanceof DateTime && $dt->format('Y-m-d') === $date;
}

function api_require_method(string ...$allowedMethods): void
{
    $current = api_request_method();
    $normalized = array_map(static fn ($method) => strtoupper($method), $allowedMethods);
    if (!in_array($current, $normalized, true)) {
        api_error('الطريقة غير مدعومة.', 405, ['method' => [$current]]);
    }
}

function api_route_not_found(): void
{
    api_error('المسار المطلوب غير موجود.', 404);
}

function api_request_header(string $name): string
{
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$serverKey])) {
        return trim((string) $_SERVER[$serverKey]);
    }

    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $key => $value) {
                if (strcasecmp((string) $key, $name) === 0) {
                    return trim((string) $value);
                }
            }
        }
    }

    return '';
}

/**
 * @return array{platform:string,version:string,build:?int,has_identity:bool}
 */
function api_client_app_context(): array
{
    $platformRaw = api_request_header('X-App-Platform');
    if ($platformRaw === '') {
        $platformRaw = (string) api_input('platform', 'android');
    }
    $platform = mobile_updates_normalize_platform($platformRaw);

    $version = api_request_header('X-App-Version');
    if ($version === '') {
        $version = trim((string) api_input('version', ''));
    }

    $build = null;
    $buildRaw = api_request_header('X-App-Build');
    if ($buildRaw === '') {
        $buildRaw = (string) api_input('build', '');
    }
    if ($buildRaw !== '' && is_numeric($buildRaw)) {
        $parsed = (int) $buildRaw;
        if ($parsed > 0) {
            $build = $parsed;
        }
    }

    return [
        'platform' => $platform,
        'version' => $version,
        'build' => $build,
        'has_identity' => $version !== '' || $build !== null,
    ];
}

function api_should_skip_update_enforcement(array $segments): bool
{
    if (!$segments) {
        return true;
    }

    if (($segments[0] ?? '') === 'app-version') {
        return true;
    }

    return false;
}

function api_enforce_min_supported_app_version(array $segments): void
{
    if (api_should_skip_update_enforcement($segments)) {
        return;
    }

    $ctx = api_client_app_context();
    $activeRelease = mobile_updates_find_active_release($ctx['platform']);
    if (!$activeRelease) {
        return;
    }

    if (!$ctx['has_identity']) {
        $check = mobile_updates_check($ctx['platform'], '', null);
        $check['update_required'] = true;
        $check['reason'] = 'missing_app_identity';
        api_json($check, 'يجب تحديث التطبيق قبل المتابعة.', 426);
    }

    $check = mobile_updates_check($ctx['platform'], $ctx['version'], $ctx['build']);
    if (!empty($check['update_required'])) {
        $check['reason'] = 'outdated_app';
        api_json($check, 'يجب تحديث التطبيق قبل المتابعة.', 426);
    }
}
