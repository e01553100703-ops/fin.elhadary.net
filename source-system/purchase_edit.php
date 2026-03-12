<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/purchase-utils.php';

require_login(['admin', 'sales']);
require_permission('purchases.manage');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

$orderId = (int) ($_GET['id'] ?? 0);
if ($orderId <= 0) {
    set_flash('error', 'لم يتم تحديد الفاتورة المطلوبة.');
    redirect('purchases.php');
}

$order = purchase_fetch_order($db, $orderId);
if (!$order) {
    set_flash('error', 'الفاتورة غير موجودة أو تم حذفها.');
    redirect('purchases.php');
}
$originalItems = $order['items'] ?? [];

// Load lookup data
if (has_role('admin')) {
    $cashAccounts = $db->query('SELECT id, name FROM cash_accounts ORDER BY name ASC')->fetchAll();
} else {
    $stmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE manager_id = :uid ORDER BY name ASC');
    $stmt->execute([':uid' => $user['id']]);
    $cashAccounts = $stmt->fetchAll();
}
$cashAccountMap = [];
foreach ($cashAccounts as $acc) {
    $cashAccountMap[(int) $acc['id']] = $acc;
}
$cashAccountsCount = count($cashAccounts);
$autoCashAccountId = $cashAccountsCount === 1 ? (int) $cashAccounts[0]['id'] : 0;
$cashAccountLocked = $autoCashAccountId > 0;

$suppliers = $db->query('SELECT id, name FROM suppliers ORDER BY name ASC')->fetchAll();
$warehouses = $db->query('SELECT id, name FROM warehouses ORDER BY name ASC')->fetchAll();
$products = $db->query('SELECT p.id, p.name, p.sku, p.warehouse_id, p.unit_price, p.category_id, w.name AS warehouse_name, cat.name AS category_name FROM products p INNER JOIN warehouses w ON w.id = p.warehouse_id LEFT JOIN categories cat ON cat.id = p.category_id ORDER BY p.name ASC')->fetchAll();

$productNameMap = [];
$productWarehouseMap = [];
$productCategoryMap = [];
foreach ($products as $prod) {
    $prodId = (int) $prod['id'];
    $productNameMap[$prodId] = $prod['name'];
    $productWarehouseMap[$prodId] = (int) $prod['warehouse_id'];
    $productCategoryMap[$prodId] = $prod['category_name'] ?? '';
}

$cashDescription = 'دفع لمورد - فاتورة شراء #' . $orderId;
$cashTxStmt = $db->prepare('SELECT id, account_id, amount FROM cash_transactions WHERE description = :desc ORDER BY id DESC LIMIT 1');
$cashTxStmt->execute([':desc' => $cashDescription]);
$existingCashTransaction = $cashTxStmt->fetch(PDO::FETCH_ASSOC) ?: null;
$existingCashAccountId = $existingCashTransaction ? (int) $existingCashTransaction['account_id'] : 0;
if ($existingCashAccountId > 0 && !isset($cashAccountMap[$existingCashAccountId])) {
    $stmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $existingCashAccountId]);
    $found = $stmt->fetch();
    if ($found) {
        $cashAccounts[] = $found;
        $cashAccountMap[(int) $found['id']] = $found;
    }
}
$initialCashAccountId = $existingCashAccountId;
if ($cashAccountLocked && $initialCashAccountId <= 0) {
    $initialCashAccountId = $autoCashAccountId;
}

$formData = [
    'supplier_id' => (int) $order['supplier_id'],
    'warehouse_id' => (int) ($order['warehouse_id'] ?? 0),
    'order_date' => $order['order_date'],
    'due_date' => $order['due_date'] ?? '',
    'amount_paid' => (float) $order['amount_paid'],
    'notes' => (string) ($order['notes'] ?? ''),
    'cash_account_id' => $initialCashAccountId,
];
$displayItems = $originalItems;
$errors = [];

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة.';
    } else {
        $supplierId = (int) ($_POST['supplier_id'] ?? 0);
        $warehouseId = (int) ($_POST['warehouse_id'] ?? 0);
        $orderDate = $_POST['order_date'] ?? date('Y-m-d');
        $dueDate = $_POST['due_date'] ?? null;
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $amountPaid = max(0.0, (float) ($_POST['amount_paid'] ?? 0));
        $cashAccountId = (int) ($_POST['cash_account_id'] ?? 0);
        if ($cashAccountLocked) {
            $lockedCashId = $existingCashTransaction ? (int) $existingCashTransaction['account_id'] : 0;
            $cashAccountId = $lockedCashId > 0 ? $lockedCashId : $autoCashAccountId;
        }

        $postedProductIds = $_POST['product_id'] ?? [];
        $quantities = $_POST['quantity'] ?? [];
        $unitCosts = $_POST['unit_cost'] ?? [];
        $lineTotals = $_POST['line_total'] ?? [];

        $lineDescriptions = [];
        foreach ($postedProductIds as $pid) {
            $pidInt = (int) $pid;
            $lineDescriptions[] = $productNameMap[$pidInt] ?? '';
        }

        $items = purchase_normalize_items(
            $postedProductIds,
            $quantities,
            $unitCosts,
            $lineDescriptions,
            $lineTotals
        );

        $displayItems = $items;
        $formData = [
            'supplier_id' => $supplierId,
            'warehouse_id' => $warehouseId,
            'order_date' => $orderDate,
            'due_date' => $dueDate ?? '',
            'amount_paid' => $amountPaid,
            'notes' => $notes,
            'cash_account_id' => $cashAccountId,
        ];

        if ($supplierId <= 0) {
            $errors[] = 'يرجى اختيار المورد.';
        }

        if ($warehouseId <= 0) {
            $errors[] = 'يرجى اختيار المخزن المستلم.';
        }

        if (!$items) {
            $errors[] = 'أضف بنداً واحداً على الأقل للفاتورة.';
        }

        if ($warehouseId > 0 && $items) {
            foreach ($items as $item) {
                $pid = (int) $item['product_id'];
                if (($productWarehouseMap[$pid] ?? null) !== $warehouseId) {
                    $errors[] = 'أحد البنود لا ينتمي إلى المخزن المحدد. يرجى التحقق من الأصناف.';
                    break;
                }
            }
        }

        $totalAmount = array_sum(array_column($items, 'line_total'));
        if ($totalAmount <= 0) {
            $errors[] = 'إجمالي الفاتورة يجب أن يكون أكبر من صفر.';
        }

        if ($amountPaid > $totalAmount) {
            $amountPaid = $totalAmount;
        }

        if ($amountPaid > 0 && $cashAccountId <= 0 && $existingCashTransaction) {
            $cashAccountId = (int) $existingCashTransaction['account_id'];
            $formData['cash_account_id'] = $cashAccountId;
        }

        if ($amountPaid > 0 && $cashAccountId <= 0) {
            $errors[] = 'يرجى اختيار الصندوق الذي تم السداد منه.';
        }
        if (
            $cashAccountId > 0
            && !isset($cashAccountMap[$cashAccountId])
            && (!$existingCashTransaction || (int) $existingCashTransaction['account_id'] !== $cashAccountId)
        ) {
            $errors[] = 'الصندوق المحدد غير متاح لك.';
        }

        $paymentStatus = 'pending';
        if ($amountPaid >= $totalAmount && $totalAmount > 0) {
            $paymentStatus = 'paid';
        } elseif ($amountPaid > 0 && $amountPaid < $totalAmount) {
            $paymentStatus = 'partial';
        }

        if (!$errors) {
            $cashTransactionId = null;
            $cashTransactionHandled = null;
            try {
                $db->beginTransaction();

                if ($originalItems) {
                    purchase_apply_inventory($db, $originalItems, -1);
                }

                $db->prepare('DELETE FROM purchase_items WHERE purchase_order_id = :id')
                    ->execute([':id' => $orderId]);

                $insertItem = $db->prepare('
                    INSERT INTO purchase_items (purchase_order_id, product_id, description, quantity, unit_cost, line_total)
                    VALUES (:purchase_order_id, :product_id, :description, :quantity, :unit_cost, :line_total)
                ');

                foreach ($items as $item) {
                    $insertItem->execute([
                        ':purchase_order_id' => $orderId,
                        ':product_id' => $item['product_id'],
                        ':description' => $item['description'] ?? null,
                        ':quantity' => $item['quantity'],
                        ':unit_cost' => $item['unit_cost'],
                        ':line_total' => $item['line_total'],
                    ]);
                }

                purchase_apply_inventory($db, $items, +1);

                $updateOrder = $db->prepare('
                    UPDATE purchase_orders
                    SET supplier_id = :supplier_id,
                        warehouse_id = :warehouse_id,
                        order_date = :order_date,
                        due_date = :due_date,
                        payment_status = :payment_status,
                        amount_paid = :amount_paid,
                        total_amount = :total_amount,
                        notes = :notes
                    WHERE id = :id
                ');
                $updateOrder->execute([
                    ':supplier_id' => $supplierId,
                    ':warehouse_id' => $warehouseId ?: null,
                    ':order_date' => $orderDate,
                    ':due_date' => $dueDate ?: null,
                    ':payment_status' => $paymentStatus,
                    ':amount_paid' => $amountPaid,
                    ':total_amount' => $totalAmount,
                    ':notes' => $notes !== '' ? $notes : null,
                    ':id' => $orderId,
                ]);

                $cashDescription = 'دفع لمورد - فاتورة شراء #' . $orderId;
                $cashStmt = $db->prepare('SELECT id FROM cash_transactions WHERE description = :desc ORDER BY id DESC LIMIT 1');
                $cashStmt->execute([':desc' => $cashDescription]);
                $cashTransactionId = $cashStmt->fetchColumn() ?: null;

                if ($amountPaid > 0) {
                    if ($cashTransactionId) {
                        $updateCash = $db->prepare('UPDATE cash_transactions SET account_id = :account_id, user_id = :user_id, amount = :amount WHERE id = :id');
                        $updateCash->execute([
                            ':account_id' => $cashAccountId,
                            ':user_id' => $user['id'],
                            ':amount' => -1 * $amountPaid,
                            ':id' => $cashTransactionId,
                        ]);
                        $cashTransactionHandled = (int) $cashTransactionId;
                    } else {
                        $insertCash = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
                        $insertCash->execute([
                            ':account_id' => $cashAccountId,
                            ':user_id' => $user['id'],
                            ':amount' => -1 * $amountPaid,
                            ':description' => $cashDescription,
                        ]);
                        $cashTransactionHandled = (int) $db->lastInsertId();
                    }
                } elseif ($cashTransactionId) {
                    $db->prepare('DELETE FROM cash_transactions WHERE id = :id')->execute([':id' => $cashTransactionId]);
                    $cashTransactionHandled = (int) $cashTransactionId;
                }

                $db->commit();

                if ($cashTransactionHandled !== null) {
                    log_action($user['id'], 'update', 'cash_transaction', $cashTransactionHandled, ['amount_paid' => $amountPaid]);
                }
                log_action($user['id'], 'update', 'purchase_order', $orderId, [
                    'supplier_id' => $supplierId,
                    'warehouse_id' => $warehouseId,
                    'total_amount' => $totalAmount,
                    'amount_paid' => $amountPaid,
                    'status' => $paymentStatus,
                ]);

                set_flash('success', 'تم تحديث الفاتورة بنجاح.');
                redirect('purchase_edit.php?id=' . $orderId);
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $errors[] = 'تعذر تحديث الفاتورة: ' . $e->getMessage();
            }
        }
    }
}

// Recalculate totals for display
$displayTotalAmount = array_sum(array_map(static function ($item) {
    return isset($item['line_total']) ? (float) $item['line_total'] : 0.0;
}, $displayItems));
$displayPaidAmount = (float) $formData['amount_paid'];
$displayDueAmount = max(0, $displayTotalAmount - $displayPaidAmount);

include __DIR__ . '/includes/layout-start.php';
?>

<section class="panel">
    <header class="panel-header">
        <div>
            <h1 style="margin:0;">🛒 تعديل فاتورة #<?= sanitize($order['order_number']); ?></h1>
            <p class="helper-text" style="margin:4px 0 0;">قم بتحديث البنود والبيانات الأساسية.</p>
        </div>
        <a class="secondary-btn" href="<?= $baseUrl ?>/invoice_print.php?type=purchase&id=<?= $orderId; ?>" target="_blank">🖨️ طباعة</a>
    </header>
    <div class="panel-body">
        <div class="grid-two">
            <div class="card">
                <p class="mb-2"><strong>المورد:</strong> <?= sanitize($order['supplier_name']); ?></p>
                <p class="mb-2"><strong>أنشئت بواسطة:</strong> <?= sanitize($order['user_full_name']); ?></p>
                <p class="mb-0"><strong>المخزن الحالي:</strong> <?= sanitize($order['warehouse_name'] ?? '—'); ?></p>
            </div>
            <div class="card">
                <p class="mb-2"><strong>المبلغ الإجمالي:</strong> <?= format_currency((float) $order['total_amount']); ?></p>
                <p class="mb-2"><strong>المدفوع:</strong> <?= format_currency((float) $order['amount_paid']); ?></p>
            </div>
        </div>
    </div>
</section>

<?php if ($errors): ?>
    <section class="panel">
        <div class="panel-body">
            <div class="alert alert-danger">
                <ul style="margin:0; padding-right:20px;">
                    <?php foreach ($errors as $err): ?>
                        <li><?= sanitize($err); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </section>
<?php endif; ?>

<form method="post">
    <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">

    <section class="panel">
        <header class="panel-header">🧾 بيانات الفاتورة</header>
        <div class="panel-body">
            <div class="grid-two">
                <div>
                    <label for="supplierId">المورد</label>
                    <select id="supplierId" name="supplier_id" required>
                        <option value="">اختر المورد</option>
                        <?php foreach ($suppliers as $supplier): ?>
                            <option value="<?= (int) $supplier['id']; ?>" <?= $formData['supplier_id'] === (int) $supplier['id'] ? 'selected' : ''; ?>>
                                <?= sanitize($supplier['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="warehouseId">المخزن المستلم</label>
                    <select id="warehouseId" name="warehouse_id" required>
                        <option value="">اختر المخزن</option>
                        <?php foreach ($warehouses as $warehouse): ?>
                            <option value="<?= (int) $warehouse['id']; ?>" <?= $formData['warehouse_id'] === (int) $warehouse['id'] ? 'selected' : ''; ?>>
                                <?= sanitize($warehouse['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="orderDate">تاريخ الفاتورة</label>
                    <input type="date" id="orderDate" name="order_date" value="<?= sanitize($formData['order_date']); ?>" required>
                </div>
                <div>
                    <label for="dueDate">تاريخ الاستحقاق</label>
                    <input type="date" id="dueDate" name="due_date" value="<?= sanitize($formData['due_date']); ?>">
                </div>
                <div>
                    <label for="amountPaid">المبلغ المدفوع (ج.م)</label>
                    <input type="number" id="amountPaid" name="amount_paid" step="0.01" min="0" value="<?= sanitize(number_format((float) $formData['amount_paid'], 2, '.', '')); ?>">
                </div>
                <div>
                    <label for="cashAccountSelect">الصندوق النقدي</label>
                    <select id="cashAccountSelect" name="cash_account_id" <?= $cashAccountLocked ? 'disabled' : ''; ?>>
                        <option value="0">لا يوجد/حدد لاحقاً</option>
                        <?php foreach ($cashAccounts as $account): ?>
                            <option value="<?= (int) $account['id']; ?>" <?= $formData['cash_account_id'] === (int) $account['id'] ? 'selected' : ''; ?>>
                                <?= sanitize($account['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($cashAccountLocked && $autoCashAccountId > 0): ?>
                        <input type="hidden" name="cash_account_id" value="<?= (int) $formData['cash_account_id']; ?>">
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <section class="panel">
        <header class="panel-header invoice-items-header">
            <span>📦 بنود الفاتورة</span>
            <div class="invoice-tools">
                <div class="invoice-product-search">
                    <input type="text" id="productQuickSearch" placeholder="ابحث باسم المنتج أو الكود" autocomplete="off">
                    <button type="button" class="secondary-btn" id="addProductBtn">➕ إضافة المنتج</button>
                </div>
                <button type="button" class="secondary-btn" id="toggleScanBtn">📷 بدء قراءة الباركود</button>
                <button type="button" class="secondary-btn" id="addItemBtn">➕ إضافة بند</button>
            </div>
        </header>
        <div class="panel-body">
            <div class="table-wrapper">
                <table class="invoice-items-table">
                    <thead>
                        <tr>
                            <th>الصنف</th>
                            <th>التصنيف</th>
                            <th>الكمية</th>
                            <th>سعر الوحدة (ج.م)</th>
                            <th>الإجمالي (ج.م)</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="itemsBody">
                        <?php if ($displayItems): ?>
                            <?php foreach ($displayItems as $item): ?>
                                <?php
                                    $pid = (int) $item['product_id'];
                                    $qty = isset($item['quantity']) ? (float) $item['quantity'] : 0;
                                    $unit = isset($item['unit_cost']) ? (float) $item['unit_cost'] : 0;
                                    $lineTotal = isset($item['line_total']) ? (float) $item['line_total'] : ($qty * $unit);
                                    $categoryName = $productCategoryMap[$pid] ?? ($item['category_name'] ?? '');
                                ?>
                                <tr>
                                    <td>
                                        <select class="item-product" name="product_id[]" required>
                                            <option value="">اختر المنتج</option>
                                            <?php foreach ($products as $productOption): ?>
                                                <?php
                                                    $optionId = (int) $productOption['id'];
                                                    $optionLabel = $productOption['name'] . ($productOption['sku'] ? ' (' . $productOption['sku'] . ')' : '');
                                                    $isSelected = $optionId === $pid ? 'selected' : '';
                                                    $optionPrice = number_format((float) ($productOption['unit_price'] ?? 0), 4, '.', '');
                                                    $optionCategory = $productOption['category_name'] ?? '';
                                                ?>
                                                <option value="<?= $optionId; ?>" data-price="<?= $optionPrice; ?>" data-category="<?= sanitize($optionCategory); ?>" <?= $isSelected; ?>>
                                                    <?= sanitize($optionLabel); ?>
                                                </option>
                                            <?php endforeach; ?>
                                            <?php if (!isset($productNameMap[$pid])): ?>
                                                <option value="<?= $pid; ?>" data-price="<?= number_format($unit, 4, '.', ''); ?>" data-category="<?= sanitize($categoryName); ?>" selected>
                                                    <?= sanitize($item['product_name'] ?? ('منتج #' . $pid)); ?>
                                                </option>
                                            <?php endif; ?>
                                        </select>
                                    </td>
                                    <td><input type="text" class="item-category" value="<?= sanitize($categoryName ?: '—'); ?>" disabled></td>
                                    <td><input type="number" class="item-quantity" name="quantity[]" value="<?= number_format($qty, 2, '.', ''); ?>" step="0.01" min="0.01" required></td>
                                    <td><input type="number" class="item-price" name="unit_cost[]" value="<?= number_format($unit, 4, '.', ''); ?>" step="0.0001" min="0" required></td>
                                    <td><input type="number" class="line-total" name="line_total[]" value="<?= number_format($lineTotal, 2, '.', ''); ?>" step="0.01" min="0"></td>
                                    <td>
                                        <button type="button" class="action-btn action-delete remove-row">حذف</button>
                                        <input type="hidden" name="item_barcode[]" value="">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr class="empty-state">
                                <td colspan="6">لا توجد بنود مسجلة لهذه الفاتورة.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="grid-two">
                <div class="card">
                    <p class="mb-2"><strong>إجمالي الفاتورة:</strong> <span id="totalAmount"><?= number_format($displayTotalAmount, 2); ?></span> ج.م</p>
                    <p class="mb-2"><strong>المدفوع:</strong> <span id="paidAmount"><?= number_format($displayPaidAmount, 2); ?></span> ج.م</p>
                    <p class="mb-0"><strong>المتبقي:</strong> <span id="dueAmount"><?= number_format($displayDueAmount, 2); ?></span> ج.م</p>
                </div>
            </div>
        </div>
    </section>

    <section class="panel">
        <header class="panel-header">📝 ملاحظات</header>
        <div class="panel-body">
            <label for="orderNotes">ملاحظات</label>
            <textarea id="orderNotes" name="notes"><?= sanitize($formData['notes']); ?></textarea>
        </div>
    </section>

    <div class="form-actions" style="justify-content:flex-end;">
        <a class="secondary-btn" href="<?= $baseUrl ?>/purchases.php">⬅️ رجوع للسجل</a>
        <a class="secondary-btn" href="<?= $baseUrl ?>/invoice_print.php?type=purchase&id=<?= $orderId; ?>&mode=thermal" target="_blank">🖨️ طباعة حرارية</a>
        <button type="submit" class="primary-btn">💾 حفظ التعديلات</button>
    </div>
</form>

<script>
    window.invoiceAllowAllProducts = true;
    window.invoiceProducts = <?= json_encode(array_map(function ($product) {
        return [
            'id' => (int) $product['id'],
            'name' => $product['name'],
            'sku' => $product['sku'],
            'warehouse_id' => (int) $product['warehouse_id'],
            'unit_price' => (float) ($product['unit_price'] ?? 0),
            'category_id' => isset($product['category_id']) ? (int) $product['category_id'] : null,
            'category_name' => (string) ($product['category_name'] ?? '')
        ];
    }, $products), JSON_UNESCAPED_UNICODE); ?>;

    window.existingInvoiceItems = <?= json_encode(array_map(function ($item) use ($productCategoryMap) {
        $pid = (int) $item['product_id'];
        return [
            'product_id' => $pid,
            'category_name' => $productCategoryMap[$pid] ?? ($item['category_name'] ?? ''),
            'product_name' => $item['product_name'] ?? '',
            'product_sku' => $item['sku'] ?? '',
            'quantity' => (float) ($item['quantity'] ?? 0),
            'unit_cost' => (float) ($item['unit_cost'] ?? 0),
            'line_total' => (float) ($item['line_total'] ?? 0),
            'warehouse_id' => isset($item['warehouse_id']) ? (int) $item['warehouse_id'] : null,
        ];
    }, $displayItems), JSON_UNESCAPED_UNICODE); ?>;

    window.invoiceSelectedWarehouseId = <?= $formData['warehouse_id'] > 0 ? (int) $formData['warehouse_id'] : 'null'; ?>;

    document.addEventListener('DOMContentLoaded', function () {
        if (window.invoiceSelectedWarehouseId) {
            var warehouseSelect = document.getElementById('warehouseId');
            if (warehouseSelect && (!warehouseSelect.value || parseInt(warehouseSelect.value, 10) !== window.invoiceSelectedWarehouseId)) {
                warehouseSelect.value = String(window.invoiceSelectedWarehouseId);
                warehouseSelect.dispatchEvent(new Event('change'));
            }
        }
    });
</script>

<?php
include __DIR__ . '/includes/layout-end.php';
