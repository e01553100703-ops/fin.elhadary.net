<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('employees.manage');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

$statusOptions = [
    'active' => 'نشط',
    'inactive' => 'غير نشط'
];

$today = new DateTimeImmutable('today');
$normalizePayDay = static function ($value): int {
    $day = (int) $value;
    if ($day < 1) {
        return 1;
    }
    if ($day > 31) {
        return 31;
    }
    return $day;
};
$payDateForMonth = static function (DateTimeImmutable $monthStart, int $payDay): DateTimeImmutable {
    $daysInMonth = (int) $monthStart->format('t');
    $day = $payDay > $daysInMonth ? $daysInMonth : $payDay;
    return $monthStart->setDate((int) $monthStart->format('Y'), (int) $monthStart->format('m'), $day);
};
$calculateCycles = static function (DateTimeImmutable $startDate, DateTimeImmutable $today, int $payDay) use ($payDateForMonth): int {
    if ($startDate > $today) {
        return 0;
    }
    $startMonth = new DateTimeImmutable($startDate->format('Y-m-01'));
    $firstPayDate = $payDateForMonth($startMonth, $payDay);
    if ($startDate > $firstPayDate) {
        $startMonth = $startMonth->modify('first day of next month');
        $firstPayDate = $payDateForMonth($startMonth, $payDay);
    }
    if ($today < $firstPayDate) {
        return 0;
    }
    $monthsDiff = ((int) $today->format('Y') - (int) $firstPayDate->format('Y')) * 12;
    $monthsDiff += (int) $today->format('m') - (int) $firstPayDate->format('m');
    $payDateThisMonth = $payDateForMonth(new DateTimeImmutable($today->format('Y-m-01')), $payDay);
    if ($today < $payDateThisMonth) {
        return $monthsDiff;
    }
    return $monthsDiff + 1;
};
$nextPayDateFor = static function (DateTimeImmutable $today, int $payDay) use ($payDateForMonth): DateTimeImmutable {
    $monthStart = new DateTimeImmutable($today->format('Y-m-01'));
    $thisPay = $payDateForMonth($monthStart, $payDay);
    if ($today <= $thisPay) {
        return $thisPay;
    }
    $nextMonth = $monthStart->modify('first day of next month');
    return $payDateForMonth($nextMonth, $payDay);
};
$resolveStartDate = static function (array $row, DateTimeImmutable $fallback): DateTimeImmutable {
    $value = '';
    if (!empty($row['salary_effective_date'])) {
        $value = $row['salary_effective_date'];
    } elseif (!empty($row['hire_date'])) {
        $value = $row['hire_date'];
    } elseif (!empty($row['created_at'])) {
        $value = substr((string) $row['created_at'], 0, 10);
    }
    try {
        return $value !== '' ? new DateTimeImmutable($value) : $fallback;
    } catch (Throwable $e) {
        return $fallback;
    }
};

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. حاول مرة أخرى.');
        redirect('employees.php');
    }

    $action = $_POST['action'] ?? '';
    $redirectPath = 'employees.php';
    $redirectTo = $_POST['redirect_to'] ?? '';
    if (is_string($redirectTo)) {
        $redirectTo = trim($redirectTo);
        if ($redirectTo !== ''
            && !preg_match('/^https?:\\/\\//i', $redirectTo)
            && !str_starts_with($redirectTo, '//')
            && preg_match('/^[A-Za-z0-9_\\-\\/\\.\\?=&%]+$/', $redirectTo)
        ) {
            $redirectPath = $redirectTo;
        }
    }
    try {
        switch ($action) {
            case 'create_employee':
                $name = trim($_POST['name'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $jobTitle = trim($_POST['job_title'] ?? '');
                $salary = normalize_numeric_input($_POST['salary'] ?? 0);
                $payDay = (int) normalize_numeric_input($_POST['pay_day'] ?? 1);
                $hireDate = trim($_POST['hire_date'] ?? '');
                $status = $_POST['status'] ?? 'active';
                $notes = trim($_POST['notes'] ?? '');

                if ($name === '') {
                    throw new RuntimeException('يرجى إدخال اسم الموظف.');
                }
                if ($salary < 0) {
                    throw new RuntimeException('الراتب لا يمكن أن يكون سالباً.');
                }
                if ($payDay < 1 || $payDay > 31) {
                    $payDay = 1;
                }
                if (!array_key_exists($status, $statusOptions)) {
                    $status = 'active';
                }
                if ($hireDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hireDate)) {
                    throw new RuntimeException('صيغة تاريخ التعيين غير صحيحة.');
                }

                $salaryEffectiveDate = $hireDate !== '' ? $hireDate : $today->format('Y-m-d');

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
                    ':name' => $name,
                    ':phone' => $phone ?: null,
                    ':job_title' => $jobTitle ?: null,
                    ':salary' => $salary,
                    ':pay_day' => $payDay,
                    ':salary_effective_date' => $salaryEffectiveDate,
                    ':accrued_carry' => 0,
                    ':last_raise_amount' => 0,
                    ':last_raise_date' => null,
                    ':hire_date' => $hireDate !== '' ? $hireDate : null,
                    ':status' => $status,
                    ':notes' => $notes !== '' ? $notes : null
                ]);

                log_action($user['id'], 'create', 'employee', (int) $db->lastInsertId(), ['name' => $name]);
                set_flash('success', 'تم إضافة الموظف بنجاح.');
                break;

            case 'update_employee':
                $employeeId = (int) ($_POST['employee_id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $jobTitle = trim($_POST['job_title'] ?? '');
                $salary = normalize_numeric_input($_POST['salary'] ?? 0);
                $payDay = (int) normalize_numeric_input($_POST['pay_day'] ?? 1);
                $hireDate = trim($_POST['hire_date'] ?? '');
                $status = $_POST['status'] ?? 'active';
                $notes = trim($_POST['notes'] ?? '');

                if ($employeeId <= 0 || $name === '') {
                    throw new RuntimeException('بيانات الموظف غير صالحة.');
                }
                if ($salary < 0) {
                    throw new RuntimeException('الراتب لا يمكن أن يكون سالباً.');
                }
                if ($payDay < 1 || $payDay > 31) {
                    $payDay = 1;
                }
                if (!array_key_exists($status, $statusOptions)) {
                    $status = 'active';
                }
                if ($hireDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hireDate)) {
                    throw new RuntimeException('صيغة تاريخ التعيين غير صحيحة.');
                }

                $currentStmt = $db->prepare('
                    SELECT salary, pay_day, salary_effective_date, accrued_carry, hire_date, created_at
                    FROM employees
                    WHERE id = :id
                    LIMIT 1
                ');
                $currentStmt->execute([':id' => $employeeId]);
                $currentEmployee = $currentStmt->fetch();
                if (!$currentEmployee) {
                    throw new RuntimeException('الموظف المحدد غير موجود.');
                }

                $salaryChanged = abs($salary - (float) $currentEmployee['salary']) > 0.0001;
                $payDayChanged = $payDay !== (int) ($currentEmployee['pay_day'] ?? 1);
                $accruedCarry = (float) ($currentEmployee['accrued_carry'] ?? 0);
                $salaryEffectiveDate = $currentEmployee['salary_effective_date'] ?? null;
                $lastRaiseAmount = (float) ($currentEmployee['last_raise_amount'] ?? 0);
                $lastRaiseDate = $currentEmployee['last_raise_date'] ?? null;

                if ($salaryChanged || $payDayChanged) {
                    $startDate = $resolveStartDate($currentEmployee, $today);
                    $oldPayDay = $normalizePayDay($currentEmployee['pay_day'] ?? 1);
                    $cycles = $calculateCycles($startDate, $today, $oldPayDay);
                    $accruedCarry += $cycles * (float) $currentEmployee['salary'];
                    $salaryEffectiveDate = $today->format('Y-m-d');
                }
                if ($salaryChanged && $salary > (float) $currentEmployee['salary']) {
                    $lastRaiseAmount = round($salary - (float) $currentEmployee['salary'], 2);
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
                    ':name' => $name,
                    ':phone' => $phone ?: null,
                    ':job_title' => $jobTitle ?: null,
                    ':salary' => $salary,
                    ':pay_day' => $payDay,
                    ':salary_effective_date' => $salaryEffectiveDate,
                    ':accrued_carry' => $accruedCarry,
                    ':last_raise_amount' => $lastRaiseAmount,
                    ':last_raise_date' => $lastRaiseDate,
                    ':hire_date' => $hireDate !== '' ? $hireDate : null,
                    ':status' => $status,
                    ':notes' => $notes !== '' ? $notes : null,
                    ':id' => $employeeId
                ]);

                log_action($user['id'], 'update', 'employee', $employeeId, ['name' => $name]);
                set_flash('success', 'تم تحديث بيانات الموظف.');
                break;

            case 'adjust_salary':
                $employeeId = (int) ($_POST['employee_id'] ?? 0);
                $increaseAmount = round(normalize_numeric_input($_POST['increase_amount'] ?? 0), 2);

                if ($employeeId <= 0) {
                    throw new RuntimeException('الموظف المحدد غير موجود.');
                }
                if ($increaseAmount <= 0) {
                    throw new RuntimeException('يرجى إدخال قيمة زيادة صحيحة.');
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
                    throw new RuntimeException('الموظف المحدد غير موجود.');
                }

                $newSalary = round((float) $currentEmployee['salary'] + $increaseAmount, 2);
                if ($newSalary < 0) {
                    throw new RuntimeException('قيمة الراتب الجديدة غير صالحة.');
                }

                $startDate = $resolveStartDate($currentEmployee, $today);
                $oldPayDay = $normalizePayDay($currentEmployee['pay_day'] ?? 1);
                $cycles = $calculateCycles($startDate, $today, $oldPayDay);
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
                    ':id' => $employeeId
                ]);

                log_action($user['id'], 'update', 'employee_salary', $employeeId, [
                    'amount' => $increaseAmount,
                    'new_salary' => $newSalary
                ]);
                set_flash('success', 'تم زيادة راتب الموظف: ' . sanitize($currentEmployee['name']) . '.');
                break;

            case 'add_employee_payment':
                $employeeId = (int) ($_POST['employee_id'] ?? 0);
                $amount = round(normalize_numeric_input($_POST['amount'] ?? 0), 2);
                $paymentDate = trim($_POST['payment_date'] ?? date('Y-m-d'));
                $notes = trim($_POST['notes'] ?? '');
                $type = $_POST['type'] ?? 'withdrawal';

                if (!in_array($type, ['withdrawal', 'deduction'], true)) {
                    $type = 'withdrawal';
                }
                if ($employeeId <= 0) {
                    throw new RuntimeException('الموظف المحدد غير موجود.');
                }
                if ($amount <= 0) {
                    throw new RuntimeException('يرجى إدخال مبلغ صحيح.');
                }
                if ($paymentDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) {
                    throw new RuntimeException('صيغة تاريخ الحركة غير صحيحة.');
                }

                $empStmt = $db->prepare('SELECT id, name FROM employees WHERE id = :id LIMIT 1');
                $empStmt->execute([':id' => $employeeId]);
                $emp = $empStmt->fetch();
                if (!$emp) {
                    throw new RuntimeException('الموظف غير موجود.');
                }

                $stmt = $db->prepare('
                    INSERT INTO employee_payments (employee_id, user_id, amount, payment_date, type, notes)
                    VALUES (:employee_id, :user_id, :amount, :payment_date, :type, :notes)
                ');
                $stmt->execute([
                    ':employee_id' => $employeeId,
                    ':user_id' => $user['id'],
                    ':amount' => $amount,
                    ':payment_date' => $paymentDate,
                    ':type' => $type,
                    ':notes' => $notes !== '' ? $notes : null
                ]);
                log_action($user['id'], 'create', 'employee_payment', (int) $db->lastInsertId(), [
                    'employee_id' => $employeeId,
                    'amount' => $amount,
                    'type' => $type
                ]);
                set_flash('success', 'تم تسجيل الحركة للموظف: ' . sanitize($emp['name']) . '.');
                break;

            case 'delete_employee':
                $employeeId = (int) ($_POST['employee_id'] ?? 0);
                if ($employeeId <= 0) {
                    throw new RuntimeException('الموظف المحدد غير موجود.');
                }
                $db->prepare('DELETE FROM employees WHERE id = :id')->execute([':id' => $employeeId]);
                log_action($user['id'], 'delete', 'employee', $employeeId);
                set_flash('success', 'تم حذف الموظف.');
                break;

            case 'add_salary_payment':
                $employeeId = (int) ($_POST['employee_id'] ?? 0);
                $amount = round(normalize_numeric_input($_POST['amount'] ?? 0), 2);
                $paymentDate = trim($_POST['payment_date'] ?? date('Y-m-d'));
                $notes = trim($_POST['notes'] ?? '');

                if ($employeeId <= 0) {
                    throw new RuntimeException('يرجى اختيار الموظف.');
                }
                $empStmt = $db->prepare('SELECT id, name FROM employees WHERE id = :id LIMIT 1');
                $empStmt->execute([':id' => $employeeId]);
                $emp = $empStmt->fetch();
                if (!$emp) {
                    throw new RuntimeException('الموظف غير موجود.');
                }
                if ($amount <= 0) {
                    throw new RuntimeException('يرجى إدخال مبلغ السداد.');
                }
                if ($paymentDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) {
                    throw new RuntimeException('صيغة تاريخ السداد غير صحيحة.');
                }

                $stmt = $db->prepare('
                    INSERT INTO employee_payments (employee_id, user_id, amount, payment_date, notes)
                    VALUES (:employee_id, :user_id, :amount, :payment_date, :notes)
                ');
                $stmt->execute([
                    ':employee_id' => $employeeId,
                    ':user_id' => $user['id'],
                    ':amount' => $amount,
                    ':payment_date' => $paymentDate,
                    ':notes' => $notes !== '' ? $notes : null
                ]);
                log_action($user['id'], 'create', 'employee_payment', (int) $db->lastInsertId(), [
                    'employee_id' => $employeeId,
                    'amount' => $amount
                ]);
                set_flash('success', 'تم تسجيل سداد الراتب للموظف: ' . sanitize($emp['name']));
                break;

            default:
                throw new RuntimeException('إجراء غير معروف.');
        }
    } catch (RuntimeException $e) {
        set_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        set_flash('error', 'حدث خطأ غير متوقع: ' . $e->getMessage());
    }

    redirect($redirectPath);
}

// Fetch employees with aggregates
$startMonth = date('Y-m-01');
$endMonth = date('Y-m-t');
$employeesStmt = $db->prepare('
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
$employeesStmt->execute([':m_start' => $startMonth, ':m_end' => $endMonth]);
$employees = $employeesStmt->fetchAll();

$employeesCount = count($employees);
$totalSalaries = array_reduce($employees, fn($carry, $row) => $carry + (float) $row['salary'], 0.0);
$totalPaidThisMonth = array_reduce($employees, fn($carry, $row) => $carry + (float) $row['paid_month'], 0.0);
$totalOutstanding = 0.0;
$totalDeductions = 0.0;

foreach ($employees as &$row) {
    $payDay = $normalizePayDay($row['pay_day'] ?? 1);
    $startDate = $resolveStartDate($row, $today);
    $accruedCarry = (float) ($row['accrued_carry'] ?? 0);
    $cycles = $calculateCycles($startDate, $today, $payDay);
    $accruedTotal = $accruedCarry + ($cycles * (float) $row['salary']);
    $paidTotal = (float) ($row['total_paid'] ?? 0);
    $deductionsTotal = (float) ($row['total_deductions'] ?? 0);
    $balance = $accruedTotal - $paidTotal - $deductionsTotal;

    $nextPayDate = $nextPayDateFor($today, $payDay);
    $daysUntilPay = (int) $today->diff($nextPayDate)->format('%a');
    $nextPayLabel = 'لاحقًا';
    $nextPayBadge = 'employee-badge--later';
    if ($daysUntilPay === 0) {
        $nextPayLabel = 'اليوم';
        $nextPayBadge = 'employee-badge--today';
    } elseif ($daysUntilPay <= 7) {
        $nextPayLabel = 'قريب';
        $nextPayBadge = 'employee-badge--soon';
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
    $row['next_pay_is_today'] = $nextPayDate->format('Y-m-d') === $today->format('Y-m-d');
    $row['days_until_pay'] = $daysUntilPay;
    $row['days_until_label'] = $daysUntilPay === 0 ? 'اليوم' : $daysUntilPay . ' يوم';
    $row['next_pay_label'] = $nextPayLabel;
    $row['next_pay_badge'] = $nextPayBadge;
    $row['balance_state'] = $balanceState;
    $row['balance_label'] = $balanceLabel;

    if ($balance > 0) {
        $totalOutstanding += $balance;
    }
    $totalDeductions += $deductionsTotal;
}
unset($row);

$filterStatus = $_GET['status'] ?? 'all';
if (!in_array($filterStatus, ['all', 'active', 'inactive'], true)) {
    $filterStatus = 'all';
}
$filterPayWindow = $_GET['pay_window'] ?? '';
$filterPaySoon = $filterPayWindow === '7';
$filteredEmployees = array_values(array_filter($employees, function (array $row) use ($filterStatus, $filterPaySoon) {
    if ($filterStatus !== 'all' && ($row['status'] ?? '') !== $filterStatus) {
        return false;
    }
    if ($filterPaySoon && (int) ($row['days_until_pay'] ?? 999) > 7) {
        return false;
    }
    return true;
}));

$editingEmployee = null;
if (isset($_GET['edit'])) {
    $editId = (int) $_GET['edit'];
    foreach ($employees as $row) {
        if ((int) $row['id'] === $editId) {
            $editingEmployee = $row;
            break;
        }
    }
}

$pageTitle = 'الموظفون والرواتب';
$headerTitle = 'إدارة الموظفين والرواتب';
$headerSubtitle = 'أضف الموظفين وسجل دفعات الرواتب وتتبع السداد الشهري.';
$activePage = 'employees';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="employees-page">
<section class="stats-grid employees-stats">
    <article class="stat-card stat-card--count">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">👔</span>
            <p class="stat-title">عدد الموظفين</p>
        </div>
        <p class="stat-value"><?= number_format($employeesCount); ?></p>
        <p class="stat-trend">إجمالي المسجلين</p>
    </article>
    <article class="stat-card stat-card--salary">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">💼</span>
            <p class="stat-title">إجمالي الرواتب الشهرية</p>
        </div>
        <p class="stat-value"><?= format_currency($totalSalaries); ?></p>
        <p class="stat-trend">الراتب الأساسي الحالي</p>
    </article>
    <article class="stat-card stat-card--paid">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">✅</span>
            <p class="stat-title">المدفوع هذا الشهر</p>
        </div>
        <p class="stat-value"><?= format_currency($totalPaidThisMonth); ?></p>
        <p class="stat-trend"><?= ucfirst(date('F Y')); ?></p>
    </article>
    <article class="stat-card stat-card--due">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">⏳</span>
            <p class="stat-title">إجمالي المستحق</p>
        </div>
        <p class="stat-value"><?= format_currency($totalOutstanding); ?></p>
        <p class="stat-trend">أرصدة مستحقة للموظفين</p>
    </article>
    <article class="stat-card stat-card--deductions">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🔻</span>
            <p class="stat-title">إجمالي الخصومات</p>
        </div>
        <p class="stat-value"><?= format_currency($totalDeductions); ?></p>
        <p class="stat-trend">خصومات مسجلة</p>
    </article>
</section>

<div class="employees-actions-bar">
    <button type="button" class="primary-btn" id="openEmployeeModalBtn">إضافة موظف 👤</button>
</div>

<section class="panel employees-panel">
    <header class="panel-header employees-panel-header">
        <span>الموظفون 👥</span>
        <span class="employees-month-badge">هذا الشهر: <?= format_currency($totalPaidThisMonth); ?></span>
    </header>
    <div class="panel-body">
        <form method="get" class="employees-filter">
            <div class="employees-filter-row">
                <div class="employees-filter-group">
                    <label for="empStatusFilter">الحالة</label>
                    <select id="empStatusFilter" name="status">
                        <option value="all" <?= $filterStatus === 'all' ? 'selected' : ''; ?>>الكل</option>
                        <option value="active" <?= $filterStatus === 'active' ? 'selected' : ''; ?>>نشط</option>
                        <option value="inactive" <?= $filterStatus === 'inactive' ? 'selected' : ''; ?>>غير نشط</option>
                    </select>
                </div>
                <div class="employees-filter-group">
                    <label class="employees-filter-check">
                        <input type="checkbox" name="pay_window" value="7" <?= $filterPaySoon ? 'checked' : ''; ?>>
                        <span>قبض خلال 7 أيام</span>
                    </label>
                </div>
                <div class="employees-filter-actions">
                    <button type="submit" class="primary-btn">تطبيق</button>
                    <a class="secondary-btn" href="<?= $baseUrl ?>/employees.php">مسح</a>
                </div>
            </div>
        </form>
        <div class="table-wrapper">
            <table class="employees-table">
                <thead>
                    <tr>
                        <th>الموظف</th>
                        <th>الراتب</th>
                        <th>آخر زيادة</th>
                        <th>يوم القبض</th>
                        <th>الرصيد الحالي</th>
                        <th>المدفوع هذا الشهر</th>
                        <th>الخصومات</th>
                        <th>المتبقي للقبض</th>
                        <th>آخر سداد</th>
                        <th>الحالة</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$filteredEmployees): ?>
                        <tr class="empty-state"><td colspan="10">لا توجد نتائج مطابقة.</td></tr>
                    <?php else: ?>
                        <?php foreach ($filteredEmployees as $emp): ?>
                            <?php
                                $balance = (float) ($emp['balance'] ?? 0);
                                $balanceClass = 'employee-balance--clear';
                                if ($balance > 0.01) {
                                    $balanceClass = 'employee-balance--due';
                                } elseif ($balance < -0.01) {
                                    $balanceClass = 'employee-balance--advance';
                                }
                                $lastRaiseAmount = (float) ($emp['last_raise_amount'] ?? 0);
                            ?>
                            <tr>
                                <td>
                                    <div class="employee-name">
                                        <a href="<?= $baseUrl ?>/employee.php?id=<?= (int) $emp['id']; ?>" class="link">
                                            <strong><?= sanitize($emp['name']); ?></strong>
                                        </a>
                                        <span class="employee-meta">
                                            <?= sanitize($emp['job_title'] ?? '—'); ?> · <?= sanitize($emp['phone'] ?? '—'); ?>
                                        </span>
                                        <span class="employee-hire"><?= $emp['hire_date'] ? sanitize($emp['hire_date']) : '—'; ?></span>
                                    </div>
                                </td>
                                <td class="employee-amount"><?= format_currency((float) $emp['salary']); ?></td>
                                <td>
                                    <?php if ($lastRaiseAmount > 0.0001 && !empty($emp['last_raise_date'])): ?>
                                        <div class="employee-raise">
                                            <span class="employee-raise-amount">+<?= format_currency($lastRaiseAmount); ?></span>
                                            <span class="employee-raise-date"><?= sanitize($emp['last_raise_date']); ?></span>
                                        </div>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td class="employee-payday"><?= (int) ($emp['pay_day'] ?? 1); ?></td>
                                <td>
                                    <div class="employee-balance-cell">
                                        <span class="employee-amount employee-balance <?= $balanceClass; ?>"><?= format_currency($balance); ?></span>
                                        <span class="employee-balance-pill employee-balance-pill--<?= sanitize($emp['balance_state']); ?>"><?= sanitize($emp['balance_label']); ?></span>
                                    </div>
                                </td>
                                <td class="employee-amount"><?= format_currency((float) $emp['paid_month']); ?></td>
                                <td class="employee-amount"><?= format_currency((float) ($emp['total_deductions'] ?? 0)); ?></td>
                                <td>
                                    <div class="employee-next-pay">
                                        <span class="employee-countdown"><?= sanitize($emp['days_until_label']); ?></span>
                                        <span class="employee-badge <?= sanitize($emp['next_pay_badge']); ?>"><?= sanitize($emp['next_pay_label']); ?></span>
                                        <span class="employee-next-date"><?= sanitize($emp['next_pay_date'] ?? '—'); ?></span>
                                    </div>
                                </td>
                                <td><?= $emp['last_pay_date'] ? sanitize($emp['last_pay_date']) : '—'; ?></td>
                                <td><span class="employee-status status-<?= sanitize($emp['status']); ?>"><?= $statusOptions[$emp['status']] ?? $emp['status']; ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<?php
?>
</div>

<div id="employeeModal" class="modal" <?= $editingEmployee ? 'data-open-on-load="true"' : ''; ?>>
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2><?= $editingEmployee ? 'تعديل موظف' : 'إضافة موظف جديد'; ?> 👤</h2>
        </div>
        <form method="post" novalidate>
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" name="action" value="<?= $editingEmployee ? 'update_employee' : 'create_employee'; ?>">
            <?php if ($editingEmployee): ?>
                <input type="hidden" name="employee_id" value="<?= (int) $editingEmployee['id']; ?>">
            <?php endif; ?>
            <div class="modal-body">
                <div class="grid-two">
                    <div>
                        <label for="empName">اسم الموظف</label>
                        <input type="text" id="empName" name="name" value="<?= $editingEmployee ? sanitize($editingEmployee['name']) : ''; ?>" required>
                    </div>
                    <div>
                        <label for="empPhone">رقم الهاتف</label>
                        <input type="text" id="empPhone" name="phone" value="<?= $editingEmployee ? sanitize($editingEmployee['phone']) : ''; ?>">
                    </div>
                    <div>
                        <label for="empJob">المسمى الوظيفي</label>
                        <input type="text" id="empJob" name="job_title" value="<?= $editingEmployee ? sanitize($editingEmployee['job_title']) : ''; ?>">
                    </div>
                    <div>
                        <label for="empSalary">الراتب الشهري (ج.م)</label>
                        <input type="number" id="empSalary" name="salary" step="0.01" min="0" value="<?= $editingEmployee ? sanitize(number_format((float) $editingEmployee['salary'], 2, '.', '')) : '0'; ?>" required>
                    </div>
                    <div>
                        <label for="empPayDay">يوم القبض (1-31)</label>
                        <input type="number" id="empPayDay" name="pay_day" min="1" max="31" value="<?= $editingEmployee ? (int) ($editingEmployee['pay_day'] ?? 1) : 25; ?>" required>
                    </div>
                    <div>
                        <label for="empHireDate">تاريخ التعيين</label>
                        <input type="date" id="empHireDate" name="hire_date" value="<?= $editingEmployee && $editingEmployee['hire_date'] ? sanitize($editingEmployee['hire_date']) : ''; ?>">
                    </div>
                    <div>
                        <label for="empStatus">الحالة</label>
                        <select id="empStatus" name="status">
                            <?php foreach ($statusOptions as $k => $label): ?>
                                <option value="<?= $k; ?>" <?= $editingEmployee && $editingEmployee['status'] === $k ? 'selected' : ''; ?>><?= $label; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="grid-column:1/-1;">
                        <label for="empNotes">ملاحظات</label>
                        <textarea id="empNotes" name="notes" rows="2"><?= $editingEmployee ? sanitize($editingEmployee['notes'] ?? '') : ''; ?></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn"><?= $editingEmployee ? 'تحديث الموظف' : 'حفظ الموظف'; ?></button>
            </div>
        </form>
    </div>
</div>

<?php
include __DIR__ . '/includes/layout-end.php';
