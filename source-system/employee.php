<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('employees.manage');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

$employeeId = (int) ($_GET['id'] ?? 0);
if ($employeeId <= 0) {
    set_flash('error', 'لم يتم تحديد الموظف.');
    redirect('employees.php');
}

$empStmt = $db->prepare('SELECT * FROM employees WHERE id = :id LIMIT 1');
$empStmt->execute([':id' => $employeeId]);
$employee = $empStmt->fetch();

if (!$employee) {
    set_flash('error', 'الموظف غير موجود.');
    redirect('employees.php');
}

$statusOptions = [
    'active' => 'نشط',
    'inactive' => 'غير نشط'
];
$paymentTypes = [
    'salary' => 'راتب',
    'withdrawal' => 'سحب/سلفة',
    'deduction' => 'خصم',
    'bonus' => 'حافز',
    'commission' => 'عمولة/نسبة'
];
$isAdmin = has_role('admin');

if ($isAdmin) {
    $cashAccounts = $db->query('SELECT id, name FROM cash_accounts ORDER BY name ASC')->fetchAll();
} else {
    $cashStmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE manager_id = :uid ORDER BY name ASC');
    $cashStmt->execute([':uid' => (int) $user['id']]);
    $cashAccounts = $cashStmt->fetchAll();
}
$cashAccountIndex = [];
foreach ($cashAccounts as $account) {
    $cashAccountIndex[(int) $account['id']] = $account;
}
$defaultCashAccountId = count($cashAccounts) === 1 ? (int) $cashAccounts[0]['id'] : 0;

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. حاول مرة أخرى.');
        redirect('employee.php?id=' . $employeeId);
    }
    $action = $_POST['action'] ?? '';
    try {
        switch ($action) {
            case 'add_salary_payment':
                $amount = round(normalize_numeric_input($_POST['amount'] ?? 0), 2);
                $paymentDate = trim($_POST['payment_date'] ?? date('Y-m-d'));
                $notes = trim($_POST['notes'] ?? '');
                $type = $_POST['type'] ?? 'salary';
                $reference = trim($_POST['reference'] ?? '');
                $percent = isset($_POST['percent']) ? normalize_numeric_input($_POST['percent']) : 0.0;
                $baseAmount = isset($_POST['base_amount']) ? normalize_numeric_input($_POST['base_amount']) : 0.0;
                $cashAccountId = (int) ($_POST['cash_account_id'] ?? 0);

                if (!array_key_exists($type, $paymentTypes)) {
                    $type = 'salary';
                }
                $requiresCashAccount = $type !== 'deduction';

                if ($type === 'commission' && $amount <= 0 && $baseAmount > 0 && $percent > 0) {
                    $amount = round($baseAmount * ($percent / 100), 2);
                }

                if ($amount <= 0) {
                    throw new RuntimeException('يرجى إدخال مبلغ السداد.');
                }
                if ($paymentDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) {
                    throw new RuntimeException('صيغة تاريخ السداد غير صحيحة.');
                }
                if ($type === 'commission' && $reference === '' && $baseAmount > 0 && $percent > 0) {
                    $reference = 'نسبة ' . rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.') . '% من ' . number_format($baseAmount, 2, '.', '');
                }
                if ($requiresCashAccount && $cashAccountId <= 0 && $defaultCashAccountId > 0) {
                    $cashAccountId = $defaultCashAccountId;
                }
                if ($requiresCashAccount) {
                    if ($cashAccountId <= 0) {
                        throw new RuntimeException('يرجى اختيار الخزنة التي سيتم الصرف منها.');
                    }
                    if (!isset($cashAccountIndex[$cashAccountId])) {
                        throw new RuntimeException('الخزنة المحددة غير متاحة لك.');
                    }
                }

                $db->beginTransaction();

                $cashTransactionId = null;
                if ($requiresCashAccount) {
                    $balanceStmt = $db->prepare('
                        SELECT COALESCE(ca.opening_balance, 0) + COALESCE(SUM(ct.amount), 0) AS balance
                        FROM cash_accounts ca
                        LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
                        WHERE ca.id = :id
                        GROUP BY ca.id
                    ');
                    $balanceStmt->execute([':id' => $cashAccountId]);
                    $balance = (float) ($balanceStmt->fetchColumn() ?: 0.0);
                    if ($balance < $amount) {
                        throw new RuntimeException('رصيد الخزنة (' . format_currency($balance) . ') غير كافٍ للصرف.');
                    }

                    $cashLabel = $paymentTypes[$type] ?? 'دفعة';
                    $cashDescription = 'دفع ' . $cashLabel . ' للموظف: ' . $employee['name'];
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
                        ':description' => $cashDescription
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
                    ':notes' => $notes !== '' ? $notes : null
                ]);

                $paymentId = (int) $db->lastInsertId();
                $db->commit();

                log_action($user['id'], 'create', 'employee_payment', $paymentId, [
                    'employee_id' => $employeeId,
                    'amount' => $amount,
                    'type' => $type,
                    'reference' => $reference !== '' ? $reference : null,
                    'cash_account_id' => $requiresCashAccount ? $cashAccountId : null,
                    'cash_transaction_id' => $cashTransactionId
                ]);
                set_flash('success', $requiresCashAccount ? 'تم تسجيل الدفعة وخصمها من الخزنة.' : 'تم تسجيل حركة الخصم للموظف.');
                break;
            default:
                throw new RuntimeException('إجراء غير معروف.');
        }
    } catch (RuntimeException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        set_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        set_flash('error', 'حدث خطأ غير متوقع: ' . $e->getMessage());
    }

    redirect('employee.php?id=' . $employeeId);
}

$totalPaidStmt = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM employee_payments WHERE employee_id = :id AND (type IS NULL OR type <> "deduction")');
$totalPaidStmt->execute([':id' => $employeeId]);
$totalPaid = (float) $totalPaidStmt->fetchColumn();

$totalDeductionsStmt = $db->prepare('SELECT COALESCE(SUM(amount),0) FROM employee_payments WHERE employee_id = :id AND type = "deduction"');
$totalDeductionsStmt->execute([':id' => $employeeId]);
$totalDeductions = (float) $totalDeductionsStmt->fetchColumn();

$monthPaidStmt = $db->prepare('
    SELECT COALESCE(SUM(amount),0) FROM employee_payments
    WHERE employee_id = :id AND payment_date BETWEEN :start AND :end AND (type IS NULL OR type <> "deduction")
');
$monthPaidStmt->execute([
    ':id' => $employeeId,
    ':start' => date('Y-m-01'),
    ':end' => date('Y-m-t')
]);
$paidThisMonth = (float) $monthPaidStmt->fetchColumn();

$lastPaymentStmt = $db->prepare('SELECT payment_date, amount FROM employee_payments WHERE employee_id = :id AND (type IS NULL OR type <> "deduction") ORDER BY payment_date DESC, id DESC LIMIT 1');
$lastPaymentStmt->execute([':id' => $employeeId]);
$lastPayment = $lastPaymentStmt->fetch();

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
$payDay = $normalizePayDay($employee['pay_day'] ?? 1);
$startValue = $employee['salary_effective_date'] ?: ($employee['hire_date'] ?: ($employee['created_at'] ? substr((string) $employee['created_at'], 0, 10) : ''));
try {
    $startDate = $startValue !== '' ? new DateTimeImmutable($startValue) : $today;
} catch (Throwable $e) {
    $startDate = $today;
}
$cycles = $calculateCycles($startDate, $today, $payDay);
$accruedCarry = (float) ($employee['accrued_carry'] ?? 0);
$accruedTotal = $accruedCarry + ($cycles * (float) $employee['salary']);
$balance = $accruedTotal - $totalPaid - $totalDeductions;
$nextPayDate = $nextPayDateFor($today, $payDay);
$nextPayLabel = $nextPayDate->format('Y-m-d');
$nextPayIsToday = $nextPayLabel === $today->format('Y-m-d');

$paymentsStmt = $db->prepare('
    SELECT p.*, u.full_name AS user_name, ca.name AS cash_account_name
    FROM employee_payments p
    INNER JOIN users u ON u.id = p.user_id
    LEFT JOIN cash_accounts ca ON ca.id = p.cash_account_id
    WHERE p.employee_id = :id
    ORDER BY p.payment_date DESC, p.created_at DESC
');
$paymentsStmt->execute([':id' => $employeeId]);
$payments = $paymentsStmt->fetchAll();

$pageTitle = 'الموظف: ' . sanitize($employee['name']);
$headerTitle = sanitize($employee['name']);
$headerSubtitle = 'عرض بيانات الموظف وسجل الرواتب.';
$activePage = 'employees';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="employee-page">
<section class="panel employees-panel">
    <header class="panel-header employees-panel-header">
        <div class="employee-header-title">
            <span>ملخص الرواتب 👤</span>
            <span class="employee-header-sub">رقم الموظف: #<?= (int) $employeeId; ?></span>
        </div>
        <div class="employee-action-bar">
            <a class="secondary-btn" href="<?= $baseUrl ?>/employees.php">رجوع للقائمة</a>
            <button type="button" class="action-btn action-edit" id="openEmployeeModalBtn">تعديل</button>
            <button
                type="button"
                class="action-btn action-raise open-salary-modal"
                data-employee-id="<?= (int) $employeeId; ?>"
                data-name="<?= sanitize($employee['name']); ?>"
                data-salary="<?= number_format((float) $employee['salary'], 2, '.', ''); ?>"
            >زيادة مرتب</button>
            <button type="button" class="action-btn action-withdraw js-employee-quick" data-type="withdrawal">سحب</button>
            <button type="button" class="action-btn action-deduct js-employee-quick" data-type="deduction">خصم</button>
            <form method="post" action="<?= $baseUrl ?>/employees.php" onsubmit="return confirm('تأكيد حذف الموظف؟');">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="delete_employee">
                <input type="hidden" name="employee_id" value="<?= (int) $employeeId; ?>">
                <input type="hidden" name="redirect_to" value="employees.php">
                <button type="submit" class="action-btn action-delete">حذف</button>
            </form>
        </div>
    </header>
    <div class="panel-body">
        <div class="stats-grid employees-stats">
            <article class="stat-card stat-card--salary">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">💼</span>
                    <p class="stat-title">الراتب الشهري</p>
                </div>
                <p class="stat-value"><?= format_currency((float) $employee['salary']); ?></p>
                <p class="stat-trend">يوم القبض: <?= $payDay; ?></p>
            </article>
            <article class="stat-card stat-card--due">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">⏳</span>
                    <p class="stat-title">الرصيد الحالي</p>
                </div>
                <p class="stat-value"><?= format_currency($balance); ?></p>
                <p class="stat-trend">إجمالي المستحق حتى الآن</p>
            </article>
            <article class="stat-card stat-card--paid">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">✅</span>
                    <p class="stat-title">المدفوع هذا الشهر</p>
                </div>
                <p class="stat-value"><?= format_currency($paidThisMonth); ?></p>
                <p class="stat-trend">دفعات شهرية</p>
            </article>
            <article class="stat-card stat-card--deductions">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">🔻</span>
                    <p class="stat-title">إجمالي الخصومات</p>
                </div>
                <p class="stat-value"><?= format_currency($totalDeductions); ?></p>
                <p class="stat-trend">خصومات مسجلة</p>
            </article>
            <article class="stat-card stat-card--next">
                <div class="stat-head">
                    <span class="stat-emoji" aria-hidden="true">📅</span>
                    <p class="stat-title">موعد القبض القادم</p>
                </div>
                <p class="stat-value"><?= sanitize($nextPayLabel); ?></p>
                <p class="stat-trend"><?= $nextPayIsToday ? 'اليوم' : 'قادم'; ?></p>
            </article>
        </div>
    </div>
</section>

<section class="panel employees-panel" id="employeePaymentSection">
    <header class="panel-header">تسجيل حركة مالية</header>
    <div class="panel-body">
        <form method="post" class="grid-two" novalidate>
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" name="action" value="add_salary_payment">
            <input type="hidden" name="employee_id" value="<?= (int) $employeeId; ?>">
            <div>
                <label>الموظف</label>
                <input type="text" value="<?= sanitize($employee['name']); ?>" readonly>
            </div>
            <div>
                <label for="payType">نوع الحركة</label>
                <select id="payType" name="type">
                    <?php foreach ($paymentTypes as $k => $label): ?>
                        <option value="<?= $k; ?>"><?= $label; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="salaryAmount">المبلغ (ج.م)</label>
                <input type="number" id="salaryAmount" name="amount" min="0" step="0.01" required>
            </div>
            <div>
                <label for="salaryDate">تاريخ السداد</label>
                <input type="date" id="salaryDate" name="payment_date" value="<?= date('Y-m-d'); ?>" required>
            </div>
            <div id="cashAccountFieldWrap">
                <label for="payCashAccount">الخزنة</label>
                <select id="payCashAccount" name="cash_account_id" data-no-accounts="<?= !$cashAccounts ? '1' : '0'; ?>" <?= !$cashAccounts ? 'disabled' : ''; ?>>
                    <option value="">اختر الخزنة</option>
                    <?php foreach ($cashAccounts as $account): ?>
                        <option value="<?= (int) $account['id']; ?>" <?= $defaultCashAccountId === (int) $account['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($account['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (!$cashAccounts): ?>
                    <p class="helper-text">لا توجد خزنة متاحة لك حالياً.</p>
                <?php endif; ?>
            </div>
            <div>
                <label for="baseAmount">مبلغ أساس (للحسبة النسبية)</label>
                <input type="number" id="baseAmount" name="base_amount" min="0" step="0.01" placeholder="مثال: إجمالي بيع">
            </div>
            <div>
                <label for="percent">النسبة %</label>
                <input type="number" id="percent" name="percent" min="0" step="0.01" placeholder="مثال: 5">
            </div>
            <div style="grid-column:1/-1;">
                <label for="reference">مرجع/سبب</label>
                <input type="text" id="reference" name="reference" placeholder="مثال: حافز اجتهاد أو نسبة من صفقة رقم 123">
            </div>
            <div style="grid-column:1/-1;">
                <label for="salaryNotes">ملاحظات</label>
                <input type="text" id="salaryNotes" name="notes" placeholder="بيان السداد (اختياري)">
            </div>
            <div class="form-actions" style="grid-column:1/-1; justify-content:flex-end;">
                <button type="button" class="secondary-btn" id="fillSalaryBtn" data-salary="<?= number_format((float) $employee['salary'], 2, '.', ''); ?>">استخدام الراتب الأساسي</button>
                <button type="submit" class="primary-btn">تسجيل الحركة</button>
            </div>
        </form>
    </div>
</section>

<div id="employeeModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>تعديل بيانات الموظف</h2>
        </div>
        <form method="post" action="<?= $baseUrl ?>/employees.php" novalidate>
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" name="action" value="update_employee">
            <input type="hidden" name="employee_id" value="<?= (int) $employeeId; ?>">
            <input type="hidden" name="redirect_to" value="employee.php?id=<?= (int) $employeeId; ?>">
            <div class="modal-body">
                <div class="grid-two">
                    <div>
                        <label for="empName">اسم الموظف</label>
                        <input type="text" id="empName" name="name" value="<?= sanitize($employee['name']); ?>" required>
                    </div>
                    <div>
                        <label for="empPhone">رقم الهاتف</label>
                        <input type="text" id="empPhone" name="phone" value="<?= sanitize($employee['phone'] ?? ''); ?>">
                    </div>
                    <div>
                        <label for="empJob">المسمى الوظيفي</label>
                        <input type="text" id="empJob" name="job_title" value="<?= sanitize($employee['job_title'] ?? ''); ?>">
                    </div>
                    <div>
                        <label for="empSalary">الراتب الشهري (ج.م)</label>
                        <input type="number" id="empSalary" name="salary" step="0.01" min="0" value="<?= sanitize(number_format((float) $employee['salary'], 2, '.', '')); ?>" required>
                    </div>
                    <div>
                        <label for="empPayDay">يوم القبض (1-31)</label>
                        <input type="number" id="empPayDay" name="pay_day" min="1" max="31" value="<?= (int) ($employee['pay_day'] ?? 1); ?>" required>
                    </div>
                    <div>
                        <label for="empHireDate">تاريخ التعيين</label>
                        <input type="date" id="empHireDate" name="hire_date" value="<?= $employee['hire_date'] ? sanitize($employee['hire_date']) : ''; ?>">
                    </div>
                    <div>
                        <label for="empStatus">الحالة</label>
                        <select id="empStatus" name="status">
                            <?php foreach ($statusOptions as $k => $label): ?>
                                <option value="<?= $k; ?>" <?= ($employee['status'] ?? '') === $k ? 'selected' : ''; ?>><?= $label; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="grid-column:1/-1;">
                        <label for="empNotes">ملاحظات</label>
                        <textarea id="empNotes" name="notes" rows="2"><?= sanitize($employee['notes'] ?? ''); ?></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn">تحديث الموظف</button>
            </div>
        </form>
    </div>
</div>

<div id="salaryIncreaseModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>زيادة مرتب الموظف</h2>
        </div>
        <form method="post" action="<?= $baseUrl ?>/employees.php" novalidate>
            <div class="modal-body">
                <div class="grid-two">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                    <input type="hidden" name="action" value="adjust_salary">
                    <input type="hidden" name="employee_id" id="salaryEmployeeId" value="<?= (int) $employeeId; ?>">
                    <input type="hidden" name="redirect_to" value="employee.php?id=<?= (int) $employeeId; ?>">
                    <div>
                        <label for="salaryEmployeeName">الموظف</label>
                        <input type="text" id="salaryEmployeeName" value="<?= sanitize($employee['name']); ?>" readonly>
                    </div>
                    <div>
                        <label for="salaryCurrent">الراتب الحالي</label>
                        <input type="text" id="salaryCurrent" value="<?= format_currency((float) $employee['salary']); ?>" readonly>
                    </div>
                    <div>
                        <label for="salaryIncrease">قيمة الزيادة (ج.م)</label>
                        <input type="number" id="salaryIncrease" name="increase_amount" min="0" step="0.01" required>
                    </div>
                    <div>
                        <label for="salaryNew">الراتب الجديد</label>
                        <input type="text" id="salaryNew" value="<?= format_currency((float) $employee['salary']); ?>" readonly>
                    </div>
                    <div style="grid-column:1/-1;">
                        <p class="helper-text" style="margin:0;">سيتم تطبيق الزيادة من اليوم تلقائياً.</p>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn">حفظ الزيادة</button>
            </div>
        </form>
    </div>
</div>

<section class="panel employees-panel">
    <header class="panel-header">سجل سدادات الرواتب والحوافز</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table class="employees-table">
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>النوع</th>
                        <th>المبلغ</th>
                        <th>الخزنة</th>
                        <th>المرجع</th>
                        <th>ملاحظات</th>
                        <th>المستخدم</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$payments): ?>
                        <tr class="empty-state"><td colspan="7">لا توجد سدادات مسجلة لهذا الموظف.</td></tr>
                    <?php else: ?>
                        <?php foreach ($payments as $pay): ?>
                            <?php
                                $ptype = $pay['type'] ?? 'salary';
                                $ptypeLabel = $paymentTypes[$ptype] ?? $ptype;
                                $badgeClass = $ptype === 'deduction' ? 'status-pending' : ($ptype === 'bonus' ? 'status-on_hold' : ($ptype === 'commission' ? 'status-in_progress' : 'status-completed'));
                                $amountValue = (float) $pay['amount'];
                                $amountClass = $ptype === 'deduction' ? 'employee-amount--deduction' : '';
                            ?>
                            <tr>
                                <td><?= sanitize($pay['payment_date']); ?></td>
                                <td><span class="badge <?= $badgeClass; ?>"><?= sanitize($ptypeLabel); ?></span></td>
                                <td class="employee-amount <?= $amountClass; ?>"><?= $ptype === 'deduction' ? '-' : ''; ?><?= format_currency($amountValue); ?></td>
                                <td><?= sanitize($pay['cash_account_name'] ?? ($ptype === 'deduction' ? '—' : 'غير محددة')); ?></td>
                                <td><?= sanitize($pay['reference'] ?? '—'); ?></td>
                                <td><?= sanitize($pay['notes'] ?? '—'); ?></td>
                                <td><?= sanitize($pay['user_name']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const fillBtn = document.getElementById('fillSalaryBtn');
    const amountInput = document.getElementById('salaryAmount');
    const typeSelect = document.getElementById('payType');
    const cashWrap = document.getElementById('cashAccountFieldWrap');
    const cashSelect = document.getElementById('payCashAccount');
    const baseInput = document.getElementById('baseAmount');
    const percentInput = document.getElementById('percent');
    if (fillBtn && amountInput) {
        fillBtn.addEventListener('click', function () {
            const val = this.getAttribute('data-salary') || '';
            if (val) {
                amountInput.value = val;
                amountInput.focus({ preventScroll: true });
            }
        });
    }
    if (typeSelect && fillBtn) {
        typeSelect.addEventListener('change', function () {
            const isSalary = this.value === 'salary' || this.value === 'withdrawal';
            fillBtn.style.display = isSalary ? 'inline-flex' : 'none';

            const needsCash = this.value !== 'deduction';
            if (cashSelect) {
                cashSelect.required = needsCash;
                cashSelect.disabled = !needsCash || cashSelect.getAttribute('data-no-accounts') === '1';
            }
            if (cashWrap) {
                cashWrap.style.opacity = needsCash ? '1' : '0.6';
            }
        });
        typeSelect.dispatchEvent(new Event('change'));
    }
    function maybeCalcCommission() {
        if (!typeSelect || typeSelect.value !== 'commission') return;
        if (!amountInput || !baseInput || !percentInput) return;
        const base = parseFloat(baseInput.value || '0');
        const perc = parseFloat(percentInput.value || '0');
        if (base > 0 && perc > 0) {
            const computed = (base * (perc / 100)).toFixed(2);
            amountInput.value = computed;
        }
    }
    if (baseInput) baseInput.addEventListener('input', maybeCalcCommission);
    if (percentInput) percentInput.addEventListener('input', maybeCalcCommission);
    if (typeSelect) typeSelect.addEventListener('change', maybeCalcCommission);

    const quickButtons = document.querySelectorAll('.js-employee-quick');
    if (quickButtons.length && typeSelect) {
        quickButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const type = btn.getAttribute('data-type') || 'withdrawal';
                typeSelect.value = type;
                typeSelect.dispatchEvent(new Event('change'));
                if (amountInput) {
                    amountInput.value = '';
                }
                const section = document.getElementById('employeePaymentSection');
                if (section) {
                    section.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
                if (amountInput) {
                    amountInput.focus({ preventScroll: true });
                }
            });
        });
    }
});
</script>

<?php
?>
</div>

<?php
include __DIR__ . '/includes/layout-end.php';
