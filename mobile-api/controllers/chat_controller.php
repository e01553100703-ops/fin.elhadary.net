<?php

function api_chat_index_controller(): void
{
    api_require_method('GET');
    $user = api_require_auth();
    api_json(api_chat_overview(db(), $user, [
        'limit' => $_GET['limit'] ?? 60,
        'after_id' => $_GET['after_id'] ?? 0,
    ]), 'تم تحميل الرسائل.');
}

function api_chat_store_controller(): void
{
    api_require_method('POST');
    $user = api_require_auth();
    $message = api_chat_store_message(db(), $user, api_request_body());
    api_json($message, 'تم إرسال الرسالة.', 201);
}
