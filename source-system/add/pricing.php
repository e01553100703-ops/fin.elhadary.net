<?php
// فرض HTTPS على صفحة التجديد.
$host = (string) ($_SERVER['HTTP_HOST'] ?? '');
$hostNoPort = preg_replace('/:\d+$/', '', $host);
$isLocalHost = in_array(trim($hostNoPort, '[]'), ['localhost', '127.0.0.1', '::1'], true);
$isSecure = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443)
    || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
if (!$isLocalHost && !$isSecure && $hostNoPort !== '' && !headers_sent()) {
    $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    header('Location: https://' . $hostNoPort . $requestUri, true, 302);
    exit;
}
if (!$isLocalHost && $isSecure && !headers_sent()) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// توحيد الجلسة مع النظام الأساسي لقراءة الكود الحالي (selected_db)
$appConfig = require __DIR__ . '/../config.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    @ini_set('session.cookie_httponly', '1');
    @ini_set('session.use_strict_mode', '1');
    if ($isSecure) {
        @ini_set('session.cookie_secure', '1');
    }
    if (!empty($appConfig['session_name'])) {
        @session_name($appConfig['session_name']);
    }
    @session_start();
}

try {
    // استخدام دالة الاتصال الرئيسية للحصول على اتصال PDO بقاعدة بيانات الإدارة
    require_once __DIR__ . '/../includes/db.php';
    $conn = master_db(); // يوفر كائن PDO متصل بقاعدة usersels
} catch (Throwable $e) {
    http_response_code(500);
    // عرض رسالة خطأ بسيطة للمستخدم النهائي
    $userErrorMessage = 'حدث خطأ أثناء الاتصال بقاعدة البيانات. يرجى المحاولة مرة أخرى لاحقاً.';
    // تسجيل الخطأ الفعلي للخادم لمراجعته لاحقاً
    error_log('Pricing page DB connection failed: ' . $e->getMessage());
    exit($userErrorMessage);
}

// محاولة تحميل محقق دفع خارجي (اختياري)
$externalVerifierAvailable = false;
$externalConfirmAvailable = false;
if (file_exists(__DIR__ . '/../includes/sms_verify.php')) {
    require_once __DIR__ . '/../includes/sms_verify.php';
    $externalVerifierAvailable = function_exists('verify_external_payment');
    $externalConfirmAvailable = function_exists('verify_external_confirm');
}
// تفعيل التجديد الفوري من الإعدادات
$instantRenewalEnabled = false;
// استخدام التحقق (check) فقط بدون confirm
$verifyCheckOnly = false;
if (file_exists(__DIR__ . '/../includes/helpers.php')) {
    require_once __DIR__ . '/../includes/helpers.php';
    if (function_exists('get_app_setting')) {
        $instantRenewalEnabled = (bool) get_app_setting('instant_renewal', false);
        $verifyCheckOnly = (bool) get_app_setting('verify_check_only', false);
    }
}

if (!function_exists('pricing_get_setting')) {
    function pricing_get_setting(string $key, $default)
    {
        if (!function_exists('get_app_setting')) {
            return $default;
        }
        try {
            $value = get_app_setting($key, $default);
            return $value === null ? $default : $value;
        } catch (Throwable $e) {
            return $default;
        }
    }
}

// إعدادات خاصة بفودافون كاش (يمكن تعديلها هنا مباشرة)
$vodafoneGatewayDefaults = [
    'scheme' => 'http',
    'host' => 'elhadary.net',
    'port' => 222,
    'path' => '/sas/api.php',
    'api_key' => '',
    'max_age_minutes' => 240,
    'confirm_enabled' => true,
    'verify_route' => 'api/check',
    'confirm_route' => 'api/confirm',
];
if (!function_exists('pricing_build_gateway_url')) {
    function pricing_build_gateway_url(array $cfg, string $route): string
    {
        $scheme = $cfg['scheme'] ?? 'https';
        $host = $cfg['host'] ?? 'localhost';
        $port = (int)($cfg['port'] ?? 443);
        $path = $cfg['path'] ?? '/sas/api.php';
        if ($path === '') {
            $path = '/sas/api.php';
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        $portPart = '';
        if (!in_array([$scheme, $port], [['http', 80], ['https', 443]], true)) {
            $portPart = ':' . $port;
        }
        $route = ltrim($route, '?');
        return sprintf('%s://%s%s%s?route=%s', $scheme, $host, $portPart, $path, $route);
    }
}

$walletNumberSetting = (string) pricing_get_setting('vodafone_wallet_msisdn', '01094918381');
$walletNumberSetting = trim($walletNumberSetting);
$walletNumber = $walletNumberSetting !== '' ? preg_replace('/\s+/', '', $walletNumberSetting) : '01094918381';
$walletNumberDisplay = $walletNumber;

$vodafoneCheckUrl = pricing_build_gateway_url($vodafoneGatewayDefaults, $vodafoneGatewayDefaults['verify_route']);
$vodafoneConfirmEnabled = (bool) $vodafoneGatewayDefaults['confirm_enabled'];
$vodafoneConfirmUrl = pricing_build_gateway_url($vodafoneGatewayDefaults, $vodafoneGatewayDefaults['confirm_route']);
$vodafoneApiKey = (string)$vodafoneGatewayDefaults['api_key'];
$vodafoneMaxAgeRaw = $vodafoneGatewayDefaults['max_age_minutes'];
$vodafoneMaxAgeMinutes = is_numeric($vodafoneMaxAgeRaw) ? (int)$vodafoneMaxAgeRaw : 240;
if ($vodafoneMaxAgeMinutes < 15) $vodafoneMaxAgeMinutes = 15;
if ($vodafoneMaxAgeMinutes > 1440) $vodafoneMaxAgeMinutes = 1440;

if (!function_exists('vodafone_gateway_call')) {
    /**
     * Execute a POST call against the Vodafone SMS gateway (default: /sas/api.php).
     */
    function vodafone_gateway_call(string $url, array $payload, string $apiKey = '', int $timeout = 12): array
    {
        if ($url === '') {
            return ['ok' => false, 'reason' => 'no_config'];
        }
        $encoded = http_build_query($payload, '', '&');
        $headers = ['Content-Type: application/x-www-form-urlencoded'];
        if ($apiKey !== '') {
            $headers[] = 'X-API-Key: ' . $apiKey;
        }

        $status = 0;
        $response = false;
        $error = null;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            $response = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            if ($response === false) {
                return ['ok' => false, 'reason' => 'curl_failed', 'error' => $error];
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => implode("\r\n", $headers),
                    'content' => $encoded,
                    'timeout' => $timeout,
                ]
            ]);
            $response = @file_get_contents($url, false, $context);
            $status = 200;
            if ($response === false) {
                return ['ok' => false, 'reason' => 'http_failed'];
            }
        }

        $resultBase = [
            'status' => $status,
            'requested_url' => $reqUrl,
        ];

        $rawResponse = (string)$response;
        $cleanResponse = $rawResponse;
        if (strncmp($cleanResponse, "\xEF\xBB\xBF", 3) === 0) {
            $cleanResponse = substr($cleanResponse, 3);
        }
        $cleanResponse = trim($cleanResponse);

        $decoded = json_decode($cleanResponse, true);
        if (is_array($decoded)) {
            $okKey = array_key_exists('success', $decoded) ? 'success' : 'ok';
            $decoded['status_code'] = $status;
            return $resultBase + [
                'ok' => (bool)($decoded[$okKey] ?? false),
                'raw' => $decoded,
            ];
        }

        return $resultBase + ['ok' => false, 'reason' => 'invalid_json', 'raw' => $rawResponse];
    }
}

if (!function_exists('pricing_format_gateway_error')) {
    function pricing_format_gateway_error($info, string $stageLabel): ?string
    {
        if (!is_array($info)) {
            return null;
        }
        $reason = isset($info['reason']) ? (string)$info['reason'] : '';
        $status = null;
        if (isset($info['status'])) {
            $status = (int)$info['status'];
        } elseif (isset($info['status_code'])) {
            $status = (int)$info['status_code'];
        }
        $rawMessage = null;
        if (isset($info['raw']) && is_array($info['raw']) && isset($info['raw']['message'])) {
            $rawMessage = trim((string)$info['raw']['message']);
        } elseif (isset($info['raw']) && is_string($info['raw'])) {
            $rawMessage = trim((string)$info['raw']);
        } elseif (isset($info['message'])) {
            $rawMessage = trim((string)$info['message']);
        }
        $prefix = 'مرحلة ' . $stageLabel . ': ';
        if ($reason === 'no_config') {
            return $prefix . 'إعدادات الخدمة غير مكتملة على الخادم.';
        }
        if ($reason === 'invalid_json') {
            $suffix = '';
            if (!empty($info['requested_url'])) {
                $suffix = ' (URL: ' . $info['requested_url'] . ')';
            }
            return $prefix . 'الخدمة أرسلت استجابة غير مفهومة.' . $suffix;
        }
        if ($status === 401) {
            return $prefix . 'الخادم رفض الطلب (Unauthorized 401). تأكد من مفتاح API أو بيانات التفويض.';
        }
        if ($status === 403) {
            return $prefix . 'الخادم حظر الطلب (Forbidden 403). تحقق من السماح لعناوين الخادم.';
        }
        if ($status && $status >= 500) {
            return $prefix . 'الخدمة واجهت خطأ داخلي (HTTP ' . $status . ').';
        }
        if ($rawMessage !== null && $rawMessage !== '') {
            $suffix = $status ? ' (HTTP ' . $status . ')' : '';
            if (!empty($info['requested_url'])) {
                $suffix .= ' [URL: ' . $info['requested_url'] . ']';
            }
            return $prefix . $rawMessage . $suffix;
        }
        if ($status) {
            $suffix = '';
            if (!empty($info['requested_url'])) {
                $suffix = ' [URL: ' . $info['requested_url'] . ']';
            }
            return $prefix . 'فشل HTTP ' . $status . '.' . $suffix;
        }
        return null;
    }
}

// اختيار أداة التحقق (إما الرابط المباشر أو الدوال المساعدة إن وُجدت)
$verifierHandler = null;
$confirmHandler = null;
if ($vodafoneCheckUrl !== '') {
    $verifierHandler = function (float $amount, string $payerPhone, ?string $clientCode = null) use ($vodafoneCheckUrl, $vodafoneApiKey, $vodafoneMaxAgeMinutes) {
        $payload = [
            'sender_msisdn' => $payerPhone,
            'amount' => number_format($amount, 2, '.', ''),
        ];
        if ($clientCode !== null && $clientCode !== '') {
            $payload['name'] = $clientCode;
        }
        $payload['max_age_min'] = $vodafoneMaxAgeMinutes;
        return vodafone_gateway_call($vodafoneCheckUrl, $payload, $vodafoneApiKey);
    };
}
if ($vodafoneConfirmEnabled && $vodafoneConfirmUrl !== '') {
    $confirmHandler = function (float $amount, string $payerPhone, string $clientCode, ?int $smsId = null) use ($vodafoneConfirmUrl, $vodafoneApiKey, $vodafoneMaxAgeMinutes) {
        $payload = [
            'sender_msisdn' => $payerPhone,
            'amount' => number_format($amount, 2, '.', ''),
            'client_id' => $clientCode,
        ];
        if ($smsId !== null) {
            $payload['sms_id'] = $smsId;
        }
        $payload['max_age_min'] = $vodafoneMaxAgeMinutes;
        return vodafone_gateway_call($vodafoneConfirmUrl, $payload, $vodafoneApiKey);
    };
}
if (!$verifierHandler && $externalVerifierAvailable) {
    $verifierHandler = 'verify_external_payment';
}
if (!$confirmHandler && $externalConfirmAvailable) {
    $confirmHandler = 'verify_external_confirm';
}
$externalVerifierAvailable = $verifierHandler !== null;
$externalConfirmAvailable = $confirmHandler !== null;

// تطبيع رقم مصري لصيغة 01XXXXXXXXX
function normalize_eg_msisdn_local(string $text): string {
    $digits = preg_replace('/\D+/', '', $text);
    if (preg_match('/(?:00201|201)(\d{9})/', $digits, $m)) return '01' . $m[1];
    if (preg_match('/(01\d{9})/', $digits, $m)) return $m[1];
    return $digits;
}

// Base URL للعودة إلى القائمة الرئيسية
$baseUrl = '';
if (isset($appConfig['base_url'])) {
    $baseUrl = rtrim((string)$appConfig['base_url'], '/');
}

// تجهيز جدول طلبات التجديد إذا لم يكن موجودًا
if (!function_exists('ensure_renew_requests_schema')) {
    function ensure_renew_requests_schema(PDO $conn): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        $conn->exec("CREATE TABLE IF NOT EXISTS renew_requests (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          client_code VARCHAR(80) NOT NULL,
          plan_label VARCHAR(50) NOT NULL,
          months INT NOT NULL,
          amount DECIMAL(12,2) NOT NULL,
          payer_phone VARCHAR(30) NOT NULL,
          status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
          failure_reason VARCHAR(255) DEFAULT NULL,
          raw_response LONGTEXT DEFAULT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

        $columnsMeta = [];
        try {
            $stmt = $conn->query("SHOW COLUMNS FROM renew_requests");
            if ($stmt) {
                while ($col = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    if (isset($col['Field'])) {
                        $columnsMeta[$col['Field']] = $col;
                    }
                }
            }
        } catch (Throwable $e) {
            $columnsMeta = [];
        }

        $hasFailureReason = array_key_exists('failure_reason', $columnsMeta);
        $hasRawResponse = array_key_exists('raw_response', $columnsMeta);
        $idMeta = $columnsMeta['id'] ?? null;

        try {
            if (!$hasFailureReason) {
                $conn->exec("ALTER TABLE renew_requests ADD COLUMN failure_reason VARCHAR(255) DEFAULT NULL AFTER status");
            }
        } catch (Throwable $e) {
            // best effort
        }

        try {
            if (!$hasRawResponse) {
                $conn->exec("ALTER TABLE renew_requests ADD COLUMN raw_response LONGTEXT DEFAULT NULL AFTER failure_reason");
            }
        } catch (Throwable $e) {
            // best effort
        }

        try {
            $isAutoIncrement = false;
            if (is_array($idMeta) && isset($idMeta['Extra'])) {
                $isAutoIncrement = stripos((string)$idMeta['Extra'], 'auto_increment') !== false;
            }
            if (!$isAutoIncrement) {
                $conn->exec("ALTER TABLE renew_requests MODIFY COLUMN id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY");
            }
        } catch (Throwable $e) {
            // best effort
        }
    }
}

ensure_renew_requests_schema($conn);

$errors = [];
$success = null;
$showResultOverlay = false;
$resultOk = false;
$resultMessage = '';
$resultNewEnd = null;
$resultAmount = null;
$resultPhone = null;

// القيم الافتراضية
$defaultCode = '';
if (isset($_SESSION['selected_db']) && is_string($_SESSION['selected_db']) && $_SESSION['selected_db'] !== '') {
    $defaultCode = $_SESSION['selected_db'];
} elseif (!empty($appConfig['db_name'])) {
    $defaultCode = (string) $appConfig['db_name'];
}

$plans = [
    'm1' => ['label' => 'شهر واحد', 'months' => 1],
    'm3' => ['label' => '3 شهور', 'months' => 3],
    'm6' => ['label' => '6 شهور', 'months' => 6],
    'y1' => ['label' => 'سنة كاملة', 'months' => 12],
];
$defaultPrices = [
    'm1' => 100.00,
    'm3' => 250.00,
    'm6' => 450.00,
    'y1' => 800.00,
];
$planMap = [];
foreach ($plans as $key => $planMeta) {
    $planMap[$key] = $planMeta + [
        'price' => (float) pricing_get_setting('plan_' . $key . '_price', $defaultPrices[$key])
    ];
}
$currencyLabelRaw = pricing_get_setting('label_currency', 'ج.م');
$currencyLabel = is_string($currencyLabelRaw) ? $currencyLabelRaw : 'ج.م';
$selectedPlan = 'm1';
$formAmount = number_format($planMap[$selectedPlan]['price'], 2, '.', '');
$formPayerPhone = '';
$formClientCode = $defaultCode;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $plan = $_POST['plan'] ?? '';
    $amount = trim((string)($_POST['amount'] ?? ''));
    $payer_phone = normalize_eg_msisdn_local(trim((string)($_POST['payer_phone'] ?? '')));
    $client_code = trim((string)($_POST['client_code'] ?? ''));
    // في حال عدم إدخال الكود، استخدم الكود الحالي (قاعدة البيانات المختارة)
    if ($client_code === '') {
        $client_code = (string)$defaultCode;
    }
    $formPayerPhone = $payer_phone;
    $formClientCode = $client_code;

    if (isset($planMap[$plan])) {
        $selectedPlan = $plan;
    }
    if (!isset($planMap[$plan])) {
        $errors[] = 'فضلاً اختر باقة صالحة.';
    }
    if ($amount === '' && isset($planMap[$plan])) {
        $amount = number_format($planMap[$plan]['price'], 2, '.', '');
    }

    if ($client_code === '' || !preg_match('/^[A-Za-z0-9_]+$/', $client_code)) {
        $errors[] = 'فضلاً أدخل كود عميل صالح (حروف/أرقام/شرطة سفلية).';
    }

    if ($payer_phone === '') {
        $errors[] = 'فضلاً أدخل رقم الهاتف الذي تم التحويل منه.';
    }

    // لم نعد نطلب رقم خط للتجديد؛ سيتم تمرير client_code كـ client_id لخدمة التأكيد إن لزم.

    if ($amount === '' || !is_numeric($amount) || (float)$amount <= 0) {
        $errors[] = 'فضلاً أدخل مبلغًا صالحًا.';
    }
    $formAmount = is_numeric($amount) ? number_format((float)$amount, 2, '.', '') : number_format($planMap[$selectedPlan]['price'], 2, '.', '');

    // التحقق من وجود العميل في جدول customers (قاعدة usersels)
    if (!$errors) {
        $stmt = $conn->prepare("SELECT id, customer_name_ar, phone_number, subscription_start_date, subscription_end_date FROM customers WHERE client_code = ? LIMIT 1");
        $stmt->execute([$client_code]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = null;

        if (!$customer) {
            $errors[] = 'لم يتم العثور على عميل بهذا الكود.';
        }
    }

    if (!$errors) {
        $meta = $planMap[$plan];
        $planLabel = $meta['label'];
        $months = (int)$meta['months'];
        $amountVal = round((float)$amount, 2);

        // 1) التحقق من الدفع عبر صفحة/خدمة التحقق الخارجية إن كانت مفعلة
        $verified = false; $verifyInfo = null; $smsId = null;
        if ($externalVerifierAvailable && !$instantRenewalEnabled && $verifierHandler) {
            try {
                $vr = call_user_func($verifierHandler, $amountVal, $payer_phone, $client_code);
                $verified = (bool)($vr['ok'] ?? false);
                $verifyInfo = $vr;
                // التقط sms_id إن عاد من الخدمة
                if ($verified && isset($vr['raw']) && is_array($vr['raw']) && isset($vr['raw']['sms_id'])) {
                    $smsId = (int) $vr['raw']['sms_id'];
                }
            } catch (Throwable $e) {
                $verified = false;
            }
        }

        // 2) تحديد ما إذا كنا سنجدد: يتطلب تأكيد عند توفره
        $willRenew = false;
        $confirmInfo = null; $confirmOk = false;
        if ($instantRenewalEnabled) {
            $willRenew = true;
        } elseif ($verified) {
            if (!$verifyCheckOnly && $externalConfirmAvailable && $confirmHandler) {
                try {
                    // نمرر رقم الهاتف المسجل للعميل إن وجد، وإلا نستخدم client_code
                    $clientIdForConfirm = $client_code;
                    if (!empty($customer['phone_number'])) {
                        $clientIdForConfirm = normalize_eg_msisdn_local((string)$customer['phone_number']);
                    }
                    $cr = call_user_func($confirmHandler, $amountVal, $payer_phone, $clientIdForConfirm, $smsId);
                    $confirmInfo = $cr;
                    $confirmOk = (bool)($cr['ok'] ?? false);
                    $willRenew = $confirmOk;
                } catch (Throwable $e) {
                    $confirmOk = false; $willRenew = false;
                }
            } else {
                // لا نستخدم confirm: اكتفِ بالتحقق
                $willRenew = true;
            }
        }

        // رسالة فشل واضحة عند عدم التأكد من الدفع
        $failureMsg = null;
        if (!$willRenew && !$instantRenewalEnabled) {
            // إن تحقق check ورفض confirm (عند تفعيل confirm)
            if (!$verifyCheckOnly && $verified && $externalConfirmAvailable && !$confirmOk) {
                $gatewayMsg = pricing_format_gateway_error($confirmInfo ?? null, 'التأكيد');
                if ($gatewayMsg) {
                    $failureMsg = $gatewayMsg;
                } elseif (is_array($confirmInfo ?? null) && isset($confirmInfo['raw']['message']) && trim((string)$confirmInfo['raw']['message']) !== '') {
                    $msg = (string)$confirmInfo['raw']['message'];
                    if (isset($confirmInfo['status'])) { $msg .= ' (HTTP ' . (int)$confirmInfo['status'] . ')'; }
                    $failureMsg = 'مرحلة التأكيد: ' . $msg;
                } else {
                    $failureMsg = 'تعذّر التأكيد النهائي من مزود الخدمة. يرجى المحاولة لاحقاً.';
                }
            } else {
                // تحقق check فشل
                $reason = is_array($verifyInfo ?? null) ? ($verifyInfo['reason'] ?? null) : null;
                if ($reason === 'no_match') {
                    $failureMsg = 'تعذّر التحقق من التحويل: لم يتم العثور على رسالة مطابقة للمبلغ ورقم الهاتف خلال النافذة الزمنية. تأكد من إدخال الرقم والمبلغ الصحيحين وإتمام التحويل مؤخرًا.';
                } elseif ($reason === 'curl_failed' || $reason === 'http_failed') {
                    $failureMsg = 'تعذّر الاتصال بخدمة التحقق حالياً. يرجى المحاولة لاحقاً.';
                } elseif ($reason === 'no_config') {
                    $failureMsg = 'إعداد خدمة التحقق غير مكتمل على الخادم.';
                } elseif ($gatewayMsg = pricing_format_gateway_error($verifyInfo ?? null, 'التحقق')) {
                    $failureMsg = $gatewayMsg;
                } elseif (is_array($verifyInfo ?? null) && isset($verifyInfo['raw']['message']) && trim((string)$verifyInfo['raw']['message']) !== '') {
                    $failureMsg = (string)$verifyInfo['raw']['message'];
                    if (isset($verifyInfo['status'])) { $failureMsg .= ' (HTTP ' . (int)$verifyInfo['status'] . ')'; }
                } else {
                    $failureMsg = 'لم يتم التأكد من الدفع. تأكد من صحة المبلغ ورقم الهاتف وأن التحويل تم مؤخراً.';
                }
            }
        }

        // 3) تسجيل الطلب في سجل الطلبات (approved عند التجديد وإلا rejected)
        $status = $willRenew ? 'approved' : 'rejected';
        try {
            $ins = $conn->prepare("INSERT INTO renew_requests (client_code, plan_label, months, amount, payer_phone, status, failure_reason, raw_response) VALUES (?,?,?,?,?,?,?,?)");
            $rawResp = null;
            if ($status === 'rejected') {
                $rawResp = json_encode(['verify' => $verifyInfo, 'confirm' => $confirmInfo], JSON_UNESCAPED_UNICODE);
            }
            $ins->execute([$client_code, $planLabel, $months, $amountVal, $payer_phone, $status, $failureMsg, $rawResp]);
        } catch (Throwable $e) {
            $errors[] = 'تعذر تسجيل الطلب: ' . $e->getMessage();
            // Log the detailed error for debugging
            error_log('Failed to insert into renew_requests: ' . $e->getMessage());
        }
        
        
        // 4) تطبيق التجديد مباشرة (إذا تم التحقق أو التجديد الفوري مفعل)
        if (!$errors && $willRenew) {
            $today = new DateTime('today');
            // القاعدة الجديدة: إضافة الفترة المختارة إلى المدة القديمة فقط
            // أي دائماً نمد من تاريخ الانتهاء القديم إن وُجد، بدون البدء من اليوم حتى لو انتهت
            $base = $today;
            if (!empty($customer['subscription_end_date'])) {
                try {
                    $base = new DateTime($customer['subscription_end_date']);
                } catch (Throwable $e) {
                    // إذا كان تاريخ الانتهاء غير صالح، جرّب تاريخ البدء، وإلا استخدم اليوم
                    if (!empty($customer['subscription_start_date'])) {
                        try { $base = new DateTime($customer['subscription_start_date']); } catch (Throwable $e2) {}
                    }
                }
            } elseif (!empty($customer['subscription_start_date'])) {
                try { $base = new DateTime($customer['subscription_start_date']); } catch (Throwable $e) {}
            }

            try {
                $newEnd = (clone $base)->add(new DateInterval('P' . $months . 'M'));
                $newEndStr = $newEnd->format('Y-m-d');
                $upd = $conn->prepare("UPDATE customers SET subscription_end_date = ? WHERE id = ? LIMIT 1");
                $custId = (int)$customer['id'];
                if ($upd->execute([$newEndStr, $custId])) {
                    if ($verified) {
                        $success = '✅ تم التحقق من الدفع وتجديد الاشتراك.';
                    } else {
                        $success = '⚠️ تم تجديد الاشتراك فورياً دون انتظار التحقق. سيتم التأكد لاحقاً.';
                    }
                    // إعداد بيانات نافذة النتيجة
                    $showResultOverlay = true;
                    $resultOk = true;
                    $resultMessage = $success;
                    $resultNewEnd = $newEndStr;
                    $resultAmount = $amountVal;
                    $resultPhone = $payer_phone;
                } else {
                    $errors[] = 'تم التحقق لكن تعذر تحديث تاريخ انتهاء الاشتراك.';
                }
                $upd = null;
            } catch (Throwable $e) {
                $errors[] = 'حدث خطأ أثناء حساب تاريخ التجديد: ' . $e->getMessage();
            }
        }

        if (!$errors && !$willRenew) {
            if ($failureMsg) { $errors[] = $failureMsg; }
            else { $errors[] = 'لم يتم التجديد لعدم التحقق من الدفع.'; }
            // عرض نافذة نتيجة بالفشل
            $showResultOverlay = true;
            $resultOk = false;
            $resultMessage = end($errors);
            $resultAmount = $amountVal;
            $resultPhone = $payer_phone;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تجديد الاشتراك</title>
    <?php $svg = __DIR__ . '/../assets/icons/favicon.svg'; if (file_exists($svg)) { $v = @filemtime($svg) ?: time(); ?>
    <link rel="icon" type="image/svg+xml" href="../assets/icons/favicon.svg?v=<?= $v ?>">
    <?php } else { $p = __DIR__ . '/../assets/icons/favicon.png'; if (file_exists($p)) { $v = @filemtime($p) ?: time(); ?>
    <link rel="icon" type="image/png" href="../assets/icons/favicon.png?v=<?= $v ?>">
    <link rel="shortcut icon" type="image/png" href="../assets/icons/favicon.png?v=<?= $v ?>">
    <?php } } ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;700&display=swap" rel="stylesheet">
    <style>
        body { background:#eef1f5; font-family:'Tajawal', sans-serif; min-height:100vh; display:flex; align-items:center; }
        .container-narrow { max-width: 980px; margin: 24px auto; }
        .plan { border-radius: 14px; border:1px solid #e5e7eb; background:#fff; padding:18px; cursor:pointer; transition:.15s; }
        .plan:hover { border-color:#1976d2; box-shadow:0 10px 30px rgba(0,0,0,.05); }
        .plan.selected { border-color:#1976d2; box-shadow:0 0 0 3px rgba(25,118,210,.15); }
        .price { font-size:28px; font-weight:700; color:#0b2545; }
        .transfer-box { background:#0b2545; color:#fff; border-radius: 12px; padding:16px; }
        .transfer-box strong { color:#fff; }
        /* Verify overlay */
        .verifying-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.6); display:none; align-items:center; justify-content:center; z-index: 99999; }
        .vo-card { background:#fff; width:min(520px, 92%); padding:24px; border-radius:14px; text-align:center; box-shadow:0 10px 30px rgba(0,0,0,.15); }
        .vo-title { margin: 8px 0 6px; font-weight:700; color:#0b2545; }
        .vo-note { color:#64748b; font-size:14px; }
        .vo-spinner { width:54px; height:54px; border-radius:50%; border:5px solid #e5e7eb; border-top-color:#1976d2; margin:8px auto 12px; animation: vo-spin 1s linear infinite; }
        @keyframes vo-spin { to { transform: rotate(360deg); } }
    </style>
    <script>
        document.addEventListener('DOMContentLoaded', function(){
            const planRadios = document.querySelectorAll('input[name="plan"]');
            const amountInput = document.getElementById('amount');
            const planBoxes = document.querySelectorAll('.plan');
            const prices = <?= json_encode(array_map(function ($meta) {
                return number_format($meta['price'], 2, '.', '');
            }, $planMap), JSON_UNESCAPED_UNICODE); ?>;
            planRadios.forEach(r => {
                if (r.checked) {
                    const box = document.getElementById('box-'+r.value);
                    if (box) box.classList.add('selected');
                }
                r.addEventListener('change', () => {
                    if (amountInput) {
                        amountInput.value = prices[r.value] || '';
                    }
                    planBoxes.forEach(b=>b.classList.remove('selected'));
                    const box = document.getElementById('box-'+r.value);
                    if (box) box.classList.add('selected');
                });
            });
        });
    </script>
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <style>.hidden-radio{position:absolute;opacity:0;pointer-events:none;}</style>
    <script defer src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function pickPlan(val){
            const el = document.getElementById('plan-'+val);
            if (el){ el.checked = true; el.dispatchEvent(new Event('change')); }
        }
    </script>
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <style>.form-section{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:18px}</style>
</head>
<body>
<div class="container container-narrow">
    <h2 class="mb-3">تجديد الاشتراك</h2>
    <p class="text-muted mb-4">اختر الباقة ثم قم بالتحويل على الرقم الموضح وأدخل تفاصيل التحويل لتسجيل طلب التجديد.</p>

    <?php if ($errors): ?>
        <div class="alert alert-danger">
            <ul class="mb-0">
                <?php foreach ($errors as $e): ?>
                    <li><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8'); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <form method="post" class="form-section" <?= $instantRenewalEnabled ? '' : 'data-verify-overlay="1"' ?>>
        <div class="row g-3 mb-3">
            <div class="col-12">
                <label class="form-label">اختر الباقة</label>
                <div class="row g-3">
                    <?php foreach ($planMap as $planKey => $planMeta): ?>
                        <?php
                            $priceFixed = number_format($planMeta['price'], 2, '.', '');
                            $isChecked = ($selectedPlan === $planKey);
                            $durationLabel = $planMeta['months'] === 12 ? '12 شهر' : $planMeta['months'] . ' شهر' . ($planMeta['months'] > 1 ? '' : '');
                        ?>
                        <div class="col-12 col-md-3">
                            <label class="plan w-100 d-block <?= $isChecked ? 'selected' : ''; ?>" id="box-<?= htmlspecialchars($planKey, ENT_QUOTES, 'UTF-8'); ?>" onclick="pickPlan('<?= htmlspecialchars($planKey, ENT_QUOTES, 'UTF-8'); ?>')">
                                <input
                                    class="hidden-radio"
                                    type="radio"
                                    name="plan"
                                    id="plan-<?= htmlspecialchars($planKey, ENT_QUOTES, 'UTF-8'); ?>"
                                    value="<?= htmlspecialchars($planKey, ENT_QUOTES, 'UTF-8'); ?>"
                                    <?= $isChecked ? 'checked' : ''; ?>
                                    data-price="<?= htmlspecialchars($priceFixed, ENT_QUOTES, 'UTF-8'); ?>"
                                    required
                                >
                                <div><?= htmlspecialchars($planMeta['label'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="price"><?= htmlspecialchars($priceFixed, ENT_QUOTES, 'UTF-8'); ?> <?= htmlspecialchars($currencyLabel, ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="text-muted">صلاحية: <?= htmlspecialchars($durationLabel, ENT_QUOTES, 'UTF-8'); ?></div>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="transfer-box mb-3">
            <div>قم بالتحويل على رقم محفظة فودافون كاش التالي ثم أدخل بيانات التحويل:</div>
            <div class="fs-5"><strong><?= htmlspecialchars($walletNumberDisplay, ENT_QUOTES, 'UTF-8'); ?></strong></div>
        </div>

        <div class="row g-3">
            <div class="col-12 col-md-4">
                <label for="amount" class="form-label">المبلغ المحوّل (يمكن تعديله)</label>
                <input
                    type="number"
                    step="0.01"
                    min="1"
                    class="form-control"
                    id="amount"
                    name="amount"
                    value="<?= htmlspecialchars($formAmount, ENT_QUOTES, 'UTF-8'); ?>"
                    placeholder="مثال: 100"
                    required
                >
            </div>
            <div class="col-12 col-md-4">
                <label for="payer_phone" class="form-label">رقم الهاتف الذي تم التحويل منه</label>
                <input
                    type="tel"
                    class="form-control"
                    id="payer_phone"
                    name="payer_phone"
                    value="<?= htmlspecialchars($formPayerPhone, ENT_QUOTES, 'UTF-8'); ?>"
                    placeholder="مثال: 01XXXXXXXXX"
                    required
                >
            </div>
            <div class="col-12 col-md-6">
                <label for="client_code" class="form-label">كود العميل للتجديد</label>
                <input
                    type="text"
                    class="form-control"
                    id="client_code"
                    name="client_code"
                    value="<?= htmlspecialchars($formClientCode, ENT_QUOTES, 'UTF-8'); ?>"
                    placeholder="اتركه فارغًا لاستخدام الكود الحالي"
                >
            </div>
            <div class="col-12 col-md-6 d-flex align-items-end">
                <button type="submit" class="btn btn-primary btn-lg w-100">تسجيل طلب التجديد</button>
            </div>
        </div>
    </form>
</div>
<!-- Verifying overlay (shows while checking payment) -->
<div id="verifyingOverlay" class="verifying-overlay" hidden>
    <div class="vo-card">
        <div class="vo-spinner"></div>
        <h3 class="vo-title">جاري التحقق من الدفع…</h3>
        <p class="vo-note">يرجى الانتظار حتى يتم التأكيد تلقائياً.</p>
    </div>
    
</div>
<!-- Result overlay: success or error after verification finishes -->
<?php
    $resultOverlayAttrs = '';
    if ($showResultOverlay) {
        $resultOverlayAttrs = 'style="display:flex"';
    } else {
        $resultOverlayAttrs = 'hidden';
    }
?>
<div id="resultOverlay" class="verifying-overlay" <?= $resultOverlayAttrs; ?>>
    <div class="vo-card" style="max-width:620px;">
        <?php if ($resultOk): ?>
            <h3 class="vo-title">تم تجديد الاشتراك بنجاح</h3>
            <p class="vo-note">تم التأكد من الدفع وتحديث تاريخ انتهاء الاشتراك.</p>
            <div style="margin:10px 0; text-align:right; font-size:14px; color:#334155;">
                <div><strong>المبلغ المؤكد:</strong> <?= htmlspecialchars(number_format((float)$resultAmount, 2, '.', ''), ENT_QUOTES, 'UTF-8'); ?> <?= htmlspecialchars($currencyLabel, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php if ($resultPhone): ?><div><strong>رقم المُرسل:</strong> <?= htmlspecialchars($resultPhone, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
                <?php if ($resultNewEnd): ?><div><strong>تاريخ الانتهاء الجديد:</strong> <?= htmlspecialchars($resultNewEnd, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
            </div>
            <div class="actions" style="margin-top:12px;">
                <?php if ($baseUrl !== ''): ?>
                    <a class="btn btn-primary" href="<?= $baseUrl ?>/dashboard.php" style="display:inline-block; padding:10px 16px; background:#1976d2; color:#fff; border-radius:10px; text-decoration:none;">العودة إلى القائمة الرئيسية</a>
                <?php else: ?>
                    <a class="btn btn-primary" href="../index.php" style="display:inline-block; padding:10px 16px; background:#1976d2; color:#fff; border-radius:10px; text-decoration:none;">العودة</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <h3 class="vo-title" style="color:#b91c1c;">لم يتم التجديد</h3>
            <p class="vo-note" style="margin-bottom:8px;">سبب الرفض:</p>
            <div style="background:#fef2f2; color:#7f1d1d; border:1px solid #fecaca; padding:10px; border-radius:10px; text-align:right; font-size:14px;">
                <?= htmlspecialchars($resultMessage, ENT_QUOTES, 'UTF-8'); ?>
            </div>
            <div class="actions" style="margin-top:12px;">
                <a class="btn btn-primary" href="" style="display:inline-block; padding:10px 16px; background:#1976d2; color:#fff; border-radius:10px; text-decoration:none;" onclick="document.getElementById('resultOverlay').style.display='none'; return false;">حسناً</a>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function(){
  var form = document.querySelector('form.form-section');
  var overlay = document.getElementById('verifyingOverlay');
  if (form && overlay && form.hasAttribute('data-verify-overlay')) {
    form.addEventListener('submit', function(){
      overlay.hidden = false;
      overlay.style.display = 'flex';
      var btn = form.querySelector('button[type="submit"]');
      if (btn) { btn.disabled = true; btn.textContent = 'جاري التحقق…'; }
    });
  }
});
</script>
</body>
</html>
<?php /* نهاية الملف */ ?>
