<?php

function api_employee_normalize_pay_day(mixed $value): int
{
    $day = (int) $value;
    if ($day < 1) {
        return 1;
    }
    if ($day > 31) {
        return 31;
    }
    return $day;
}

function api_employee_pay_date_for_month(DateTimeImmutable $monthStart, int $payDay): DateTimeImmutable
{
    $daysInMonth = (int) $monthStart->format('t');
    $day = $payDay > $daysInMonth ? $daysInMonth : $payDay;
    return $monthStart->setDate((int) $monthStart->format('Y'), (int) $monthStart->format('m'), $day);
}

function api_employee_calculate_cycles(DateTimeImmutable $startDate, DateTimeImmutable $today, int $payDay): int
{
    if ($startDate > $today) {
        return 0;
    }

    $startMonth = new DateTimeImmutable($startDate->format('Y-m-01'));
    $firstPayDate = api_employee_pay_date_for_month($startMonth, $payDay);
    if ($startDate > $firstPayDate) {
        $startMonth = $startMonth->modify('first day of next month');
        $firstPayDate = api_employee_pay_date_for_month($startMonth, $payDay);
    }
    if ($today < $firstPayDate) {
        return 0;
    }

    $monthsDiff = ((int) $today->format('Y') - (int) $firstPayDate->format('Y')) * 12;
    $monthsDiff += (int) $today->format('m') - (int) $firstPayDate->format('m');
    $payDateThisMonth = api_employee_pay_date_for_month(new DateTimeImmutable($today->format('Y-m-01')), $payDay);

    if ($today < $payDateThisMonth) {
        return $monthsDiff;
    }

    return $monthsDiff + 1;
}

function api_employee_next_pay_date_for(DateTimeImmutable $today, int $payDay): DateTimeImmutable
{
    $monthStart = new DateTimeImmutable($today->format('Y-m-01'));
    $thisPay = api_employee_pay_date_for_month($monthStart, $payDay);
    if ($today <= $thisPay) {
        return $thisPay;
    }

    $nextMonth = $monthStart->modify('first day of next month');
    return api_employee_pay_date_for_month($nextMonth, $payDay);
}

function api_employee_resolve_start_date(array $row, DateTimeImmutable $fallback): DateTimeImmutable
{
    $value = '';
    if (!empty($row['salary_effective_date'])) {
        $value = (string) $row['salary_effective_date'];
    } elseif (!empty($row['hire_date'])) {
        $value = (string) $row['hire_date'];
    } elseif (!empty($row['created_at'])) {
        $value = substr((string) $row['created_at'], 0, 10);
    }

    try {
        return $value !== '' ? new DateTimeImmutable($value) : $fallback;
    } catch (Throwable $e) {
        return $fallback;
    }
}

function api_employee_hydrate(array $row, ?DateTimeImmutable $today = null): array
{
    $today ??= new DateTimeImmutable('today');
    $payDay = api_employee_normalize_pay_day($row['pay_day'] ?? 1);
    $startDate = api_employee_resolve_start_date($row, $today);
    $accruedCarry = (float) ($row['accrued_carry'] ?? 0);
    $cycles = api_employee_calculate_cycles($startDate, $today, $payDay);
    $accruedTotal = $accruedCarry + ($cycles * (float) ($row['salary'] ?? 0));
    $paidTotal = (float) ($row['total_paid'] ?? 0);
    $deductionsTotal = (float) ($row['total_deductions'] ?? 0);
    $balance = round($accruedTotal - $paidTotal - $deductionsTotal, 2);

    $nextPayDate = api_employee_next_pay_date_for($today, $payDay);
    $daysUntilPay = (int) $today->diff($nextPayDate)->format('%a');
    $nextPayLabel = 'لاحقًا';
    if ($daysUntilPay === 0) {
        $nextPayLabel = 'اليوم';
    } elseif ($daysUntilPay <= 7) {
        $nextPayLabel = 'قريب';
    }

    $balanceState = 'clear';
    $balanceLabel = 'صفر';
    if ($balance > 0.01) {
        $balanceState = 'due';
        $balanceLabel = 'مستحق';
    } elseif ($balance < -0.01) {
        $balanceState = 'advance';
        $balanceLabel = 'سلفة';
    }

    $row['pay_day'] = $payDay;
    $row['accrued_total'] = $accruedTotal;
    $row['balance'] = $balance;
    $row['next_pay_date'] = $nextPayDate->format('Y-m-d');
    $row['days_until_pay'] = $daysUntilPay;
    $row['days_until_label'] = $daysUntilPay === 0 ? 'اليوم' : $daysUntilPay . ' يوم';
    $row['next_pay_label'] = $nextPayLabel;
    $row['balance_state'] = $balanceState;
    $row['balance_label'] = $balanceLabel;

    return $row;
}

function api_employees_query_rows(PDO $db): array
{
    $startMonth = date('Y-m-01');
    $endMonth = date('Y-m-t');
    $stmt = $db->prepare('
        SELECT
            e.*,
            COALESCE(SUM(CASE WHEN p.payment_date BETWEEN :m_start AND :m_end AND (p.type IS NULL OR p.type <> "deduction") THEN p.amount END), 0) AS paid_month,
            COALESCE(SUM(CASE WHEN p.type = "deduction" THEN p.amount END), 0) AS total_deductions,
            COALESCE(SUM(CASE WHEN p.type IS NULL OR p.type <> "deduction" THEN p.amount END), 0) AS total_paid,
            MAX(CASE WHEN p.type IS NULL OR p.type <> "deduction" THEN p.payment_date END) AS last_pay_date
        FROM employees e
        LEFT JOIN employee_payments p ON p.employee_id = e.id
        GROUP BY e.id
        ORDER BY e.created_at DESC
    ');
    $stmt->execute([
        ':m_start' => $startMonth,
        ':m_end' => $endMonth,
    ]);

    return $stmt->fetchAll();
}

function api_employees_list(PDO $db, array $filters): array
{
    $today = new DateTimeImmutable('today');
    $search = trim((string) ($filters['search'] ?? ''));
    $status = trim((string) ($filters['status'] ?? ''));
    $dueSoon = !empty($filters['due_soon']);
    $pagination = $filters['pagination'] ?? api_pagination_from_request();

    $rows = api_employees_query_rows($db);
    $rows = array_map(static fn ($row) => api_employee_hydrate($row, $today), $rows);

    $rows = array_values(array_filter($rows, static function (array $row) use ($search, $status, $dueSoon): bool {
        if ($status !== '' && $status !== 'all' && ($row['status'] ?? '') !== $status) {
            return false;
        }
        if ($dueSoon && (int) ($row['days_until_pay'] ?? 999) > 7) {
            return false;
        }
        if ($search !== '') {
            $haystack = mb_strtolower(implode(' ', [
                (string) ($row['name'] ?? ''),
                (string) ($row['phone'] ?? ''),
                (string) ($row['job_title'] ?? ''),
            ]));
            if (!str_contains($haystack, mb_strtolower($search))) {
                return false;
            }
        }
        return true;
    }));

    $summary = [
        'employees_count' => count($rows),
        'total_salaries' => array_reduce($rows, static fn ($carry, $row) => $carry + (float) ($row['salary'] ?? 0), 0.0),
        'total_paid_this_month' => array_reduce($rows, static fn ($carry, $row) => $carry + (float) ($row['paid_month'] ?? 0), 0.0),
        'total_outstanding' => array_reduce($rows, static fn ($carry, $row) => $carry + max((float) ($row['balance'] ?? 0), 0), 0.0),
        'total_deductions' => array_reduce($rows, static fn ($carry, $row) => $carry + (float) ($row['total_deductions'] ?? 0), 0.0),
    ];

    $total = count($rows);
    $slice = array_slice($rows, (int) $pagination['offset'], (int) $pagination['per_page']);

    return [
        'items' => array_map('api_employee_payload', $slice),
        'summary' => $summary,
        'total' => $total,
        'pagination' => $pagination,
    ];
}

function api_employees_fetch_one(PDO $db, int $employeeId): ?array
{
    $stmt = $db->prepare('
        SELECT
            e.*,
            COALESCE(SUM(CASE WHEN p.payment_date BETWEEN :m_start AND :m_end AND (p.type IS NULL OR p.type <> "deduction") THEN p.amount END), 0) AS paid_month,
            COALESCE(SUM(CASE WHEN p.type = "deduction" THEN p.amount END), 0) AS total_deductions,
            COALESCE(SUM(CASE WHEN p.type IS NULL OR p.type <> "deduction" THEN p.amount END), 0) AS total_paid,
            MAX(CASE WHEN p.type IS NULL OR p.type <> "deduction" THEN p.payment_date END) AS last_pay_date
        FROM employees e
        LEFT JOIN employee_payments p ON p.employee_id = e.id
        WHERE e.id = :id
        GROUP BY e.id
        LIMIT 1
    ');
    $stmt->execute([
        ':id' => $employeeId,
        ':m_start' => date('Y-m-01'),
        ':m_end' => date('Y-m-t'),
    ]);
    $employee = $stmt->fetch();
    if (!$employee) {
        return null;
    }

    $employee = api_employee_hydrate($employee);

    $paymentsStmt = $db->prepare('
        SELECT p.*, u.full_name AS user_name, ca.name AS cash_account_name
        FROM employee_payments p
        INNER JOIN users u ON u.id = p.user_id
        LEFT JOIN cash_accounts ca ON ca.id = p.cash_account_id
        WHERE p.employee_id = :id
        ORDER BY p.payment_date DESC, p.created_at DESC
    ');
    $paymentsStmt->execute([':id' => $employeeId]);
    $employee['payments'] = array_map('api_employee_payment_payload', $paymentsStmt->fetchAll());

    return $employee;
}

function api_employees_validate_create_payload(array $payload): array
{
    $name = trim((string) ($payload['name'] ?? ''));
    $phone = trim((string) ($payload['phone'] ?? ''));
    $jobTitle = trim((string) ($payload['job_title'] ?? ''));
    $salary = normalize_numeric_input($payload['salary'] ?? 0);
    $payDay = api_employee_normalize_pay_day(normalize_numeric_input($payload['pay_day'] ?? 1));
    $hireDate = trim((string) ($payload['hire_date'] ?? ''));
    $status = trim((string) ($payload['status'] ?? 'active'));
    $notes = trim((string) ($payload['notes'] ?? ''));

    $errors = [];
    if ($name === '') {
        $errors['name'][] = 'يرجى إدخال اسم الموظف.';
    }
    if ($salary < 0) {
        $errors['salary'][] = 'الراتب لا يمكن أن يكون سالباً.';
    }
    if ($hireDate !== '' && !api_is_valid_date($hireDate)) {
        $errors['hire_date'][] = 'صيغة تاريخ التعيين غير صحيحة.';
    }
    if (!in_array($status, ['active', 'inactive'], true)) {
        $errors['status'][] = 'الحالة غير صحيحة.';
    }
    if ($errors) {
        api_error('بيانات الموظف غير صالحة.', 422, $errors);
    }

    return [
        'name' => $name,
        'phone' => $phone,
        'job_title' => $jobTitle,
        'salary' => round($salary, 2),
        'pay_day' => $payDay,
        'hire_date' => $hireDate,
        'status' => $status,
        'notes' => $notes,
    ];
}

function api_employees_store(PDO $db, array $user, array $payload): array
{
    $data = api_employees_validate_create_payload($payload);
    $today = new DateTimeImmutable('today');
    $salaryEffectiveDate = $data['hire_date'] !== '' ? $data['hire_date'] : $today->format('Y-m-d');

    $stmt = $db->prepare('
        INSERT INTO employees (
            name, phone, job_title, salary, pay_day,
            salary_effective_date, accrued_carry,
            last_raise_amount, last_raise_date,
            hire_date, status, notes
        )
        VALUES (
            :name, :phone, :job_title, :salary, :pay_day,
            :salary_effective_date, :accrued_carry,
            :last_raise_amount, :last_raise_date,
            :hire_date, :status, :notes
        )
    ');
    $stmt->execute([
        ':name' => $data['name'],
        ':phone' => $data['phone'] !== '' ? $data['phone'] : null,
        ':job_title' => $data['job_title'] !== '' ? $data['job_title'] : null,
        ':salary' => $data['salary'],
        ':pay_day' => $data['pay_day'],
        ':salary_effective_date' => $salaryEffectiveDate,
        ':accrued_carry' => 0,
        ':last_raise_amount' => 0,
        ':last_raise_date' => null,
        ':hire_date' => $data['hire_date'] !== '' ? $data['hire_date'] : null,
        ':status' => $data['status'],
        ':notes' => $data['notes'] !== '' ? $data['notes'] : null,
    ]);

    $employeeId = (int) $db->lastInsertId();
    log_action((int) $user['id'], 'api_create', 'employee', $employeeId, ['name' => $data['name']]);

    return api_employees_fetch_one($db, $employeeId) ?? [];
}

function api_employees_update(PDO $db, array $user, int $employeeId, array $payload): array
{
    $data = api_employees_validate_create_payload($payload);

    $currentStmt = $db->prepare('
        SELECT salary, pay_day, salary_effective_date, accrued_carry, last_raise_amount, last_raise_date, hire_date, created_at
        FROM employees
        WHERE id = :id
        LIMIT 1
    ');
    $currentStmt->execute([':id' => $employeeId]);
    $currentEmployee = $currentStmt->fetch();
    if (!$currentEmployee) {
        api_error('الموظف المحدد غير موجود.', 404);
    }

    $today = new DateTimeImmutable('today');
    $salaryChanged = abs($data['salary'] - (float) $currentEmployee['salary']) > 0.0001;
    $payDayChanged = $data['pay_day'] !== (int) ($currentEmployee['pay_day'] ?? 1);
    $accruedCarry = (float) ($currentEmployee['accrued_carry'] ?? 0);
    $salaryEffectiveDate = $currentEmployee['salary_effective_date'] ?? null;
    $lastRaiseAmount = (float) ($currentEmployee['last_raise_amount'] ?? 0);
    $lastRaiseDate = $currentEmployee['last_raise_date'] ?? null;

    if ($salaryChanged || $payDayChanged) {
        $startDate = api_employee_resolve_start_date($currentEmployee, $today);
        $oldPayDay = api_employee_normalize_pay_day($currentEmployee['pay_day'] ?? 1);
        $cycles = api_employee_calculate_cycles($startDate, $today, $oldPayDay);
        $accruedCarry += $cycles * (float) $currentEmployee['salary'];
        $salaryEffectiveDate = $today->format('Y-m-d');
    }

    if ($salaryChanged && $data['salary'] > (float) $currentEmployee['salary']) {
        $lastRaiseAmount = round($data['salary'] - (float) $currentEmployee['salary'], 2);
        $lastRaiseDate = $today->format('Y-m-d');
    }

    $stmt = $db->prepare('
        UPDATE employees
        SET name = :name,
            phone = :phone,
            job_title = :job_title,
            salary = :salary,
            pay_day = :pay_day,
            salary_effective_date = :salary_effective_date,
            accrued_carry = :accrued_carry,
            last_raise_amount = :last_raise_amount,
            last_raise_date = :last_raise_date,
            hire_date = :hire_date,
            status = :status,
            notes = :notes
        WHERE id = :id
    ');
    $stmt->execute([
        ':id' => $employeeId,
        ':name' => $data['name'],
        ':phone' => $data['phone'] !== '' ? $data['phone'] : null,
        ':job_title' => $data['job_title'] !== '' ? $data['job_title'] : null,
        ':salary' => $data['salary'],
        ':pay_day' => $data['pay_day'],
        ':salary_effective_date' => $salaryEffectiveDate,
        ':accrued_carry' => $accruedCarry,
        ':last_raise_amount' => $lastRaiseAmount,
        ':last_raise_date' => $lastRaiseDate,
        ':hire_date' => $data['hire_date'] !== '' ? $data['hire_date'] : null,
        ':status' => $data['status'],
        ':notes' => $data['notes'] !== '' ? $data['notes'] : null,
    ]);

    log_action((int) $user['id'], 'api_update', 'employee', $employeeId, ['name' => $data['name']]);

    return api_employees_fetch_one($db, $employeeId) ?? [];
}

function api_employees_raise_salary(PDO $db, array $user, int $employeeId, array $payload): array
{
    $increaseAmount = round(normalize_numeric_input($payload['increase_amount'] ?? 0), 2);
    if ($increaseAmount <= 0) {
        api_error('يرجى إدخال قيمة زيادة صحيحة.', 422, [
            'increase_amount' => ['يرجى إدخال قيمة زيادة صحيحة.'],
        ]);
    }

    $currentStmt = $db->prepare('
        SELECT id, name, salary, pay_day, salary_effective_date, accrued_carry, hire_date, created_at
        FROM employees
        WHERE id = :id
        LIMIT 1
    ');
    $currentStmt->execute([':id' => $employeeId]);
    $currentEmployee = $currentStmt->fetch();
    if (!$currentEmployee) {
        api_error('الموظف المحدد غير موجود.', 404);
    }

    $today = new DateTimeImmutable('today');
    $newSalary = round((float) $currentEmployee['salary'] + $increaseAmount, 2);
    $startDate = api_employee_resolve_start_date($currentEmployee, $today);
    $oldPayDay = api_employee_normalize_pay_day($currentEmployee['pay_day'] ?? 1);
    $cycles = api_employee_calculate_cycles($startDate, $today, $oldPayDay);
    $accruedCarry = (float) ($currentEmployee['accrued_carry'] ?? 0);
    $accruedCarry += $cycles * (float) $currentEmployee['salary'];
    $salaryEffectiveDate = $today->format('Y-m-d');

    $updateStmt = $db->prepare('
        UPDATE employees
        SET salary = :salary,
            salary_effective_date = :salary_effective_date,
            accrued_carry = :accrued_carry,
            last_raise_amount = :last_raise_amount,
            last_raise_date = :last_raise_date
        WHERE id = :id
    ');
    $updateStmt->execute([
        ':salary' => $newSalary,
        ':salary_effective_date' => $salaryEffectiveDate,
        ':accrued_carry' => $accruedCarry,
        ':last_raise_amount' => $increaseAmount,
        ':last_raise_date' => $salaryEffectiveDate,
        ':id' => $employeeId,
    ]);

    log_action((int) $user['id'], 'api_update', 'employee_salary', $employeeId, [
        'amount' => $increaseAmount,
        'new_salary' => $newSalary,
    ]);

    return api_employees_fetch_one($db, $employeeId) ?? [];
}

function api_employee_allowed_cash_accounts(PDO $db, array $user): array
{
    if (($user['role'] ?? '') === 'admin') {
        return $db->query('SELECT id, name FROM cash_accounts ORDER BY name ASC')->fetchAll();
    }

    $stmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE manager_id = :uid ORDER BY name ASC');
    $stmt->execute([':uid' => (int) $user['id']]);
    return $stmt->fetchAll();
}

function api_employee_cash_balance(PDO $db, int $accountId): float
{
    $stmt = $db->prepare('
        SELECT COALESCE(ca.opening_balance, 0) + COALESCE(SUM(ct.amount), 0) AS balance
        FROM cash_accounts ca
        LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
        WHERE ca.id = :id
        GROUP BY ca.id
    ');
    $stmt->execute([':id' => $accountId]);
    return (float) ($stmt->fetchColumn() ?: 0.0);
}

function api_employees_add_payment(PDO $db, array $user, int $employeeId, array $payload): array
{
    $employee = api_employees_fetch_one($db, $employeeId);
    if (!$employee) {
        api_error('الموظف غير موجود.', 404);
    }

    $amount = round(normalize_numeric_input($payload['amount'] ?? 0), 2);
    $paymentDate = trim((string) ($payload['payment_date'] ?? date('Y-m-d')));
    $notes = trim((string) ($payload['notes'] ?? ''));
    $type = trim((string) ($payload['type'] ?? 'salary'));
    $reference = trim((string) ($payload['reference'] ?? ''));
    $percent = normalize_numeric_input($payload['percent'] ?? 0.0);
    $baseAmount = normalize_numeric_input($payload['base_amount'] ?? 0.0);
    $cashAccountId = (int) ($payload['cash_account_id'] ?? 0);

    if (!in_array($type, ['salary', 'withdrawal', 'deduction', 'bonus', 'commission'], true)) {
        $type = 'salary';
    }
    $requiresCashAccount = $type !== 'deduction';

    if ($type === 'commission' && $amount <= 0 && $baseAmount > 0 && $percent > 0) {
        $amount = round($baseAmount * ($percent / 100), 2);
    }

    $errors = [];
    if ($amount <= 0) {
        $errors['amount'][] = 'يرجى إدخال مبلغ صحيح.';
    }
    if (!api_is_valid_date($paymentDate)) {
        $errors['payment_date'][] = 'صيغة تاريخ السداد غير صحيحة.';
    }

    $cashAccounts = api_employee_allowed_cash_accounts($db, $user);
    $cashAccountIndex = [];
    foreach ($cashAccounts as $account) {
        $cashAccountIndex[(int) $account['id']] = $account;
    }
    $defaultCashAccountId = count($cashAccounts) === 1 ? (int) $cashAccounts[0]['id'] : 0;

    if ($requiresCashAccount && $cashAccountId <= 0 && $defaultCashAccountId > 0) {
        $cashAccountId = $defaultCashAccountId;
    }
    if ($requiresCashAccount) {
        if ($cashAccountId <= 0) {
            $errors['cash_account_id'][] = 'يرجى اختيار الخزنة التي سيتم الصرف منها.';
        } elseif (!isset($cashAccountIndex[$cashAccountId])) {
            $errors['cash_account_id'][] = 'الخزنة المحددة غير متاحة لك.';
        }
    }
    if ($errors) {
        api_error('بيانات الحركة غير صالحة.', 422, $errors);
    }

    try {
        $db->beginTransaction();

        $cashTransactionId = null;
        if ($requiresCashAccount) {
            $balance = api_employee_cash_balance($db, $cashAccountId);
            if ($balance < $amount) {
                api_error('رصيد الخزنة غير كافٍ للصرف.', 422, [
                    'cash_account_id' => ['رصيد الخزنة غير كافٍ للصرف.'],
                ]);
            }

            $paymentTypes = [
                'salary' => 'راتب',
                'withdrawal' => 'سحب/سلفة',
                'deduction' => 'خصم',
                'bonus' => 'حافز',
                'commission' => 'عمولة/نسبة',
            ];
            $cashLabel = $paymentTypes[$type] ?? 'دفعة';
            $cashDescription = 'دفع ' . $cashLabel . ' للموظف: ' . ($employee['name'] ?? '');
            if ($reference !== '') {
                $cashDescription .= ' - ' . $reference;
            }

            $cashStmt = $db->prepare('
                INSERT INTO cash_transactions (account_id, user_id, amount, description)
                VALUES (:account_id, :user_id, :amount, :description)
            ');
            $cashStmt->execute([
                ':account_id' => $cashAccountId,
                ':user_id' => $user['id'],
                ':amount' => -1 * $amount,
                ':description' => $cashDescription,
            ]);
            $cashTransactionId = (int) $db->lastInsertId();
        }

        $stmt = $db->prepare('
            INSERT INTO employee_payments (
                employee_id, user_id, cash_account_id, cash_transaction_id,
                amount, payment_date, type, reference, notes
            )
            VALUES (
                :employee_id, :user_id, :cash_account_id, :cash_transaction_id,
                :amount, :payment_date, :type, :reference, :notes
            )
        ');
        $stmt->execute([
            ':employee_id' => $employeeId,
            ':user_id' => $user['id'],
            ':cash_account_id' => $requiresCashAccount ? $cashAccountId : null,
            ':cash_transaction_id' => $cashTransactionId,
            ':amount' => $amount,
            ':payment_date' => $paymentDate,
            ':type' => $type,
            ':reference' => $reference !== '' ? $reference : null,
            ':notes' => $notes !== '' ? $notes : null,
        ]);

        $paymentId = (int) $db->lastInsertId();
        $db->commit();

        log_action((int) $user['id'], 'api_create', 'employee_payment', $paymentId, [
            'employee_id' => $employeeId,
            'amount' => $amount,
            'type' => $type,
            'reference' => $reference !== '' ? $reference : null,
            'cash_account_id' => $requiresCashAccount ? $cashAccountId : null,
            'cash_transaction_id' => $cashTransactionId,
        ]);

        return api_employees_fetch_one($db, $employeeId) ?? [];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function api_employees_delete(PDO $db, array $user, int $employeeId): void
{
    $employee = api_employees_fetch_one($db, $employeeId);
    if (!$employee) {
        api_error('الموظف المحدد غير موجود.', 404);
    }

    $db->prepare('DELETE FROM employees WHERE id = :id')->execute([':id' => $employeeId]);
    log_action((int) $user['id'], 'api_delete', 'employee', $employeeId, ['name' => $employee['name'] ?? '']);
}
