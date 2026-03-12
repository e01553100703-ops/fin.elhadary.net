<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/helpers.php';

require_login(['admin']);

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

if (!function_exists('settings_dump_database')) {
    function settings_dump_database(PDO $db): string
    {
        $dbName = $GLOBALS['config']['db_name'] ?? '';
        $timestamp = date('Y-m-d H:i:s');
        $dump = "-- Backup for database: {$dbName}\n-- Generated at: {$timestamp}\n\n";
        $dump .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

        $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $createStmt = $db->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_ASSOC);
            $createSql = '';
            if ($createStmt) {
                $createSql = $createStmt['Create Table'] ?? (array_values($createStmt)[1] ?? '');
            }
            $dump .= "-- Structure for table `{$table}`\n";
            $dump .= "DROP TABLE IF EXISTS `{$table}`;\n";
            $dump .= $createSql . ";\n\n";

            $rows = $db->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) {
                continue;
            }
            $dump .= "-- Data for table `{$table}`\n";
            $columns = array_keys($rows[0]);
            $columnList = '`' . implode('`,`', $columns) . '`';
            foreach (array_chunk($rows, 100) as $chunk) {
                $values = [];
                foreach ($chunk as $row) {
                    $valueParts = [];
                    foreach ($columns as $col) {
                        $val = $row[$col];
                        if ($val === null) {
                            $valueParts[] = 'NULL';
                        } else {
                            $valueParts[] = $db->quote($val);
                        }
                    }
                    $values[] = '(' . implode(',', $valueParts) . ')';
                }
                $dump .= "INSERT INTO `{$table}` ({$columnList}) VALUES\n" . implode(",\n", $values) . ";\n\n";
            }
        }

        $dump .= "SET FOREIGN_KEY_CHECKS=1;\n";
        return $dump;
    }
}

if (!function_exists('settings_restore_database')) {
    function settings_restore_database(PDO $db, string $sql): void
    {
        $statements = preg_split('/;(?=\s*[\r\n]|$)/', $sql);
        try {
            $db->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach ($statements as $statement) {
                $statement = trim($statement);
                if ($statement === '') {
                    continue;
                }
                $db->exec($statement);
            }
            $db->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (Throwable $e) {
            try {
                $db->exec('SET FOREIGN_KEY_CHECKS=1');
            } catch (Throwable $inner) {
                // ignore restore of FK state failure
            }
            throw $e;
        }
    }
}

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة.');
        redirect('settings.php');
    }

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'download_backup':
                $sqlDump = settings_dump_database($db);
                $fileName = 'backup-' . date('Ymd-His') . '.sql';
                header('Content-Type: application/sql');
                header('Content-Disposition: attachment; filename="' . $fileName . '"');
                header('Content-Length: ' . strlen($sqlDump));
                echo $sqlDump;
                exit;

            case 'restore_backup':
                if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('يرجى اختيار ملف النسخة الاحتياطية.');
                }
                $sizeLimit = 5 * 1024 * 1024; // 5MB
                if ($_FILES['backup_file']['size'] > $sizeLimit) {
                    throw new RuntimeException('حجم الملف يتجاوز الحد المسموح (5 ميجابايت).');
                }
                $content = file_get_contents($_FILES['backup_file']['tmp_name']);
                if ($content === false || trim($content) === '') {
                    throw new RuntimeException('ملف النسخة الاحتياطية فارغ أو غير صالح.');
                }
                settings_restore_database($db, $content);
                log_action($user['id'], 'restore', 'database', null);
                set_flash('success', 'تم استعادة النسخة الاحتياطية بنجاح.');
                break;

            case 'change_password':
                $newPassword = $_POST['new_password'] ?? '';
                $confirmPassword = $_POST['confirm_password'] ?? '';

                if ($newPassword === '' || $confirmPassword === '') {
                    throw new RuntimeException('يرجى إدخال كلمة المرور الجديدة وتأكيدها.');
                }

                if ($newPassword !== $confirmPassword) {
                    throw new RuntimeException('كلمتا المرور غير متطابقتين.');
                }

                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
                $updateStmt = $db->prepare('UPDATE users SET password = :password WHERE id = :id');
                $updateStmt->execute([':password' => $hashedPassword, ':id' => $user['id']]);

                log_action($user['id'], 'update', 'user_password', $user['id']);
                set_flash('success', 'تم تغيير كلمة المرور بنجاح.');
                break;

            case 'create_user':
                $username = strtolower(trim($_POST['username'] ?? ''));
                $fullName = trim($_POST['full_name'] ?? '');
                $password = $_POST['password'] ?? '';
                $role = $_POST['role'] ?? 'sales';

                if ($username === '' || $fullName === '' || $password === '') {
                    throw new RuntimeException('يرجى تعبئة جميع الحقول المطلوبة لإنشاء المستخدم.');
                }

                if (!in_array($role, ['admin', 'sales'], true)) {
                    $role = 'sales';
                }

                $checkStmt = $db->prepare('SELECT COUNT(*) FROM users WHERE username = :username');
                $checkStmt->execute([':username' => $username]);
                if ($checkStmt->fetchColumn() > 0) {
                    throw new RuntimeException('اسم المستخدم مستخدم مسبقاً.');
                }

                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $createStmt = $db->prepare('INSERT INTO users (username, full_name, password, role) VALUES (:username, :full_name, :password, :role)');
                $createStmt->execute([
                    ':username' => $username,
                    ':full_name' => $fullName,
                    ':password' => $hashedPassword,
                    ':role' => $role
                ]);

                $newUserId = (int) $db->lastInsertId();

                if ($newUserId > 0 && $role !== 'admin' && !empty(DEFAULT_ROLE_PERMISSIONS[$role])) {
                    $insertPermissionStmt = $db->prepare('INSERT INTO user_permissions (user_id, permission) VALUES (:user_id, :permission)');
                    foreach (DEFAULT_ROLE_PERMISSIONS[$role] as $permission) {
                        $insertPermissionStmt->execute([
                            ':user_id' => $newUserId,
                            ':permission' => $permission
                        ]);
                    }
                }

                log_action($user['id'], 'create', 'user', $newUserId, ['role' => $role]);
                set_flash('success', 'تم إنشاء المستخدم بنجاح.');
                break;

            case 'update_user':
                $targetUserId = (int) ($_POST['user_id'] ?? 0);
                $username = strtolower(trim($_POST['username'] ?? ''));
                $fullName = trim($_POST['full_name'] ?? '');
                $role = $_POST['role'] ?? 'sales';

                if ($targetUserId <= 0 || $username === '' || $fullName === '') {
                    throw new RuntimeException('بيانات المستخدم غير صالحة.');
                }
                if (!in_array($role, ['admin', 'sales'], true)) {
                    $role = 'sales';
                }

                $checkStmt = $db->prepare('SELECT COUNT(*) FROM users WHERE username = :username AND id != :id');
                $checkStmt->execute([':username' => $username, ':id' => $targetUserId]);
                if ($checkStmt->fetchColumn() > 0) {
                    throw new RuntimeException('اسم المستخدم المحدد مستخدم مسبقاً.');
                }

                $updateStmt = $db->prepare('UPDATE users SET username = :username, full_name = :full_name, role = :role WHERE id = :id');
                $updateStmt->execute([
                    ':username' => $username,
                    ':full_name' => $fullName,
                    ':role' => $role,
                    ':id' => $targetUserId
                ]);

                log_action($user['id'], 'update', 'user', $targetUserId, ['username' => $username, 'role' => $role]);
                set_flash('success', 'تم تحديث بيانات المستخدم بنجاح.');
                break;

            case 'delete_user':
                $targetUserId = (int) ($_POST['user_id'] ?? 0);
                if ($targetUserId <= 0 || $targetUserId === $user['id']) {
                    throw new RuntimeException('لا يمكن حذف هذا المستخدم.');
                }

                // Check for related records before deleting
                $relatedChecks = [
                    'sales' => 'فواتير بيع',
                    'purchase_orders' => 'فواتير شراء',
                    'expenses' => 'مصاريف',
                    'cash_transactions' => 'حركات نقدية'
                ];

                foreach ($relatedChecks as $table => $label) {
                    $stmt = $db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE user_id = :user_id");
                    $stmt->execute([':user_id' => $targetUserId]);
                    if ($stmt->fetchColumn() > 0) {
                        throw new RuntimeException("لا يمكن حذف المستخدم لارتباطه بسجلات {$label}.");
                    }
                }

                $db->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $targetUserId]);
                log_action($user['id'], 'delete', 'user', $targetUserId);
                set_flash('success', 'تم حذف المستخدم بنجاح.');
                break;

            case 'reset_password':
                $targetUserId = (int) ($_POST['user_id'] ?? 0);
                $newPassword = $_POST['new_password'] ?? '';
                $confirmPassword = $_POST['confirm_password'] ?? '';

                if ($targetUserId <= 0) {
                    throw new RuntimeException('المستخدم المحدد غير موجود.');
                }

                if ($newPassword === '' || $confirmPassword === '') {
                    throw new RuntimeException('يرجى إدخال كلمة المرور الجديدة.');
                }

                if ($newPassword !== $confirmPassword) {
                    throw new RuntimeException('كلمتا المرور غير متطابقتين.');
                }

                if ($targetUserId === $user['id']) {
                    throw new RuntimeException('استخدم نموذج تغيير كلمة المرور الخاصة بك.');
                }

                $userStmt = $db->prepare('SELECT id, role FROM users WHERE id = :id');
                $userStmt->execute([':id' => $targetUserId]);
                $targetUser = $userStmt->fetch();

                if (!$targetUser) {
                    throw new RuntimeException('المستخدم المحدد غير موجود.');
                }

                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
                $resetStmt = $db->prepare('UPDATE users SET password = :password WHERE id = :id');
                $resetStmt->execute([':password' => $hashedPassword, ':id' => $targetUserId]);

                log_action($user['id'], 'update', 'user_password', $targetUserId);
                set_flash('success', 'تم تحديث كلمة المرور للمستخدم المحدد.');
                break;

            case 'update_permissions':
                $targetUserId = (int) ($_POST['user_id'] ?? 0);
                $submitted = $_POST['permissions'] ?? [];

                if ($targetUserId <= 0) {
                    throw new RuntimeException('المستخدم المحدد غير موجود.');
                }

                $userStmt = $db->prepare('SELECT id, username, role FROM users WHERE id = :id');
                $userStmt->execute([':id' => $targetUserId]);
                $targetUser = $userStmt->fetch();

                if (!$targetUser) {
                    throw new RuntimeException('المستخدم المحدد غير موجود.');
                }

                $allowedPermissions = array_keys(AVAILABLE_PERMISSIONS);
                $selectedPermissions = [];
                if (is_array($submitted)) {
                    foreach ($submitted as $perm) {
                        $perm = (string) $perm;
                        if (in_array($perm, $allowedPermissions, true)) {
                            $selectedPermissions[] = $perm;
                        }
                    }
                }
                $selectedPermissions = array_values(array_unique($selectedPermissions));

                $deleteStmt = $db->prepare('DELETE FROM user_permissions WHERE user_id = :id');
                $deleteStmt->execute([':id' => $targetUserId]);

                if ($targetUser['role'] !== 'admin' && $selectedPermissions) {
                    $insertStmt = $db->prepare('INSERT INTO user_permissions (user_id, permission) VALUES (:user_id, :permission)');
                    foreach ($selectedPermissions as $permission) {
                        $insertStmt->execute([
                            ':user_id' => $targetUserId,
                            ':permission' => $permission
                        ]);
                    }
                }

                refresh_user_permissions($targetUserId);
                log_action($user['id'], 'update', 'user_permissions', $targetUserId, ['permissions' => $selectedPermissions]);
                set_flash('success', 'تم تحديث صلاحيات المستخدم بنجاح.');
                break;

            case 'reset_data':
                // Destructive: require admin password to proceed
                $adminPassword = $_POST['admin_password'] ?? '';
                if ($adminPassword === '') {
                    throw new RuntimeException('يرجى إدخال كلمة المرور للتأكيد.');
                }

                $stmt = $db->prepare('SELECT password FROM users WHERE id = :id');
                $stmt->execute([':id' => $user['id']]);
                $storedPassword = $stmt->fetchColumn();
                if (!$storedPassword || !password_verify($adminPassword, $storedPassword)) {
                    throw new RuntimeException('كلمة المرور غير صحيحة. لا يمكن المتابعة.');
                }

                // List of tables to clear (keep users and user_permissions intact)
                $tablesToClear = [
                    'sale_items', 'sales',
                    'purchase_items', 'purchase_orders',
                    'expenses', 'cash_transactions', 'client_payments',
                    'products', 'clients', 'suppliers', 'warehouses', 'cash_accounts'
                ];

                $db->beginTransaction();
                try {
                    // Temporarily disable foreign key checks for safe truncation
                    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
                    foreach ($tablesToClear as $t) {
                        $db->exec("DELETE FROM `" . $t . "`");
                    }
                    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
                    $db->commit();
                } catch (Throwable $e) {
                    $db->rollBack();
                    throw $e;
                }

                log_action($user['id'], 'reset', 'data', null);
                set_flash('success', 'تم إعادة تهيئة البيانات بنجاح. يرجى مراجعة إعدادات الحسابات والمخازن إذا لزم الأمر.');
                break;

                // theme selection removed: site uses single dark-mode style

            case 'save_printing':
                // Gather and persist printing settings
                $companyName = trim($_POST['company_name'] ?? '');
                $companyPhone = trim($_POST['company_phone'] ?? '');
                $companyAddress = trim($_POST['company_address'] ?? '');

                $showName = isset($_POST['print_show_company_name']);
                $showPhone = isset($_POST['print_show_company_phone']);
                $showAddress = isset($_POST['print_show_company_address']);
                $showThanks = isset($_POST['print_show_thanks']);

                // (Removed) Receipt barcode settings — not used on receipts

                set_app_setting('company_name', $companyName);
                set_app_setting('company_phone', $companyPhone);
                set_app_setting('company_address', $companyAddress);
                set_app_setting('print_show_company_name', $showName);
                set_app_setting('print_show_company_phone', $showPhone);
                set_app_setting('print_show_company_address', $showAddress);
                set_app_setting('print_show_thanks', $showThanks);

                // Extended general printing settings
                $printLogoUrl = trim($_POST['print_logo_url'] ?? '');
                $printDefaultMode = $_POST['print_default_mode'] ?? 'a4';
                if ($printDefaultMode !== 'thermal') { $printDefaultMode = 'a4'; }
                $printCopies = (int) ($_POST['print_copies'] ?? 1);
                if ($printCopies < 1) $printCopies = 1; if ($printCopies > 5) $printCopies = 5;
                $printPageMargin = (int) ($_POST['print_page_margin_mm'] ?? 10);
                if ($printPageMargin < 0) $printPageMargin = 0; if ($printPageMargin > 25) $printPageMargin = 25;
                $printThermalWidth = (int) ($_POST['print_thermal_width_mm'] ?? 80);
                if ($printThermalWidth < 48) $printThermalWidth = 48; if ($printThermalWidth > 90) $printThermalWidth = 90;
                $printAuto = isset($_POST['print_autoprint']);

                set_app_setting('print_logo_url', $printLogoUrl);
                set_app_setting('print_default_mode', $printDefaultMode);
                set_app_setting('print_copies', $printCopies);
                set_app_setting('print_page_margin_mm', $printPageMargin);
                set_app_setting('print_thermal_width_mm', $printThermalWidth);
                set_app_setting('print_autoprint', $printAuto);

                // (Removed) No saving for receipt barcode settings

                // Product barcode label settings
                $labelShowCompany = isset($_POST['label_show_company_name']);
                $labelShowName = isset($_POST['label_show_product_name']);
                $labelShowSku = isset($_POST['label_show_sku']);
                $labelShowPrice = isset($_POST['label_show_price']);
                $labelPricePrefix = trim($_POST['label_price_prefix'] ?? 'السعر:');
                $labelCurrency = trim($_POST['label_currency'] ?? 'ج.م');
                $labelW = (int) ($_POST['label_default_w_mm'] ?? 40);
                $labelH = (int) ($_POST['label_default_h_mm'] ?? 30);
                $labelBh = (int) ($_POST['label_default_barcode_h_mm'] ?? 20);
                $labelCopies = (int) ($_POST['label_default_copies'] ?? 1);
                if ($labelW < 20) $labelW = 20; if ($labelW > 100) $labelW = 100;
                if ($labelH < 15) $labelH = 15; if ($labelH > 100) $labelH = 100;
                if ($labelBh < 10) $labelBh = 10; if ($labelBh > 80) $labelBh = 80;
                if ($labelCopies < 1) $labelCopies = 1; if ($labelCopies > 60) $labelCopies = 60;

                set_app_setting('label_show_company_name', $labelShowCompany);
                set_app_setting('label_show_product_name', $labelShowName);
                set_app_setting('label_show_sku', $labelShowSku);
                set_app_setting('label_show_price', $labelShowPrice);
                set_app_setting('label_price_prefix', $labelPricePrefix);
                set_app_setting('label_currency', $labelCurrency);
                set_app_setting('label_default_w_mm', $labelW);
                set_app_setting('label_default_h_mm', $labelH);
                set_app_setting('label_default_barcode_h_mm', $labelBh);
                set_app_setting('label_default_copies', $labelCopies);

                set_flash('success', 'تم حفظ إعدادات الطباعة بنجاح.');
                break;

            default:
                set_flash('error', 'إجراء غير معروف.');
        }
    } catch (RuntimeException $e) {
        set_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }
        set_flash('error', 'حدث خطأ غير متوقع: ' . $e->getMessage());
    }

    $tab = $_GET['tab'] ?? 'account';
    redirect('settings.php?tab=' . urlencode($tab));
}

$usersStmt = $db->query('SELECT id, username, full_name, role, created_at FROM users ORDER BY role ASC, full_name ASC');
$users = $usersStmt->fetchAll();
$userPermissionsMap = [];
$permissionsRows = $db->query('SELECT user_id, permission FROM user_permissions ORDER BY permission ASC')->fetchAll();
foreach ($permissionsRows as $row) {
    $userPermissionsMap[(int) $row['user_id']][] = $row['permission'];
}

$pageTitle = 'الإعدادات';
$headerTitle = 'إعدادات النظام';
$headerSubtitle = 'إدارة النظام: الحساب، المستخدمون، والصلاحيات.';
$activePage = 'settings';

include __DIR__ . '/includes/layout-start.php';
?>

<nav class="settings-nav">
    <?php
        $tab = $_GET['tab'] ?? 'account';
        $tabs = [
            'account' => 'حسابي',
            'users' => 'المستخدمون',
            'permissions' => 'الصلاحيات',
            'backup' => 'النسخ الاحتياطي',
            'maintenance' => 'صيانة',
            'printing' => 'الطباعة'
        ];
        foreach ($tabs as $key => $label):
    ?>
        <a href="?tab=<?= $key; ?>" class="<?= $tab === $key ? 'active' : ''; ?>"><?= $label; ?></a>
    <?php endforeach; ?>
</nav>

<?php
    // include fragment for selected tab
    $allowed = ['account','users','permissions','backup','maintenance','printing'];
    if (!in_array($tab, $allowed, true)) { $tab = 'account'; }
    include __DIR__ . '/includes/settings/' . $tab . '.php';

    include __DIR__ . '/includes/layout-end.php';
?>
