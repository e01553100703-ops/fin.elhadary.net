<?php

function api_employees_index_controller(): void
{
    api_require_method('GET');
    api_require_permission('employees.manage');

    $db = db();
    $pagination = api_pagination_from_request();
    $search = trim((string) ($_GET['search'] ?? $_GET['q'] ?? ''));
    $status = trim((string) ($_GET['status'] ?? 'all'));
    if (!in_array($status, ['all', 'active', 'inactive'], true)) {
        $status = 'all';
    }
    $dueSoonValue = $_GET['due_soon'] ?? $_GET['dueSoon'] ?? false;
    $dueSoon = in_array($dueSoonValue, [true, '1', 1, 'true', 'yes'], true);

    $result = api_employees_list($db, [
        'search' => $search,
        'status' => $status,
        'due_soon' => $dueSoon,
        'pagination' => $pagination,
    ]);

    $payload = api_paginated_payload($result['items'], (int) $result['total'], $result['pagination']);
    $payload['summary'] = $result['summary'];

    api_json($payload, 'تم تحميل الموظفين.');
}

function api_employees_show_controller(int $employeeId): void
{
    api_require_method('GET');
    api_require_permission('employees.manage');

    $employee = api_employees_fetch_one(db(), $employeeId);
    if (!$employee) {
        api_error('الموظف غير موجود.', 404);
    }

    api_json(
        api_employee_payload($employee, $employee['payments'] ?? []),
        'تم تحميل بيانات الموظف.'
    );
}

function api_employees_store_controller(): void
{
    api_require_method('POST');
    $user = api_require_permission('employees.manage');

    $employee = api_employees_store(db(), $user, api_request_body());
    api_json(
        api_employee_payload($employee, $employee['payments'] ?? []),
        'تم إضافة الموظف بنجاح.',
        201
    );
}

function api_employees_update_controller(int $employeeId): void
{
    api_require_method('PUT', 'PATCH', 'POST');
    $user = api_require_permission('employees.manage');

    $employee = api_employees_update(db(), $user, $employeeId, api_request_body());
    api_json(
        api_employee_payload($employee, $employee['payments'] ?? []),
        'تم تحديث بيانات الموظف.'
    );
}

function api_employees_delete_controller(int $employeeId): void
{
    api_require_method('DELETE', 'POST');
    $user = api_require_permission('employees.manage');

    api_employees_delete(db(), $user, $employeeId);
    api_json(null, 'تم حذف الموظف.');
}

function api_employees_raise_salary_controller(int $employeeId): void
{
    api_require_method('POST');
    $user = api_require_permission('employees.manage');

    $employee = api_employees_raise_salary(db(), $user, $employeeId, api_request_body());
    api_json(
        api_employee_payload($employee, $employee['payments'] ?? []),
        'تم تعديل راتب الموظف بنجاح.'
    );
}

function api_employees_add_payment_controller(int $employeeId): void
{
    api_require_method('POST');
    $user = api_require_permission('employees.manage');

    $employee = api_employees_add_payment(db(), $user, $employeeId, api_request_body());
    api_json(
        api_employee_payload($employee, $employee['payments'] ?? []),
        'تم تسجيل حركة الموظف بنجاح.'
    );
}
