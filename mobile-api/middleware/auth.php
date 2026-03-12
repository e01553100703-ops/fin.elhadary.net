<?php

function api_current_user(): ?array
{
    static $resolved = false;
    static $user = null;

    if ($resolved) {
        return $user;
    }
    $resolved = true;

    $token = api_bearer_token();
    if (!$token) {
        return $user = null;
    }

    return $user = api_token_user($token);
}

function api_require_auth(): array
{
    $user = api_current_user();
    if (!$user) {
        api_error('يجب تسجيل الدخول للوصول إلى هذا المورد.', 401);
    }

    if (!empty($user['client_code'])) {
        api_set_selected_db((string) $user['client_code']);
    }

    return $user;
}

function api_user_can(array $user, string|array $permission): bool
{
    if (($user['role'] ?? '') === 'admin') {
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

function api_require_permission(string|array $permission): array
{
    $user = api_require_auth();
    if (!api_user_can($user, $permission)) {
        api_error('ليست لديك الصلاحية لتنفيذ هذا الإجراء.', 403);
    }

    return $user;
}
