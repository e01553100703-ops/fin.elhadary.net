<?php

function api_cash_accounts_index_controller(): void
{
    api_require_method('GET');
    $user = api_require_auth();
    $items = array_map('api_cash_account_payload', api_cash_accounts_rows(db(), $user));
    api_json($items, 'تم تحميل الصناديق النقدية.');
}

function api_cash_accounts_show_controller(int $accountId): void
{
    api_require_method('GET');
    $user = api_require_permission('cash.view');
    $details = api_cash_account_details(db(), $user, $accountId, [
        'date_from' => $_GET['date_from'] ?? '',
        'date_to' => $_GET['date_to'] ?? '',
        'search' => $_GET['search'] ?? $_GET['q'] ?? '',
        'category' => $_GET['category'] ?? $_GET['tr_cat'] ?? '',
        'limit' => $_GET['limit'] ?? $_GET['tr_limit'] ?? 60,
    ]);
    api_json($details, 'تم تحميل تفاصيل الصندوق.');
}

function api_cash_accounts_store_controller(): void
{
    api_require_method('POST');
    $user = api_require_auth();
    $account = api_cash_create_account(db(), $user, api_request_body());
    api_json(api_cash_account_payload($account), 'تم إنشاء الصندوق بنجاح.', 201);
}

function api_cash_accounts_delete_controller(int $accountId): void
{
    api_require_method('DELETE', 'POST');
    $user = api_require_auth();
    api_cash_delete_account(db(), $user, $accountId);
    api_json(null, 'تم حذف الصندوق.');
}

function api_cash_transactions_store_controller(): void
{
    api_require_method('POST');
    $user = api_require_permission('cash.view');
    $transaction = api_cash_add_transaction(db(), $user, api_request_body());
    api_json($transaction, 'تم تسجيل الحركة النقدية.');
}

function api_cash_transfers_store_controller(): void
{
    api_require_method('POST');
    $user = api_require_auth();
    $transfer = api_cash_transfer_funds(db(), $user, api_request_body());
    api_json($transfer, 'تم نقل المبلغ بين الصناديق.');
}
