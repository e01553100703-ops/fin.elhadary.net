<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('expenses.create');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');
$isAdmin = has_role('admin');

$expenseId = (int) ($_GET['id'] ?? 0);
$editing = $expenseId > 0;
$errors = [];

$priorityOptions = [
    'critical' => 'مهم جداً',
    'important' => 'متوسط الأهمية',
    'optional' => 'غير مهم'
];

// Load cash accounts: admins see all, regular users only see accounts they manage
if (has_role('admin')) {
    $cashAccounts = $db->query('SELECT id, name FROM cash_accounts ORDER BY name ASC')->fetchAll();
} else {
    $stmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE manager_id = :uid ORDER BY name ASC');
    $stmt->execute([':uid' => $user['id']]);
    $cashAccounts = $stmt->fetchAll();
}
$cashAccountIndex = [];
foreach ($cashAccounts as $account) {
    $cashAccountIndex[(int) $account['id']] = $account;
}

if ($editing) {
    $stmt = $db->prepare('SELECT * FROM expenses WHERE id = :id');
    $stmt->execute([':id' => $expenseId]);
    $expense = $stmt->fetch();
    if (!$expense) {
        set_flash('error', 'لم يتم العثور على المصروف المطلوب.');
        redirect('expenses.php');
    }
    if (!$isAdmin && (int) $expense['user_id'] !== (int) $user['id']) {
        set_flash('error', 'ليست لديك صلاحية لتعديل هذا المصروف.');
        redirect('expenses.php');
    }
    // Fetch the selected cash account for the expense being edited
    if ($expense['cash_transaction_id']) {
        $stmt = $db->prepare('SELECT account_id FROM cash_transactions WHERE id = :id');
        $stmt->execute([':id' => $expense['cash_transaction_id']]);
        $expense['cash_account_id'] = $stmt->fetchColumn() ?: null;
    }
} else {
    $expense = [
        'title' => '',
        'description' => '',
        'amount' => '',
        'expense_date' => date('Y-m-d'),
        'priority' => 'important',
        'user_id' => $user['id']
    ];
}

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة.';
    } else {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $amount = (float) ($_POST['amount'] ?? 0);
        $expenseDate = $_POST['expense_date'] ?? date('Y-m-d');
        $priority = $_POST['priority'] ?? 'important';
        $cashAccountId = (int) ($_POST['cash_account_id'] ?? 0);

        if ($title === '') {
            $errors[] = 'يرجى إدخال عنوان للمصروف.';
        }
        if ($amount <= 0) {
            $errors[] = 'قيمة المصروف يجب أن تكون أكبر من صفر.';
        }
        if (!array_key_exists($priority, $priorityOptions)) {
            $priority = 'important';
        }

        if ($cashAccountId <= 0) {
            $errors[] = 'يرجى اختيار الصندوق الذي تم الصرف منه.';
        } elseif (!isset($cashAccountIndex[$cashAccountId])) {
            $errors[] = 'الصندوق المحدد غير موجود أو ليس لديك صلاحية الوصول إليه.';
        }

        if (!$errors) {
            try {
                $db->beginTransaction();

                // Check cash account balance
                $balStmt = $db->prepare('SELECT COALESCE(ca.opening_balance,0) + COALESCE(SUM(ct.amount),0) AS balance FROM cash_accounts ca LEFT JOIN cash_transactions ct ON ct.account_id = ca.id WHERE ca.id = :id GROUP BY ca.id');
                $balStmt->execute([':id' => $cashAccountId]);
                $balance = (float) ($balStmt->fetchColumn() ?: 0.0);

                // When editing, the available balance should include the old amount of the expense
                $availableBalance = $editing ? $balance + (float) $expense['amount'] : $balance;

                if ($availableBalance < $amount) {
                    throw new RuntimeException('رصيد الصندوق المختار (' . format_currency($availableBalance) . ') لا يكفي لتغطية قيمة المصروف.');
                }

                if ($editing) {
                    // Update existing expense
                    $stmt = $db->prepare('UPDATE expenses SET title = :title, description = :description, amount = :amount, expense_date = :expense_date, priority = :priority WHERE id = :id');
                    $stmt->execute([
                        ':title' => $title,
                        ':description' => $description ?: null,
                        ':amount' => $amount,
                        ':expense_date' => $expenseDate,
                        ':priority' => $priority,
                        ':id' => $expenseId
                    ]);

                    // Create a cash transaction for the expense
                    $cashDesc = 'مصروف: ' . $title;
                    $existingTxId = $expense['cash_transaction_id'] ? (int) $expense['cash_transaction_id'] : 0;

                    if ($existingTxId > 0) {
                        $updateCash = $db->prepare('UPDATE cash_transactions SET account_id = :account_id, amount = :amount, description = :description WHERE id = :id');
                        $updateCash->execute([
                            ':account_id' => $cashAccountId,
                            ':amount' => -1 * $amount,
                            ':description' => $cashDesc,
                            ':id' => $existingTxId
                        ]);
                    } else {
                        $insertCash = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
                        $insertCash->execute([':account_id' => $cashAccountId, ':user_id' => $user['id'], ':amount' => -1 * $amount, ':description' => $cashDesc]);
                        $newTxId = (int) $db->lastInsertId();
                        $db->prepare('UPDATE expenses SET cash_transaction_id = :tx_id WHERE id = :id')->execute([':tx_id' => $newTxId, ':id' => $expenseId]);
                    }

                } else {
                    // Create new expense
                    $stmt = $db->prepare('INSERT INTO expenses (title, description, amount, expense_date, priority, user_id) VALUES (:title, :description, :amount, :expense_date, :priority, :user_id)');
                    $stmt->execute([':title' => $title, ':description' => $description ?: null, ':amount' => $amount, ':expense_date' => $expenseDate, ':priority' => $priority, ':user_id' => $user['id']]);
                    $newExpenseId = (int) $db->lastInsertId();

                    // Create a cash transaction for the expense
                    $cashDesc = 'مصروف: ' . $title;
                    $insertCash = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
                    $insertCash->execute([':account_id' => $cashAccountId, ':user_id' => $user['id'], ':amount' => -1 * $amount, ':description' => $cashDesc]);
                    $cashTxId = (int) $db->lastInsertId();

                    // Link cash transaction to expense
                    $db->prepare('UPDATE expenses SET cash_transaction_id = :tx_id WHERE id = :id')->execute([':tx_id' => $cashTxId, ':id' => $newExpenseId]);

                }

                $db->commit();

                // Log and set flash message only after successful commit
                if ($editing) {
                    log_action($user['id'], 'update', 'expense', $expenseId, ['title' => $title, 'amount' => $amount, 'cash_account_id' => $cashAccountId]);
                    set_flash('success', 'تم تحديث المصروف وخصمه من الصندوق.');
                } else {
                    log_action($user['id'], 'create', 'expense', $newExpenseId, ['title' => $title, 'amount' => $amount, 'cash_account_id' => $cashAccountId]);
                    set_flash('success', 'تم تسجيل المصروف وخصمه من الصندوق.');
                }

                redirect('expenses.php');

            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $errors[] = 'حدث خطأ: ' . $e->getMessage();
            }
        }

        $expense = [
            'title' => $title,
            'description' => $description,
            'amount' => $amount,
            'expense_date' => $expenseDate,
            'priority' => $priority,
            'user_id' => $user['id'],
            'cash_account_id' => $cashAccountId
        ];
    }
}

$pageTitle = $editing ? 'تعديل مصروف' : 'تسجيل مصروف جديد';
$headerTitle = $pageTitle;
$headerSubtitle = 'إدارة المصاريف وتصنيف أهميتها.';
$activePage = 'expenses_create';

include __DIR__ . '/includes/layout-start.php';
?>

<?php if ($errors): ?>
    <?php foreach ($errors as $error): ?>
        <div class="flash flash-error"><?= sanitize($error); ?></div>
    <?php endforeach; ?>
<?php endif; ?>

<section class="panel">
    <header class="panel-header"><?= $editing ? 'تحديث بيانات المصروف' : 'إضافة مصروف جديد'; ?></header>
    <div class="panel-body">
        <form method="post" class="grid-two" novalidate>
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <div>
                <label for="expenseTitle">عنوان المصروف</label>
                <input type="text" id="expenseTitle" name="title" value="<?= sanitize($expense['title']); ?>" required>
            </div>
            <div>
                <label for="expenseAmount">المبلغ (ج.م)</label>
                <input type="number" id="expenseAmount" name="amount" step="0.01" min="0" value="<?= sanitize($expense['amount']); ?>" required>
            </div>
            <div>
                <label for="expenseDate">تاريخ الصرف</label>
                <input type="date" id="expenseDate" name="expense_date" value="<?= sanitize($expense['expense_date']); ?>" required>
            </div>
            <div>
                <label for="expensePriority">درجة الأهمية</label>
                <select id="expensePriority" name="priority">
                    <?php foreach ($priorityOptions as $value => $label): ?>
                        <option value="<?= $value; ?>" <?= $expense['priority'] === $value ? 'selected' : ''; ?>><?= $label; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="cashAccountSelect">الصندوق</label>
                <select id="cashAccountSelect" name="cash_account_id" required <?= !$cashAccounts ? 'disabled' : '' ?>>
                    <option value="">اختر الصندوق الذي تم الصرف منه</option>
                    <?php foreach ($cashAccounts as $ca): ?>
                        <option value="<?= (int) $ca['id']; ?>" <?= ($expense['cash_account_id'] ?? 0) == $ca['id'] ? 'selected' : '' ?>>
                            <?= sanitize($ca['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (!$cashAccounts): ?>
                    <p class="helper-text">لا توجد صناديق متاحة لك. يرجى التواصل مع المسؤول.</p>
                <?php endif; ?>
            </div>
            <div style="grid-column: 1 / -1;">
                <label for="expenseDescription">الوصف</label>
                <textarea id="expenseDescription" name="description" rows="4"><?= sanitize($expense['description'] ?? ''); ?></textarea>
            </div>
            <div class="form-actions" style="grid-column: 1 / -1; justify-content:flex-end;">
                <a class="secondary-btn" href="<?= $baseUrl ?>/expenses.php">رجوع لقائمة المصاريف</a>
                <button type="submit" class="primary-btn"><?= $editing ? 'تحديث المصروف' : 'حفظ المصروف'; ?></button>
            </div>
        </form>
    </div>
</section>

<?php
include __DIR__ . '/includes/layout-end.php';
