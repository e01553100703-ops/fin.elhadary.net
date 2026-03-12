<?php

function api_invoice_base_url(): string
{
    return rtrim((string) ($GLOBALS['config']['base_url'] ?? ''), '/');
}

function api_invoice_company_payload(): array
{
    return [
        'name' => (string) get_app_setting(
            'company_name',
            (string) ($GLOBALS['config']['app_name'] ?? '')
        ),
        'phone' => (string) get_app_setting('company_phone', ''),
        'address' => (string) get_app_setting('company_address', ''),
        'show_name' => (bool) get_app_setting('print_show_company_name', true),
        'show_phone' => (bool) get_app_setting('print_show_company_phone', false),
        'show_address' => (bool) get_app_setting('print_show_company_address', false),
        'show_thanks' => (bool) get_app_setting('print_show_thanks', true),
        'logo_url' => trim((string) get_app_setting('print_logo_url', '')),
    ];
}

function api_invoice_print_settings_payload(): array
{
    $defaultMode = (string) get_app_setting('print_default_mode', 'a4');
    if ($defaultMode !== 'thermal') {
        $defaultMode = 'a4';
    }

    return [
        'default_mode' => $defaultMode,
        'copies' => (int) get_app_setting('print_copies', 1),
        'page_margin_mm' => (int) get_app_setting('print_page_margin_mm', 10),
        'thermal_width_mm' => (int) get_app_setting('print_thermal_width_mm', 80),
        'auto_print' => (bool) get_app_setting('print_autoprint', false),
    ];
}

function api_invoice_urls_payload(string $type, int $invoiceId): array
{
    $baseUrl = api_invoice_base_url();
    if ($baseUrl === '') {
        return [
            'a4' => '',
            'thermal' => '',
            'thermal_landscape' => '',
        ];
    }

    $query = http_build_query([
        'type' => $type,
        'id' => $invoiceId,
    ]);

    return [
        'a4' => $baseUrl . '/invoice_print.php?' . $query,
        'thermal' => $baseUrl . '/invoice_print.php?' . $query . '&mode=thermal',
        'thermal_landscape' => $baseUrl . '/invoice_print.php?' . $query . '&mode=thermal&o=landscape',
    ];
}

function api_invoice_sale_print(PDO $db, int $saleId): array
{
    $sale = api_sales_fetch_one($db, $saleId);
    if (!$sale) {
        api_error('فاتورة البيع غير موجودة.', 404);
    }

    $totalAmount = (float) ($sale['amount'] ?? 0);
    $amountPaid = (float) ($sale['amount_paid'] ?? 0);

    return [
        'type' => 'sale',
        'title' => 'فاتورة بيع',
        'invoice_number_label' => 'رقم الفاتورة',
        'invoice_number' => 'SALE-' . (int) ($sale['id'] ?? 0),
        'invoice_date_label' => 'تاريخ البيع',
        'invoice_date' => (string) ($sale['sale_date'] ?? ''),
        'party_label' => 'العميل',
        'party' => [
            'name' => (string) ($sale['client_name'] ?? ''),
            'phone' => (string) ($sale['client_phone'] ?? ''),
            'address' => (string) ($sale['client_address'] ?? ''),
        ],
        'company' => api_invoice_company_payload(),
        'print_settings' => api_invoice_print_settings_payload(),
        'urls' => api_invoice_urls_payload('sale', (int) ($sale['id'] ?? 0)),
        'items' => $sale['items'] ?? [],
        'totals' => [
            'total_amount' => $totalAmount,
            'amount_paid' => $amountPaid,
            'due_amount' => max(0, round($totalAmount - $amountPaid, 2)),
        ],
        'notes' => (string) ($sale['notes'] ?? ''),
    ];
}

function api_invoice_purchase_print(PDO $db, int $purchaseId): array
{
    $purchase = api_purchase_fetch_one($db, $purchaseId);
    if (!$purchase) {
        api_error('فاتورة الشراء غير موجودة.', 404);
    }

    $totalAmount = (float) ($purchase['total_amount'] ?? 0);
    $amountPaid = (float) ($purchase['amount_paid'] ?? 0);
    $supplierPhone = '';
    $supplierAddress = '';
    if (!empty($purchase['supplier_id'])) {
        $supplierStmt = $db->prepare('SELECT phone, address FROM suppliers WHERE id = :id LIMIT 1');
        $supplierStmt->execute([':id' => (int) $purchase['supplier_id']]);
        $supplier = $supplierStmt->fetch() ?: [];
        $supplierPhone = (string) ($supplier['phone'] ?? '');
        $supplierAddress = (string) ($supplier['address'] ?? '');
    }

    return [
        'type' => 'purchase',
        'title' => 'فاتورة شراء',
        'invoice_number_label' => 'رقم الفاتورة',
        'invoice_number' => (string) ($purchase['order_number'] ?? ''),
        'invoice_date_label' => 'تاريخ الفاتورة',
        'invoice_date' => (string) ($purchase['order_date'] ?? ''),
        'party_label' => 'المورد',
        'party' => [
            'name' => (string) ($purchase['supplier_name'] ?? ''),
            'phone' => $supplierPhone,
            'address' => $supplierAddress,
        ],
        'company' => api_invoice_company_payload(),
        'print_settings' => api_invoice_print_settings_payload(),
        'urls' => api_invoice_urls_payload('purchase', (int) ($purchase['id'] ?? 0)),
        'items' => $purchase['items'] ?? [],
        'totals' => [
            'total_amount' => $totalAmount,
            'amount_paid' => $amountPaid,
            'due_amount' => max(0, round($totalAmount - $amountPaid, 2)),
        ],
        'notes' => (string) ($purchase['notes'] ?? ''),
    ];
}
