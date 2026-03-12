<?php

function api_subscription_show_controller(): void
{
    api_require_method('GET');
    api_require_auth();
    api_json(api_settings_subscription_overview(), 'تم تحميل معلومات الاشتراك.');
}

function api_settings_overview_controller(): void
{
    api_require_method('GET');
    $user = api_settings_require_admin();
    $data = api_settings_overview(db(), $user);
    api_json($data, 'تم تحميل الإعدادات.');
}

function api_settings_users_index_controller(): void
{
    api_require_method('GET');
    api_settings_require_admin();
    $items = array_map('api_managed_user_payload', api_settings_fetch_users(db()));
    api_json($items, 'تم تحميل المستخدمين.');
}

function api_settings_users_show_controller(int $userId): void
{
    api_require_method('GET');
    api_settings_require_admin();
    $managedUser = api_settings_fetch_user(db(), $userId);
    if (!$managedUser) {
        api_error('المستخدم غير موجود.', 404);
    }
    api_json(api_managed_user_payload($managedUser), 'تم تحميل بيانات المستخدم.');
}

function api_settings_users_store_controller(): void
{
    api_require_method('POST');
    $user = api_settings_require_admin();
    $managedUser = api_settings_create_user(db(), $user, api_request_body());
    api_json(api_managed_user_payload($managedUser), 'تم إنشاء المستخدم بنجاح.', 201);
}

function api_settings_users_update_controller(int $userId): void
{
    api_require_method('PUT', 'PATCH', 'POST');
    $user = api_settings_require_admin();
    $managedUser = api_settings_update_user(db(), $user, $userId, api_request_body());
    api_json(api_managed_user_payload($managedUser), 'تم تحديث بيانات المستخدم.');
}

function api_settings_users_delete_controller(int $userId): void
{
    api_require_method('DELETE', 'POST');
    $user = api_settings_require_admin();
    api_settings_delete_user(db(), $user, $userId);
    api_json(null, 'تم حذف المستخدم.');
}

function api_settings_users_reset_password_controller(int $userId): void
{
    api_require_method('POST');
    $user = api_settings_require_admin();
    $managedUser = api_settings_reset_user_password(db(), $user, $userId, api_request_body());
    api_json(api_managed_user_payload($managedUser), 'تم تحديث كلمة المرور.');
}

function api_settings_users_permissions_controller(int $userId): void
{
    api_require_method('POST');
    $user = api_settings_require_admin();
    $managedUser = api_settings_update_permissions(db(), $user, $userId, api_request_body());
    api_json(api_managed_user_payload($managedUser), 'تم تحديث الصلاحيات.');
}

function api_settings_change_password_controller(): void
{
    api_require_method('POST');
    $user = api_require_auth();
    api_settings_change_password(db(), $user, api_request_body());
    api_json(null, 'تم تغيير كلمة المرور بنجاح.');
}

function api_settings_printing_update_controller(): void
{
    api_require_method('POST');
    $user = api_settings_require_admin();
    $printing = api_settings_update_printing($user, api_request_body());
    api_json(api_printing_settings_payload($printing), 'تم حفظ إعدادات الطباعة.');
}

function api_settings_maintenance_overview_controller(): void
{
    api_require_method('GET');
    api_settings_require_admin();
    api_json(api_settings_maintenance_overview(db()), 'تم تحميل بيانات الصيانة.');
}

function api_settings_backup_export_controller(): void
{
    api_require_method('POST');
    $user = api_settings_require_admin();
    api_json(api_settings_export_backup(db(), $user), 'تم تجهيز النسخة الاحتياطية.');
}

function api_settings_backup_restore_controller(): void
{
    api_require_method('POST');
    $user = api_settings_require_admin();
    $overview = api_settings_restore_backup(db(), $user, api_request_body());
    api_json($overview, 'تمت استعادة النسخة الاحتياطية.');
}

function api_settings_reset_data_controller(): void
{
    api_require_method('POST');
    $user = api_settings_require_admin();
    $overview = api_settings_reset_data(db(), $user, api_request_body());
    api_json($overview, 'تمت إعادة تهيئة البيانات.');
}
