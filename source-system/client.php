<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('clients.manage');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');
$isAdmin = has_role('admin');

// Load cash accounts for deposit selection
if ($isAdmin) {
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
$cashAccountsCount = count($cashAccounts);
$autoCashAccountId = $cashAccountsCount === 1 ? (int) $cashAccounts[0]['id'] : 0;
$cashAccountLocked = $autoCashAccountId > 0;
$selectedCashAccountId = (int) ($_POST['cash_account_id'] ?? 0);
if ($selectedCashAccountId <= 0 && $autoCashAccountId > 0) {
    $selectedCashAccountId = $autoCashAccountId;
}

$clientId = (int) ($_GET['id'] ?? 0);
if ($clientId <= 0) {
    set_flash('error', 'لم يتم تحديد العميل.');
    redirect('clients.php');
}

$stmt = $db->prepare('SELECT * FROM clients WHERE id = :id');
$stmt->execute([':id' => $clientId]);
$client = $stmt->fetch();

if (!$client) {
    set_flash('error', 'العميل غير موجود.');
    redirect('clients.php');
}

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة.');
        redirect('client.php?id=' . $clientId);
    }

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'add_payment':
                $postedClientId = (int) ($_POST['client_id'] ?? 0);
                if ($postedClientId !== $clientId) {
                    throw new RuntimeException('العميل المحدد لا يطابق الطلب المرسل.');
                }

                $saleId = (int) ($_POST['sale_id'] ?? 0);
                if ($saleId <= 0) {
                    throw new RuntimeException('يرجى اختيار فاتورة للسداد.');
                }
                $amount = round(normalize_numeric_input($_POST['amount'] ?? 0), 2);
                $cashAccountId = (int) ($_POST['cash_account_id'] ?? 0);
                if ($cashAccountLocked && $autoCashAccountId > 0) {
                    $cashAccountId = $autoCashAccountId;
                }
                $paymentDate = trim($_POST['payment_date'] ?? date('Y-m-d'));
                $notes = trim($_POST['notes'] ?? '');

                if ($amount <= 0) {
                    throw new RuntimeException('يرجى إدخال مبلغ السداد.');
                }

                if ($cashAccountId <= 0 || !isset($cashAccountIndex[$cashAccountId])) {
                    throw new RuntimeException('يرجى اختيار صندوق نقدي صالح لتسجيل السداد.');
                }

                if ($paymentDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) {
                    throw new RuntimeException('صيغة تاريخ السداد غير صحيحة.');
                }

                $resolveStatus = static function (float $paid, float $total): string {
                    if ($paid <= 0.0001) {
                        return 'pending';
                    }
                    if ($paid >= $total - 0.0001) {
                        return 'paid';
                    }
                    return 'partial';
                };

                $paymentInsert = $db->prepare('
                    INSERT INTO client_payments (client_id, sale_id, user_id, amount, payment_date, notes)
                    VALUES (:client_id, :sale_id, :user_id, :amount, :payment_date, :notes)
                ');
                $updateSale = $db->prepare('UPDATE sales SET amount_paid = :amount_paid, status = :status WHERE id = :id');
                $insertCash = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');

                $saleStmt = $db->prepare('SELECT id, amount, amount_paid FROM sales WHERE id = :id AND client_id = :client_id LIMIT 1');
                $saleStmt->execute([':id' => $saleId, ':client_id' => $clientId]);
                $sale = $saleStmt->fetch();
                if (!$sale) {
                    throw new RuntimeException('الفاتورة المحددة غير موجودة لهذا العميل.');
                }

                $remaining = (float) $sale['amount'] - (float) $sale['amount_paid'];
                if ($remaining <= 0.0001) {
                    throw new RuntimeException('هذه الفاتورة مسددة بالكامل بالفعل.');
                }
                if ($amount - $remaining > 0.0001) {
                    throw new RuntimeException('المبلغ المدخل يتجاوز المتبقي للفاتورة (' . format_currency($remaining) . ').');
                }

                $db->beginTransaction();
                $newPaid = (float) $sale['amount_paid'] + $amount;
                $status = $resolveStatus($newPaid, (float) $sale['amount']);

                $updateSale->execute([
                    ':amount_paid' => $newPaid,
                    ':status' => $status,
                    ':id' => $saleId
                ]);

                $paymentInsert->execute([
                    ':client_id' => $clientId,
                    ':sale_id' => $saleId,
                    ':user_id' => $user['id'],
                    ':amount' => $amount,
                    ':payment_date' => $paymentDate,
                    ':notes' => $notes !== '' ? $notes : null
                ]);
                $paymentRecordId = (int) $db->lastInsertId();

                $cashDescription = 'سداد عميل - فاتورة بيع #' . $saleId;
                $insertCash->execute([
                    ':account_id' => $cashAccountId,
                    ':user_id' => $user['id'],
                    ':amount' => $amount,
                    ':description' => $cashDescription
                ]);
                $cashTransactionId = (int) $db->lastInsertId();

                $db->commit();

                log_action($user['id'], 'create', 'client_payment', $paymentRecordId, [
                    'client_id' => $clientId,
                    'sale_id' => $saleId,
                    'amount' => $amount,
                    'cash_transaction_id' => $cashTransactionId
                ]);
                log_action($user['id'], 'create', 'cash_transaction', $cashTransactionId, [
                    'account_id' => $cashAccountId,
                    'amount' => $amount
                ]);
                set_flash('success', 'تم تسجيل السداد على الفاتورة #' . (int) $saleId . ' بنجاح.');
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

    redirect('client.php?id=' . $clientId);
}

$salesStmt = $db->prepare('
    SELECT s.*, u.full_name AS user_name
    FROM sales s
    INNER JOIN users u ON u.id = s.user_id
    WHERE s.client_id = :client_id
    ORDER BY s.sale_date DESC, s.created_at DESC
');
$salesStmt->execute([':client_id' => $clientId]);
$sales = $salesStmt->fetchAll();

$paymentsStmt = $db->prepare('
    SELECT cp.*, s.sale_date, s.amount AS sale_amount, u.full_name AS user_name
    FROM client_payments cp
    LEFT JOIN sales s ON s.id = cp.sale_id
    INNER JOIN users u ON u.id = cp.user_id
    WHERE cp.client_id = :client_id
    ORDER BY cp.payment_date DESC, cp.created_at DESC
');
$paymentsStmt->execute([':client_id' => $clientId]);
$payments = $paymentsStmt->fetchAll();

$aggregatesStmt = $db->prepare('
    SELECT COALESCE(SUM(amount), 0) AS total_sales, COALESCE(SUM(amount_paid), 0) AS total_paid
    FROM sales
    WHERE client_id = :client_id
');
$aggregatesStmt->execute([':client_id' => $clientId]);
$aggregates = $aggregatesStmt->fetch() ?: ['total_sales' => 0, 'total_paid' => 0];
$outstanding = (float) $aggregates['total_sales'] - (float) $aggregates['total_paid'];
$dueSales = array_values(array_filter($sales, function ($saleRow) {
    return ((float) $saleRow['amount'] - (float) $saleRow['amount_paid']) > 0.0001;
}));
$topDueSales = array_slice($dueSales, 0, 5);
$latestSale = $sales[0] ?? null;
$latestPayment = $payments[0] ?? null;
$totalInvoices = count($sales);
$dueCount = count($dueSales);
$outstandingClass = $outstanding > 0.01 ? 'client-amount--due' : ($outstanding < -0.01 ? 'client-amount--credit' : 'client-amount--clear');

$statusOptions = [
    'pending' => 'قيد السداد',
    'partial' => 'سداد جزئي',
    'paid' => 'مدفوعة بالكامل'
];

$pageTitle = 'تفاصيل العميل';
$headerTitle = 'العميل: ' . sanitize($client['name']);
$headerSubtitle = 'عرض فواتير البيع والسدادات والأرصدة.';
$activePage = 'clients';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="client-page">
<section class="stats-grid client-stats">
    <article class="stat-card stat-card--count">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🧾</span>
            <p class="stat-title">عدد الفواتير</p>
        </div>
        <p class="stat-value"><?= number_format($totalInvoices); ?></p>
        <p class="stat-trend">آخر بيع: <?= $latestSale ? sanitize($latestSale['sale_date']) : '—'; ?></p>
    </article>
    <article class="stat-card stat-card--sales">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">📈</span>
            <p class="stat-title">إجمالي المبيعات</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $aggregates['total_sales']); ?></p>
        <p class="stat-trend">قيمة جميع الفواتير</p>
    </article>
    <article class="stat-card stat-card--paid">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">💸</span>
            <p class="stat-title">إجمالي المدفوع</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $aggregates['total_paid']); ?></p>
        <p class="stat-trend">آخر سداد: <?= $latestPayment ? sanitize($latestPayment['payment_date']) : '—'; ?></p>
    </article>
    <article class="stat-card stat-card--due">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">⚠️</span>
            <p class="stat-title">الرصيد المتبقي</p>
        </div>
        <p class="stat-value"><?= format_currency($outstanding); ?></p>
        <p class="stat-trend">فواتير مستحقة: <?= number_format($dueCount); ?></p>
    </article>
</section>

<section class="panel client-panel">
    <header class="panel-header client-panel-header">
        <span>بيانات العميل</span>
        <a class="secondary-btn" href="<?= $baseUrl ?>/clients.php">رجوع للعملاء</a>
    </header>
    <div class="panel-body">
        <div class="client-info-grid">
            <div class="client-card client-profile-card">
                <div class="client-card-title">البيانات الأساسية</div>
                <ul class="client-info-list">
                    <li><span>الاسم</span><strong><?= sanitize($client['name']); ?></strong></li>
                    <li><span>الهاتف</span><strong><?= sanitize($client['phone'] ?? '—'); ?></strong></li>
                    <li><span>البريد</span><strong><?= sanitize($client['email'] ?? '—'); ?></strong></li>
                    <li><span>العنوان</span><strong><?= sanitize($client['address'] ?? '—'); ?></strong></li>
                </ul>
            </div>
            <div class="client-card client-balance-card">
                <div class="client-card-title">ملخص التعاملات</div>
                <ul class="client-info-list">
                    <li><span>إجمالي فواتير البيع</span><strong class="cell-amount"><?= format_currency((float) $aggregates['total_sales']); ?></strong></li>
                    <li><span>المبالغ المدفوعة</span><strong class="cell-amount"><?= format_currency((float) $aggregates['total_paid']); ?></strong></li>
                    <li><span>الرصيد المتبقي</span><strong class="cell-amount <?= $outstandingClass; ?>"><?= format_currency($outstanding); ?></strong></li>
                </ul>
            </div>
            <?php if (!empty($client['notes'])): ?>
                <div class="client-card client-notes-card client-span-full">
                    <div class="client-card-title">ملاحظات</div>
                    <p class="client-note"><?= nl2br(sanitize($client['notes'])); ?></p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="panel client-panel">
    <header class="panel-header client-panel-header">
        <span>تسجيل سداد لهذا العميل</span>
        <span class="client-outstanding-badge">المتبقي: <?= format_currency(max($outstanding, 0)); ?></span>
    </header>
    <div class="panel-body">
        <div class="client-payment-grid">
            <div class="client-card client-payment-card" id="clientPaymentFormCard">
                <div class="client-payment-head">
                    <div>
                        <p class="client-payment-balance">الرصيد المتبقي: <strong><?= format_currency(max($outstanding, 0)); ?></strong></p>
                        <p class="helper-text">اختر الفاتورة وحدد مبلغ السداد والملاحظات.</p>
                    </div>
                </div>
                <form id="clientPaymentForm" method="post" action="<?= $baseUrl ?>/client.php?id=<?= (int) $clientId; ?>" class="grid-two client-payment-form" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                    <input type="hidden" name="action" value="add_payment">
                    <input type="hidden" name="client_id" value="<?= (int) $clientId; ?>">

                    <div class="client-span-full">
                        <label for="clientPaymentSale">الفاتورة</label>
                        <select id="clientPaymentSale" name="sale_id" required>
                            <option value="" selected disabled>اختر فاتورة</option>
                            <?php foreach ($sales as $sale): ?>
                                <?php $remaining = (float) $sale['amount'] - (float) $sale['amount_paid']; ?>
                                <?php if ($remaining <= 0) continue; ?>
                                <option value="<?= (int) $sale['id']; ?>" data-remaining="<?= number_format($remaining, 2, '.', ''); ?>">
                                    <?= sanitize($sale['sale_date']); ?> — متبقي <?= format_currency($remaining); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="helper-text" id="clientPaymentHint">اختر فاتورة لعرض المتبقي.</p>
                    </div>

                    <div>
                        <label for="clientPaymentCashAccount">الصندوق النقدي</label>
                        <select id="clientPaymentCashAccount" name="cash_account_id" <?= $cashAccountLocked ? 'disabled' : ''; ?> required>
                            <option value="">اختر الصندوق</option>
                            <?php foreach ($cashAccounts as $ca): ?>
                                <option value="<?= (int)$ca['id']; ?>" <?= $selectedCashAccountId === (int) $ca['id'] ? 'selected' : ''; ?>>
                                    <?= sanitize($ca['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($cashAccountLocked && $autoCashAccountId > 0): ?>
                            <input type="hidden" name="cash_account_id" value="<?= (int) $autoCashAccountId; ?>">
                        <?php endif; ?>
                    </div>
                    <div>
                        <label for="clientPaymentAmount">المبلغ (ج.م)</label>
                        <input type="number" id="clientPaymentAmount" name="amount" step="0.01" min="0" data-total-outstanding="<?= number_format(max($outstanding, 0), 2, '.', ''); ?>" required>
                    </div>
                    <div>
                        <label for="clientPaymentDate">تاريخ السداد</label>
                        <input type="date" id="clientPaymentDate" name="payment_date" value="<?= date('Y-m-d'); ?>" required>
                    </div>
                    <div class="client-span-full">
                        <label for="clientPaymentNotes">ملاحظات</label>
                        <input type="text" id="clientPaymentNotes" name="notes" placeholder="وصف مختصر للسداد (اختياري)">
                    </div>
                    <div class="form-actions client-span-full client-form-actions">
                        <button type="submit" class="primary-btn">تسجيل السداد</button>
                    </div>
                </form>
            </div>

            <div class="client-card client-due-card">
                <div class="client-due-head">
                    <div>
                        <h3>الفواتير المستحقة</h3>
                        <p class="helper-text">انقر على الفاتورة لملء بيانات السداد تلقائياً.</p>
                    </div>
                    <div class="client-due-badge">
                        <?= number_format($dueCount); ?> فاتورة بمبلغ مستحق <?= format_currency(max($outstanding, 0)); ?>
                    </div>
                </div>
                <?php if (!$topDueSales): ?>
                    <p class="helper-text">لا توجد فواتير مستحقة حالياً.</p>
                <?php else: ?>
                    <ul class="client-due-list">
                        <?php foreach ($topDueSales as $dueSale): ?>
                            <?php
                                $remaining = max(0, (float) $dueSale['amount'] - (float) $dueSale['amount_paid']);
                                $statusKey = $dueSale['status'] ?? 'pending';
                                $statusClass = $statusKey === 'paid' ? 'status-paid' : ($statusKey === 'partial' ? 'status-partial' : 'status-pending');
                            ?>
                            <li class="client-due-item">
                                <div class="client-due-meta">
                                    <span class="client-sale-date"><?= sanitize($dueSale['sale_date'] ?? ''); ?></span>
                                    <span class="client-sale-amount cell-amount"><?= format_currency((float) $dueSale['amount']); ?></span>
                                    <span class="client-sale-remaining amount-due">متبقي <?= format_currency($remaining); ?></span>
                                    <span class="status-pill <?= $statusClass; ?>"><?= sanitize($statusOptions[$statusKey] ?? $statusKey); ?></span>
                                </div>
                                <button type="button" class="secondary-btn js-fill-payment" data-sale-id="<?= (int) $dueSale['id']; ?>" data-due="<?= number_format($remaining, 2, '.', ''); ?>">سداد هذه الفاتورة</button>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<section class="panel client-panel">
    <header class="panel-header">فواتير البيع</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table class="client-table">
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>القيمة</th>
                        <th>المدفوع</th>
                        <th>المتبقي</th>
                        <th>الحالة</th>
                        <th>المستخدم</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$sales): ?>
                        <tr class="empty-state">
                            <td colspan="7">لا توجد عمليات بيع مسجلة لهذا العميل.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($sales as $sale): ?>
                            <?php
                                $remaining = (float) $sale['amount'] - (float) $sale['amount_paid'];
                                $remainingClass = $remaining > 0.0001 ? 'amount-due' : 'amount-ok';
                                $statusKey = $sale['status'] ?? 'pending';
                                $statusClass = $statusKey === 'paid' ? 'status-paid' : ($statusKey === 'partial' ? 'status-partial' : 'status-pending');
                            ?>
                            <tr>
                                <td><?= sanitize($sale['sale_date']); ?></td>
                                <td class="cell-amount"><?= format_currency((float) $sale['amount']); ?></td>
                                <td class="cell-amount"><?= format_currency((float) $sale['amount_paid']); ?></td>
                                <td class="cell-amount <?= $remainingClass; ?>"><?= format_currency($remaining); ?></td>
                                <td><span class="status-pill <?= $statusClass; ?>"><?= sanitize($statusOptions[$statusKey] ?? $statusKey); ?></span></td>
                                <td><?= sanitize($sale['user_name']); ?></td>
                                <td>
                                    <div class="table-actions client-actions">
                                        <a class="action-btn action-edit" href="<?= $baseUrl ?>/sale_create.php?id=<?= (int) $sale['id']; ?>">تعديل</a>
                                        <?php if ($remaining > 0.0001): ?>
                                            <button type="button" class="action-btn action-view js-fill-payment" data-sale-id="<?= (int) $sale['id']; ?>" data-due="<?= number_format($remaining, 2, '.', ''); ?>">سداد</button>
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

<section class="panel client-panel">
    <header class="panel-header">السدادات</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table class="client-table">
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>المبلغ</th>
                        <th>مرتبط بالفاتورة</th>
                        <th>ملاحظات</th>
                        <th>المستخدم</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$payments): ?>
                        <tr class="empty-state">
                            <td colspan="5">لا توجد سدادات مسجلة لهذا العميل.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($payments as $payment): ?>
                            <tr>
                                <td><?= sanitize($payment['payment_date']); ?></td>
                                <td class="cell-amount"><?= format_currency((float) $payment['amount']); ?></td>
                                <td>
                                    <?php if ($payment['sale_id']): ?>
                                        <?= sanitize($payment['sale_date'] ?? ''); ?> — <?= format_currency((float) ($payment['sale_amount'] ?? 0)); ?>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td><?= sanitize($payment['notes'] ?? '—'); ?></td>
                                <td><?= sanitize($payment['user_name']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const saleSelect = document.getElementById('clientPaymentSale');
    const amountInput = document.getElementById('clientPaymentAmount');
    const hintEl = document.getElementById('clientPaymentHint');
    const formCard = document.getElementById('clientPaymentFormCard');
    function formatCurrency(val) {
        return Number(val || 0).toLocaleString('ar-EG', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ج.م';
    }

    function updateHint() {
        if (!saleSelect || !amountInput || !hintEl) {
            return;
        }
        const option = saleSelect.value ? saleSelect.options[saleSelect.selectedIndex] : null;
        const remaining = option ? parseFloat(option.getAttribute('data-remaining') || '0') : 0;
        if (remaining > 0) {
            amountInput.setAttribute('max', remaining.toFixed(2));
            hintEl.textContent = 'المتبقي على هذه الفاتورة: ' + formatCurrency(remaining);
        } else {
            amountInput.removeAttribute('max');
            hintEl.textContent = 'اختر فاتورة لعرض المتبقي.';
        }
    }

    updateHint();
    if (saleSelect) {
        saleSelect.addEventListener('change', function () {
            if (amountInput) {
                amountInput.value = '';
            }
            updateHint();
        });
    }

    document.querySelectorAll('.js-fill-payment').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const saleId = this.dataset.saleId || '0';
            const due = parseFloat(this.dataset.due || '0');
            if (saleSelect) {
                saleSelect.value = saleId;
                saleSelect.dispatchEvent(new Event('change'));
            }
            if (amountInput && due > 0) {
                amountInput.value = due.toFixed(2);
                amountInput.focus({ preventScroll: true });
            }
            if (formCard) {
                formCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
    });
});
</script>

<?php
include __DIR__ . '/includes/layout-end.php';
