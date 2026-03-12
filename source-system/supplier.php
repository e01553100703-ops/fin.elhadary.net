<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/purchase-utils.php';

require_login(['admin', 'sales']);
require_permission('suppliers.manage');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

// Load cash accounts (admins see all, regular users only their managed accounts)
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

$supplierId = (int) ($_GET['id'] ?? 0);
if ($supplierId <= 0) {
    set_flash('error', 'لم يتم تحديد المورد.');
    redirect('suppliers.php');
}

$stmt = $db->prepare('SELECT * FROM suppliers WHERE id = :id');
$stmt->execute([':id' => $supplierId]);
$supplier = $stmt->fetch();

if (!$supplier) {
    set_flash('error', 'المورد غير موجود.');
    redirect('suppliers.php');
}

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة.');
        redirect('supplier.php?id=' . $supplierId);
    }

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'update_status':
                if (!user_can('purchases.manage')) {
                    throw new RuntimeException('ليست لديك الصلاحية لتعديل حالة فواتير الشراء.');
                }
                $orderId = (int) ($_POST['order_id'] ?? 0);
                if ($orderId <= 0) {
                    throw new RuntimeException('بيانات الفاتورة غير صالحة.');
                }
                $paymentToAdd = normalize_numeric_input($_POST['payment_to_add'] ?? 0);

                $order = purchase_fetch_order($db, $orderId);
                if (!$order || (int) $order['supplier_id'] !== $supplierId) {
                    throw new RuntimeException('الفاتورة غير تابعة لهذا المورد.');
                }

                $totalAmount = (float) $order['total_amount'];
                $currentPaid = (float) $order['amount_paid'];
                $remaining = $totalAmount - $currentPaid;
                if ($remaining < 0) {
                    $remaining = 0;
                }

                if ($remaining <= 0.01) {
                    throw new RuntimeException('الفاتورة مسددة بالكامل بالفعل.');
                }
                if ($paymentToAdd <= 0) {
                    throw new RuntimeException('يرجى إدخال مبلغ سداد صحيح.');
                }

                $appliedPayment = min($paymentToAdd, $remaining);
                if ($appliedPayment <= 0) {
                    throw new RuntimeException('لا يوجد متبقي للسداد.');
                }

                $amountPaid = $currentPaid + $appliedPayment;
                if ($amountPaid <= 0.01) {
                    $status = 'pending';
                } elseif ($amountPaid + 0.01 < $totalAmount) {
                    $status = 'partial';
                } else {
                    $status = 'paid';
                }

                if (empty($cashAccounts)) {
                    throw new RuntimeException('لا توجد صناديق نقدية متاحة لتسجيل السداد.');
                }

                $cashAccountId = (int) ($_POST['cash_account_id'] ?? 0);
                $cashTransactionId = null;
                $cashTransactionDetails = null;
                if ($cashAccountId <= 0) {
                    throw new RuntimeException('يرجى اختيار الصندوق النقدي الذي سيتم السداد منه.');
                }
                if (!isset($cashAccountIndex[$cashAccountId])) {
                    throw new RuntimeException('الصندوق المحدد غير موجود أو ليس لديك صلاحية الوصول إليه.');
                }

                // fetch current balance for the account
                $balStmt = $db->prepare('SELECT COALESCE(ca.opening_balance, 0) + COALESCE(SUM(ct.amount),0) AS balance FROM cash_accounts ca LEFT JOIN cash_transactions ct ON ct.account_id = ca.id WHERE ca.id = :id GROUP BY ca.id');
                $balStmt->execute([':id' => $cashAccountId]);
                $balRow = $balStmt->fetch();
                $balance = $balRow ? (float) $balRow['balance'] : 0.0;

                if ($balance < $appliedPayment) {
                    throw new RuntimeException('رصيد الصندوق المختار لا يكفي لتغطية مبلغ السداد. الرصيد الحالي: ' . format_currency($balance));
                }

                try {
                    // perform update and optional cash transaction inside transaction
                    $db->beginTransaction();
                    $stmt = $db->prepare('UPDATE purchase_orders SET payment_status = :status, amount_paid = :amount_paid WHERE id = :id');
                    $stmt->execute([
                        ':status' => $status,
                        ':amount_paid' => $amountPaid,
                        ':id' => $orderId
                    ]);

                    $cashDescription = 'دفع لمورد - فاتورة #' . $orderId;
                    $insertCash = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
                    // for supplier payments we store negative amount (withdraw)
                    $insertCash->execute([
                        ':account_id' => $cashAccountId,
                        ':user_id' => $user['id'],
                        ':amount' => -1 * $appliedPayment,
                        ':description' => $cashDescription
                    ]);
                    $cashTransactionId = (int) $db->lastInsertId();
                    $cashTransactionDetails = [
                        'account_id' => $cashAccountId,
                        'amount' => -1 * $appliedPayment,
                        'order_id' => $orderId
                    ];

                    $db->commit();

                    if ($cashTransactionId !== null) {
                        log_action($user['id'], 'create', 'cash_transaction', $cashTransactionId, $cashTransactionDetails);
                    }
                    log_action($user['id'], 'update', 'purchase_order_status', $orderId, ['status' => $status, 'amount_paid' => $amountPaid]);
                    set_flash('success', 'تم تحديث حالة الفاتورة.');
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    // Re-throw the exception to be caught by the outer catch block
                    throw $e;
                }
                break;

            case 'delete_order':
                if (!has_role('admin') && !user_can('purchases.manage')) {
                    throw new RuntimeException('صلاحياتك لا تسمح بحذف الفاتورة.');
                }

                $orderId = (int) ($_POST['order_id'] ?? 0);
                $order = purchase_fetch_order($db, $orderId);
                if (!$order || (int) $order['supplier_id'] !== $supplierId) {
                    throw new RuntimeException('الفاتورة غير موجودة أو لا تتبع المورد.');
                }

                purchase_delete_order($db, $orderId, $user['id']);
                set_flash('success', 'تم حذف الفاتورة.');
                break;

            default:
                set_flash('error', 'إجراء غير معروف.');
        }
    } catch (RuntimeException $e) {
        set_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        set_flash('error', 'حدث خطأ غير متوقع: ' . $e->getMessage());
    }

    redirect('supplier.php?id=' . $supplierId);
}

$summaryStmt = $db->prepare('
    SELECT
        COUNT(*) AS orders_count,
        MAX(order_date) AS last_order_date,
        COALESCE(SUM(total_amount), 0) AS total_amount,
        COALESCE(SUM(amount_paid), 0) AS total_paid,
        COALESCE(SUM(total_amount - amount_paid), 0) AS outstanding,
        COALESCE(SUM(CASE WHEN (total_amount - amount_paid) > 0.01 THEN 1 ELSE 0 END), 0) AS due_count
    FROM purchase_orders
    WHERE supplier_id = :id
');
$summaryStmt->execute([':id' => $supplierId]);
$summary = $summaryStmt->fetch() ?: [
    'orders_count' => 0,
    'last_order_date' => null,
    'total_amount' => 0,
    'total_paid' => 0,
    'outstanding' => 0,
    'due_count' => 0
];
$summaryOutstanding = max((float) $summary['outstanding'], 0);
$summaryOutstandingClass = $summaryOutstanding > 0.01 ? 'amount-due' : 'amount-ok';

$perPage = 20;
$page = max(1, (int) ($_GET['page'] ?? 1));
$totalRows = (int) ($summary['orders_count'] ?? 0);
$totalPages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$buildPageUrl = static function (int $pageNum) use ($baseUrl, $supplierId): string {
    return $baseUrl . '/supplier.php?id=' . $supplierId . '&page=' . $pageNum;
};

$ordersStmt = $db->prepare('
    SELECT po.*, u.full_name AS user_full_name, w.name AS warehouse_name,
           COUNT(pi.id) AS items_count, COALESCE(SUM(pi.quantity), 0) AS items_quantity
    FROM purchase_orders po
    INNER JOIN users u ON u.id = po.user_id
    LEFT JOIN warehouses w ON w.id = po.warehouse_id
    LEFT JOIN purchase_items pi ON pi.purchase_order_id = po.id
    WHERE po.supplier_id = :id
    GROUP BY po.id, u.full_name, w.name
    ORDER BY po.order_date DESC, po.created_at DESC
    LIMIT :limit OFFSET :offset
');
$ordersStmt->bindValue(':id', $supplierId, PDO::PARAM_INT);
$ordersStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$ordersStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$ordersStmt->execute();
$orders = $ordersStmt->fetchAll();

$statusLabels = [
    'pending' => 'قيد السداد',
    'partial' => 'سداد جزئي',
    'paid' => 'مدفوعة'
];
$canManagePurchases = user_can('purchases.manage');
$canRecordPayment = $canManagePurchases && !empty($cashAccounts);
$canCreatePurchase = user_can('purchases.create') || $canManagePurchases;

$pageTitle = 'مورد: ' . $supplier['name'];
$headerTitle = 'تفاصيل المورد - ' . sanitize($supplier['name']);
$headerSubtitle = 'عرض بيانات المورد وفواتيره.';
$activePage = 'suppliers';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="supplier-page">
<section class="stats-grid supplier-stats">
    <article class="stat-card stat-card--count">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🧾</span>
            <p class="stat-title">عدد الفواتير</p>
        </div>
        <p class="stat-value"><?= number_format((int) $summary['orders_count']); ?></p>
        <p class="stat-trend">آخر فاتورة: <?= $summary['last_order_date'] ? sanitize($summary['last_order_date']) : '—'; ?></p>
    </article>
    <article class="stat-card stat-card--purchases">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">📦</span>
            <p class="stat-title">إجمالي المشتريات</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['total_amount']); ?></p>
        <p class="stat-trend">قيمة فواتير الشراء</p>
    </article>
    <article class="stat-card stat-card--paid">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">💸</span>
            <p class="stat-title">إجمالي المدفوع</p>
        </div>
        <p class="stat-value"><?= format_currency((float) $summary['total_paid']); ?></p>
        <p class="stat-trend">إجمالي السداد للمورد</p>
    </article>
    <article class="stat-card stat-card--due">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">⚠️</span>
            <p class="stat-title">الرصيد المتبقي</p>
        </div>
        <p class="stat-value"><?= format_currency($summaryOutstanding); ?></p>
        <p class="stat-trend">فواتير مستحقة: <?= number_format((int) $summary['due_count']); ?></p>
    </article>
</section>

<section class="panel supplier-panel">
    <header class="panel-header supplier-panel-header">
        <span>بيانات المورد</span>
        <div class="supplier-header-actions">
            <a class="secondary-btn" href="<?= $baseUrl ?>/suppliers.php">رجوع لقائمة الموردين</a>
            <?php if ($canCreatePurchase): ?>
                <a class="primary-btn" href="<?= $baseUrl ?>/purchase_create.php?supplier=<?= (int) $supplierId; ?>">إنشاء فاتورة شراء</a>
            <?php endif; ?>
        </div>
    </header>
    <div class="panel-body">
        <div class="supplier-info-grid">
            <div class="supplier-card supplier-profile-card">
                <div class="supplier-card-title">البيانات الأساسية</div>
                <ul class="supplier-info-list">
                    <li><span>اسم المورد</span><strong><?= sanitize($supplier['name']); ?></strong></li>
                    <li><span>المسؤول</span><strong><?= sanitize($supplier['contact_name'] ?? '—'); ?></strong></li>
                    <li><span>الهاتف</span><strong><?= sanitize($supplier['phone'] ?? '—'); ?></strong></li>
                    <li><span>البريد الإلكتروني</span><strong><?= sanitize($supplier['email'] ?? '—'); ?></strong></li>
                    <li><span>العنوان</span><strong><?= sanitize($supplier['address'] ?? '—'); ?></strong></li>
                </ul>
            </div>
            <div class="supplier-card supplier-balance-card">
                <div class="supplier-card-title">ملخص التعاملات</div>
                <ul class="supplier-info-list">
                    <li><span>عدد الفواتير</span><strong><?= number_format((int) $summary['orders_count']); ?></strong></li>
                    <li><span>إجمالي المشتريات</span><strong class="cell-amount"><?= format_currency((float) $summary['total_amount']); ?></strong></li>
                    <li><span>المدفوع</span><strong class="cell-amount"><?= format_currency((float) $summary['total_paid']); ?></strong></li>
                    <li><span>المتبقي</span><strong class="cell-amount <?= $summaryOutstandingClass; ?>"><?= format_currency($summaryOutstanding); ?></strong></li>
                </ul>
            </div>
            <?php if (!empty($supplier['notes'])): ?>
                <div class="supplier-card supplier-notes-card supplier-span-full">
                    <div class="supplier-card-title">ملاحظات</div>
                    <p class="supplier-note"><?= nl2br(sanitize($supplier['notes'])); ?></p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="panel supplier-panel">
    <header class="panel-header supplier-panel-header">
        <span>فواتير المورد</span>
        <span class="supplier-outstanding-badge">المتبقي: <?= format_currency($summaryOutstanding); ?></span>
    </header>
    <div class="panel-body">
        <?php if ($canManagePurchases && empty($cashAccounts)): ?>
            <div class="supplier-alert">لا توجد صناديق نقدية متاحة لتسجيل السداد. يرجى إضافة صندوق أولاً.</div>
        <?php endif; ?>
        <div class="table-wrapper purchase-table-wrapper">
            <table class="purchase-table">
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>رقم الفاتورة</th>
                        <th>المخزن</th>
                        <th>البنود</th>
                        <th>إجمالي الكمية</th>
                        <th>الإجمالي</th>
                        <th>المدفوع</th>
                        <th>المتبقي</th>
                        <th>الحالة</th>
                        <th>المسؤول</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$orders): ?>
                        <tr class="empty-state">
                            <td colspan="11">لا توجد فواتير مسجلة لهذا المورد.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($orders as $order): ?>
                            <?php
                                $outstanding = (float) $order['total_amount'] - (float) $order['amount_paid'];
                                if ($outstanding < 0) {
                                    $outstanding = 0;
                                }
                                $statusKey = $order['payment_status'];
                                $statusLabel = $statusLabels[$statusKey] ?? $statusKey;
                                $statusClass = 'status-' . $statusKey;
                                $outstandingClass = $outstanding > 0.01 ? 'amount-due' : 'amount-ok';
                            ?>
                            <tr>
                                <td data-label="التاريخ"><?= sanitize($order['order_date']); ?></td>
                                <td data-label="رقم الفاتورة"><span class="order-number"><?= sanitize($order['order_number']); ?></span></td>
                                <td data-label="المخزن"><?= sanitize($order['warehouse_name'] ?? '—'); ?></td>
                                <td data-label="البنود"><span class="pill"><?= number_format((int) $order['items_count']); ?></span></td>
                                <td data-label="إجمالي الكمية"><span class="pill pill-muted"><?= number_format($order['items_quantity'], 2); ?></span></td>
                                <td data-label="الإجمالي" class="cell-amount"><?= format_currency((float) $order['total_amount']); ?></td>
                                <td data-label="المدفوع" class="cell-amount"><?= format_currency((float) $order['amount_paid']); ?></td>
                                <td data-label="المتبقي" class="cell-amount <?= $outstandingClass; ?>"><?= format_currency($outstanding); ?></td>
                                <td data-label="الحالة"><span class="status-pill <?= $statusClass; ?>"><?= $statusLabel; ?></span></td>
                                <td data-label="المسؤول"><?= sanitize($order['user_full_name']); ?></td>
                                <td data-label="الإجراءات">
                                    <div class="table-actions">
                                        <?php if ($canManagePurchases): ?>
                                            <a class="action-btn action-view" href="<?= $baseUrl ?>/purchase_edit.php?id=<?= (int) $order['id']; ?>">عرض/تعديل</a>
                                            <?php if ($canRecordPayment && $outstanding > 0.01): ?>
                                                <button type="button" class="action-btn action-edit open-payment-modal" data-order-id="<?= (int) $order['id']; ?>" data-order-number="<?= sanitize($order['order_number']); ?>" data-total-amount="<?= (float) $order['total_amount']; ?>" data-paid-amount="<?= (float) $order['amount_paid']; ?>">تسجيل سداد</button>
                                            <?php endif; ?>
                                            <button type="button" class="action-btn action-delete open-delete-modal"
                                                    data-delete-url="<?= $baseUrl ?>/supplier.php?id=<?= $supplierId ?>"
                                                    data-item-id="<?= (int) $order['id'] ?>"
                                                    data-item-name="فاتورة الشراء رقم <?= sanitize($order['order_number']) ?>">حذف</button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($totalPages > 1): ?>
            <?php
                $window = 2;
                $startPage = max(1, $page - $window);
                $endPage = min($totalPages, $page + $window);
            ?>
            <div class="supplier-pagination">
                <span class="supplier-pagination-info">صفحة <?= $page; ?> من <?= $totalPages; ?> · <?= number_format($totalRows); ?> فاتورة</span>
                <div class="supplier-pagination-links">
                    <?php if ($page > 1): ?>
                        <a class="secondary-btn pagination-btn" href="<?= $buildPageUrl($page - 1); ?>">السابق</a>
                    <?php else: ?>
                        <span class="secondary-btn pagination-btn is-disabled">السابق</span>
                    <?php endif; ?>

                    <?php if ($startPage > 1): ?>
                        <a class="pagination-number" href="<?= $buildPageUrl(1); ?>">1</a>
                        <?php if ($startPage > 2): ?>
                            <span class="pagination-ellipsis">...</span>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php for ($p = $startPage; $p <= $endPage; $p++): ?>
                        <?php if ($p === $page): ?>
                            <span class="pagination-number is-active" aria-current="page"><?= $p; ?></span>
                        <?php else: ?>
                            <a class="pagination-number" href="<?= $buildPageUrl($p); ?>"><?= $p; ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($endPage < $totalPages): ?>
                        <?php if ($endPage < $totalPages - 1): ?>
                            <span class="pagination-ellipsis">...</span>
                        <?php endif; ?>
                        <a class="pagination-number" href="<?= $buildPageUrl($totalPages); ?>"><?= $totalPages; ?></a>
                    <?php endif; ?>

                    <?php if ($page < $totalPages): ?>
                        <a class="secondary-btn pagination-btn" href="<?= $buildPageUrl($page + 1); ?>">التالي</a>
                    <?php else: ?>
                        <span class="secondary-btn pagination-btn is-disabled">التالي</span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

</div>

<?php if ($canRecordPayment): ?>
<!-- Payment Modal -->
<div id="paymentModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2 id="paymentModalTitle">تسجيل سداد لفاتورة</h2>
        </div>
        <form id="paymentForm" method="post">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="update_status">
                <input type="hidden" name="order_id" id="paymentOrderId">

                <p><strong>إجمالي الفاتورة:</strong> <span id="modalTotalAmount"></span></p>
                <p style="margin-bottom: 20px;"><strong>المتبقي حالياً:</strong> <span id="modalDueAmount"></span></p>

                <div class="grid-two">
                    <div>
                        <label for="paymentAmountPaid">أضف مبلغاً للسداد</label>
                        <input type="number" id="paymentAmountPaid" name="payment_to_add" step="0.01" min="0.01" required>
                    </div>
                    <div>
                        <label for="paymentCashAccount">الدفع من صندوق</label>
                        <select id="paymentCashAccount" name="cash_account_id" required>
                            <option value="" disabled selected>اختر الصندوق</option>
                            <?php foreach ($cashAccounts as $account): ?>
                                <option value="<?= (int) $account['id']; ?>"><?= sanitize($account['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn">حفظ السداد</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Generic Delete Confirmation Modal -->
<div id="deleteConfirmationModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>تأكيد الحذف</h2>
        </div>
        <form id="deleteForm" method="post">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="delete_order">
                <input type="hidden" name="order_id" id="deleteItemId">
                <p>هل أنت متأكد أنك تريد حذف: <strong id="deleteItemName"></strong>؟</p>
                <p class="helper-text">سيتم عكس تأثير الفاتورة على المخزون. لا يمكن التراجع عن هذا الإجراء.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn danger-btn">نعم، قم بالحذف</button>
            </div>
        </form>
    </div>
</div>

<?php
include __DIR__ . '/includes/layout-end.php';
