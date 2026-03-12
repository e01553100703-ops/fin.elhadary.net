<?php

function api_user_payload(array $user): array
{
    return [
        'id' => (int) ($user['id'] ?? 0),
        'username' => (string) ($user['username'] ?? ''),
        'full_name' => (string) ($user['full_name'] ?? ''),
        'role' => (string) ($user['role'] ?? ''),
        'permissions' => array_values($user['permissions'] ?? []),
    ];
}

function api_client_payload(array $row, array $sales = []): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name'] ?? ''),
        'phone' => (string) ($row['phone'] ?? ''),
        'email' => (string) ($row['email'] ?? ''),
        'address' => (string) ($row['address'] ?? ''),
        'notes' => (string) ($row['notes'] ?? ''),
        'total_sales' => (float) ($row['total_sales'] ?? 0),
        'total_paid_sales' => (float) ($row['total_paid_sales'] ?? 0),
        'outstanding' => (float) ($row['outstanding'] ?? 0),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        'sales' => $sales,
    ];
}

function api_product_payload(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name'] ?? ''),
        'sku' => (string) ($row['sku'] ?? ''),
        'unit_price' => (float) ($row['unit_price'] ?? 0),
        'quantity' => (float) ($row['quantity'] ?? 0),
        'low_stock_threshold' => isset($row['low_stock_threshold']) ? (float) $row['low_stock_threshold'] : null,
        'category' => [
            'id' => isset($row['category_id']) ? (int) $row['category_id'] : null,
            'name' => (string) ($row['category_name'] ?? ''),
        ],
        'warehouse' => [
            'id' => isset($row['warehouse_id']) ? (int) $row['warehouse_id'] : null,
            'name' => (string) ($row['warehouse_name'] ?? ''),
        ],
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
    ];
}

function api_product_label_settings_payload(array $row): array
{
    return [
        'show_company_name' => (bool) ($row['show_company_name'] ?? false),
        'show_product_name' => (bool) ($row['show_product_name'] ?? false),
        'show_sku' => (bool) ($row['show_sku'] ?? false),
        'show_price' => (bool) ($row['show_price'] ?? false),
        'price_prefix' => (string) ($row['price_prefix'] ?? ''),
        'currency' => (string) ($row['currency'] ?? ''),
        'company_name' => (string) ($row['company_name'] ?? ''),
        'default_w_mm' => (int) ($row['default_w_mm'] ?? 40),
        'default_h_mm' => (int) ($row['default_h_mm'] ?? 30),
        'default_barcode_h_mm' => (int) ($row['default_barcode_h_mm'] ?? 20),
        'default_copies' => (int) ($row['default_copies'] ?? 1),
    ];
}

function api_product_serial_payload(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'product_id' => (int) ($row['product_id'] ?? 0),
        'code' => (string) ($row['code'] ?? ''),
        'warehouse' => [
            'id' => isset($row['warehouse_id']) ? (int) $row['warehouse_id'] : null,
            'name' => (string) ($row['warehouse_name'] ?? ''),
        ],
        'status' => (string) ($row['status'] ?? 'in_stock'),
        'sold_at' => (string) ($row['sold_at'] ?? ''),
        'sale_id' => isset($row['sale_id']) ? (int) $row['sale_id'] : null,
        'sale_date' => (string) ($row['sale_date'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
    ];
}

function api_product_lookup_payload(array $row, string $barcodeCode): array
{
    return [
        'barcode_code' => $barcodeCode,
        'product' => api_product_payload($row),
    ];
}

function api_cash_account_payload(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name'] ?? ''),
        'manager_id' => isset($row['manager_id']) ? (int) $row['manager_id'] : null,
        'manager_name' => (string) ($row['manager_name'] ?? ''),
        'opening_balance' => (float) ($row['opening_balance'] ?? 0),
        'transactions_total' => (float) ($row['transactions_total'] ?? 0),
        'balance' => (float) ($row['balance'] ?? 0),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
    ];
}

function api_sale_item_payload(array $row): array
{
    return [
        'id' => isset($row['id']) ? (int) $row['id'] : null,
        'product_id' => (int) ($row['product_id'] ?? 0),
        'product_name' => (string) ($row['product_name'] ?? ''),
        'sku' => (string) ($row['sku'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
        'quantity' => (float) ($row['quantity'] ?? 0),
        'unit_price' => (float) ($row['unit_price'] ?? ($row['unit_cost'] ?? 0)),
        'line_total' => (float) ($row['line_total'] ?? 0),
    ];
}

function api_sale_payload(array $row, array $items = []): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'client' => [
            'id' => (int) ($row['client_id'] ?? 0),
            'name' => (string) ($row['client_name'] ?? ''),
        ],
        'user' => [
            'id' => (int) ($row['user_id'] ?? 0),
            'name' => (string) ($row['user_name'] ?? ''),
        ],
        'cash_account_id' => isset($row['cash_account_id']) ? (int) $row['cash_account_id'] : null,
        'amount' => (float) ($row['amount'] ?? 0),
        'amount_paid' => (float) ($row['amount_paid'] ?? 0),
        'sale_date' => (string) ($row['sale_date'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'notes' => (string) ($row['notes'] ?? ''),
        'inventory_applied' => (bool) ($row['inventory_applied'] ?? false),
        'items_count' => isset($row['items_count']) ? (int) $row['items_count'] : count($items),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        'items' => $items,
    ];
}

function api_purchase_item_payload(array $row): array
{
    return [
        'id' => isset($row['id']) ? (int) $row['id'] : null,
        'product_id' => (int) ($row['product_id'] ?? 0),
        'product_name' => (string) ($row['product_name'] ?? ''),
        'sku' => (string) ($row['sku'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
        'quantity' => (float) ($row['quantity'] ?? 0),
        'unit_cost' => (float) ($row['unit_cost'] ?? 0),
        'line_total' => (float) ($row['line_total'] ?? 0),
    ];
}

function api_purchase_payload(array $row, array $items = []): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'order_number' => (string) ($row['order_number'] ?? ''),
        'supplier' => [
            'id' => (int) ($row['supplier_id'] ?? 0),
            'name' => (string) ($row['supplier_name'] ?? ''),
        ],
        'warehouse' => [
            'id' => isset($row['warehouse_id']) ? (int) $row['warehouse_id'] : null,
            'name' => (string) ($row['warehouse_name'] ?? ''),
        ],
        'user' => [
            'id' => (int) ($row['user_id'] ?? 0),
            'name' => (string) ($row['user_name'] ?? $row['user_full_name'] ?? ''),
        ],
        'payment_status' => (string) ($row['payment_status'] ?? ''),
        'cash_account_id' => isset($row['cash_account_id']) ? (int) $row['cash_account_id'] : null,
        'cash_transaction_id' => isset($row['cash_transaction_id']) ? (int) $row['cash_transaction_id'] : null,
        'amount_paid' => (float) ($row['amount_paid'] ?? 0),
        'total_amount' => (float) ($row['total_amount'] ?? 0),
        'order_date' => (string) ($row['order_date'] ?? ''),
        'due_date' => (string) ($row['due_date'] ?? ''),
        'notes' => (string) ($row['notes'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        'items' => $items,
    ];
}

function api_supplier_purchase_payload(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'order_number' => (string) ($row['order_number'] ?? ''),
        'order_date' => (string) ($row['order_date'] ?? ''),
        'payment_status' => (string) ($row['payment_status'] ?? ''),
        'amount_paid' => (float) ($row['amount_paid'] ?? 0),
        'total_amount' => (float) ($row['total_amount'] ?? 0),
        'items_count' => (int) ($row['items_count'] ?? 0),
        'warehouse_name' => (string) ($row['warehouse_name'] ?? ''),
        'user_name' => (string) ($row['user_name'] ?? $row['user_full_name'] ?? ''),
    ];
}

function api_supplier_payload(array $row, array $orders = []): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name'] ?? ''),
        'contact_name' => (string) ($row['contact_name'] ?? ''),
        'phone' => (string) ($row['phone'] ?? ''),
        'email' => (string) ($row['email'] ?? ''),
        'address' => (string) ($row['address'] ?? ''),
        'notes' => (string) ($row['notes'] ?? ''),
        'total_purchases' => (float) ($row['total_purchases'] ?? $row['total_amount'] ?? 0),
        'total_paid' => (float) ($row['total_paid'] ?? 0),
        'outstanding' => (float) ($row['outstanding'] ?? 0),
        'orders_count' => (int) ($row['orders_count'] ?? 0),
        'last_order_date' => (string) ($row['last_order_date'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        'orders' => $orders,
    ];
}

function api_expense_payload(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'title' => (string) ($row['title'] ?? ''),
        'description' => (string) ($row['description'] ?? ''),
        'amount' => (float) ($row['amount'] ?? 0),
        'expense_date' => (string) ($row['expense_date'] ?? ''),
        'priority' => (string) ($row['priority'] ?? ''),
        'cash_transaction_id' => isset($row['cash_transaction_id']) ? (int) $row['cash_transaction_id'] : null,
        'cash_account' => [
            'id' => isset($row['cash_account_id']) ? (int) $row['cash_account_id'] : null,
            'name' => (string) ($row['cash_account_name'] ?? ''),
        ],
        'user' => [
            'id' => (int) ($row['user_id'] ?? 0),
            'name' => (string) ($row['user_name'] ?? $row['full_name'] ?? ''),
        ],
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
    ];
}

function api_employee_payment_payload(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'employee_id' => (int) ($row['employee_id'] ?? 0),
        'amount' => (float) ($row['amount'] ?? 0),
        'payment_date' => (string) ($row['payment_date'] ?? ''),
        'type' => (string) ($row['type'] ?? 'salary'),
        'reference' => (string) ($row['reference'] ?? ''),
        'notes' => (string) ($row['notes'] ?? ''),
        'cash_account' => [
            'id' => isset($row['cash_account_id']) ? (int) $row['cash_account_id'] : null,
            'name' => (string) ($row['cash_account_name'] ?? ''),
        ],
        'cash_transaction_id' => isset($row['cash_transaction_id']) ? (int) $row['cash_transaction_id'] : null,
        'user' => [
            'id' => (int) ($row['user_id'] ?? 0),
            'name' => (string) ($row['user_name'] ?? $row['full_name'] ?? ''),
        ],
        'created_at' => (string) ($row['created_at'] ?? ''),
    ];
}

function api_employee_payload(array $row, array $payments = []): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name'] ?? ''),
        'phone' => (string) ($row['phone'] ?? ''),
        'job_title' => (string) ($row['job_title'] ?? ''),
        'salary' => (float) ($row['salary'] ?? 0),
        'pay_day' => (int) ($row['pay_day'] ?? 1),
        'salary_effective_date' => (string) ($row['salary_effective_date'] ?? ''),
        'accrued_carry' => (float) ($row['accrued_carry'] ?? 0),
        'last_raise_amount' => (float) ($row['last_raise_amount'] ?? 0),
        'last_raise_date' => (string) ($row['last_raise_date'] ?? ''),
        'hire_date' => (string) ($row['hire_date'] ?? ''),
        'status' => (string) ($row['status'] ?? 'active'),
        'notes' => (string) ($row['notes'] ?? ''),
        'paid_month' => (float) ($row['paid_month'] ?? 0),
        'total_paid' => (float) ($row['total_paid'] ?? 0),
        'total_deductions' => (float) ($row['total_deductions'] ?? 0),
        'last_pay_date' => (string) ($row['last_pay_date'] ?? ''),
        'accrued_total' => (float) ($row['accrued_total'] ?? 0),
        'balance' => (float) ($row['balance'] ?? 0),
        'balance_state' => (string) ($row['balance_state'] ?? ''),
        'balance_label' => (string) ($row['balance_label'] ?? ''),
        'next_pay_date' => (string) ($row['next_pay_date'] ?? ''),
        'next_pay_label' => (string) ($row['next_pay_label'] ?? ''),
        'days_until_pay' => (int) ($row['days_until_pay'] ?? 0),
        'days_until_label' => (string) ($row['days_until_label'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        'payments' => $payments,
    ];
}

function api_managed_user_payload(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'username' => (string) ($row['username'] ?? ''),
        'full_name' => (string) ($row['full_name'] ?? ''),
        'role' => (string) ($row['role'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'permissions' => array_values($row['permissions'] ?? []),
    ];
}

function api_printing_settings_payload(array $row): array
{
    return [
        'company_name' => (string) ($row['company_name'] ?? ''),
        'company_phone' => (string) ($row['company_phone'] ?? ''),
        'company_address' => (string) ($row['company_address'] ?? ''),
        'print_show_company_name' => (bool) ($row['print_show_company_name'] ?? false),
        'print_show_company_phone' => (bool) ($row['print_show_company_phone'] ?? false),
        'print_show_company_address' => (bool) ($row['print_show_company_address'] ?? false),
        'print_show_thanks' => (bool) ($row['print_show_thanks'] ?? false),
        'print_logo_url' => (string) ($row['print_logo_url'] ?? ''),
        'print_default_mode' => (string) ($row['print_default_mode'] ?? 'a4'),
        'print_copies' => (int) ($row['print_copies'] ?? 1),
        'print_page_margin_mm' => (int) ($row['print_page_margin_mm'] ?? 10),
        'print_thermal_width_mm' => (int) ($row['print_thermal_width_mm'] ?? 80),
        'print_autoprint' => (bool) ($row['print_autoprint'] ?? false),
        'label_show_company_name' => (bool) ($row['label_show_company_name'] ?? false),
        'label_show_product_name' => (bool) ($row['label_show_product_name'] ?? false),
        'label_show_sku' => (bool) ($row['label_show_sku'] ?? false),
        'label_show_price' => (bool) ($row['label_show_price'] ?? false),
        'label_price_prefix' => (string) ($row['label_price_prefix'] ?? ''),
        'label_currency' => (string) ($row['label_currency'] ?? ''),
        'label_default_w_mm' => (int) ($row['label_default_w_mm'] ?? 40),
        'label_default_h_mm' => (int) ($row['label_default_h_mm'] ?? 30),
        'label_default_barcode_h_mm' => (int) ($row['label_default_barcode_h_mm'] ?? 20),
        'label_default_copies' => (int) ($row['label_default_copies'] ?? 1),
    ];
}

function api_audit_log_payload(array $row): array
{
    return [
        'id' => (int) ($row['id'] ?? 0),
        'user' => [
            'id' => isset($row['user_id']) ? (int) $row['user_id'] : null,
            'name' => (string) ($row['user_name'] ?? 'نظام'),
        ],
        'action' => (string) ($row['action'] ?? ''),
        'action_label' => api_logs_action_label((string) ($row['action'] ?? '')),
        'entity' => (string) ($row['entity'] ?? ''),
        'entity_label' => api_logs_entity_label((string) ($row['entity'] ?? '')),
        'entity_id' => isset($row['entity_id']) ? (int) $row['entity_id'] : null,
        'details' => api_logs_decode_details($row['details'] ?? null),
        'created_at' => (string) ($row['created_at'] ?? ''),
    ];
}
