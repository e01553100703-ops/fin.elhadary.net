<?php
// فرض HTTPS لهذه الصفحة العامة أيضا.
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

if (session_status() !== PHP_SESSION_ACTIVE) {
    @ini_set('session.cookie_httponly', '1');
    @ini_set('session.use_strict_mode', '1');
    if ($isSecure) {
        @ini_set('session.cookie_secure', '1');
    }
    session_start();
}


require 'db_config.php'; // استدعاء ملف إعدادات قاعدة البيانات
// احتفاظ ببيانات اتصال قاعدة البيانات الأصلية لتجنب التعارض مع متغيرات النموذج
$dbServer = $servername;
$dbUser   = $username;
$dbPass   = $password; // قد يتم استخدام $password لاحقًا لكلمة مرور المستخدم

// تأكد من وجود جدول customers قبل أي عمليات عليه
function ensureCustomersTable($conn)
{
    $sql = "CREATE TABLE IF NOT EXISTS customers (
        id INT(11) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        client_code VARCHAR(10) NOT NULL UNIQUE,
        customer_name_ar VARCHAR(255) NOT NULL,
        company_name VARCHAR(255) NOT NULL,
        phone_number VARCHAR(20) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        subscription_start_date DATE NOT NULL,
        subscription_end_date DATE NOT NULL,
        registration_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )";
    return $conn->query($sql) === TRUE;
}

function generateUniqueClientCode($conn) {
    do {
        // توليد كود مكون من 3 أرقام (100 إلى 999)
        try {
            $code = (string) random_int(100, 999);
        } catch (Throwable $e) {
            $code = (string) mt_rand(100, 999);
        }

        // التحقق من أن الكود فريد في قاعدة البيانات
        $stmt = $conn->prepare("SELECT id FROM customers WHERE client_code = ?");
        if ($stmt === false) {
            // فشل في التحضير (غالبًا لعدم وجود الجدول)
            $_SESSION['error_message'] = 'حدث خطأ في قراءة الأكواد الحالية: ' . $conn->error;
            return (string) mt_rand(100, 999); // إرجاع كود مؤقت لتجنب الكسر
        }
        $stmt->bind_param("s", $code);
        $stmt->execute();
        $stmt->store_result();
        $is_unique = ($stmt->num_rows === 0);
        $stmt->close();

    } while (!$is_unique);
    return $code;
}

// معالجة بيانات النموذج عند إرساله
// تأكد من وجود الجدول قبل أي استخدام
if (!ensureCustomersTable($conn)) {
    $_SESSION['error_message'] = 'تعذر تهيئة جدول العملاء: ' . $conn->error;
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // جمع البيانات من النموذج
    $client_code = $_POST['client_code'];
    $customer_name_ar = $_POST['customer_name_ar'];
    $company_name = $_POST['company_name'];
    $phone_number = $_POST['phone_number'];
    $password = $_POST['password'];
    $password_confirm = $_POST['password_confirm'];

    // التحقق من أن الحقول ليست فارغة
    if (empty($customer_name_ar) || empty($company_name) || empty($phone_number) || empty($password) || empty($password_confirm)) {
        $_SESSION['error_message'] = "الرجاء ملء جميع الحقول.";
        header("Location: register.php");
        exit();
    } elseif ($password !== $password_confirm) {
        $_SESSION['error_message'] = "كلمتا السر غير متطابقتين.";
        header("Location: register.php");
        exit();
    }

    // التحقق من أن رقم الموبايل غير مسجل من قبل
    $check_phone_stmt = $conn->prepare("SELECT id FROM customers WHERE phone_number = ?");
    if ($check_phone_stmt === false) {
        $_SESSION['error_message'] = 'تعذر التحقق من رقم الموبايل: ' . $conn->error;
        header("Location: register.php");
        exit();
    }
    $check_phone_stmt->bind_param("s", $phone_number);
    $check_phone_stmt->execute();
    $check_phone_stmt->store_result();

    if ($check_phone_stmt->num_rows > 0) {
        $_SESSION['error_message'] = "رقم الموبايل هذا مسجل بالفعل. هل لديك حساب قديم؟";
        $check_phone_stmt->close();
        header("Location: register.php");
        exit();
    } else {
        // إذا كانت جميع المدخلات صالحة، استمر في المعالجة
        $password_hash = password_hash($password, PASSWORD_DEFAULT);

        // تاريخ الإضافة وتاريخ انتهاء الاشتراك (بعد 15 يوم)
        $subscription_start_date = date('Y-m-d');
        $subscription_end_date = date('Y-m-d', strtotime('+15 days'));

        // بما أن الكود تم التأكد من أنه فريد عند إنشائه، يمكننا الإدخال مباشرة
        $insert_stmt = $conn->prepare("INSERT INTO customers (client_code, customer_name_ar, company_name, phone_number, password_hash, subscription_start_date, subscription_end_date) VALUES (?, ?, ?, ?, ?, ?, ?)");
        if ($insert_stmt === false) {
            $_SESSION['error_message'] = 'تعذر إنشاء الحساب: ' . $conn->error;
            header("Location: register.php");
            exit();
        }
        $insert_stmt->bind_param("sssssss", $client_code, $customer_name_ar, $company_name, $phone_number, $password_hash, $subscription_start_date, $subscription_end_date);

        // تنفيذ الاستعلام
        if ($insert_stmt->execute()) {
            // بعد نجاح إنشاء الحساب، ننشئ قاعدة بيانات جديدة باسم كود العميل
            $safeDbName = preg_replace('/[^A-Za-z0-9_]/', '_', $client_code);
            if ($safeDbName === '' || $safeDbName === null) {
                $safeDbName = 'client_' . time();
            }

            $createDbSql = "CREATE DATABASE IF NOT EXISTS `" . $safeDbName . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci";
            $dbCreated = $conn->query($createDbSql);

            $finalMsg = "تم إنشاء الحساب بنجاح!";
            if ($dbCreated === TRUE) {
                $finalMsg .= " وتم إنشاء قاعدة البيانات الخاصة بك باسم: " . htmlspecialchars($safeDbName) . ".";

                // الاتصال بقاعدة البيانات الجديدة وتهيئتها عبر ملف SQL
                $clientConn = new mysqli($dbServer, $dbUser, $dbPass, $safeDbName);
                if ($clientConn->connect_error) {
                    $finalMsg .= " لكن تعذّر الاتصال بقاعدة البيانات الجديدة لتهيئة الجداول: " . $clientConn->connect_error;
                } else {
                    $schemaPath = __DIR__ . DIRECTORY_SEPARATOR . 'client_schema.sql';
                    if (!file_exists($schemaPath)) {
                        $finalMsg .= " ولكن لم يتم العثور على ملف مخطط الجداول (client_schema.sql).";
                    } else {
                        $schemaSql = file_get_contents($schemaPath);
                        // Strip UTF-8 BOM if present and normalize content before executing
                        if ($schemaSql !== false) {
                            // Remove UTF-8 BOM (EF BB BF) that breaks MySQL parsing of leading comments
                            $schemaSql = preg_replace('/^\xEF\xBB\xBF/', '', $schemaSql);
                        }
                        if ($schemaSql === false || trim($schemaSql) === '') {
                            $finalMsg .= " ولكن فشل تحميل تعليمات إنشاء الجداول.";
                        } else {
                            if ($clientConn->multi_query($schemaSql)) {
                                // تفريغ جميع النتائج لضمان اكتمال التنفيذ
                                do {
                                    if ($result = $clientConn->store_result()) {
                                        $result->free();
                                    }
                                } while ($clientConn->more_results() && $clientConn->next_result());

                                if ($clientConn->errno) {
                                    $finalMsg .= " لكن حدث خطأ أثناء تهيئة الجداول: " . $clientConn->error;
                                } else {
                                    $finalMsg .= " وتم تهيئة الجداول الافتراضية بنجاح.";
                                    // تحديث كلمة مرور الأدمن في قاعدة العميل إلى نفس كلمة المرور المختارة
                                    $adminHash = $password_hash; // نفس التجزئة المستخدمة لحساب العميل
                                    $upd = $clientConn->prepare("UPDATE users SET password = ? WHERE username = 'admin' LIMIT 1");
                                    if ($upd) {
                                        $upd->bind_param("s", $adminHash);
                                        if ($upd->execute()) {
                                            $finalMsg .= " وتم تعيين كلمة مرور الأدمن بنجاح.";
                                        } else {
                                            $finalMsg .= " ولكن تعذّر تعيين كلمة مرور الأدمن: " . $clientConn->error;
                                        }
                                        $upd->close();
                                    } else {
                                        $finalMsg .= " ولكن فشل تجهيز تحديث كلمة مرور الأدمن.";
                                    }

                                    // تأكيد تحديث مخطط قاعدة البيانات بأحدث الترقيات المستخدمة داخل النظام
                                    try {
                                        require_once __DIR__ . '/../includes/db.php';
                                        $cfg = get_master_db_config();
                                        $dsnParts = [
                                            sprintf('mysql:host=%s', $cfg['host']),
                                            $cfg['port'] ? 'port=' . (int) $cfg['port'] : null,
                                            'dbname=' . $safeDbName,
                                            'charset=utf8mb4'
                                        ];
                                        $dsn = implode(';', array_filter($dsnParts));
                                        $clientPdo = new PDO(
                                            $dsn,
                                            $cfg['user'],
                                            $cfg['pass'],
                                            [
                                                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                                                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                                                PDO::ATTR_EMULATE_PREPARES => false
                                            ]
                                        );
                                        ensure_base_tables($clientPdo);
                                        ensure_client_schema($clientPdo);
                                        run_migrations($clientPdo);
                                        $clientPdo = null;
                                        $finalMsg .= " وتم تحديث قاعدة البيانات الخاصة بك لأحدث إصدار تلقائياً.";
                                    } catch (Throwable $e) {
                                        $finalMsg .= " ولكن حدث خطأ أثناء تحديث مخطط قاعدة البيانات: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
                                    }
                                }
                            } else {
                                $finalMsg .= " لكن فشل تنفيذ ملف تهيئة الجداول: " . $clientConn->error;
                            }
                        }
                    }
                    $clientConn->close();
                }
            } else {
                // إذا فشل إنشاء قاعدة البيانات، نبلّغ بذلك مع الإبقاء على نجاح إنشاء الحساب
                $finalMsg .= " لكن حدث خطأ أثناء إنشاء قاعدة البيانات الخاصة: " . $conn->error;
            }

            $_SESSION['success_message'] = $finalMsg . " يمكنك الآن تسجيل الدخول باستخدام كود العميل الخاص بك.";

            // إغلاق الموارد قبل إخراج صفحة الملخص
            $insert_stmt->close();
            $conn->close();

            // حساب مدة الاشتراك والمتبقي
            try {
                $startDt = new DateTime($subscription_start_date);
                $endDt   = new DateTime($subscription_end_date);
                $today   = new DateTime('today');
                $totalDays = (int) $startDt->diff($endDt)->days;
                $remainingDays = ($today <= $endDt) ? (int) $today->diff($endDt)->days : 0;
            } catch (Throwable $e) {
                $totalDays = 0;
                $remainingDays = 0;
            }

            // صفحة ملخص نجاح التسجيل قبل الرجوع لصفحة الدخول
            $safeName  = htmlspecialchars($customer_name_ar, ENT_QUOTES, 'UTF-8');
            $safePhone = htmlspecialchars($phone_number, ENT_QUOTES, 'UTF-8');
            $safeCode  = htmlspecialchars($client_code, ENT_QUOTES, 'UTF-8');
            $safeStart = htmlspecialchars($subscription_start_date, ENT_QUOTES, 'UTF-8');
            $safeEnd   = htmlspecialchars($subscription_end_date, ENT_QUOTES, 'UTF-8');

            echo "<!DOCTYPE html>\n" .
                 "<html lang=\"ar\" dir=\"rtl\">\n" .
                 "<head>\n" .
                 "    <meta charset=\"UTF-8\">\n" .
                 "    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">\n" .
                 "    <title>تم إنشاء الحساب</title>\n" .
                 (function(){
                     $svg=__DIR__ . '/../assets/icons/favicon.svg';
                     if (file_exists($svg)) {
                         $v=@filemtime($svg) ?: time();
                         return "    <link rel=\\\"icon\\\" type=\\\"image/svg+xml\\\" href=\\\"../assets/icons/favicon.svg?v={$v}\\\">\\n";
                     }
                     $p=__DIR__ . '/../assets/icons/favicon.png';
                     if (file_exists($p)) {
                         $v=@filemtime($p) ?: time();
                         return "    <link rel=\\\"icon\\\" type=\\\"image/png\\\" href=\\\"../assets/icons/favicon.png?v={$v}\\\">\\n    <link rel=\\\"shortcut icon\\\" type=\\\"image/png\\\" href=\\\"../assets/icons/favicon.png?v={$v}\\\">\\n";
                     }
                     return '';
                 })() .
                 "    <link href=\"https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css\" rel=\"stylesheet\">\n" .
                 "    <link href=\"https://fonts.googleapis.com/css2?family=Tajawal:wght@400;700&display=swap\" rel=\"stylesheet\">\n" .
                 "    <style>body{background:#eef1f5;font-family:'Tajawal',sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px}.card{border-radius:16px;box-shadow:0 10px 30px rgba(0,0,0,.05)}.summary-item{display:flex;justify-content:space-between;padding:10px 0;border-bottom:1px solid #f1f3f5}.summary-item:last-child{border-bottom:none}.summary-label{color:#6b7280}.summary-value{font-weight:700;color:#111827}</style>\n" .
                 "</head>\n" .
                 "<body>\n" .
                 "  <div class=\"container\" style=\"max-width:680px;\">\n" .
                 "    <div class=\"card p-4 p-md-5\">\n" .
                 "      <h2 class=\"mb-2 text-success\">تم إنشاء الحساب بنجاح</h2>\n" .
                 "      <p class=\"text-muted mb-4\">يمكنك مراجعة تفاصيل اشتراكك أدناه. احتفِظ بالكود لاستخدامه عند تسجيل الدخول. اسم المستخدم الافتراضي لصاحب الحساب هو <strong>admin</strong> ويمكن إضافة مستخدمين آخرين بأسماء مختلفة.</p>\n" .
                 "      <div class=\"summary-item\"><span class=\"summary-label\">الاسم</span><span class=\"summary-value\">{$safeName}</span></div>\n" .
                 "      <div class=\"summary-item\"><span class=\"summary-label\">رقم الهاتف</span><span class=\"summary-value\">{$safePhone}</span></div>\n" .
                 "      <div class=\"summary-item\"><span class=\"summary-label\">كود العميل</span><span class=\"summary-value\">{$safeCode}</span></div>\n" .
                 "      <div class=\"summary-item\"><span class=\"summary-label\">اسم المستخدم الافتراضي لصاحب الحساب</span><span class=\"summary-value\">admin</span></div>\n" .
                 "      <div class=\"summary-item\"><span class=\"summary-label\">بداية الاشتراك</span><span class=\"summary-value\">{$safeStart}</span></div>\n" .
                 "      <div class=\"summary-item\"><span class=\"summary-label\">نهاية الاشتراك</span><span class=\"summary-value\">{$safeEnd}</span></div>\n" .
                 "      <div class=\"summary-item\"><span class=\"summary-label\">مدة الاشتراك</span><span class=\"summary-value\">{$totalDays} يوم</span></div>\n" .
                 "      <div class=\"summary-item\"><span class=\"summary-label\">المتبقي</span><span class=\"summary-value\">{$remainingDays} يوم</span></div>\n" .
                 "      <div class=\"d-grid gap-2 mt-4\">\n" .
                 "        <a href=\"../index.php\" class=\"btn btn-primary btn-lg\">الذهاب إلى صفحة تسجيل الدخول</a>\n" .
                 "      </div>\n" .
                 "    </div>\n" .
                 "  </div>\n" .
                 "</body>\n" .
                 "</html>";
            exit();
        } else {
            $_SESSION['error_message'] = "خطأ في تسجيل الحساب: " . $insert_stmt->error;
            $insert_stmt->close();
        }
    }
    // أغلق الاتصال فقط بعد الانتهاء من جميع عمليات قاعدة البيانات
    $conn->close();
}

// توليد كود عميل جديد في كل مرة يتم فيها تحميل الصفحة
$clientCode = generateUniqueClientCode($conn);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إنشاء حساب جديد</title>
    <?php if (file_exists(__DIR__ . '/../assets/icons/favicon.svg')): ?>
        <link rel="icon" type="image/svg+xml" href="../assets/icons/favicon.svg">
    <?php elseif (file_exists(__DIR__ . '/../assets/icons/favicon.png')): ?>
        <link rel="icon" type="image/png" href="../assets/icons/favicon.png">
    <?php endif; ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --brand-primary: #0f766e;
            --brand-accent: #0ea5e9;
            --brand-ink: #0f172a;
            --brand-muted: #64748b;
            --surface: #ffffff;
            --surface-soft: #f8fafc;
            --edge: #dbe4ee;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: 'Tajawal', sans-serif;
            min-height: 100vh;
            margin: 0;
            padding: 24px;
            background:
                radial-gradient(800px 400px at 10% 0%, rgba(14, 165, 233, 0.16), transparent 60%),
                radial-gradient(700px 320px at 90% 10%, rgba(15, 118, 110, 0.14), transparent 55%),
                linear-gradient(165deg, #f8fafc 0%, #edf2f7 52%, #f8fafc 100%);
            color: var(--brand-ink);
        }

        .register-page {
            width: min(1120px, 100%);
            margin: 0 auto;
            display: grid;
            grid-template-columns: minmax(0, 0.9fr) minmax(0, 1.1fr);
            gap: 22px;
            align-items: stretch;
        }

        .register-showcase {
            position: relative;
            border-radius: 26px;
            padding: 30px 26px;
            overflow: hidden;
            color: #ffffff;
            background: linear-gradient(145deg, #0f172a 0%, #0f766e 55%, #0ea5e9 100%);
            box-shadow: 0 24px 55px rgba(15, 23, 42, 0.28);
            display: grid;
            gap: 16px;
            min-height: 620px;
        }

        .register-showcase::before,
        .register-showcase::after {
            content: '';
            position: absolute;
            border-radius: 999px;
            pointer-events: none;
            opacity: .45;
        }

        .register-showcase::before {
            width: 260px;
            height: 260px;
            top: -140px;
            right: -70px;
            background: radial-gradient(circle, rgba(255, 255, 255, .9) 0%, rgba(255, 255, 255, 0) 72%);
        }

        .register-showcase::after {
            width: 220px;
            height: 220px;
            bottom: -110px;
            left: -80px;
            background: radial-gradient(circle, rgba(255, 255, 255, .76) 0%, rgba(255, 255, 255, 0) 70%);
        }

        .showcase-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            align-self: start;
            width: max-content;
            padding: 8px 14px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 700;
            background: rgba(255, 255, 255, .18);
            border: 1px solid rgba(255, 255, 255, .24);
        }

        .showcase-title {
            margin: 4px 0 0;
            font-size: clamp(28px, 3.6vw, 40px);
            line-height: 1.15;
            font-weight: 700;
        }

        .showcase-text {
            margin: 0;
            font-size: 15px;
            line-height: 1.8;
            color: rgba(255, 255, 255, .92);
            max-width: 38ch;
        }

        .showcase-features {
            list-style: none;
            padding: 0;
            margin: 8px 0 0;
            display: grid;
            gap: 10px;
        }

        .showcase-features li {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 11px 14px;
            border-radius: 14px;
            background: rgba(255, 255, 255, .14);
            border: 1px solid rgba(255, 255, 255, .2);
            font-size: 14px;
        }

        .showcase-features .icon {
            width: 30px;
            height: 30px;
            border-radius: 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: rgba(255, 255, 255, .24);
        }

        .showcase-footer {
            margin-top: auto;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
        }

        .showcase-footer .chip {
            padding: 8px 14px;
            border-radius: 999px;
            font-size: 13px;
            background: rgba(255, 255, 255, .16);
        }

        .register-form-shell {
            border-radius: 26px;
            background: var(--surface);
            border: 1px solid var(--edge);
            box-shadow: 0 20px 45px rgba(15, 23, 42, 0.12);
            padding: 34px 30px;
        }

        .section-title {
            margin-bottom: 20px;
        }

        .section-kicker {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 12px;
            border-radius: 999px;
            font-size: 12px;
            color: #0369a1;
            background: rgba(14, 165, 233, .12);
        }

        .section-title h2 {
            margin: 12px 0 8px;
            font-weight: 700;
            font-size: 34px;
            color: var(--brand-ink);
        }

        .section-subtitle {
            margin: 0;
            font-size: 14px;
            color: var(--brand-muted);
            line-height: 1.7;
        }

        .client-code-display {
            border-radius: 18px;
            margin-bottom: 16px;
            padding: 16px 18px;
            background: linear-gradient(120deg, rgba(14, 165, 233, 0.13), rgba(15, 118, 110, 0.14));
            border: 1px solid rgba(15, 118, 110, 0.2);
            text-align: center;
        }

        .client-code-display p {
            margin: 0 0 8px;
            font-size: 13px;
            color: #0f172a;
        }

        .client-code-display .code {
            font-weight: 700;
            font-size: clamp(28px, 5vw, 38px);
            letter-spacing: 3px;
            color: #0f766e;
            line-height: 1;
        }

        .code-actions {
            margin-top: 10px;
            display: flex;
            justify-content: center;
        }

        .code-copy-btn {
            border: 1px solid rgba(15, 118, 110, .24);
            background: rgba(255, 255, 255, .7);
            color: #0f766e;
            font-size: 12px;
            border-radius: 999px;
            padding: 6px 12px;
            cursor: pointer;
        }

        .code-copy-btn:hover {
            background: #ffffff;
        }

        .step-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 16px;
        }

        .step-chips span {
            font-size: 12px;
            color: #334155;
            padding: 6px 10px;
            border-radius: 999px;
            background: var(--surface-soft);
            border: 1px solid #e2e8f0;
        }

        .register-form .form-label {
            font-size: 13px;
            font-weight: 700;
            color: #334155;
            margin-bottom: 6px;
        }

        .register-form .input-group-text {
            background: #f8fafc;
            border-color: #dbe4ee;
            color: #0f766e;
        }

        .register-form .input-group .btn {
            border-color: #dbe4ee;
            background: #f8fafc;
            color: #0f766e;
            font-weight: 700;
            min-width: 72px;
        }

        .register-form .input-group .btn:hover {
            background: #f1f5f9;
            color: #0f172a;
        }

        .register-form .form-control {
            border-color: #dbe4ee;
            padding: 11px 12px;
            border-radius: 10px;
        }

        .register-form .form-control:focus {
            border-color: #0ea5e9;
            box-shadow: 0 0 0 0.22rem rgba(14, 165, 233, .16);
        }

        .password-meter {
            margin-top: 8px;
        }

        .password-meter-track {
            width: 100%;
            height: 7px;
            border-radius: 999px;
            background: #e2e8f0;
            overflow: hidden;
        }

        .password-meter-bar {
            height: 100%;
            width: 0;
            border-radius: inherit;
            background: #ef4444;
            transition: width .2s ease, background-color .2s ease;
        }

        .password-meter-text {
            margin-top: 5px;
            font-size: 12px;
            color: var(--brand-muted);
        }

        .submit-row {
            display: grid;
            gap: 8px;
            margin-top: 4px;
        }

        .btn-create {
            border: none;
            border-radius: 12px;
            padding: 12px 14px;
            font-weight: 700;
            font-size: 16px;
            color: #fff;
            background: linear-gradient(120deg, var(--brand-primary), var(--brand-accent));
            box-shadow: 0 14px 30px rgba(14, 116, 144, .2);
        }

        .btn-create:hover {
            filter: brightness(1.02);
            color: #fff;
        }

        .login-link {
            text-align: center;
            font-size: 13px;
            color: #475569;
        }

        .login-link a {
            color: #0369a1;
            text-decoration: none;
            font-weight: 700;
        }

        .alert {
            border-radius: 12px;
            font-size: 14px;
        }

        @media (max-width: 980px) {
            body {
                padding: 12px;
            }

            .register-page {
                grid-template-columns: 1fr;
                gap: 14px;
            }

            .register-showcase {
                min-height: auto;
                padding: 22px 18px;
                border-radius: 20px;
            }

            .register-form-shell {
                border-radius: 20px;
                padding: 22px 18px;
            }

            .section-title h2 {
                font-size: 28px;
            }

            .showcase-title {
                font-size: 28px;
            }
        }

        @media (max-width: 575px) {
            .register-form .input-group .btn {
                padding-inline: 10px;
                font-size: 13px;
            }
        }
    </style>
</head>
<body>
<main class="register-page">
    <section class="register-showcase">
        <span class="showcase-badge">🚀 تجربة كاملة لمدة 15 يوم</span>
        <h1 class="showcase-title">ابدأ نظامك المالي خلال دقائق</h1>
        <p class="showcase-text">
            أنشئ حسابك الجديد واربط المبيعات والمشتريات والصناديق في لوحة واحدة واضحة.
            كل شيء جاهز لتبدأ اليوم بدون خطوات معقدة.
        </p>
        <ul class="showcase-features">
            <li><span class="icon">📊</span> تقارير يومية واضحة لحركة البيع والشراء</li>
            <li><span class="icon">🔐</span> حماية قوية لبياناتك وبيانات العملاء</li>
            <li><span class="icon">⚡</span> واجهة سريعة تعمل من الموبايل والكمبيوتر</li>
            <li><span class="icon">💼</span> إدارة عميل، مورد، مخزون وصندوق من مكان واحد</li>
        </ul>
        <div class="showcase-footer">
            <span class="chip">⏱️ إعداد سريع</span>
            <span class="chip">📱 متجاوب بالكامل</span>
            <span class="chip">🧩 مناسب للتوسع</span>
        </div>
    </section>

    <section class="register-form-shell">
        <div class="section-title">
            <span class="section-kicker">✨ إنشاء حساب جديد</span>
            <h2>انطلق الآن</h2>
            <p class="section-subtitle">
                أدخل البيانات التالية مرة واحدة فقط، وبعدها سجّل الدخول بكود العميل مباشرة.
                اسم المستخدم الافتراضي لصاحب الحساب: <strong>admin</strong>، ويمكن إضافة مدراء/مستخدمين آخرين بأسماء مختلفة من الإعدادات.
            </p>
        </div>

        <?php
        // عرض رسائل الخطأ
        if (isset($_SESSION['error_message'])) {
            echo '<div class="alert alert-danger">' . $_SESSION['error_message'] . '</div>';
            unset($_SESSION['error_message']); // حذف الرسالة بعد عرضها
        }
        // عرض رسائل النجاح (إذا لم يتم إعادة التوجيه)
        if (isset($_SESSION['success_message'])) {
            echo '<div class="alert alert-success">' . $_SESSION['success_message'] . '</div>';
            unset($_SESSION['success_message']);
        }
        ?>

        <div class="client-code-display">
            <p>🔑 كود العميل الخاص بك (احتفظ به لتسجيل الدخول)</p>
            <div class="code" id="client_code"><?php echo $clientCode; ?></div>
            <div class="code-actions">
                <button type="button" class="code-copy-btn" id="copyClientCode">نسخ الكود</button>
            </div>
        </div>

        <div class="alert alert-info mb-3">
            👤 الحساب الأساسي يدخل بـ <strong>admin</strong>، وأي مدير/موظف آخر يدخل باسم المستخدم الخاص به.
        </div>

        <div class="step-chips">
            <span>1) أدخل بياناتك</span>
            <span>2) احفظ كود العميل</span>
            <span>3) ابدأ الاستخدام</span>
        </div>

        <form action="" method="post" class="register-form">
            <input type="hidden" name="client_code" value="<?php echo $clientCode; ?>">
            <div class="mb-3">
                <label for="customer_name_ar" class="form-label">اسم العميل (بالعربية)</label>
                <div class="input-group">
                    <span class="input-group-text">👤</span>
                    <input type="text" class="form-control" id="customer_name_ar" name="customer_name_ar" placeholder="اكتب اسم العميل بالعربية" required>
                </div>
            </div>
            <div class="mb-3">
                <label for="company_name" class="form-label">اسم الشركة</label>
                <div class="input-group">
                    <span class="input-group-text">🏢</span>
                    <input type="text" class="form-control" id="company_name" name="company_name" placeholder="اكتب اسم الشركة" required>
                </div>
            </div>
            <div class="mb-3">
                <label for="phone_number" class="form-label">رقم الموبايل</label>
                <div class="input-group">
                    <span class="input-group-text">📱</span>
                    <input type="tel" class="form-control" id="phone_number" name="phone_number" placeholder="01xxxxxxxxx" required>
                </div>
            </div>
            <div class="mb-3">
                <label for="password" class="form-label">كلمة السر</label>
                <div class="input-group">
                    <span class="input-group-text">🔒</span>
                    <input type="password" class="form-control" id="password" name="password" required>
                    <button class="btn" type="button" id="togglePassword">إظهار</button>
                </div>
                <div class="password-meter" aria-hidden="true">
                    <div class="password-meter-track">
                        <div class="password-meter-bar" id="passwordMeterBar"></div>
                    </div>
                    <div class="password-meter-text" id="passwordMeterText">قوة كلمة المرور: غير محددة</div>
                </div>
            </div>
            <div class="mb-3">
                <label for="password_confirm" class="form-label">تأكيد كلمة السر</label>
                <div class="input-group">
                    <span class="input-group-text">✅</span>
                    <input type="password" class="form-control" id="password_confirm" name="password_confirm" required>
                    <button class="btn" type="button" id="togglePasswordConfirm">إظهار</button>
                </div>
            </div>
            <div class="submit-row">
                <button type="submit" class="btn btn-create">إنشاء الحساب</button>
                <div class="login-link">لديك حساب بالفعل؟ <a href="../index.php">سجل الدخول من هنا</a></div>
            </div>
        </form>
    </section>
</main>

<script>
    (function () {
        const togglePassword = document.getElementById('togglePassword');
        const password = document.getElementById('password');
        const togglePasswordConfirm = document.getElementById('togglePasswordConfirm');
        const passwordConfirm = document.getElementById('password_confirm');
        const copyClientCode = document.getElementById('copyClientCode');
        const clientCodeNode = document.getElementById('client_code');
        const meterBar = document.getElementById('passwordMeterBar');
        const meterText = document.getElementById('passwordMeterText');

        if (togglePassword && password) {
            togglePassword.addEventListener('click', function () {
                const type = password.getAttribute('type') === 'password' ? 'text' : 'password';
                password.setAttribute('type', type);
                this.textContent = type === 'password' ? 'إظهار' : 'إخفاء';
            });
        }

        if (togglePasswordConfirm && passwordConfirm) {
            togglePasswordConfirm.addEventListener('click', function () {
                const type = passwordConfirm.getAttribute('type') === 'password' ? 'text' : 'password';
                passwordConfirm.setAttribute('type', type);
                this.textContent = type === 'password' ? 'إظهار' : 'إخفاء';
            });
        }

        if (copyClientCode && clientCodeNode) {
            copyClientCode.addEventListener('click', function () {
                const codeValue = clientCodeNode.textContent.trim();
                if (!codeValue) return;

                navigator.clipboard.writeText(codeValue).then(() => {
                    this.textContent = 'تم النسخ ✅';
                    setTimeout(() => {
                        this.textContent = 'نسخ الكود';
                    }, 1400);
                }).catch(() => {
                    this.textContent = 'تعذر النسخ';
                    setTimeout(() => {
                        this.textContent = 'نسخ الكود';
                    }, 1400);
                });
            });
        }

        function evaluatePasswordStrength(value) {
            if (!value) {
                return { width: 0, color: '#e2e8f0', label: 'قوة كلمة المرور: غير محددة' };
            }

            let score = 0;
            if (value.length >= 8) score++;
            if (/[A-Z]/.test(value) || /[\u0600-\u06FF]/.test(value)) score++;
            if (/[0-9]/.test(value)) score++;
            if (/[^A-Za-z0-9\u0600-\u06FF]/.test(value)) score++;

            const levels = [
                { width: 20, color: '#ef4444', label: 'قوة كلمة المرور: ضعيفة جدا' },
                { width: 40, color: '#f97316', label: 'قوة كلمة المرور: ضعيفة' },
                { width: 65, color: '#eab308', label: 'قوة كلمة المرور: متوسطة' },
                { width: 85, color: '#22c55e', label: 'قوة كلمة المرور: قوية' },
                { width: 100, color: '#16a34a', label: 'قوة كلمة المرور: قوية جدا' }
            ];

            return levels[score];
        }

        if (password && meterBar && meterText) {
            password.addEventListener('input', function () {
                const state = evaluatePasswordStrength(this.value);
                meterBar.style.width = state.width + '%';
                meterBar.style.backgroundColor = state.color;
                meterText.textContent = state.label;
            });
        }
    })();
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
