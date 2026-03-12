<?php

function api_product_barcode_controller(int $productId): void
{
    api_require_method('GET');
    api_require_auth();

    $product = api_product_codes_fetch_product(db(), $productId);
    if (!$product) {
        api_error('المنتج غير موجود.', 404);
    }

    api_json(api_product_codes_barcode_payload($product), 'تم تحميل بيانات الباركود.');
}

function api_product_qr_controller(int $productId): void
{
    api_require_method('GET');
    api_require_auth();

    $product = api_product_codes_fetch_product(db(), $productId);
    if (!$product) {
        api_error('المنتج غير موجود.', 404);
    }

    api_json(api_product_codes_qr_payload($product), 'تم تحميل بيانات QR.');
}

function api_product_serials_index_controller(int $productId): void
{
    api_require_method('GET');
    api_require_permission('inventory.manage');

    $result = api_product_serials_list(db(), $productId, [
        'search' => trim((string) ($_GET['search'] ?? $_GET['q'] ?? '')),
        'status' => trim((string) ($_GET['status'] ?? '')),
        'pagination' => api_pagination_from_request(),
    ]);

    $payload = api_paginated_payload($result['items'], (int) $result['total'], $result['pagination']);
    $payload['product'] = $result['product'];
    $payload['summary'] = $result['summary'];

    api_json($payload, 'تم تحميل سيريالات المنتج.');
}

function api_product_serials_store_controller(int $productId): void
{
    api_require_method('POST');
    $user = api_require_permission('inventory.manage');

    $serial = api_product_serials_store(db(), $user, $productId, api_request_body());
    api_json(api_product_serial_payload($serial), 'تمت إضافة السيريال بنجاح.', 201);
}

function api_product_serials_update_controller(int $productId, int $serialId): void
{
    api_require_method('PUT', 'PATCH', 'POST');
    $user = api_require_permission('inventory.manage');

    $serial = api_product_serials_update(db(), $user, $productId, $serialId, api_request_body());
    api_json(api_product_serial_payload($serial), 'تم تحديث السيريال.');
}

function api_product_serials_delete_controller(int $productId, int $serialId): void
{
    api_require_method('DELETE', 'POST');
    $user = api_require_permission('inventory.manage');

    api_product_serials_delete(db(), $user, $productId, $serialId);
    api_json(null, 'تم حذف السيريال.');
}

function api_barcode_lookup_controller(): void
{
    api_require_method('GET');
    api_require_auth();

    $code = trim((string) ($_GET['code'] ?? ''));
    if ($code === '') {
        api_error('كود الباركود مطلوب.', 422, [
            'code' => ['كود الباركود مطلوب.'],
        ]);
    }

    $row = api_product_barcode_lookup(db(), $code);
    if (!$row) {
        api_error('لم يتم العثور على المنتج المطلوب.', 404);
    }

    api_json(api_product_lookup_payload($row, $code), 'تم العثور على المنتج.');
}
