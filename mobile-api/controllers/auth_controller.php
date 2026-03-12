<?php

function api_auth_login_controller(): void
{
    api_require_method('POST');

    $payload = api_attempt_login(
        (string) api_input('code', ''),
        (string) api_input('username', ''),
        (string) api_input('password', ''),
        trim((string) api_input('device_name', 'Flutter App'))
    );

    api_json($payload, 'تم تسجيل الدخول بنجاح.');
}

function api_auth_logout_controller(): void
{
    api_require_method('POST');
    api_require_auth();

    $token = api_bearer_token();
    if ($token) {
        api_token_revoke($token);
    }

    api_json(null, 'تم تسجيل الخروج بنجاح.');
}

function api_auth_me_controller(): void
{
    api_require_method('GET');
    $user = api_require_auth();
    api_json(api_user_payload($user), 'تم تحميل بيانات المستخدم.');
}
