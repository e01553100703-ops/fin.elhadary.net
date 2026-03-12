<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/purchase-utils.php';

if (!function_exists('sale_inventory_payload_from_rows')) {
    function sale_inventory_payload_from_rows(array $rows): array
    {
        $payload = [];
        foreach ($rows as $row) {
            $quantity = (float) ($row['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }
            $unitPrice = (float) ($row['unit_cost'] ?? ($row['unit_price'] ?? 0));
            $payload[] = [
                'product_id' => (int) $row['product_id'],
                'quantity' => $quantity,
                'unit_cost' => $unitPrice,
                'line_total' => (float) ($row['line_total'] ?? ($quantity * $unitPrice)),
                'description' => $row['description'] ?? null
            ];
        }

        return $payload;
    }
}

require_login();
require_permission('sales.create');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

$saleId = (int) ($_GET['id'] ?? 0);
$editing = $saleId > 0;
$errors = [];

$clients = $db->query('SELECT id, name, phone FROM clients ORDER BY name ASC')->fetchAll();
$products = $db->query('SELECT p.id, p.name, p.sku, p.unit_price, p.category_id, cat.name AS category_name FROM products p LEFT JOIN categories cat ON cat.id = p.category_id ORDER BY p.name ASC')->fetchAll();
$productLookup = [];
foreach ($products as $product) {
    $productLookup[(int) $product['id']] = [
        'name' => (string) $product['name'],
        'sku' => (string) ($product['sku'] ?? ''),
        'category_name' => (string) ($product['category_name'] ?? '')
    ];
}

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
$cashAccountsCount = count($cashAccounts);
$autoCashAccountId = $cashAccountsCount === 1 ? (int) $cashAccounts[0]['id'] : 0;
$cashAccountLocked = $autoCashAccountId > 0;

if (!function_exists('ensure_sale_barcode_columns')) {
    function ensure_sale_barcode_columns(PDO $db): void
    {
        static $ensured = false;
        if ($ensured) {
            return;
        }
        $ensured = true;
        try {
            $db->exec('ALTER TABLE product_barcodes ADD COLUMN sold_at DATETIME NULL AFTER status');
        } catch (Throwable $e) {
            // ignore; column likely exists
        }
        try {
            $db->exec('ALTER TABLE product_barcodes ADD COLUMN sale_id INT UNSIGNED NULL AFTER sold_at');
        } catch (Throwable $e) {
            // ignore; column likely exists
        }
    }
}

$newClientNameInput = '';
$saleItems = [];
$originalSale = null;

if ($editing) {
    $stmt = $db->prepare('SELECT * FROM sales WHERE id = :id');
    $stmt->execute([':id' => $saleId]);
    $sale = $stmt->fetch();
    if (!$sale) {
        set_flash('error', 'لم يتم العثور على فاتورة البيع المطلوبة.');
        redirect('sales.php');
    }
    $originalSale = $sale;
    $saleItems = $db->prepare('SELECT * FROM sale_items WHERE sale_id = :id ORDER BY id');
    $saleItems->execute([':id' => $saleId]);
    $saleItems = $saleItems->fetchAll();
} else {
    $sale = [
        'client_id' => 0,
        'amount' => 0,
        'amount_paid' => 0,
        'sale_date' => date('Y-m-d'),
        'status' => 'pending',
        'notes' => '',
        'cash_account_id' => $autoCashAccountId > 0 ? $autoCashAccountId : null,
        'cash_transaction_id' => null,
        'inventory_applied' => 0
    ];
}

$existingCashTransactionId = $originalSale ? (int) ($originalSale['cash_transaction_id'] ?? 0) : 0;
$existingInventoryApplied = $originalSale ? (int) ($originalSale['inventory_applied'] ?? 0) : 0;

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة.';
    } else {
        $clientId = (int) ($_POST['client_id'] ?? 0);
        $clientName = trim((string) ($_POST['client_name'] ?? ''));
        if ($clientName !== '') {
            $clientName = preg_replace('/\s+/u', ' ', $clientName);
            $clientName = trim($clientName);
        }
        $amountPaid = (float) ($_POST['amount_paid'] ?? 0);
        $saleDate = $_POST['sale_date'] ?? date('Y-m-d');
        $status = 'pending';
        $notes = trim($_POST['notes'] ?? '');
        $cashAccountId = (int) ($_POST['cash_account_id'] ?? 0);
        if ($cashAccountLocked) {
            $lockedCashId = $editing ? (int) ($originalSale['cash_account_id'] ?? 0) : 0;
            $cashAccountId = $lockedCashId > 0 ? $lockedCashId : $autoCashAccountId;
        }

        // Auto-create or reuse a default client when none is provided
        if ($clientId <= 0) {
            if ($clientName === '') {
                $clientName = 'عميل بدون اسم';
            }
            try {
                $findClient = $db->prepare('SELECT id FROM clients WHERE name = :name LIMIT 1');
                $findClient->execute([':name' => $clientName]);
                $foundId = (int) $findClient->fetchColumn();
                if ($foundId > 0) {
                    $clientId = $foundId;
                } else {
                    $insertClient = $db->prepare('INSERT INTO clients (name) VALUES (:name)');
                    $insertClient->execute([':name' => $clientName]);
                    $clientId = (int) $db->lastInsertId();
                    // Refresh clients list for UI consistency if needed
                    $clients = $db->query('SELECT id, name, phone FROM clients ORDER BY name ASC')->fetchAll();
                }
            } catch (Throwable $e) {
                $errors[] = 'تعذر إنشاء العميل الافتراضي: ' . $e->getMessage();
            }
        }

        // Build descriptions from selected products (use product name as description)
        $postedProductIds = $_POST['product_id'] ?? [];
        $productNameMap = [];
        foreach ($products as $p) { $productNameMap[(int)$p['id']] = (string)$p['name']; }
        $descriptionsFromProducts = [];
        foreach ($postedProductIds as $ppid) {
            $pid = (int) $ppid;
            $descriptionsFromProducts[] = $productNameMap[$pid] ?? '';
        }

        $saleItems = purchase_normalize_items(
            $postedProductIds,
            $_POST['quantity'] ?? [],
            ($_POST['unit_cost'] ?? $_POST['unit_price'] ?? []),
            $descriptionsFromProducts,
            $_POST['line_total'] ?? []
        );

        if (!$saleItems) {
            $errors[] = 'أضف بنداً واحداً على الأقل للفاتورة.';
        }

        $totalAmount = array_sum(array_column($saleItems, 'line_total'));
        if ($totalAmount <= 0) {
            $errors[] = 'إجمالي الفاتورة يجب أن يكون أكبر من صفر.';
        }

        if ($amountPaid < 0) {
            $amountPaid = 0;
        }
        if ($amountPaid > $totalAmount) {
            $amountPaid = $totalAmount;
        }

        if ($status === 'paid') {
            $amountPaid = $totalAmount;
        } elseif ($status === 'pending' && $amountPaid > 0 && $amountPaid < $totalAmount) {
            $status = 'partial';
        }

        if ($amountPaid === 0) {
            $status = 'pending';
        } elseif ($amountPaid < $totalAmount) {
            $status = 'partial';
        } else {
            $status = 'paid';
            $amountPaid = $totalAmount;
        }

        if ($amountPaid > 0) {
            if (!$cashAccounts) {
                $errors[] = 'لا يوجد صناديق نقدية متاحة. قم بإنشاء صندوق نقدي قبل تسجيل المدفوعات.';
            }
            if ($cashAccountId <= 0) {
                $errors[] = 'يرجى اختيار الصندوق الذي تم استلام المبلغ به.';
            } elseif (!isset($cashAccountIndex[$cashAccountId])) {
                $errors[] = 'الصندوق المحدد غير موجود.';
            }
        } else {
            $cashAccountId = 0;
        }

        $cashTransactionId = $existingCashTransactionId;
        $inventoryApplied = $existingInventoryApplied;

        $postedBarcodes = [];
        if (!empty($_POST['item_barcode']) && is_array($_POST['item_barcode'])) {
            $postedBarcodes = array_filter(array_map(fn($val) => trim((string) $val), $_POST['item_barcode']));
            if ($postedBarcodes) {
                ensure_sale_barcode_columns($db);
            }
        }

        if (!$errors) {
            try {
                $db->beginTransaction();

                // client is ensured above; no-op here

                if ($editing) {
                    $existingItemsStmt = $db->prepare('SELECT product_id, quantity, unit_price, line_total, description FROM sale_items WHERE sale_id = :id');
                    $existingItemsStmt->execute([':id' => $saleId]);
                    $existingItemsPayload = sale_inventory_payload_from_rows($existingItemsStmt->fetchAll());
                    if ($existingItemsPayload && $existingInventoryApplied === 1) {
                        purchase_apply_inventory($db, $existingItemsPayload, +1, [
                            'update_price_on_add' => false
                        ]);
                    }
                    $db->prepare('DELETE FROM sale_items WHERE sale_id = :id')->execute([':id' => $saleId]);
                    $targetSaleId = $saleId;
                } else {
                    $insertSale = $db->prepare('
                        INSERT INTO sales (client_id, user_id, cash_account_id, amount, amount_paid, sale_date, status, notes, inventory_applied)
                        VALUES (:client_id, :user_id, :cash_account_id, :amount, :amount_paid, :sale_date, :status, :notes, 0)
                    ');
                    $insertSale->execute([
                        ':client_id' => $clientId,
                        ':user_id' => $user['id'],
                        ':cash_account_id' => $cashAccountId > 0 ? $cashAccountId : null,
                        ':amount' => $totalAmount,
                        ':amount_paid' => $amountPaid,
                        ':sale_date' => $saleDate,
                        ':status' => $status,
                        ':notes' => $notes !== '' ? $notes : null
                    ]);
                    $targetSaleId = (int) $db->lastInsertId();
                    $cashTransactionId = 0;
                    $inventoryApplied = 0;
                }

                $insertItem = $db->prepare('
                    INSERT INTO sale_items (sale_id, product_id, description, quantity, unit_price, line_total)
                    VALUES (:sale_id, :product_id, :description, :quantity, :unit_price, :line_total)
                ');
                foreach ($saleItems as $item) {
                    $insertItem->execute([
                        ':sale_id' => $targetSaleId,
                        ':product_id' => $item['product_id'],
                        ':description' => $item['description'],
                        ':quantity' => $item['quantity'],
                        ':unit_price' => $item['unit_cost'],
                        ':line_total' => $item['line_total']
                    ]);
                }

                if ($saleItems) {
                    purchase_apply_inventory($db, $saleItems, -1, [
                        'allow_negative' => false,
                        'update_price_on_add' => false
                    ]);
                    $inventoryApplied = 1;
                }

                // Mark scanned barcodes as sold if provided
                if ($postedBarcodes) {
                    $upd = $db->prepare('UPDATE product_barcodes SET status = "sold", sold_at = NOW(), sale_id = :sale_id WHERE code = :code AND status = "in_stock" LIMIT 1');
                    foreach ($postedBarcodes as $codeVal) {
                        try {
                            $upd->execute([':code' => $codeVal, ':sale_id' => $targetSaleId]);
                        } catch (Throwable $e) {
                            // ignore barcode failures to avoid interrupting main flow
                        }
                    }
                }

                if ($amountPaid > 0) {
                    $cashDescription = 'تحصيل فاتورة بيع رقم #' . $targetSaleId;
                    if ($cashTransactionId > 0) {
                        $updateCash = $db->prepare('UPDATE cash_transactions SET account_id = :account_id, user_id = :user_id, amount = :amount, description = :description WHERE id = :id');
                        $updateCash->execute([
                            ':account_id' => $cashAccountId,
                            ':user_id' => $user['id'],
                            ':amount' => $amountPaid,
                            ':description' => $cashDescription,
                            ':id' => $cashTransactionId
                        ]);
                    } else {
                        $insertCash = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
                        $insertCash->execute([
                            ':account_id' => $cashAccountId,
                            ':user_id' => $user['id'],
                            ':amount' => $amountPaid,
                            ':description' => $cashDescription
                        ]);
                        $cashTransactionId = (int) $db->lastInsertId();
                    }
                } elseif ($cashTransactionId > 0) {
                    $db->prepare('DELETE FROM cash_transactions WHERE id = :id')->execute([':id' => $cashTransactionId]);
                    $cashTransactionId = 0;
                }

                if ($editing) {
                    $updateSale = $db->prepare('
                        UPDATE sales
                        SET client_id = :client_id,
                            amount = :amount,
                            amount_paid = :amount_paid,
                            sale_date = :sale_date,
                            status = :status,
                            notes = :notes,
                            cash_account_id = :cash_account_id,
                            cash_transaction_id = :cash_transaction_id,
                            inventory_applied = :inventory_applied
                        WHERE id = :id
                    ');
                    $updateSale->execute([
                        ':client_id' => $clientId,
                        ':amount' => $totalAmount,
                        ':amount_paid' => $amountPaid,
                        ':sale_date' => $saleDate,
                        ':status' => $status,
                        ':notes' => $notes !== '' ? $notes : null,
                        ':cash_account_id' => $cashAccountId > 0 ? $cashAccountId : null,
                        ':cash_transaction_id' => $cashTransactionId > 0 ? $cashTransactionId : null,
                        ':inventory_applied' => $inventoryApplied,
                        ':id' => $targetSaleId
                    ]);
                } else {
                    $updateSale = $db->prepare('
                        UPDATE sales
                        SET amount = :amount,
                            amount_paid = :amount_paid,
                            status = :status,
                            notes = :notes,
                            cash_account_id = :cash_account_id,
                            cash_transaction_id = :cash_transaction_id,
                            inventory_applied = :inventory_applied
                        WHERE id = :id
                    ');
                    $updateSale->execute([
                        ':amount' => $totalAmount,
                        ':amount_paid' => $amountPaid,
                        ':status' => $status,
                        ':notes' => $notes !== '' ? $notes : null,
                        ':cash_account_id' => $cashAccountId > 0 ? $cashAccountId : null,
                        ':cash_transaction_id' => $cashTransactionId > 0 ? $cashTransactionId : null,
                        ':inventory_applied' => $inventoryApplied,
                        ':id' => $targetSaleId
                    ]);
                }

                $db->commit();

                $logDetails = [
                    'amount' => $totalAmount,
                    'client_id' => $clientId,
                    'amount_paid' => $amountPaid,
                    'cash_account_id' => $cashAccountId > 0 ? $cashAccountId : null
                ];
                if ($editing) {
                    log_action($user['id'], 'update', 'sale', $targetSaleId, $logDetails);
                    set_flash('success', 'تم تحديث فاتورة البيع بنجاح.');
                } else {
                    log_action($user['id'], 'create', 'sale', $targetSaleId, $logDetails);
                    set_flash('success', 'تم تسجيل فاتورة البيع بنجاح.');
                }

                redirect('sales.php');
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $errors[] = 'حدث خطأ أثناء حفظ الفاتورة: ' . $e->getMessage();
                $clients = $db->query('SELECT id, name FROM clients ORDER BY name ASC')->fetchAll();
            }
        }

        $sale = [
            'client_id' => $clientId,
            'amount' => $totalAmount,
            'amount_paid' => $amountPaid,
            'sale_date' => $saleDate,
            'status' => $status,
            'notes' => $notes,
            'cash_account_id' => $cashAccountId > 0 ? $cashAccountId : null,
            'cash_transaction_id' => $cashTransactionId > 0 ? $cashTransactionId : null,
            'inventory_applied' => $inventoryApplied
        ];
    }
}

$pageTitle = $editing ? 'تعديل فاتورة بيع' : 'تسجيل فاتورة بيع';
$headerTitle = $pageTitle;
$headerSubtitle = 'إدارة فواتير البيع وتحديث حالتها.';
$activePage = 'sales_create';

include __DIR__ . '/includes/layout-start.php';
?>

<?php if ($errors): ?>
    <?php foreach ($errors as $error): ?>
        <div class="flash flash-error"><?= sanitize($error); ?></div>
    <?php endforeach; ?>
<?php endif; ?>

<section class="panel">
    <header class="panel-header"><?= $editing ? 'تحديث بيانات فاتورة البيع' : 'إضافة فاتورة بيع جديدة'; ?></header>
    <div class="panel-body">
        <form method="post" class="invoice-form-grid" novalidate>
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" id="clientId" name="client_id" value="<?= (int) ($sale['client_id'] ?? 0); ?>">
            <div style="position: relative;">
                <label for="clientName">العميل</label>
                <input type="text" id="clientName" name="client_name" placeholder="ابحث أو أدخل اسم عميل جديد"
                       value="<?= sanitize($editing ? ($db->query('SELECT name FROM clients WHERE id=' . (int)$sale['client_id'])->fetchColumn() ?: '') : ''); ?>"
                       autocomplete="off"
                       required>
                <div id="clientSuggestions" class="autocomplete-suggestions"></div>
            </div>

             <div>
                <label for="saleAmountPaid">المبلغ المدفوع (ج.م)</label>
                <input type="number" id="saleAmountPaid" name="amount_paid" step="0.01" min="0" value="<?= sanitize($sale['amount_paid']); ?>">
            </div>
            <div>
                <label for="saleCashAccount">الصندوق المستلم</label>
                <?php
                // If editing and the original cash_account_id is not in the current list (user restricted),
                // fetch and append it so it remains selectable/readable.
                $currentCashIds = array_map(fn($c) => (int) $c['id'], $cashAccounts);
                $originalCashId = (int) ($sale['cash_account_id'] ?? 0);
                if ($editing && $originalCashId > 0 && !in_array($originalCashId, $currentCashIds, true)) {
                    $stmt = $db->prepare('SELECT id, name FROM cash_accounts WHERE id = :id LIMIT 1');
                    $stmt->execute([':id' => $originalCashId]);
                    $found = $stmt->fetch();
                    if ($found) {
                        $cashAccounts[] = $found;
                    }
                }
                ?>
                <select id="saleCashAccount" name="cash_account_id" <?= $cashAccounts && !$cashAccountLocked ? '' : 'disabled'; ?>>
                    <option value="0">اختر الصندوق</option>
                    <?php foreach ($cashAccounts as $account): ?>
                        <option value="<?= (int) $account['id']; ?>" <?= (int) ($sale['cash_account_id'] ?? 0) === (int) $account['id'] ? 'selected' : ''; ?>>
                            <?= sanitize($account['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($cashAccountLocked && $autoCashAccountId > 0): ?>
                    <input type="hidden" name="cash_account_id" value="<?= (int) (($sale['cash_account_id'] ?? 0) > 0 ? $sale['cash_account_id'] : $autoCashAccountId); ?>">
                <?php endif; ?>
                <p class="helper-text" id="cashAccountHint" style="<?= $cashAccounts ? 'display:none;' : ''; ?>">
                    <?= $cashAccounts ? 'اختيار الصندوق يصبح إلزامياً عند تسجيل مبلغ مدفوع.' : 'لا توجد صناديق نقدية حالياً، أنشئ صندوقاً من صفحة الصندوق النقدي قبل تسجيل مبالغ مدفوعة.'; ?>
                </p>
            </div>
            <div>
                <label for="saleDate">تاريخ الفاتورة</label>
                <input type="date" id="saleDate" name="sale_date" value="<?= sanitize($sale['sale_date']); ?>" required>
            </div>
            <div style="grid-column: 1 / -1;">
                <div class="panel invoice-items-panel">
                    <header class="panel-header invoice-items-header">
                        <span>بنود الفاتورة</span>
                        <div class="invoice-tools">
                            <div class="invoice-product-search">
                                <input type="text" id="productQuickSearch" placeholder="ابحث باسم المنتج أو الكود" autocomplete="off">
                                <button type="button" class="secondary-btn" id="addProductBtn">➕ إضافة المنتج</button>
                            </div>
                            <button type="button" class="secondary-btn" id="toggleScanBtn">📷 بدء قراءة الباركود</button>
                            <button type="button" class="secondary-btn" id="addItemBtn">➕ إضافة بند</button>
                        </div>
                    </header>
                    <div>
                        <div class="table-wrapper">
                            <table class="invoice-items-table">
                                <thead>
                                    <tr>
                                        <th>الصنف</th>
                                        <th>التصنيف</th>
                                        <th>الكمية</th>
                                        <th>سعر الوحدة</th>
                                        <th>الإجمالي</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody id="itemsBody"></tbody>
                            </table>
                        </div>
                        <div class="invoice-summary">
                            <p><strong>إجمالي الفاتورة:</strong> <span id="totalAmount"><?= format_currency((float) $sale['amount']); ?></span></p>
                            <p><strong>المبلغ المدفوع:</strong> <span id="totalPaid"><?= format_currency((float) $sale['amount_paid']); ?></span></p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel" style="grid-column: 1 / -1;">
                <header class="panel-header">ملاحظات</header>
                <div class="panel-body">
                    <label for="saleNotes">ملاحظات</label>
                    <textarea id="saleNotes" name="notes" rows="4"><?= sanitize($sale['notes'] ?? ''); ?></textarea>
                </div>
            </div>

            <div class="form-actions" style="grid-column: 1 / -1; justify-content:flex-end;">
                <a class="secondary-btn" href="<?= $baseUrl ?>/sales.php">⬅️ رجوع لقائمة الفواتير</a>
                <?php if ($editing): ?>
                    <a class="secondary-btn" href="<?= $baseUrl ?>/invoice_print.php?type=sale&id=<?= $saleId; ?>" target="_blank">🖨️ طباعة</a>
                    <a class="secondary-btn" href="<?= $baseUrl ?>/invoice_print.php?type=sale&id=<?= $saleId; ?>&mode=thermal" target="_blank">🖨️ طباعة حرارية</a>
                    <?php if (user_can(['sales.delete', 'sales.manage'])): ?>
                        <button type="button" class="secondary-btn danger-btn open-delete-modal" data-delete-url="<?= $baseUrl ?>/sales.php" data-item-id="<?= (int) $saleId ?>" data-item-name="فاتورة البيع رقم #<?= (int) $saleId ?>">🗑️ حذف</button>
                    <?php endif; ?>
                <?php endif; ?>
                <button type="submit" class="primary-btn"><?= $editing ? '💾 تحديث الفاتورة' : '💾 حفظ الفاتورة'; ?></button>
            </div>
        </form>
    </div>
</section>

<script>
    window.invoiceClients = <?= json_encode(array_map(function ($clientRow) {
        return [
            'id' => (int) $clientRow['id'],
            'name' => (string) $clientRow['name'],
            'phone' => isset($clientRow['phone']) ? (string) $clientRow['phone'] : null
        ];
    }, $clients), JSON_UNESCAPED_UNICODE); ?>;
</script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const input = document.getElementById('clientName');
    const hiddenId = document.getElementById('clientId');
    const suggestionsBox = document.getElementById('clientSuggestions');
    if (!input || !hiddenId || !suggestionsBox) {
        return;
    }

    let debounceTimer = null;
    let activeIndex = -1;
    let items = [];
    let abortController = null;
    const localClients = Array.isArray(window.invoiceClients) ? window.invoiceClients : [];

    function clearSuggestions() {
        items = [];
        activeIndex = -1;
        suggestionsBox.innerHTML = '';
        suggestionsBox.classList.remove('is-visible');
    }

    function applySelection(index) {
        const item = items[index];
        if (!item) {
            return;
        }
        input.value = item.name;
        hiddenId.value = item.id;
        input.dataset.clientPhone = item.phone || '';
        clearSuggestions();
    }

    function renderSuggestions(list) {
        activeIndex = -1;
        suggestionsBox.innerHTML = '';
        if (!list.length) {
            const empty = document.createElement('div');
            empty.className = 'autocomplete-item is-empty';
            empty.textContent = 'لا توجد نتائج مطابقة';
            suggestionsBox.appendChild(empty);
            suggestionsBox.classList.add('is-visible');
            return;
        }
        list.forEach((item, idx) => {
            const div = document.createElement('div');
            div.className = 'autocomplete-item';
            div.setAttribute('data-index', String(idx));
            const phone = item.phone ? ` — ${item.phone}` : '';
            div.innerHTML = `<span class="autocomplete-name">${item.name}</span><span class="autocomplete-meta">${phone}</span>`;
            div.addEventListener('mousedown', function (event) {
                event.preventDefault();
                applySelection(idx);
            });
            suggestionsBox.appendChild(div);
        });
        suggestionsBox.classList.add('is-visible');
    }

    function setActive(index) {
        const children = suggestionsBox.querySelectorAll('.autocomplete-item');
        children.forEach(child => child.classList.remove('is-active'));
        if (index >= 0 && children[index]) {
            children[index].classList.add('is-active');
        }
    }

    function fetchSuggestions(query, useRemote = false) {
        const normalized = query.toLowerCase();
        const localMatches = localClients
            .filter(row => {
                const name = (row.name || '').toLowerCase();
                const phone = (row.phone || '');
                return name.includes(normalized) || phone.includes(query);
            })
            .slice(0, 10);
        if (!useRemote || localMatches.length > 0 || query.length < 2) {
            items = localMatches;
            renderSuggestions(items);
            return;
        }

        if (abortController) {
            abortController.abort();
        }
        if (typeof AbortController !== 'undefined') {
            abortController = new AbortController();
        } else {
            abortController = null;
        }
        const base = (window.APP_BASE_URL || '');
        const fetchOptions = abortController ? { signal: abortController.signal, credentials: 'same-origin' } : { credentials: 'same-origin' };
        fetch(`${base}/client_search.php?q=${encodeURIComponent(query)}`, fetchOptions)
            .then(response => response.ok ? response.json() : [])
            .then(data => {
                const remoteItems = Array.isArray(data) ? data.map(row => ({
                    id: Number(row.id),
                    name: String(row.name || ''),
                    phone: row.phone || ''
                })) : [];
                items = remoteItems.length ? remoteItems : localMatches;
                renderSuggestions(items);
            })
            .catch(() => {
                if (abortController && abortController.signal && abortController.signal.aborted) {
                    return;
                }
                items = localMatches;
                renderSuggestions(items);
            });
    }

    input.addEventListener('input', function () {
        hiddenId.value = '0';
        input.removeAttribute('data-client-phone');
        const value = input.value.trim();
        if (value.length === 0) {
            clearSuggestions();
            return;
        }
        if (debounceTimer) {
            clearTimeout(debounceTimer);
        }
        debounceTimer = setTimeout(() => fetchSuggestions(value, true), 150);
    });

    input.addEventListener('keydown', function (event) {
        if (!suggestionsBox.classList.contains('is-visible')) {
            return;
        }
        if (items.length === 0) {
            if (event.key === 'Escape') {
                clearSuggestions();
            }
            return;
        }
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            activeIndex = (activeIndex + 1) % items.length;
            setActive(activeIndex);
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            activeIndex = activeIndex <= 0 ? items.length - 1 : activeIndex - 1;
            setActive(activeIndex);
        } else if (event.key === 'Enter') {
            if (activeIndex >= 0) {
                event.preventDefault();
                applySelection(activeIndex);
            } else {
                clearSuggestions();
            }
        } else if (event.key === 'Escape') {
            clearSuggestions();
        }
    });

    input.addEventListener('focus', function () {
        const value = input.value.trim();
        if (value.length > 0 && items.length === 0) {
            fetchSuggestions(value, true);
        }
    });

    document.addEventListener('click', function (event) {
        if (!suggestionsBox.contains(event.target) && event.target !== input) {
            clearSuggestions();
        }
    });
});
</script>

<script>
    // Pass PHP data to JavaScript
    window.invoiceProducts = <?= json_encode(array_map(function ($product) {
        return [
            'id' => (int) $product['id'],
            'name' => $product['name'],
            'sku' => $product['sku'],
            'unit_price' => (float) ($product['unit_price'] ?? 0),
            'category_id' => isset($product['category_id']) ? (int)$product['category_id'] : null,
            'category_name' => (string) ($product['category_name'] ?? '')
        ];
    }, $products), JSON_UNESCAPED_UNICODE); ?>;

    window.existingInvoiceItems = <?= json_encode(array_map(function ($item) use ($productLookup) {
        $productId = (int) $item['product_id'];
        $unitCost = (float) ($item['unit_cost'] ?? $item['unit_price'] ?? 0);
        return [
            'product_id' => $productId,
            'product_name' => $productLookup[$productId]['name'] ?? null,
            'product_sku' => $productLookup[$productId]['sku'] ?? null,
            'category_name' => $productLookup[$productId]['category_name'] ?? '',
            'quantity' => (float) $item['quantity'],
            'unit_cost' => $unitCost,
            'unit_price' => $unitCost,
            'line_total' => (float) ($item['line_total'] ?? ($unitCost * (float) $item['quantity'])),
            'description' => $item['description'] ?? null
        ];
    }, $saleItems), JSON_UNESCAPED_UNICODE); ?>;
</script>

<?php
include __DIR__ . '/includes/layout-end.php';
