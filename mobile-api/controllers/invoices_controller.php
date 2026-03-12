<?php

function api_sales_print_controller(int $saleId): void
{
    api_require_method('GET');
    api_require_permission('sales.view');
    api_json(api_invoice_sale_print(db(), $saleId), 'تم تحميل نسخة الطباعة.');
}

function api_purchases_print_controller(int $purchaseId): void
{
    api_require_method('GET');
    api_require_permission('purchases.view');
    api_json(api_invoice_purchase_print(db(), $purchaseId), 'تم تحميل نسخة الطباعة.');
}
