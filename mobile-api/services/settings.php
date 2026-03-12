<?php

function api_settings_require_admin(): array
{
    $user = api_require_auth();
    if (($user['role'] ?? '') !== 'admin') {
        api_error('هذه الإعدادات متاحة للمسؤول فقط.', 403);
    }

    return $user;
}

function api_settings_bool_value(mixed $value, bool $default = false): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_numeric($value)) {
        return ((int) $value) === 1;
    }
    if (is_string($value)) {
        $normalized = strtolower(trim($value));
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
    }

    return $default;
}

function api_settings_int_value(mixed $value, int $min, int $max, int $default): int
{
    $parsed = is_numeric($value) ? (int) $value : $default;
    if ($parsed < $min) {
        return $min;
    }
    if ($parsed > $max) {
        return $max;
    }

    return $parsed;
}

function api_settings_printing_snapshot(): array
{
    return [
        'company_name' => (string) get_app_setting('company_name', (string) ($GLOBALS['config']['app_name'] ?? '')),
        'company_phone' => (string) get_app_setting('company_phone', ''),
        'company_address' => (string) get_app_setting('company_address', ''),
        'print_show_company_name' => (bool) get_app_setting('print_show_company_name', true),
        'print_show_company_phone' => (bool) get_app_setting('print_show_company_phone', false),
        'print_show_company_address' => (bool) get_app_setting('print_show_company_address', false),
        'print_show_thanks' => (bool) get_app_setting('print_show_thanks', true),
        'print_logo_url' => (string) get_app_setting('print_logo_url', ''),
        'print_default_mode' => (string) get_app_setting('print_default_mode', 'a4'),
        'print_copies' => (int) get_app_setting('print_copies', 1),
        'print_page_margin_mm' => (int) get_app_setting('print_page_margin_mm', 10),
        'print_thermal_width_mm' => (int) get_app_setting('print_thermal_width_mm', 80),
        'print_autoprint' => (bool) get_app_setting('print_autoprint', false),
        'label_show_company_name' => (bool) get_app_setting('label_show_company_name', false),
        'label_show_product_name' => (bool) get_app_setting('label_show_product_name', true),
        'label_show_sku' => (bool) get_app_setting('label_show_sku', true),
        'label_show_price' => (bool) get_app_setting('label_show_price', false),
        'label_price_prefix' => (string) get_app_setting('label_price_prefix', 'السعر:'),
        'label_currency' => (string) get_app_setting('label_currency', 'ج.م'),
        'label_default_w_mm' => (int) get_app_setting('label_default_w_mm', 40),
        'label_default_h_mm' => (int) get_app_setting('label_default_h_mm', 30),
        'label_default_barcode_h_mm' => (int) get_app_setting('label_default_barcode_h_mm', 20),
        'label_default_copies' => (int) get_app_setting('label_default_copies', 1),
    ];
}

function api_settings_fetch_permissions_map(PDO $db): array
{
    $map = [];
    $rows = $db->query('SELECT user_id, permission FROM user_permissions ORDER BY permission ASC')->fetchAll();
    foreach ($rows as $row) {
        $map[(int) $row['user_id']][] = (string) $row['permission'];
    }

    return $map;
}

function api_settings_permission_groups_payload(): array
{
    $payload = [];
    foreach (PERMISSION_GROUPS as $key => $group) {
        $permissions = [];
        foreach ($group['permissions'] as $permission) {
            $permissions[] = [
                'key' => $permission,
                'label' => AVAILABLE_PERMISSIONS[$permission] ?? $permission,
            ];
        }
        $payload[] = [
            'key' => $key,
            'label' => (string) ($group['label'] ?? $key),
            'permissions' => $permissions,
        ];
    }

    return $payload;
}

function api_settings_fetch_users(PDO $db): array
{
    $permissionsMap = api_settings_fetch_permissions_map($db);
    $rows = $db->query('SELECT id, username, full_name, role, created_at FROM users ORDER BY role ASC, full_name ASC')->fetchAll();

    return array_map(static function (array $row) use ($permissionsMap): array {
        $row['permissions'] = ($row['role'] ?? '') === 'admin'
            ? array_keys(AVAILABLE_PERMISSIONS)
            : ($permissionsMap[(int) ($row['id'] ?? 0)] ?? []);
        return $row;
    }, $rows);
}

function api_settings_fetch_user(PDO $db, int $userId): ?array
{
    $stmt = $db->prepare('SELECT id, username, full_name, role, created_at FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    if (($row['role'] ?? '') === 'admin') {
        $row['permissions'] = array_keys(AVAILABLE_PERMISSIONS);
        return $row;
    }

    $permissions = fetch_user_permissions($userId);
    if (!$permissions && isset(DEFAULT_ROLE_PERMISSIONS[$row['role'] ?? ''])) {
        $permissions = DEFAULT_ROLE_PERMISSIONS[$row['role']];
    }
    $row['permissions'] = array_values(array_unique($permissions));

    return $row;
}

function api_settings_subscription_overview(): ?array
{
    try {
        $clientCode = active_client_code();
        if ($clientCode === '') {
            return null;
        }

        $stmt = master_db()->prepare('
            SELECT
                customer_name_ar,
                company_name,
                phone_number,
                subscription_start_date,
                subscription_end_date
            FROM customers
            WHERE client_code = :code
            LIMIT 1
        ');
        $stmt->execute([':code' => $clientCode]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        $companyName = trim((string) ($row['company_name'] ?? ''));
        if ($companyName === '') {
            $companyName = trim((string) ($row['customer_name_ar'] ?? ''));
        }

        $startDate = (string) ($row['subscription_start_date'] ?? '');
        $endDate = (string) ($row['subscription_end_date'] ?? '');
        $remainingDays = null;
        $totalDays = null;
        $expired = false;
        $statusLabel = 'غير محدد';

        try {
            if ($endDate !== '') {
                $today = new DateTime('today');
                $endDt = new DateTime($endDate);
                $expired = $today > $endDt;
                if ($expired) {
                    $remainingDays = 0;
                    $statusLabel = 'انتهى الاشتراك';
                } else {
                    $remainingDays = (int) $today->diff($endDt)->days;
                    $statusLabel = $remainingDays === 0 ? 'ينتهي اليوم' : 'نشط';
                }
            }

            if ($startDate !== '' && $endDate !== '') {
                $startDt = new DateTime($startDate);
                $endDt = new DateTime($endDate);
                $totalDays = (int) $startDt->diff($endDt)->days;
            }
        } catch (Throwable $e) {
            $remainingDays = null;
            $totalDays = null;
            $expired = false;
            $statusLabel = 'غير محدد';
        }

        return [
            'client_code' => $clientCode,
            'company_name' => $companyName,
            'phone_number' => (string) ($row['phone_number'] ?? ''),
            'subscription_start_date' => $startDate,
            'subscription_end_date' => $endDate,
            'total_days' => $totalDays,
            'remaining_days' => $remainingDays,
            'expired' => $expired,
            'status_label' => $statusLabel,
        ];
    } catch (Throwable $e) {
        return null;
    }
}

function api_settings_overview(PDO $db, array $user): array
{
    $users = api_settings_fetch_users($db);
    $adminsCount = 0;
    $salesUsersCount = 0;
    foreach ($users as $managedUser) {
        if (($managedUser['role'] ?? '') === 'admin') {
            $adminsCount++;
        } else {
            $salesUsersCount++;
        }
    }

    return [
        'current_user' => api_user_payload($user),
        'summary' => [
            'users_count' => count($users),
            'admins_count' => $adminsCount,
            'sales_users_count' => $salesUsersCount,
            'permissions_count' => count(AVAILABLE_PERMISSIONS),
        ],
        'printing' => api_settings_printing_payload(api_settings_printing_snapshot()),
        'maintenance' => api_settings_maintenance_overview($db),
        'subscription' => api_settings_subscription_overview(),
        'permission_groups' => api_settings_permission_groups_payload(),
        'users' => array_map('api_managed_user_payload', $users),
    ];
}

function api_settings_change_password(PDO $db, array $user, array $payload): void
{
    $newPassword = (string) ($payload['new_password'] ?? '');
    $confirmPassword = (string) ($payload['confirm_password'] ?? '');

    $errors = [];
    if ($newPassword === '') {
        $errors['new_password'][] = 'يرجى إدخال كلمة المرور الجديدة.';
    } elseif (mb_strlen($newPassword) < 6) {
        $errors['new_password'][] = 'كلمة المرور يجب ألا تقل عن 6 أحرف.';
    }
    if ($confirmPassword === '') {
        $errors['confirm_password'][] = 'يرجى تأكيد كلمة المرور.';
    }
    if ($newPassword !== '' && $confirmPassword !== '' && $newPassword !== $confirmPassword) {
        $errors['confirm_password'][] = 'كلمتا المرور غير متطابقتين.';
    }
    if ($errors) {
        api_error('بيانات كلمة المرور غير صالحة.', 422, $errors);
    }

    $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
    $updateStmt = $db->prepare('UPDATE users SET password = :password WHERE id = :id');
    $updateStmt->execute([
        ':password' => $hashedPassword,
        ':id' => (int) $user['id'],
    ]);

    log_action((int) $user['id'], 'api_update', 'user_password', (int) $user['id']);
}

function api_settings_validate_user_payload(array $payload, bool $isCreate = false): array
{
    $username = strtolower(trim((string) ($payload['username'] ?? '')));
    $fullName = trim((string) ($payload['full_name'] ?? ''));
    $role = trim((string) ($payload['role'] ?? 'sales'));
    $password = (string) ($payload['password'] ?? '');

    $errors = [];
    if ($username === '') {
        $errors['username'][] = 'اسم المستخدم مطلوب.';
    }
    if ($fullName === '') {
        $errors['full_name'][] = 'الاسم الكامل مطلوب.';
    }
    if (!in_array($role, ['admin', 'sales'], true)) {
        $errors['role'][] = 'الدور المحدد غير صالح.';
    }
    if ($isCreate) {
        if ($password === '') {
            $errors['password'][] = 'كلمة المرور مطلوبة.';
        } elseif (mb_strlen($password) < 6) {
            $errors['password'][] = 'كلمة المرور يجب ألا تقل عن 6 أحرف.';
        }
    }
    if ($errors) {
        api_error('بيانات المستخدم غير صالحة.', 422, $errors);
    }

    return [
        'username' => $username,
        'full_name' => $fullName,
        'role' => $role,
        'password' => $password,
    ];
}

function api_settings_create_user(PDO $db, array $actor, array $payload): array
{
    $data = api_settings_validate_user_payload($payload, true);

    $checkStmt = $db->prepare('SELECT COUNT(*) FROM users WHERE username = :username');
    $checkStmt->execute([':username' => $data['username']]);
    if ((int) $checkStmt->fetchColumn() > 0) {
        api_error('اسم المستخدم مستخدم مسبقًا.', 422, [
            'username' => ['اسم المستخدم مستخدم مسبقًا.'],
        ]);
    }

    $hashedPassword = password_hash($data['password'], PASSWORD_DEFAULT);
    $createStmt = $db->prepare('
        INSERT INTO users (username, full_name, password, role)
        VALUES (:username, :full_name, :password, :role)
    ');
    $createStmt->execute([
        ':username' => $data['username'],
        ':full_name' => $data['full_name'],
        ':password' => $hashedPassword,
        ':role' => $data['role'],
    ]);

    $newUserId = (int) $db->lastInsertId();
    if ($newUserId > 0 && $data['role'] !== 'admin' && !empty(DEFAULT_ROLE_PERMISSIONS[$data['role']])) {
        $insertPermissionStmt = $db->prepare('INSERT INTO user_permissions (user_id, permission) VALUES (:user_id, :permission)');
        foreach (DEFAULT_ROLE_PERMISSIONS[$data['role']] as $permission) {
            $insertPermissionStmt->execute([
                ':user_id' => $newUserId,
                ':permission' => $permission,
            ]);
        }
    }

    log_action((int) $actor['id'], 'api_create', 'user', $newUserId, ['role' => $data['role']]);

    return api_settings_fetch_user($db, $newUserId) ?? [];
}

function api_settings_update_user(PDO $db, array $actor, int $userId, array $payload): array
{
    if ($userId <= 0) {
        api_error('المستخدم المحدد غير موجود.', 404);
    }
    if ($userId === (int) $actor['id']) {
        api_error('لا يمكن تعديل حسابك من هذه الشاشة.', 422, [
            'user_id' => ['استخدم إعدادات الحساب لتغيير بياناتك الحساسة.'],
        ]);
    }

    $existing = api_settings_fetch_user($db, $userId);
    if (!$existing) {
        api_error('المستخدم المحدد غير موجود.', 404);
    }

    $data = api_settings_validate_user_payload($payload, false);
    $checkStmt = $db->prepare('SELECT COUNT(*) FROM users WHERE username = :username AND id != :id');
    $checkStmt->execute([
        ':username' => $data['username'],
        ':id' => $userId,
    ]);
    if ((int) $checkStmt->fetchColumn() > 0) {
        api_error('اسم المستخدم المحدد مستخدم مسبقًا.', 422, [
            'username' => ['اسم المستخدم المحدد مستخدم مسبقًا.'],
        ]);
    }

    $updateStmt = $db->prepare('
        UPDATE users
        SET username = :username,
            full_name = :full_name,
            role = :role
        WHERE id = :id
    ');
    $updateStmt->execute([
        ':username' => $data['username'],
        ':full_name' => $data['full_name'],
        ':role' => $data['role'],
        ':id' => $userId,
    ]);

    log_action((int) $actor['id'], 'api_update', 'user', $userId, [
        'username' => $data['username'],
        'role' => $data['role'],
    ]);

    return api_settings_fetch_user($db, $userId) ?? [];
}

function api_settings_reset_user_password(PDO $db, array $actor, int $userId, array $payload): array
{
    if ($userId <= 0) {
        api_error('المستخدم المحدد غير موجود.', 404);
    }
    if ($userId === (int) $actor['id']) {
        api_error('استخدم تغيير كلمة المرور الخاصة بك بدلًا من إعادة التعيين.', 422);
    }

    $targetUser = api_settings_fetch_user($db, $userId);
    if (!$targetUser) {
        api_error('المستخدم المحدد غير موجود.', 404);
    }

    $newPassword = (string) ($payload['new_password'] ?? '');
    $confirmPassword = (string) ($payload['confirm_password'] ?? '');
    $errors = [];
    if ($newPassword === '') {
        $errors['new_password'][] = 'يرجى إدخال كلمة المرور الجديدة.';
    } elseif (mb_strlen($newPassword) < 6) {
        $errors['new_password'][] = 'كلمة المرور يجب ألا تقل عن 6 أحرف.';
    }
    if ($confirmPassword === '') {
        $errors['confirm_password'][] = 'يرجى تأكيد كلمة المرور.';
    }
    if ($newPassword !== '' && $confirmPassword !== '' && $newPassword !== $confirmPassword) {
        $errors['confirm_password'][] = 'كلمتا المرور غير متطابقتين.';
    }
    if ($errors) {
        api_error('بيانات كلمة المرور غير صالحة.', 422, $errors);
    }

    $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
    $resetStmt = $db->prepare('UPDATE users SET password = :password WHERE id = :id');
    $resetStmt->execute([
        ':password' => $hashedPassword,
        ':id' => $userId,
    ]);

    log_action((int) $actor['id'], 'api_update', 'user_password', $userId);

    return api_settings_fetch_user($db, $userId) ?? [];
}

function api_settings_update_permissions(PDO $db, array $actor, int $userId, array $payload): array
{
    if ($userId <= 0) {
        api_error('المستخدم المحدد غير موجود.', 404);
    }
    if ($userId === (int) $actor['id']) {
        api_error('لا يمكن تعديل صلاحيات حسابك من هذه الشاشة.', 422);
    }

    $targetUser = api_settings_fetch_user($db, $userId);
    if (!$targetUser) {
        api_error('المستخدم المحدد غير موجود.', 404);
    }

    $submitted = $payload['permissions'] ?? [];
    $allowedPermissions = array_keys(AVAILABLE_PERMISSIONS);
    $selectedPermissions = [];
    if (is_array($submitted)) {
        foreach ($submitted as $permission) {
            $permission = (string) $permission;
            if (in_array($permission, $allowedPermissions, true)) {
                $selectedPermissions[] = $permission;
            }
        }
    }
    $selectedPermissions = array_values(array_unique($selectedPermissions));

    $deleteStmt = $db->prepare('DELETE FROM user_permissions WHERE user_id = :id');
    $deleteStmt->execute([':id' => $userId]);

    if (($targetUser['role'] ?? '') !== 'admin' && $selectedPermissions) {
        $insertStmt = $db->prepare('INSERT INTO user_permissions (user_id, permission) VALUES (:user_id, :permission)');
        foreach ($selectedPermissions as $permission) {
            $insertStmt->execute([
                ':user_id' => $userId,
                ':permission' => $permission,
            ]);
        }
    }

    refresh_user_permissions($userId);
    log_action((int) $actor['id'], 'api_update', 'user_permissions', $userId, ['permissions' => $selectedPermissions]);

    return api_settings_fetch_user($db, $userId) ?? [];
}

function api_settings_delete_user(PDO $db, array $actor, int $userId): void
{
    if ($userId <= 0) {
        api_error('المستخدم المحدد غير موجود.', 404);
    }
    if ($userId === (int) $actor['id']) {
        api_error('لا يمكن حذف حسابك الحالي.', 422);
    }

    $existing = api_settings_fetch_user($db, $userId);
    if (!$existing) {
        api_error('المستخدم المحدد غير موجود.', 404);
    }

    $relatedChecks = [
        'sales' => 'فواتير بيع',
        'purchase_orders' => 'فواتير شراء',
        'expenses' => 'مصاريف',
        'cash_transactions' => 'حركات نقدية',
    ];

    foreach ($relatedChecks as $table => $label) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE user_id = :user_id");
        $stmt->execute([':user_id' => $userId]);
        if ((int) $stmt->fetchColumn() > 0) {
            api_error("لا يمكن حذف المستخدم لارتباطه بسجلات {$label}.", 422, [
                'user_id' => ["لا يمكن حذف المستخدم لارتباطه بسجلات {$label}."],
            ]);
        }
    }

    $db->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $userId]);
    log_action((int) $actor['id'], 'api_delete', 'user', $userId);
}

function api_settings_update_printing(array $actor, array $payload): array
{
    $companyName = trim((string) ($payload['company_name'] ?? ''));
    $companyPhone = trim((string) ($payload['company_phone'] ?? ''));
    $companyAddress = trim((string) ($payload['company_address'] ?? ''));
    $printDefaultMode = (string) ($payload['print_default_mode'] ?? 'a4');
    if ($printDefaultMode !== 'thermal') {
        $printDefaultMode = 'a4';
    }

    set_app_setting('company_name', $companyName);
    set_app_setting('company_phone', $companyPhone);
    set_app_setting('company_address', $companyAddress);
    set_app_setting('print_show_company_name', api_settings_bool_value($payload['print_show_company_name'] ?? true, true));
    set_app_setting('print_show_company_phone', api_settings_bool_value($payload['print_show_company_phone'] ?? false, false));
    set_app_setting('print_show_company_address', api_settings_bool_value($payload['print_show_company_address'] ?? false, false));
    set_app_setting('print_show_thanks', api_settings_bool_value($payload['print_show_thanks'] ?? true, true));
    set_app_setting('print_logo_url', trim((string) ($payload['print_logo_url'] ?? '')));
    set_app_setting('print_default_mode', $printDefaultMode);
    set_app_setting('print_copies', api_settings_int_value($payload['print_copies'] ?? 1, 1, 5, 1));
    set_app_setting('print_page_margin_mm', api_settings_int_value($payload['print_page_margin_mm'] ?? 10, 0, 25, 10));
    set_app_setting('print_thermal_width_mm', api_settings_int_value($payload['print_thermal_width_mm'] ?? 80, 48, 90, 80));
    set_app_setting('print_autoprint', api_settings_bool_value($payload['print_autoprint'] ?? false, false));

    set_app_setting('label_show_company_name', api_settings_bool_value($payload['label_show_company_name'] ?? false, false));
    set_app_setting('label_show_product_name', api_settings_bool_value($payload['label_show_product_name'] ?? true, true));
    set_app_setting('label_show_sku', api_settings_bool_value($payload['label_show_sku'] ?? true, true));
    set_app_setting('label_show_price', api_settings_bool_value($payload['label_show_price'] ?? false, false));
    set_app_setting('label_price_prefix', trim((string) ($payload['label_price_prefix'] ?? 'السعر:')));
    set_app_setting('label_currency', trim((string) ($payload['label_currency'] ?? 'ج.م')));
    set_app_setting('label_default_w_mm', api_settings_int_value($payload['label_default_w_mm'] ?? 40, 20, 100, 40));
    set_app_setting('label_default_h_mm', api_settings_int_value($payload['label_default_h_mm'] ?? 30, 15, 100, 30));
    set_app_setting('label_default_barcode_h_mm', api_settings_int_value($payload['label_default_barcode_h_mm'] ?? 20, 10, 80, 20));
    set_app_setting('label_default_copies', api_settings_int_value($payload['label_default_copies'] ?? 1, 1, 60, 1));

    log_action((int) $actor['id'], 'api_update', 'printing_settings', null);

    return api_settings_printing_snapshot();
}

function api_settings_backup_limit_bytes(): int
{
    return 5 * 1024 * 1024;
}

function api_settings_backup_limit_mb(): int
{
    return 5;
}

function api_settings_dump_database(PDO $db): string
{
    $dbName = (string) ($GLOBALS['config']['db_name'] ?? '');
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
                foreach ($columns as $column) {
                    $value = $row[$column] ?? null;
                    $valueParts[] = $value === null ? 'NULL' : $db->quote((string) $value);
                }
                $values[] = '(' . implode(',', $valueParts) . ')';
            }
            $dump .= "INSERT INTO `{$table}` ({$columnList}) VALUES\n" . implode(",\n", $values) . ";\n\n";
        }
    }

    $dump .= "SET FOREIGN_KEY_CHECKS=1;\n";

    return $dump;
}

function api_settings_restore_database(PDO $db, string $sql): void
{
    $statements = preg_split('/;(?=\s*[\r\n]|$)/', $sql);
    try {
        $db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($statements as $statement) {
            $statement = trim((string) $statement);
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
        }
        throw $e;
    }
}

function api_settings_reset_targets(): array
{
    return [
        ['table' => 'sale_items', 'label' => 'بنود البيع'],
        ['table' => 'sales', 'label' => 'فواتير البيع'],
        ['table' => 'purchase_items', 'label' => 'بنود الشراء'],
        ['table' => 'purchase_orders', 'label' => 'فواتير الشراء'],
        ['table' => 'expenses', 'label' => 'المصروفات'],
        ['table' => 'cash_transactions', 'label' => 'الحركات النقدية'],
        ['table' => 'client_payments', 'label' => 'مدفوعات العملاء'],
        ['table' => 'product_barcodes', 'label' => 'سيريالات المنتجات'],
        ['table' => 'products', 'label' => 'المنتجات'],
        ['table' => 'clients', 'label' => 'العملاء'],
        ['table' => 'suppliers', 'label' => 'الموردون'],
        ['table' => 'warehouses', 'label' => 'المخازن'],
        ['table' => 'cash_accounts', 'label' => 'الصناديق النقدية'],
    ];
}

function api_settings_table_exists(PDO $db, string $table): bool
{
    $stmt = $db->prepare('SHOW TABLES LIKE :table_name');
    $stmt->execute([':table_name' => $table]);

    return (bool) $stmt->fetchColumn();
}

function api_settings_maintenance_overview(PDO $db): array
{
    $targets = [];
    $totalRows = 0;

    foreach (api_settings_reset_targets() as $target) {
        $table = (string) ($target['table'] ?? '');
        $count = 0;
        try {
            $count = (int) $db->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        } catch (Throwable $e) {
            $count = 0;
        }
        $totalRows += $count;
        $targets[] = [
            'table' => $table,
            'label' => (string) ($target['label'] ?? $table),
            'count' => $count,
        ];
    }

    return [
        'backup_limit_mb' => api_settings_backup_limit_mb(),
        'reset_rows_count' => $totalRows,
        'targets' => $targets,
        'restore_supported' => true,
        'export_supported' => true,
    ];
}

function api_settings_export_backup(PDO $db, array $actor): array
{
    $sqlDump = api_settings_dump_database($db);
    $sizeBytes = strlen($sqlDump);
    if ($sizeBytes > api_settings_backup_limit_bytes()) {
        api_error('حجم النسخة الاحتياطية يتجاوز الحد المسموح.', 422, [
            'backup' => ['حجم النسخة الاحتياطية يتجاوز الحد المسموح.'],
        ]);
    }

    log_action((int) ($actor['id'] ?? 0), 'api_export', 'database_backup', null, [
        'size_bytes' => $sizeBytes,
    ]);

    return [
        'filename' => 'backup-' . date('Ymd-His') . '.sql',
        'sql' => $sqlDump,
        'size_bytes' => $sizeBytes,
    ];
}

function api_settings_restore_backup(PDO $db, array $actor, array $payload): array
{
    $sql = (string) ($payload['sql'] ?? '');
    if (trim($sql) === '') {
        api_error('محتوى النسخة الاحتياطية مطلوب.', 422, [
            'sql' => ['محتوى النسخة الاحتياطية مطلوب.'],
        ]);
    }
    if (strlen($sql) > api_settings_backup_limit_bytes()) {
        api_error('حجم الملف يتجاوز الحد المسموح.', 422, [
            'sql' => ['حجم الملف يتجاوز الحد المسموح.'],
        ]);
    }

    api_settings_restore_database($db, $sql);
    log_action((int) ($actor['id'] ?? 0), 'api_restore', 'database_backup', null);

    return api_settings_maintenance_overview($db);
}

function api_settings_reset_data(PDO $db, array $actor, array $payload): array
{
    $adminPassword = (string) ($payload['admin_password'] ?? '');
    if ($adminPassword === '') {
        api_error('يرجى إدخال كلمة المرور للتأكيد.', 422, [
            'admin_password' => ['يرجى إدخال كلمة المرور للتأكيد.'],
        ]);
    }

    $stmt = $db->prepare('SELECT password FROM users WHERE id = :id');
    $stmt->execute([':id' => (int) ($actor['id'] ?? 0)]);
    $storedPassword = $stmt->fetchColumn();
    if (!$storedPassword || !password_verify($adminPassword, (string) $storedPassword)) {
        api_error('كلمة المرور غير صحيحة. لا يمكن المتابعة.', 422, [
            'admin_password' => ['كلمة المرور غير صحيحة. لا يمكن المتابعة.'],
        ]);
    }

    $db->beginTransaction();
    try {
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (api_settings_reset_targets() as $target) {
            $table = (string) ($target['table'] ?? '');
            if ($table === '' || !api_settings_table_exists($db, $table)) {
                continue;
            }
            $db->exec("DELETE FROM `{$table}`");
        }
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        try {
            $db->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $inner) {
        }
        api_error('تعذر إعادة تهيئة البيانات: ' . $e->getMessage(), 500);
    }

    log_action((int) ($actor['id'] ?? 0), 'api_reset', 'data', null);

    return api_settings_maintenance_overview($db);
}
