<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('cash.view');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');
$isAdmin = has_role('admin');

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة.');
        redirect('cash.php');
    }

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'create_account':
                if (!$isAdmin) {
                    throw new RuntimeException('صلاحياتك لا تسمح بإنشاء صناديق نقدية.');
                }

                $name = trim($_POST['account_name'] ?? '');
                if ($name !== '') {
                    $name = preg_replace('/\s+/u', ' ', $name);
                    $name = trim($name);
                }
                $managerId = (int) ($_POST['manager_id'] ?? 0);
                $openingBalance = normalize_numeric_input($_POST['opening_balance'] ?? 0);

                if ($name === '') {
                    throw new RuntimeException('يرجى إدخال اسم الصندوق.');
                }

                $stmt = $db->prepare('INSERT INTO cash_accounts (name, manager_id, opening_balance) VALUES (:name, :manager_id, :opening_balance)');
                $stmt->execute([
                    ':name' => $name,
                    ':manager_id' => $managerId > 0 ? $managerId : null,
                    ':opening_balance' => $openingBalance
                ]);

                log_action($user['id'], 'create', 'cash_account', (int) $db->lastInsertId(), ['name' => $name, 'opening_balance' => $openingBalance]);
                set_flash('success', 'تم إنشاء الصندوق بنجاح.');
                break;

            case 'add_transaction':
                $accountId = (int) ($_POST['account_id'] ?? 0);
                $type = $_POST['type'] ?? 'deposit';
                $amount = normalize_numeric_input($_POST['amount'] ?? 0);
                $description = trim($_POST['description'] ?? '');

                if ($accountId <= 0 || $amount <= 0) {
                    throw new RuntimeException('بيانات الحركة النقدية غير صالحة.');
                }

                if (!in_array($type, ['deposit', 'withdraw'], true)) {
                    $type = 'deposit';
                }

                $accountStmt = $db->prepare('
                    SELECT ca.id,
                           ca.name,
                           COALESCE(ca.opening_balance, 0) + COALESCE(SUM(ct.amount), 0) AS balance
                    FROM cash_accounts ca
                    LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
                    WHERE ca.id = :id
                    GROUP BY ca.id, ca.name, ca.opening_balance
                ');
                $accountStmt->execute([':id' => $accountId]);
                $accountRow = $accountStmt->fetch();
                if (!$accountRow) {
                    throw new RuntimeException('الصندوق المحدد غير موجود.');
                }

                if ($type === 'withdraw' && (float) $accountRow['balance'] < $amount) {
                    throw new RuntimeException('رصيد الصندوق (' . format_currency((float) $accountRow['balance']) . ') غير كافٍ لإتمام السحب.');
                }

                if ($type === 'withdraw') {
                    $amount *= -1;
                }

                $stmt = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
                $stmt->execute([
                    ':account_id' => $accountId,
                    ':user_id' => $user['id'],
                    ':amount' => $amount,
                    ':description' => $description !== '' ? $description : null
                ]);

                log_action($user['id'], 'create', 'cash_transaction', (int) $db->lastInsertId(), ['account_id' => $accountId, 'amount' => $amount]);
                set_flash('success', 'تم تسجيل الحركة النقدية بنجاح.');
                break;

            case 'transfer_funds':
                if (!user_can('cash.transfer')) {
                    throw new RuntimeException('ليست لديك صلاحية نقل الأموال.');
                }

                $fromAccountId = (int) ($_POST['from_account_id'] ?? 0);
                $toAccountId = (int) ($_POST['to_account_id'] ?? 0);
                $amount = normalize_numeric_input($_POST['transfer_amount'] ?? 0);
                $description = trim($_POST['transfer_description'] ?? '');

                if ($fromAccountId <= 0 || $toAccountId <= 0 || $amount <= 0) {
                    throw new RuntimeException('يرجى تعبئة جميع حقول نموذج النقل بشكل صحيح.');
                }
                if ($fromAccountId === $toAccountId) {
                    throw new RuntimeException('لا يمكن نقل الأموال إلى نفس الصندوق.');
                }

                // Check source account balance
                $balStmt = $db->prepare('SELECT COALESCE(ca.opening_balance, 0) + COALESCE(SUM(ct.amount), 0) AS balance FROM cash_accounts ca LEFT JOIN cash_transactions ct ON ct.account_id = ca.id WHERE ca.id = :id GROUP BY ca.id');
                $balStmt->execute([':id' => $fromAccountId]);
                $sourceRow = $balStmt->fetch();
                if (!$sourceRow) {
                    throw new RuntimeException('الصندوق المصدر غير موجود.');
                }
                $sourceBalance = (float) $sourceRow['balance'];

                if ($sourceBalance < $amount) {
                    throw new RuntimeException('رصيد الصندوق المصدر (' . format_currency($sourceBalance) . ') غير كافٍ لتغطية المبلغ المراد نقله.');
                }

                $destStmt = $db->prepare('SELECT id FROM cash_accounts WHERE id = :id');
                $destStmt->execute([':id' => $toAccountId]);
                if (!$destStmt->fetchColumn()) {
                    throw new RuntimeException('الصندوق الهدف غير موجود.');
                }


                $db->beginTransaction();

                // Withdraw from source
                $withdrawDesc = 'نقل إلى صندوق آخر' . ($description ? " - {$description}" : '');
                $stmt = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
                $stmt->execute([
                    ':account_id' => $fromAccountId,
                    ':user_id' => $user['id'],
                    ':amount' => -$amount,
                    ':description' => $withdrawDesc
                ]);
                $withdrawId = (int) $db->lastInsertId();

                // Deposit to destination
                $depositDesc = 'استلام من صندوق آخر' . ($description ? " - {$description}" : '');
                $stmt->execute([
                    ':account_id' => $toAccountId,
                    ':user_id' => $user['id'],
                    ':amount' => $amount,
                    ':description' => $depositDesc
                ]);
                $depositId = (int) $db->lastInsertId();

                $db->commit();

                $logDetails = ['from' => $fromAccountId, 'to' => $toAccountId, 'amount' => $amount, 'withdraw_tx' => $withdrawId, 'deposit_tx' => $depositId];
                log_action($user['id'], 'transfer', 'cash', null, $logDetails);
                set_flash('success', 'تم نقل المبلغ بنجاح بين الصناديق.');
                break;

            case 'delete_account':
                if (!$isAdmin) {
                    throw new RuntimeException('صلاحياتك لا تسمح بحذف الصندوق.');
                }

                $accountId = (int) ($_POST['account_id'] ?? 0);
                if ($accountId <= 0) {
                    throw new RuntimeException('لم يتم العثور على الصندوق.');
                }

                $db->prepare('DELETE FROM cash_accounts WHERE id = :id')->execute([':id' => $accountId]);
                log_action($user['id'], 'delete', 'cash_account', $accountId);
                set_flash('success', 'تم حذف الصندوق وجميع حركاته.');
                break;

            default:
                set_flash('error', 'إجراء غير معروف.');
        }
    } catch (RuntimeException $e) {
        set_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }
        set_flash('error', 'حدث خطأ غير متوقع: ' . $e->getMessage());
    }

    redirect('cash.php');
}

$accountsStmt = $db->query('
    SELECT ca.id,
           ca.name,
           ca.manager_id,
           ca.opening_balance,
           ca.created_at,
           COALESCE(ca.updated_at, ca.created_at) AS updated_at,
           u.full_name AS manager_name,
           COALESCE(SUM(ct.amount), 0) AS transactions_total,
           ca.opening_balance + COALESCE(SUM(ct.amount), 0) AS balance
    FROM cash_accounts ca
    LEFT JOIN cash_transactions ct ON ct.account_id = ca.id
    LEFT JOIN users u ON u.id = ca.manager_id
    GROUP BY ca.id, ca.name, ca.manager_id, ca.opening_balance, ca.created_at, ca.updated_at, u.full_name
    ORDER BY ca.created_at DESC
');
$accounts = $accountsStmt->fetchAll();

$accountsCount = count($accounts);
$accountIndex = [];
foreach ($accounts as $account) {
    $accountIndex[(int) $account['id']] = $account;
}

$totalCash = array_reduce($accounts, fn($carry, $account) => $carry + (float) $account['balance'], 0.0);
$openingTotal = array_reduce($accounts, fn($carry, $account) => $carry + (float) $account['opening_balance'], 0.0);
$netTransactions = array_reduce($accounts, fn($carry, $account) => $carry + (float) $account['transactions_total'], 0.0);
$topAccount = null;
foreach ($accounts as $account) {
    if ($topAccount === null || (float) $account['balance'] > (float) $topAccount['balance']) {
        $topAccount = $account;
    }
}

$managersStmt = $db->query('SELECT id, full_name FROM users ORDER BY full_name ASC');
$managers = $managersStmt->fetchAll();

$selectedAccountId = (int) ($_GET['account'] ?? 0);
$selectedAccount = $selectedAccountId > 0 ? ($accountIndex[$selectedAccountId] ?? null) : null;

$autoAccountId = $accountsCount === 1 ? (int) $accounts[0]['id'] : 0;
$transactionAccountId = (int) ($_POST['account_id'] ?? 0);
if ($transactionAccountId <= 0 && $selectedAccountId > 0) {
    $transactionAccountId = $selectedAccountId;
}
if ($transactionAccountId <= 0 && $autoAccountId > 0) {
    $transactionAccountId = $autoAccountId;
}
if ($transactionAccountId > 0 && !isset($accountIndex[$transactionAccountId])) {
    $transactionAccountId = 0;
}
$transactionAccountLocked = $autoAccountId > 0;
$transferFromAccountId = (int) ($_POST['from_account_id'] ?? 0);
if ($transferFromAccountId <= 0 && $selectedAccountId > 0) {
    $transferFromAccountId = $selectedAccountId;
}
if ($transferFromAccountId > 0 && !isset($accountIndex[$transferFromAccountId])) {
    $transferFromAccountId = 0;
}
$transferToAccountId = (int) ($_POST['to_account_id'] ?? 0);
if ($transferToAccountId > 0 && !isset($accountIndex[$transferToAccountId])) {
    $transferToAccountId = 0;
}

// Filters for selected account transactions
$trFrom = $_GET['tr_from'] ?? '';
$trTo   = $_GET['tr_to'] ?? '';
$trQ    = trim($_GET['tr_q'] ?? '');
$trCat  = $_GET['tr_cat'] ?? '';
$trLimit = (int) ($_GET['tr_limit'] ?? 50);
if ($trLimit < 10) $trLimit = 10; if ($trLimit > 500) $trLimit = 500;

$accountTransactions = [];
if ($selectedAccountId > 0) {
    $sql = "
        SELECT ct.*, u.full_name AS user_name
        FROM cash_transactions ct
        INNER JOIN users u ON u.id = ct.user_id
        WHERE ct.account_id = :account_id
    ";
    $params = [':account_id' => $selectedAccountId];
    if ($trFrom !== '') { $sql .= " AND DATE(ct.created_at) >= :from"; $params[':from'] = $trFrom; }
    if ($trTo !== '')   { $sql .= " AND DATE(ct.created_at) <= :to";   $params[':to']   = $trTo; }
    if ($trQ !== '')    { $sql .= " AND (ct.description LIKE :q)";      $params[':q']    = '%'.$trQ.'%'; }
    // Classification filter (category)
    if ($trCat !== '') {
        if ($trCat === 'sales') {
            $sql .= " AND (ct.description LIKE 'تحصيل فاتورة بيع رقم #%'
                         OR ct.description LIKE 'سداد عميل %')";
        } elseif ($trCat === 'purchases') {
            $sql .= " AND (ct.description LIKE 'دفع لمورد - فاتورة #%'
                           OR ct.description LIKE 'دفع لمورد - فاتورة شراء #%')";
        } elseif ($trCat === 'expenses') {
            $sql .= " AND ct.description LIKE 'مصروف:%'";
        } elseif ($trCat === 'transfer') {
            $sql .= " AND (ct.description LIKE 'استلام من صندوق آخر%'
                         OR ct.description LIKE 'نقل إلى صندوق آخر%')";
        } elseif ($trCat === 'deposit') {
            $sql .= " AND ct.amount > 0
                       AND (ct.description IS NULL OR (
                         ct.description NOT LIKE 'تحصيل فاتورة بيع رقم #%'
                         AND ct.description NOT LIKE 'سداد عميل %'
                         AND ct.description NOT LIKE 'استلام من صندوق آخر%'
                         AND ct.description NOT LIKE 'نقل إلى صندوق آخر%'
                         AND ct.description NOT LIKE 'مصروف:%'
                         AND ct.description NOT LIKE 'دفع لمورد - فاتورة #%'
                         AND ct.description NOT LIKE 'دفع لمورد - فاتورة شراء #%'
                       ))";
        } elseif ($trCat === 'withdraw') {
            $sql .= " AND ct.amount < 0
                       AND (ct.description IS NULL OR (
                         ct.description NOT LIKE 'تحصيل فاتورة بيع رقم #%'
                         AND ct.description NOT LIKE 'سداد عميل %'
                         AND ct.description NOT LIKE 'استلام من صندوق آخر%'
                         AND ct.description NOT LIKE 'نقل إلى صندوق آخر%'
                         AND ct.description NOT LIKE 'مصروف:%'
                         AND ct.description NOT LIKE 'دفع لمورد - فاتورة #%'
                         AND ct.description NOT LIKE 'دفع لمورد - فاتورة شراء #%'
                       ))";
        }
    }
    $sql .= " ORDER BY ct.created_at DESC LIMIT :lim";
    $transactionStmt = $db->prepare($sql);
    foreach ($params as $k => $v) { $transactionStmt->bindValue($k, $v); }
    $transactionStmt->bindValue(':lim', $trLimit, PDO::PARAM_INT);
    $transactionStmt->execute();
    $accountTransactions = $transactionStmt->fetchAll();
}

$pageTitle = 'الصندوق النقدي';
$headerTitle = 'إدارة الصناديق النقدية';
$headerSubtitle = 'متابعة الأرصدة والحركات النقدية لكل صندوق ومدير.';
$activePage = 'cash';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="cash-page">
<section class="stats-grid cash-stats">
    <article class="stat-card stat-card--total">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">💰</span>
            <p class="stat-title">إجمالي النقد المتاح</p>
        </div>
        <p class="stat-value"><?= format_currency($totalCash); ?></p>
        <p class="stat-trend"><?= number_format($accountsCount); ?> صندوق مسجل</p>
    </article>
    <article class="stat-card stat-card--accounts">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🧾</span>
            <p class="stat-title">إجمالي الرصيد الافتتاحي</p>
        </div>
        <p class="stat-value"><?= format_currency($openingTotal); ?></p>
        <p class="stat-trend">مجموع الأرصدة عند الإنشاء</p>
    </article>
    <article class="stat-card stat-card--top">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🏦</span>
            <p class="stat-title">أعلى رصيد</p>
        </div>
        <p class="stat-value"><?= $topAccount ? format_currency((float) $topAccount['balance']) : '—'; ?></p>
        <p class="stat-trend">
            <?php if ($topAccount): ?>
                <?= sanitize($topAccount['name']); ?><?= $topAccount['manager_name'] ? ' — ' . sanitize($topAccount['manager_name']) : ''; ?>
            <?php else: ?>
                لا توجد صناديق بعد
            <?php endif; ?>
        </p>
    </article>
    <article class="stat-card stat-card--movement">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🔄</span>
            <p class="stat-title">صافي الحركات</p>
        </div>
        <p class="stat-value"><?= format_currency($netTransactions); ?></p>
        <p class="stat-trend">إجمالي الإيداعات ناقص السحوبات</p>
    </article>
</section>

<div class="cash-layout">
    <div class="cash-main">
        <section class="panel cash-panel cash-panel--list">
            <header class="panel-header cash-panel-header">
                <div class="cash-panel-title">
                    <span class="cash-panel-icon" aria-hidden="true">🏦</span>
                    <div>
                        <h3>الصناديق النقدية</h3>
                        <p>ملخص لكل صندوق ومديره والرصيد الحالي.</p>
                    </div>
                </div>
                <div class="cash-panel-meta">
                    <span class="cash-count">الإجمالي: <?= number_format($accountsCount); ?> صندوق</span>
                    <?php if ($isAdmin): ?>
                        <button type="button" id="openCashAccountModalBtn" class="primary-btn cash-add-btn">➕ إضافة صندوق جديد</button>
                    <?php endif; ?>
                </div>
            </header>
            <div class="panel-body">
                <?php if ($accounts): ?>
                    <p class="helper-text">اضغط على اسم الصندوق لعرض الحركات المرتبطة به.</p>
                <?php endif; ?>
                <div class="table-wrapper">
                    <table class="cash-table">
                        <thead>
                            <tr>
                                <th>الصندوق</th>
                                <th>المدير</th>
                                <th>الرصيد الافتتاحي</th>
                                <th>صافي الحركات</th>
                                <th>الرصيد الحالي</th>
                                <th>آخر تحديث</th>
                                <th>الإجراءات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$accounts): ?>
                                <tr class="empty-state">
                                    <td colspan="7">لا توجد صناديق نقدية مسجلة بعد.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($accounts as $account): ?>
                                    <tr class="<?= $selectedAccountId === (int) $account['id'] ? 'is-active' : ''; ?>">
                                        <td>
                                            <a class="cash-account-link" href="<?= $baseUrl ?>/cash.php?account=<?= (int) $account['id']; ?>">
                                                <?= sanitize($account['name']); ?>
                                            </a>
                                        </td>
                                        <td><?= sanitize($account['manager_name'] ?? 'غير محدد'); ?></td>
                                        <td class="cash-amount"><?= format_currency((float) $account['opening_balance']); ?></td>
                                        <td class="cash-amount"><?= format_currency((float) $account['transactions_total']); ?></td>
                                        <td class="cash-amount cash-balance"><?= format_currency((float) $account['balance']); ?></td>
                                        <td class="cash-updated"><?= sanitize($account['updated_at'] ?? '—'); ?></td>
                                        <td>
                                            <div class="table-actions cash-actions">
                                                <?php if ($isAdmin): ?>
                                                    <form method="post" onsubmit="return confirm('تأكيد حذف الصندوق؟ سيتم حذف جميع الحركات المرتبطة به.');">
                                                        <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                                                        <input type="hidden" name="action" value="delete_account">
                                                        <input type="hidden" name="account_id" value="<?= (int) $account['id']; ?>">
                                                        <button type="submit" class="action-btn action-delete">حذف</button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <?php if ($selectedAccountId): ?>
        <section class="panel cash-panel cash-panel--transactions">
            <header class="panel-header cash-panel-header">
                <div class="cash-panel-title">
                    <span class="cash-panel-icon" aria-hidden="true">📒</span>
                    <div>
                        <h3>حركات الصندوق<?= $selectedAccount ? ': ' . sanitize($selectedAccount['name']) : ''; ?></h3>
                        <p>تتبع الإيداعات والسحوبات والتحويلات بسهولة.</p>
                    </div>
                </div>
                <div class="cash-panel-meta">
                    <?php if ($selectedAccount): ?>
                        <span class="cash-account-badge">الرصيد الحالي: <?= format_currency((float) $selectedAccount['balance']); ?></span>
                    <?php endif; ?>
                </div>
            </header>
            <div class="panel-body">
                <form method="get" class="cash-filter-card">
                    <input type="hidden" name="account" value="<?= (int) $selectedAccountId; ?>">

                    <div class="cash-filter-row">
                        <div class="cash-filter-group">
                            <label for="trCat">التصنيف</label>
                            <select id="trCat" name="tr_cat">
                                <?php $cats = [
                                    '' => 'الكل',
                                    'sales' => 'مبيعات',
                                    'purchases' => 'مشتريات',
                                    'expenses' => 'مصروفات',
                                    'deposit' => 'إيداع (يدوي)',
                                    'withdraw' => 'سحب (يدوي)',
                                    'transfer' => 'تحويل بين الصناديق'
                                ]; ?>
                                <?php $curCat = $trCat; foreach ($cats as $val => $label): ?>
                                    <option value="<?= $val; ?>" <?= $curCat === $val ? 'selected' : ''; ?>><?= $label; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="cash-filter-group">
                            <label for="trFrom">من تاريخ</label>
                            <input type="date" id="trFrom" name="tr_from" value="<?= sanitize($trFrom); ?>">
                        </div>
                        <div class="cash-filter-group">
                            <label for="trTo">إلى تاريخ</label>
                            <input type="date" id="trTo" name="tr_to" value="<?= sanitize($trTo); ?>">
                        </div>
                        <div class="cash-filter-group cash-filter-search">
                            <label for="trQ">كلمة مفتاحية</label>
                            <input type="text" id="trQ" name="tr_q" value="<?= sanitize($trQ); ?>" placeholder="الوصف...">
                        </div>
                        <div class="cash-filter-group">
                            <label for="trLimit">عدد النتائج</label>
                            <input type="number" id="trLimit" name="tr_limit" value="<?= (int) $trLimit; ?>" min="10" max="500" step="10">
                        </div>
                        <div class="cash-filter-group cash-filter-actions">
                            <button type="submit" class="primary-btn">تصفية</button>
                            <a class="secondary-btn" href="<?= $baseUrl ?>/cash.php?account=<?= (int) $selectedAccountId; ?>">إعادة التعيين</a>
                        </div>
                    </div>
                </form>
                <div class="table-wrapper">
                    <table class="cash-transactions-table">
                        <thead>
                            <tr>
                                <th>التاريخ</th>
                                <th>المبلغ</th>
                                <th>الوصف</th>
                                <th>المستخدم</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$accountTransactions): ?>
                                <tr class="empty-state"><td colspan="4">لا توجد حركات مطابقة للمعايير.</td></tr>
                            <?php else: foreach ($accountTransactions as $transaction): ?>
                                <?php $amountClass = (float) $transaction['amount'] < 0 ? 'cash-amount--out' : 'cash-amount--in'; ?>
                                <tr>
                                    <td><?= sanitize($transaction['created_at']); ?></td>
                                    <td class="cash-amount <?= $amountClass; ?>"><?= format_currency((float) $transaction['amount']); ?></td>
                                    <td><?= sanitize($transaction['description'] ?? '—'); ?></td>
                                    <td><?= sanitize($transaction['user_name']); ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
        <?php endif; ?>
    </div>

    <aside class="cash-side">
        <?php if ($accounts): ?>
        <section class="cash-card">
            <header class="cash-card-header">
                <span class="cash-card-icon" aria-hidden="true">💵</span>
                <div class="cash-card-title">
                    <h3>تسجيل حركة نقدية</h3>
                    <p>إيداع أو سحب مع وصف واضح للحركة.</p>
                </div>
            </header>
            <div class="cash-card-body">
                <form method="post" class="cash-form" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                    <input type="hidden" name="action" value="add_transaction">
                    <div>
                        <label for="transactionAccount">الصندوق</label>
                        <select id="transactionAccount" name="account_id" <?= $transactionAccountLocked ? 'disabled' : ''; ?> required>
                            <option value="">اختر الصندوق</option>
                            <?php foreach ($accounts as $account): ?>
                                <option value="<?= (int) $account['id']; ?>" <?= $transactionAccountId === (int) $account['id'] ? 'selected' : ''; ?>>
                                    <?= sanitize($account['name']); ?> — <?= format_currency((float) $account['balance']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($transactionAccountLocked && $autoAccountId > 0): ?>
                            <input type="hidden" name="account_id" value="<?= (int) $autoAccountId; ?>">
                        <?php endif; ?>
                    </div>
                    <div>
                        <label for="transactionType">نوع الحركة</label>
                        <select id="transactionType" name="type">
                            <option value="deposit">إيداع</option>
                            <option value="withdraw">سحب</option>
                        </select>
                    </div>
                    <div>
                        <label for="transactionAmount">المبلغ (ج.م)</label>
                        <input type="number" id="transactionAmount" name="amount" step="0.01" min="0" required>
                    </div>
                    <div>
                        <label for="transactionDescription">الوصف</label>
                        <input type="text" id="transactionDescription" name="description" placeholder="وصف مختصر للحركة">
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="primary-btn">حفظ الحركة</button>
                    </div>
                </form>
            </div>
        </section>
        <?php endif; ?>

        <?php if (user_can('cash.transfer') && count($accounts) >= 2): ?>
        <section class="cash-card">
            <header class="cash-card-header">
                <span class="cash-card-icon" aria-hidden="true">🔁</span>
                <div class="cash-card-title">
                    <h3>نقل الأموال بين الصناديق</h3>
                    <p>حوّل الرصيد بين الصناديق مع توضيح السبب.</p>
                </div>
            </header>
            <div class="cash-card-body">
                <form method="post" class="cash-form" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                    <input type="hidden" name="action" value="transfer_funds">
                    <div>
                        <label for="fromAccount">من الصندوق</label>
                        <select id="fromAccount" name="from_account_id" required>
                            <option value="">اختر الصندوق المصدر</option>
                            <?php foreach ($accounts as $account): ?>
                                <option value="<?= (int) $account['id']; ?>" <?= $transferFromAccountId === (int) $account['id'] ? 'selected' : ''; ?>>
                                    <?= sanitize($account['name']); ?> — <?= format_currency((float) $account['balance']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="toAccount">إلى الصندوق</label>
                        <select id="toAccount" name="to_account_id" required>
                            <option value="">اختر الصندوق الهدف</option>
                            <?php foreach ($accounts as $account): ?>
                                <option value="<?= (int) $account['id']; ?>" <?= $transferToAccountId === (int) $account['id'] ? 'selected' : ''; ?>>
                                    <?= sanitize($account['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="transferAmount">المبلغ المراد نقله (ج.م)</label>
                        <input type="number" id="transferAmount" name="transfer_amount" step="0.01" min="0" required>
                    </div>
                    <div>
                        <label for="transferDescription">وصف عملية النقل (اختياري)</label>
                        <input type="text" id="transferDescription" name="transfer_description" placeholder="مثال: تغطية عجز">
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="primary-btn">تنفيذ النقل</button>
                    </div>
                </form>
            </div>
        </section>
        <?php endif; ?>
    </aside>
</div>

<?php if ($isAdmin): ?>
<div id="cashAccountModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>إضافة صندوق جديد</h2>
        </div>
        <form method="post" novalidate>
            <div class="modal-body grid-two">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="create_account">
                <div>
                    <label for="newAccountName">اسم الصندوق</label>
                    <input type="text" id="newAccountName" name="account_name" required>
                </div>
                <div>
                    <label for="accountManager">مدير الصندوق</label>
                    <select id="accountManager" name="manager_id">
                        <option value="0">غير محدد</option>
                        <?php foreach ($managers as $manager): ?>
                            <option value="<?= (int) $manager['id']; ?>"><?= sanitize($manager['full_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="openingBalance">الرصيد الافتتاحي (ج.م)</label>
                    <input type="number" id="openingBalance" name="opening_balance" step="0.01" value="0">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn">حفظ الصندوق</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

</div>

<?php
include __DIR__ . '/includes/layout-end.php';
