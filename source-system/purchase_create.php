<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/purchase-utils.php';

require_login(['admin', 'sales']);
require_permission('purchases.create');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

// load cash accounts (admins see all, regular users only their managed accounts)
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
$selectedCashAccountId = (int) ($_POST['cash_account_id'] ?? 0);
if ($selectedCashAccountId <= 0 && $autoCashAccountId > 0) {
    $selectedCashAccountId = $autoCashAccountId;
}

$suppliers = $db->query('SELECT id, name, phone FROM suppliers ORDER BY name ASC')->fetchAll();
$supplierLookup = [];
foreach ($suppliers as $row) {
    $supplierLookup[(int) $row['id']] = $row;
}
$products = $db->query('SELECT p.id, p.name, p.sku, p.warehouse_id, p.category_id, w.name AS warehouse_name, cat.name AS category_name FROM products p INNER JOIN warehouses w ON w.id = p.warehouse_id LEFT JOIN categories cat ON cat.id = p.category_id ORDER BY p.name ASC')->fetchAll();
$warehouses = $db->query('SELECT id, name FROM warehouses ORDER BY name ASC')->fetchAll();

$preselectedSupplier = (int) ($_GET['supplier'] ?? 0);
$selectedSupplierId = (int) ($_POST['supplier_id'] ?? $preselectedSupplier);
$selectedWarehouseId = (int) ($_POST['warehouse_id'] ?? 0);

if (!$products || !$warehouses) { // The user wants to remove the supplier check, which is already not here. This block is for products and warehouses.
    if (!$products) {
        set_flash('info', 'أضف منتجاً واحداً على الأقل من صفحة المخزون قبل إنشاء فاتورة.');
    }
    if (!$warehouses) {
        set_flash('info', 'أضف مخزناً واحداً على الأقل قبل إنشاء فاتورة.');
    }
}

$errors = [];
$oldItemsData = [];

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة.';
    } else {
        $supplierId = (int) ($_POST['supplier_id'] ?? 0);
        $supplierName = trim((string) ($_POST['supplier_name'] ?? ''));
        if ($supplierName !== '') {
            $supplierName = preg_replace('/\s+/u', ' ', $supplierName);
            $supplierName = trim($supplierName);
        }
        $supplierNameNormalized = $supplierName !== '' ? normalize_name_key($supplierName) : '';
        $warehouseId = (int) ($_POST['warehouse_id'] ?? 0);
        $orderDate = $_POST['order_date'] ?? date('Y-m-d');
        $dueDate = $_POST['due_date'] ?? null;
        $paymentStatus = 'pending';
        $amountPaid = (float) ($_POST['amount_paid'] ?? 0);
        $notes = trim($_POST['notes'] ?? '');
        $resolvedCashAccountId = $selectedCashAccountId;
        if ($cashAccountLocked && $autoCashAccountId > 0) {
            $resolvedCashAccountId = $autoCashAccountId;
        }

        // Use product name as line description
        $postedProductIds = $_POST['product_id'] ?? [];
        $productNameMap = [];
        foreach ($products as $p) { $productNameMap[(int)$p['id']] = (string)$p['name']; }
        $descriptionsFromProducts = [];
        foreach ($postedProductIds as $ppid) { $descriptionsFromProducts[] = $productNameMap[(int)$ppid] ?? ''; }

        $items = purchase_normalize_items(
            $postedProductIds,
            $_POST['quantity'] ?? [],
            $_POST['unit_cost'] ?? [],
            $descriptionsFromProducts,
            $_POST['line_total'] ?? []
        );

        $serialPayloads = $_POST['serial_payload'] ?? [];
        if (!is_array($serialPayloads)) {
            $serialPayloads = [];
        }
        $serialPayloads = array_values($serialPayloads);
        foreach ($items as $idx => &$it) {
            $rawSerial = $serialPayloads[$idx] ?? '';
            $serials = [];
            if (is_string($rawSerial) && $rawSerial !== '') {
                try {
                    $decoded = json_decode($rawSerial, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        foreach ($decoded as $entry) {
                            $entry = trim((string) $entry);
                            if ($entry !== '') {
                                $serials[$entry] = true;
                            }
                        }
                        $serials = array_keys($serials);
                    }
                } catch (Throwable $e) {
                    $serials = [];
                }
            }
            $it['serials'] = $serials;
        }
        unset($it);

        $oldItemsData = $items;
        $selectedWarehouseId = $warehouseId;

        if ($warehouseId > 0 && $items) {
            $productIds = array_values(array_unique(array_filter(array_column($items, 'product_id'))));
            if ($productIds) {
                $placeholders = implode(',', array_fill(0, count($productIds), '?'));
                $stmt = $db->prepare("SELECT id, warehouse_id FROM products WHERE id IN ($placeholders)");
                $stmt->execute($productIds);
                $productWarehouses = [];
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $productWarehouses[(int) $row['id']] = (int) $row['warehouse_id'];
                }
                foreach ($items as $item) {
                    if (($productWarehouses[$item['product_id']] ?? null) !== $warehouseId) {
                        $errors[] = 'أحد البنود لا يرتبط بالمخزن المحدد. تأكد من اختيار المخزن الصحيح.';
                        break;
                    }
                }
            }
        }

        if ($supplierId <= 0 && $supplierName === '') {
            $errors[] = 'يرجى اختيار المورد أو إدخال مورد جديد.';
        }
        if ($warehouseId <= 0) {
            $errors[] = 'يرجى اختيار المخزن المستلم.';
        }
        if (!$items) {
            $errors[] = 'أضف بنداً واحداً على الأقل للفاتورة.';
        }

        $totalAmount = array_sum(array_column($items, 'line_total'));

        if ($totalAmount <= 0) {
            $errors[] = 'إجمالي الفاتورة يجب أن يكون أكبر من صفر.';
        }

        if ($amountPaid < 0) {
            $amountPaid = 0;
        }
        if ($amountPaid > $totalAmount) {
            $amountPaid = $totalAmount;
        }

        if ($amountPaid === 0) {
            $paymentStatus = 'pending';
        } elseif ($amountPaid < $totalAmount) {
            $paymentStatus = 'partial';
        } else {
            $paymentStatus = 'paid';
        }

        if ($amountPaid > 0) {
            $cashAccountId = $resolvedCashAccountId;
            if (!$cashAccounts) {
                $errors[] = 'لا يوجد صناديق نقدية متاحة. قم بإنشاء صندوق نقدي قبل تسجيل المدفوعات.';
            }
            if ($cashAccountId <= 0) {
                $errors[] = 'يرجى اختيار الصندوق الذي تم الدفع منه.';
            } elseif (!isset($cashAccountIndex[$cashAccountId])) {
                $errors[] = 'الصندوق المحدد غير موجود أو ليس لديك صلاحية الوصول إليه.';
            }
        }

        if (!$errors) {
            $transactionStarted = $db->beginTransaction();
            if (!$transactionStarted) {
                $errors[] = 'تعذر بدء معاملة قاعدة البيانات. حاول مرة أخرى.';
            }
        }

        if (!$errors) {

            try {
                // If supplier not selected but a new supplier name is provided, attempt to reuse or create supplier
                if ($supplierId <= 0 && $supplierName !== '') {
                    $lookupSupplier = $db->prepare('SELECT id FROM suppliers WHERE name_normalized = :name_normalized LIMIT 1');
                    $lookupSupplier->execute([':name_normalized' => $supplierNameNormalized]);
                    $existingSupplierId = (int) $lookupSupplier->fetchColumn();
                    if ($existingSupplierId > 0) {
                        $supplierId = $existingSupplierId;
                    } else {
                        $insertSupplier = $db->prepare('INSERT INTO suppliers (name, name_normalized) VALUES (:name, :name_normalized)');
                        $insertSupplier->execute([
                            ':name' => $supplierName,
                            ':name_normalized' => $supplierNameNormalized
                        ]);
                        $supplierId = (int) $db->lastInsertId();
                        // refresh suppliers list for consistency
                        $suppliers = $db->query('SELECT id, name, phone FROM suppliers ORDER BY name ASC')->fetchAll();
                        $supplierLookup = [];
                        foreach ($suppliers as $row) {
                            $supplierLookup[(int) $row['id']] = $row;
                        }
                    }
                }

                $orderNumber = purchase_generate_order_number($db);

                $insertOrder = $db->prepare('
                    INSERT INTO purchase_orders (supplier_id, warehouse_id, user_id, order_number, order_date, due_date, payment_status, amount_paid, total_amount, notes)
                    VALUES (:supplier_id, :warehouse_id, :user_id, :order_number, :order_date, :due_date, :payment_status, :amount_paid, :total_amount, :notes)
                ');
                $insertOrder->execute([
                    ':supplier_id' => $supplierId,
                    ':warehouse_id' => $warehouseId > 0 ? $warehouseId : null,
                    ':user_id' => $user['id'],
                    ':order_number' => $orderNumber,
                    ':order_date' => $orderDate,
                    ':due_date' => $dueDate ?: null,
                    ':payment_status' => $paymentStatus,
                    ':amount_paid' => $amountPaid,
                    ':total_amount' => $totalAmount,
                    ':notes' => $notes ?: null
                ]);

                $orderId = (int) $db->lastInsertId();

                $insertItem = $db->prepare('
                    INSERT INTO purchase_items (purchase_order_id, product_id, description, quantity, unit_cost, line_total)
                    VALUES (:order_id, :product_id, :description, :quantity, :unit_cost, :line_total)
                ');

                foreach ($items as $item) {
                    $insertItem->execute([
                        ':order_id' => $orderId,
                        ':product_id' => $item['product_id'],
                        ':description' => $item['description'],
                        ':quantity' => $item['quantity'],
                        ':unit_cost' => $item['unit_cost'],
                        ':line_total' => $item['line_total']
                    ]);
                }

                purchase_apply_inventory($db, $items, +1);

                // Generate per-unit barcodes for received items
                try {
                    $db->exec("CREATE TABLE IF NOT EXISTS product_barcodes (
                        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        product_id INT UNSIGNED NOT NULL,
                        code VARCHAR(191) NOT NULL UNIQUE,
                        warehouse_id INT UNSIGNED DEFAULT NULL,
                        status ENUM('in_stock','sold') NOT NULL DEFAULT 'in_stock',
                        sold_at DATETIME NULL,
                        sale_id INT UNSIGNED NULL,
                        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_pb_product (product_id),
                        INDEX idx_pb_wh (warehouse_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
                    $insBC = $db->prepare('INSERT IGNORE INTO product_barcodes (product_id, code, warehouse_id) VALUES (:pid, :code, :wh)');
                    foreach ($items as $it) {
                        $pid = (int) $it['product_id'];
                        $qty = (int) round((float)$it['quantity']);
                        if ($qty <= 0) {
                            continue;
                        }
                        $serials = isset($it['serials']) && is_array($it['serials']) ? $it['serials'] : [];
                        if ($serials) {
                            foreach ($serials as $codeVal) {
                                $codeVal = trim((string) $codeVal);
                                if ($codeVal === '') {
                                    continue;
                                }
                                try {
                                    $insBC->execute([':pid' => $pid, ':code' => $codeVal, ':wh' => $warehouseId ?: null]);
                                } catch (Throwable $e) {
                                    // ignore individual failures
                                }
                            }
                        } else {
                            // Generate random codes as fallback when no serials provided
                            $capQty = $qty > 1000 ? 1000 : $qty;
                            for ($k = 0; $k < $capQty; $k++) {
                                $rand = substr(strtoupper(bin2hex(random_bytes(4))), 0, 6);
                                $code = 'BC-' . $pid . '-' . date('ymd') . '-' . $rand . '-' . $k;
                                try { $insBC->execute([':pid' => $pid, ':code' => $code, ':wh' => $warehouseId ?: null]); } catch (Throwable $e) {}
                            }
                        }
                    }
                } catch (Throwable $e) {
                    // ignore barcode generation errors
                }

                log_action($user['id'], 'create', 'purchase_order', $orderId, ['order_number' => $orderNumber]);

                // If a payment was made immediately and a cash account was provided, check balance and record transaction
                $cashAccountId = $resolvedCashAccountId;
                if ($amountPaid > 0 && $cashAccountId > 0) {
                    if (!isset($cashAccountIndex[$cashAccountId])) {
                        throw new RuntimeException('الصندوق المحدد غير موجود أو ليس لديك صلاحية الوصول إليه.');
                    }
                    $balStmt = $db->prepare('SELECT COALESCE(ca.opening_balance,0) + COALESCE(SUM(ct.amount),0) AS balance FROM cash_accounts ca LEFT JOIN cash_transactions ct ON ct.account_id = ca.id WHERE ca.id = :id GROUP BY ca.id');
                    $balStmt->execute([':id' => $cashAccountId]);
                    $balRow = $balStmt->fetch();
                    $balance = $balRow ? (float) $balRow['balance'] : 0.0;
                    if ($balance < $amountPaid) {
                        throw new RuntimeException('رصيد الصندوق المختار لا يكفي لتغطية مبلغ السداد. الرصيد الحالي: ' . format_currency($balance));
                    }

                    $cashDesc = 'دفع لمورد - فاتورة شراء #' . $orderId;
                    $insertCash = $db->prepare('INSERT INTO cash_transactions (account_id, user_id, amount, description) VALUES (:account_id, :user_id, :amount, :description)');
                    $insertCash->execute([
                        ':account_id' => $cashAccountId,
                        ':user_id' => $user['id'],
                        ':amount' => -1 * $amountPaid,
                        ':description' => $cashDesc
                    ]);
                    log_action($user['id'], 'create', 'cash_transaction', (int) $db->lastInsertId(), ['account_id' => $cashAccountId, 'amount' => -1 * $amountPaid]);
                }

                if ($db->inTransaction()) {
                    $db->commit();
                }

                set_flash('success', 'تم إنشاء فاتورة الشراء بنجاح.');
                redirect('purchase_edit.php?id=' . $orderId);
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $errors[] = 'حدث خطأ أثناء حفظ الفاتورة: ' . $e->getMessage();
            }
        }
    }
}

$pageTitle = 'إنشاء فاتورة شراء';
$headerTitle = 'إنشاء فاتورة شراء جديدة';
$headerSubtitle = 'أضف بنود الفاتورة وحدد حالة السداد بسهولة.';
$activePage = 'purchase_create';

include __DIR__ . '/includes/layout-start.php';
?>

<?php if (!empty($errors)): ?>
    <?php foreach ($errors as $error): ?>
        <div class="flash flash-error"><?= sanitize($error); ?></div>
    <?php endforeach; ?>
<?php endif; ?>

<?php if (!$products || !$warehouses): ?>
    <div class="panel">
        <div class="panel-body">
            <p class="helper-text">لا يمكن إنشاء فاتورة حتى يتم إضافة منتج ومخزن واحد على الأقل.</p>
        </div>
    </div>
<?php else: ?>
    <form method="post" id="purchaseForm">
        <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
        <div class="panel">
            <header class="panel-header">البيانات الأساسية للفاتورة</header>
            <div class="panel-body invoice-form-grid">
                <div>
                    <label for="supplierName">المورد</label>
                    <input type="hidden" id="supplierId" name="supplier_id" value="<?= $selectedSupplierId > 0 ? $selectedSupplierId : '0'; ?>">
                    <div style="position: relative;">
                        <input type="text" id="supplierName" name="supplier_name" placeholder="ابحث أو أدخل اسم مورد جديد"
                               value="<?= sanitize(($_POST['supplier_name'] ?? '') ?: ($selectedSupplierId > 0 && isset($supplierLookup[$selectedSupplierId]) ? ($supplierLookup[$selectedSupplierId]['name'] ?? '') : '')); ?>"
                               autocomplete="off"
                               required>
                        <div id="supplierSuggestions" class="autocomplete-suggestions"></div>
                    </div>
                </div>
                <!-- <div>
                    <label for="supplierId">المورد</label>
                    <select id="supplierId" name="supplier_id" required>
                        <option value="">اختر المورد</option>
                        <?php foreach ($suppliers as $supplier): ?>
                            <option value="<?= (int) $supplier['id']; ?>" <?= $selectedSupplierId === (int) $supplier['id'] ? 'selected' : ''; ?>>
                                <?= sanitize($supplier['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div> -->
                <div>
                    <label for="warehouseId">المخزن المستلم</label>
                    <select id="warehouseId" name="warehouse_id" required>
                        <option value="">اختر المخزن</option>
                        <?php foreach ($warehouses as $warehouse): ?>
                            <option value="<?= (int) $warehouse['id']; ?>" <?= $selectedWarehouseId === (int) $warehouse['id'] ? 'selected' : ''; ?>>
                                <?= sanitize($warehouse['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="orderDate">تاريخ الفاتورة</label>
                    <input type="date" id="orderDate" name="order_date" value="<?= sanitize($_POST['order_date'] ?? date('Y-m-d')); ?>" required>
                </div>
                <div>
                    <label for="dueDate">تاريخ الاستحقاق (آجل)</label>
                    <input type="date" id="dueDate" name="due_date" value="<?= sanitize($_POST['due_date'] ?? ''); ?>">
                </div>
                <div>
                    <label for="amountPaid">المبلغ المدفوع (ج.م)</label>
                    <input type="number" id="amountPaid" name="amount_paid" step="0.01" min="0" value="<?= sanitize($_POST['amount_paid'] ?? '0'); ?>">
                </div>
                <div>
                    <label for="cashAccountSelect">الصندوق (لو تم الدفع نقداً)</label>
                    <select id="cashAccountSelect" name="cash_account_id" <?= $cashAccountLocked ? 'disabled' : ''; ?>>
                        <option value="0" <?= $selectedCashAccountId === 0 ? 'selected' : ''; ?>>لا يوجد/اختر لاحقاً</option>
                        <?php foreach (($cashAccounts ?? []) as $ca): ?>
                            <option value="<?= (int) $ca['id']; ?>" <?= $selectedCashAccountId === (int) $ca['id'] ? 'selected' : ''; ?>><?= sanitize($ca['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($cashAccountLocked && $autoCashAccountId > 0): ?>
                        <input type="hidden" name="cash_account_id" value="<?= (int) $autoCashAccountId; ?>">
                    <?php endif; ?>
                </div>
            </div>
        </div>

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
                                <th>سعر الوحدة (ج.م)</th>
                                <th>الإجمالي (ج.م)</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody id="itemsBody">
                            <!-- سيتم ملء الصفوف عبر جافاسكربت -->
                        </tbody>
                    </table>
                </div>
                <div class="invoice-summary">
                    <p><strong>إجمالي الفاتورة:</strong> <span id="totalAmount">0.00</span> ج.م</p>
                    <p><strong>المدفوع:</strong> <span id="paidAmount">0.00</span> ج.م</p>
                    <p><strong>المتبقي:</strong> <span id="dueAmount">0.00</span> ج.م</p>
                </div>
            </div>
        </div>

        <div class="panel">
            <header class="panel-header">ملاحظات</header>
            <div class="panel-body">
                <label for="orderNotes">ملاحظات</label>
                <textarea id="orderNotes" name="notes"><?= sanitize($_POST['notes'] ?? ''); ?></textarea>
            </div>
        </div>

        <div class="form-actions" style="justify-content:flex-end;">
            <a class="secondary-btn" href="<?= $baseUrl ?>/purchases.php">⬅️ إلغاء</a>
            <button type="submit" class="primary-btn">💾 حفظ الفاتورة</button>
        </div>
    </form>

<?php endif; ?>

<script>
    window.invoiceSuppliers = <?= json_encode(array_map(function ($supplierRow) {
        return [
            'id' => (int) $supplierRow['id'],
            'name' => (string) $supplierRow['name'],
            'phone' => isset($supplierRow['phone']) ? (string) $supplierRow['phone'] : null
        ];
    }, $suppliers), JSON_UNESCAPED_UNICODE); ?>;
</script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const input = document.getElementById('supplierName');
    const hiddenId = document.getElementById('supplierId');
    const suggestionsBox = document.getElementById('supplierSuggestions');
    if (!input || !hiddenId || !suggestionsBox) {
        return;
    }

    let debounceTimer = null;
    let activeIndex = -1;
    let items = [];
    const localSuppliers = Array.isArray(window.invoiceSuppliers) ? window.invoiceSuppliers : [];
    let abortController = null;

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
        input.dataset.supplierPhone = item.phone || '';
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

    function fetchSuggestions(query, allowRemote = false) {
        const norm = query.toLowerCase();
        const localMatches = localSuppliers
            .filter(row => {
                const name = (row.name || '').toLowerCase();
                const phone = row.phone || '';
                return name.includes(norm) || (phone && phone.includes(query));
            })
            .slice(0, 10);

        if (!allowRemote || localMatches.length > 0 || query.length < 2) {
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
        fetch(`${base}/supplier_search.php?q=${encodeURIComponent(query)}`, fetchOptions)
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
        input.removeAttribute('data-supplier-phone');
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
            if (event.key === 'Escape') {
                clearSuggestions();
            }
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
    window.invoiceContext = 'purchase';
</script>

<script>
    // Pass PHP data to JavaScript
    window.invoiceProducts = <?= json_encode(array_map(function ($product) {
        return [
            'id' => (int) $product['id'],
            'name' => $product['name'],
            'sku' => $product['sku'],
            'warehouse_id' => (int) $product['warehouse_id'],
            'unit_price' => (float) ($product['unit_price'] ?? 0),
            'category_id' => isset($product['category_id']) ? (int)$product['category_id'] : null,
            'category_name' => (string) ($product['category_name'] ?? '')
        ];
    }, $products), JSON_UNESCAPED_UNICODE); ?>;

    window.existingInvoiceItems = <?= json_encode(array_map(function ($item) use ($products) {
        $map = [];
        foreach ($products as $p) { $map[(int)$p['id']] = (string)($p['category_name'] ?? ''); }
        $quantity = (float) ($item['quantity'] ?? 0);
        $unitCost = (float) ($item['unit_cost'] ?? 0);
        return [
            'product_id' => (int) $item['product_id'],
            'category_name' => $map[(int)$item['product_id']] ?? '',
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'line_total' => isset($item['line_total']) ? (float) $item['line_total'] : ($quantity * $unitCost),
            'serials' => isset($item['serials']) && is_array($item['serials']) ? array_values(array_filter($item['serials'], fn($v) => trim((string)$v) !== '')) : []
        ];
    }, $oldItemsData), JSON_UNESCAPED_UNICODE); ?>;
</script>

<?php
include __DIR__ . '/includes/layout-end.php';
?>
