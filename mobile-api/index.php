<?php

require __DIR__ . '/bootstrap/app.php';

$segments = api_request_segments();
$method = api_request_method();

if (!$segments) {
    api_json([
        'name' => 'ElHadary Mobile API',
        'version' => 'v1',
    ], 'واجهة برمجة التطبيق جاهزة.');
}

api_enforce_min_supported_app_version($segments);

try {
    if ($segments[0] === 'auth' && count($segments) === 2) {
        if ($segments[1] === 'login') {
            api_auth_login_controller();
        }
        if ($segments[1] === 'logout') {
            api_auth_logout_controller();
        }
        if ($segments[1] === 'me') {
            api_auth_me_controller();
        }
    }

    if ($segments[0] === 'app-version' && count($segments) === 1 && $method === 'GET') {
        api_app_version_show_controller();
    }

    if ($segments[0] === 'dashboard' && count($segments) === 1) {
        api_dashboard_controller();
    }

    if ($segments[0] === 'subscription' && count($segments) === 1 && $method === 'GET') {
        api_subscription_show_controller();
    }

    if ($segments[0] === 'reports' && count($segments) === 2) {
        if ($segments[1] === 'overview') {
            api_reports_overview_controller();
        }
        if ($segments[1] === 'meta') {
            api_reports_meta_controller();
        }
        if (in_array($segments[1], ['sales', 'purchases', 'expenses', 'products', 'clients', 'suppliers', 'profit', 'invoice-profit'], true)) {
            api_reports_detail_controller($segments[1]);
        }
    }

    if ($segments[0] === 'settings') {
        if (count($segments) === 1 && $method === 'GET') {
            api_settings_overview_controller();
        }
        if (count($segments) === 2 && $segments[1] === 'password' && $method === 'POST') {
            api_settings_change_password_controller();
        }
        if (count($segments) === 2 && $segments[1] === 'printing' && $method === 'POST') {
            api_settings_printing_update_controller();
        }
        if (count($segments) === 2 && $segments[1] === 'maintenance' && $method === 'GET') {
            api_settings_maintenance_overview_controller();
        }
        if (count($segments) === 3 && $segments[1] === 'backup' && $segments[2] === 'export' && $method === 'POST') {
            api_settings_backup_export_controller();
        }
        if (count($segments) === 3 && $segments[1] === 'backup' && $segments[2] === 'restore' && $method === 'POST') {
            api_settings_backup_restore_controller();
        }
        if (count($segments) === 2 && $segments[1] === 'reset-data' && $method === 'POST') {
            api_settings_reset_data_controller();
        }
        if (count($segments) === 2 && $segments[1] === 'users' && $method === 'GET') {
            api_settings_users_index_controller();
        }
        if (count($segments) === 2 && $segments[1] === 'users' && $method === 'POST') {
            api_settings_users_store_controller();
        }
        if (count($segments) === 3 && $segments[1] === 'users' && ctype_digit($segments[2]) && $method === 'GET') {
            api_settings_users_show_controller((int) $segments[2]);
        }
        if (count($segments) === 3 && $segments[1] === 'users' && ctype_digit($segments[2]) && in_array($method, ['PUT', 'PATCH', 'POST'], true)) {
            api_settings_users_update_controller((int) $segments[2]);
        }
        if (count($segments) === 3 && $segments[1] === 'users' && ctype_digit($segments[2]) && $method === 'DELETE') {
            api_settings_users_delete_controller((int) $segments[2]);
        }
        if (count($segments) === 4 && $segments[1] === 'users' && ctype_digit($segments[2]) && $segments[3] === 'password' && $method === 'POST') {
            api_settings_users_reset_password_controller((int) $segments[2]);
        }
        if (count($segments) === 4 && $segments[1] === 'users' && ctype_digit($segments[2]) && $segments[3] === 'permissions' && $method === 'POST') {
            api_settings_users_permissions_controller((int) $segments[2]);
        }
    }

    if ($segments[0] === 'logs' && count($segments) === 1 && $method === 'GET') {
        api_logs_index_controller();
    }

    if ($segments[0] === 'chat') {
        if (count($segments) === 1 && $method === 'GET') {
            api_chat_index_controller();
        }
        if (count($segments) === 1 && $method === 'POST') {
            api_chat_store_controller();
        }
    }

    if ($segments[0] === 'clients') {
        if (count($segments) === 1 && $method === 'GET') {
            api_clients_index_controller();
        }
        if (count($segments) === 1 && $method === 'POST') {
            api_clients_store_controller();
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'GET') {
            api_clients_show_controller((int) $segments[1]);
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && in_array($method, ['PUT', 'PATCH', 'POST'], true)) {
            api_clients_update_controller((int) $segments[1]);
        }
    }

    if ($segments[0] === 'products') {
        if (count($segments) === 1 && $method === 'GET') {
            api_products_index_controller();
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'GET') {
            api_products_show_controller((int) $segments[1]);
        }
        if (count($segments) === 3 && ctype_digit($segments[1]) && $segments[2] === 'barcode' && $method === 'GET') {
            api_product_barcode_controller((int) $segments[1]);
        }
        if (count($segments) === 3 && ctype_digit($segments[1]) && $segments[2] === 'qr' && $method === 'GET') {
            api_product_qr_controller((int) $segments[1]);
        }
        if (count($segments) === 3 && ctype_digit($segments[1]) && $segments[2] === 'serials' && $method === 'GET') {
            api_product_serials_index_controller((int) $segments[1]);
        }
        if (count($segments) === 3 && ctype_digit($segments[1]) && $segments[2] === 'serials' && $method === 'POST') {
            api_product_serials_store_controller((int) $segments[1]);
        }
        if (count($segments) === 4 && ctype_digit($segments[1]) && $segments[2] === 'serials' && ctype_digit($segments[3]) && in_array($method, ['PUT', 'PATCH', 'POST'], true)) {
            api_product_serials_update_controller((int) $segments[1], (int) $segments[3]);
        }
        if (count($segments) === 4 && ctype_digit($segments[1]) && $segments[2] === 'serials' && ctype_digit($segments[3]) && $method === 'DELETE') {
            api_product_serials_delete_controller((int) $segments[1], (int) $segments[3]);
        }
    }

    if ($segments[0] === 'barcode-lookup' && count($segments) === 1 && $method === 'GET') {
        api_barcode_lookup_controller();
    }

    if ($segments[0] === 'cash-accounts') {
        if (count($segments) === 1 && $method === 'GET') {
            api_cash_accounts_index_controller();
        }
        if (count($segments) === 1 && $method === 'POST') {
            api_cash_accounts_store_controller();
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'GET') {
            api_cash_accounts_show_controller((int) $segments[1]);
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && in_array($method, ['DELETE', 'POST'], true)) {
            api_cash_accounts_delete_controller((int) $segments[1]);
        }
    }

    if ($segments[0] === 'cash-transactions' && count($segments) === 1 && $method === 'POST') {
        api_cash_transactions_store_controller();
    }

    if ($segments[0] === 'cash-transfers' && count($segments) === 1 && $method === 'POST') {
        api_cash_transfers_store_controller();
    }

    if ($segments[0] === 'sales') {
        if (count($segments) === 1 && $method === 'GET') {
            api_sales_index_controller();
        }
        if (count($segments) === 1 && $method === 'POST') {
            api_sales_store_controller();
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'GET') {
            api_sales_show_controller((int) $segments[1]);
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && in_array($method, ['PUT', 'PATCH', 'POST'], true)) {
            api_sales_update_controller((int) $segments[1]);
        }
        if (count($segments) === 3 && ctype_digit($segments[1]) && $segments[2] === 'print' && $method === 'GET') {
            api_sales_print_controller((int) $segments[1]);
        }
    }

    if ($segments[0] === 'purchases') {
        if (count($segments) === 1 && $method === 'GET') {
            api_purchases_index_controller();
        }
        if (count($segments) === 1 && $method === 'POST') {
            api_purchases_store_controller();
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'GET') {
            api_purchases_show_controller((int) $segments[1]);
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && in_array($method, ['PUT', 'PATCH', 'POST'], true)) {
            api_purchases_update_controller((int) $segments[1]);
        }
        if (count($segments) === 3 && ctype_digit($segments[1]) && $segments[2] === 'print' && $method === 'GET') {
            api_purchases_print_controller((int) $segments[1]);
        }
    }

    if ($segments[0] === 'suppliers') {
        if (count($segments) === 1 && $method === 'GET') {
            api_suppliers_index_controller();
        }
        if (count($segments) === 1 && $method === 'POST') {
            api_suppliers_store_controller();
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'GET') {
            api_suppliers_show_controller((int) $segments[1]);
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && in_array($method, ['PUT', 'PATCH'], true)) {
            api_suppliers_update_controller((int) $segments[1]);
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'DELETE') {
            api_suppliers_delete_controller((int) $segments[1]);
        }
    }

    if ($segments[0] === 'expenses') {
        if (count($segments) === 1 && $method === 'GET') {
            api_expenses_index_controller();
        }
        if (count($segments) === 1 && $method === 'POST') {
            api_expenses_store_controller();
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'GET') {
            api_expenses_show_controller((int) $segments[1]);
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && in_array($method, ['PUT', 'PATCH'], true)) {
            api_expenses_update_controller((int) $segments[1]);
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'DELETE') {
            api_expenses_delete_controller((int) $segments[1]);
        }
    }

    if ($segments[0] === 'employees') {
        if (count($segments) === 1 && $method === 'GET') {
            api_employees_index_controller();
        }
        if (count($segments) === 1 && $method === 'POST') {
            api_employees_store_controller();
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'GET') {
            api_employees_show_controller((int) $segments[1]);
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && in_array($method, ['PUT', 'PATCH', 'POST'], true)) {
            api_employees_update_controller((int) $segments[1]);
        }
        if (count($segments) === 2 && ctype_digit($segments[1]) && $method === 'DELETE') {
            api_employees_delete_controller((int) $segments[1]);
        }
        if (count($segments) === 3 && ctype_digit($segments[1]) && $segments[2] === 'raise' && $method === 'POST') {
            api_employees_raise_salary_controller((int) $segments[1]);
        }
        if (count($segments) === 3 && ctype_digit($segments[1]) && $segments[2] === 'payments' && $method === 'POST') {
            api_employees_add_payment_controller((int) $segments[1]);
        }
    }
} catch (Throwable $e) {
    api_error('حدث خطأ داخلي غير متوقع: ' . $e->getMessage(), 500);
}

api_route_not_found();
