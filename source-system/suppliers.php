<?php

require_once __DIR__ . '/includes/auth.php';

require_login(['admin', 'sales']);
require_permission('suppliers.manage');

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

$editingId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editSupplier = null;

if ($editingId > 0) {
    $stmt = $db->prepare('SELECT * FROM suppliers WHERE id = :id');
    $stmt->execute([':id' => $editingId]);
    $editSupplier = $stmt->fetch();
    if (!$editSupplier) {
        set_flash('error', 'المورد المطلوب للتعديل غير موجود.');
        redirect('suppliers.php');
    }
}

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة.');
        redirect('suppliers.php');
    }

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'create_supplier':
                $name = trim((string) ($_POST['name'] ?? ''));
                if ($name !== '') {
                    $name = preg_replace('/\s+/u', ' ', $name);
                    $name = trim($name);
                }
                $nameNormalized = normalize_name_key($name);
                $contact = trim($_POST['contact_name'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $address = trim($_POST['address'] ?? '');
                $notes = trim($_POST['notes'] ?? '');

                if ($name === '') {
                    throw new RuntimeException('اسم المورد مطلوب.');
                }

                $dupStmt = $db->prepare('SELECT id FROM suppliers WHERE name_normalized = :name_normalized LIMIT 1');
                $dupStmt->execute([':name_normalized' => $nameNormalized]);
                if ($dupStmt->fetchColumn()) {
                    throw new RuntimeException('هذا المورد مسجل بالفعل.');
                }

                $stmt = $db->prepare('INSERT INTO suppliers (name, name_normalized, contact_name, phone, email, address, notes) VALUES (:name, :name_normalized, :contact, :phone, :email, :address, :notes)');
                $stmt->execute([
                    ':name' => $name,
                    ':name_normalized' => $nameNormalized,
                    ':contact' => $contact ?: null,
                    ':phone' => $phone ?: null,
                    ':email' => $email ?: null,
                    ':address' => $address ?: null,
                    ':notes' => $notes ?: null
                ]);

                log_action($user['id'], 'create', 'supplier', (int) $db->lastInsertId(), ['name' => $name]);
                set_flash('success', 'تم إضافة المورد بنجاح.');
                break;

            case 'update_supplier':
                $supplierId = (int) ($_POST['supplier_id'] ?? 0);
                $name = trim((string) ($_POST['name'] ?? ''));
                if ($name !== '') {
                    $name = preg_replace('/\s+/u', ' ', $name);
                    $name = trim($name);
                }
                $nameNormalized = normalize_name_key($name);
                $contact = trim($_POST['contact_name'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $address = trim($_POST['address'] ?? '');
                $notes = trim($_POST['notes'] ?? '');

                if ($supplierId <= 0 || $name === '') {
                    throw new RuntimeException('بيانات المورد غير صالحة.');
                }

                $dupUpdateStmt = $db->prepare('SELECT id FROM suppliers WHERE name_normalized = :name_normalized AND id <> :id LIMIT 1');
                $dupUpdateStmt->execute([':name_normalized' => $nameNormalized, ':id' => $supplierId]);
                if ($dupUpdateStmt->fetchColumn()) {
                    throw new RuntimeException('اسم المورد مستخدم بالفعل.');
                }

                $stmt = $db->prepare('UPDATE suppliers SET name = :name, name_normalized = :name_normalized, contact_name = :contact, phone = :phone, email = :email, address = :address, notes = :notes WHERE id = :id');
                $stmt->execute([
                    ':id' => $supplierId,
                    ':name' => $name,
                    ':name_normalized' => $nameNormalized,
                    ':contact' => $contact ?: null,
                    ':phone' => $phone ?: null,
                    ':email' => $email ?: null,
                    ':address' => $address ?: null,
                    ':notes' => $notes ?: null
                ]);

                log_action($user['id'], 'update', 'supplier', $supplierId, ['name' => $name]);
                set_flash('success', 'تم تحديث بيانات المورد.');
                break;

            case 'delete_supplier':
                $supplierId = (int) ($_POST['supplier_id'] ?? 0);
                if ($supplierId <= 0) {
                    throw new RuntimeException('بيانات المورد غير صالحة.');
                }

                $orderCountStmt = $db->prepare('SELECT COUNT(*) FROM purchase_orders WHERE supplier_id = :id');
                $orderCountStmt->execute([':id' => $supplierId]);
                $orderCount = (int) $orderCountStmt->fetchColumn();
                if ($orderCount > 0) {
                    throw new RuntimeException('لا يمكن حذف المورد لارتباطه بـ (' . $orderCount . ') فاتورة. يرجى مراجعة وحذف الفواتير المرتبطة أولاً.');
                }

                $db->prepare('DELETE FROM suppliers WHERE id = :id')->execute([':id' => $supplierId]);
                log_action($user['id'], 'delete', 'supplier', $supplierId);
                set_flash('success', 'تم حذف المورد.');
                break;

            default:
                set_flash('error', 'إجراء غير معروف.');
        }
    } catch (RuntimeException $e) {
        set_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        set_flash('error', 'حدث خطأ غير متوقع: ' . $e->getMessage());
    }

    redirect('suppliers.php');
}

// ---- Filters for suppliers (recompute $suppliersData) ----
$q = trim((string)($_GET['q'] ?? ''));
$due = (string)($_GET['due'] ?? ''); // '', 'with', 'cleared'
$minDue = isset($_GET['min_due']) && $_GET['min_due'] !== '' ? normalize_numeric_input($_GET['min_due']) : null;
$maxDue = isset($_GET['max_due']) && $_GET['max_due'] !== '' ? normalize_numeric_input($_GET['max_due']) : null;
if ($minDue !== null && $minDue < 0) {
    $minDue = 0.0;
}
if ($maxDue !== null && $maxDue < 0) {
    $maxDue = 0.0;
}
if ($minDue !== null && $maxDue !== null && $minDue > $maxDue) {
    [$minDue, $maxDue] = [$maxDue, $minDue];
}

$perPage = 20;
$page = max(1, (int) ($_GET['page'] ?? 1));

$baseSql = "
    FROM suppliers s
    LEFT JOIN (
        SELECT supplier_id,
               COALESCE(SUM(total_amount), 0) AS total_purchases,
               COALESCE(SUM(amount_paid), 0) AS total_paid,
               COALESCE(SUM(total_amount - amount_paid), 0) AS outstanding,
               COUNT(*) AS orders_count
        FROM purchase_orders
        GROUP BY supplier_id
    ) po ON po.supplier_id = s.id
    WHERE 1=1
";
$params = [];
if ($q !== '') {
    $baseSql .= ' AND (s.name LIKE :q_name OR s.contact_name LIKE :q_contact OR s.phone LIKE :q_phone OR s.email LIKE :q_email OR s.address LIKE :q_address)';
    $searchTerm = '%' . $q . '%';
    $params[':q_name'] = $searchTerm;
    $params[':q_contact'] = $searchTerm;
    $params[':q_phone'] = $searchTerm;
    $params[':q_email'] = $searchTerm;
    $params[':q_address'] = $searchTerm;
}
if ($due === 'with') {
    $baseSql .= ' AND COALESCE(po.outstanding, 0) > 0.01';
} elseif ($due === 'cleared') {
    $baseSql .= ' AND COALESCE(po.outstanding, 0) <= 0.01';
}
if ($minDue !== null) {
    $baseSql .= ' AND COALESCE(po.outstanding, 0) >= :min_due';
    $params[':min_due'] = $minDue;
}
if ($maxDue !== null) {
    $baseSql .= ' AND COALESCE(po.outstanding, 0) <= :max_due';
    $params[':max_due'] = $maxDue;
}

$summaryStmt = $db->prepare("
    SELECT
        COUNT(*) AS suppliers_count,
        COALESCE(SUM(total_purchases), 0) AS total_purchases,
        COALESCE(SUM(total_paid), 0) AS total_paid,
        COALESCE(SUM(outstanding), 0) AS total_outstanding,
        COALESCE(SUM(CASE WHEN outstanding > 0.01 THEN 1 ELSE 0 END), 0) AS due_count
    FROM (
        SELECT
            s.id,
            COALESCE(po.total_purchases, 0) AS total_purchases,
            COALESCE(po.total_paid, 0) AS total_paid,
            COALESCE(po.outstanding, 0) AS outstanding
        {$baseSql}
    ) summary
");
foreach ($params as $k => $v) {
    $summaryStmt->bindValue($k, $v);
}
$summaryStmt->execute();
$summary = $summaryStmt->fetch() ?: [
    'suppliers_count' => 0,
    'total_purchases' => 0,
    'total_paid' => 0,
    'total_outstanding' => 0,
    'due_count' => 0
];

$totalRows = (int) ($summary['suppliers_count'] ?? 0);
$totalPages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$selectSql = "
    SELECT
        s.*,
        COALESCE(po.total_purchases, 0) AS total_purchases,
        COALESCE(po.total_paid, 0) AS total_paid,
        COALESCE(po.outstanding, 0) AS outstanding,
        COALESCE(po.orders_count, 0) AS orders_count
";
$suppliersStmt = $db->prepare("
    {$selectSql}
    {$baseSql}
    ORDER BY s.name ASC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) {
    $suppliersStmt->bindValue($k, $v);
}
$suppliersStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$suppliersStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$suppliersStmt->execute();
$suppliersData = $suppliersStmt->fetchAll();

$buildPageUrl = static function (int $pageNum) use ($baseUrl, $q, $due, $minDue, $maxDue): string {
    $params = ['page' => $pageNum];
    if ($q !== '') { $params['q'] = $q; }
    if ($due !== '') { $params['due'] = $due; }
    if ($minDue !== null) { $params['min_due'] = rtrim(rtrim(number_format($minDue, 2, '.', ''), '0'), '.'); }
    if ($maxDue !== null) { $params['max_due'] = rtrim(rtrim(number_format($maxDue, 2, '.', ''), '0'), '.'); }
    return $baseUrl . '/suppliers.php?' . http_build_query($params);
};

$buildFilterUrl = static function (array $overrides = []) use ($baseUrl, $q, $due, $minDue, $maxDue): string {
    $params = [
        'q' => $q !== '' ? $q : null,
        'due' => $due !== '' ? $due : null,
        'min_due' => $minDue !== null ? rtrim(rtrim(number_format($minDue, 2, '.', ''), '0'), '.') : null,
        'max_due' => $maxDue !== null ? rtrim(rtrim(number_format($maxDue, 2, '.', ''), '0'), '.') : null
    ];
    foreach ($overrides as $key => $value) {
        $params[$key] = $value;
    }
    $filtered = [];
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $filtered[$key] = $value;
    }
    $query = $filtered ? ('?' . http_build_query($filtered)) : '';
    return $baseUrl . '/suppliers.php' . $query;
};

$pageTitle = 'الموردون';
$headerTitle = 'إدارة الموردين';
$headerSubtitle = 'عرض وتحديث بيانات الموردين وإجمالي تعاملاتهم.';
$activePage = 'suppliers';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="suppliers-page">
<section class="stats-grid suppliers-stats">
    <article class="stat-card stat-card--count">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🏷️</span>
            <p class="stat-title">عدد الموردين</p>
        </div>
        <p class="stat-value"><?= number_format((int) ($summary['suppliers_count'] ?? 0)); ?></p>
        <p class="stat-trend">إجمالي الموردين المسجلين</p>
    </article>
    <article class="stat-card stat-card--purchases">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">📦</span>
            <p class="stat-title">إجمالي المشتريات</p>
        </div>
        <p class="stat-value"><?= format_currency((float) ($summary['total_purchases'] ?? 0)); ?></p>
        <p class="stat-trend">قيمة فواتير الشراء</p>
    </article>
    <article class="stat-card stat-card--paid">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">💸</span>
            <p class="stat-title">إجمالي المدفوع</p>
        </div>
        <p class="stat-value"><?= format_currency((float) ($summary['total_paid'] ?? 0)); ?></p>
        <p class="stat-trend">مدفوعات الموردين</p>
    </article>
    <article class="stat-card stat-card--due">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">⚠️</span>
            <p class="stat-title">إجمالي المتبقي</p>
        </div>
        <p class="stat-value"><?= format_currency((float) ($summary['total_outstanding'] ?? 0)); ?></p>
        <p class="stat-trend">مبالغ تحتاج متابعة</p>
    </article>
    <article class="stat-card stat-card--duecount">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🧾</span>
            <p class="stat-title">موردون عليهم مديونية</p>
        </div>
        <p class="stat-value"><?= number_format((int) ($summary['due_count'] ?? 0)); ?></p>
        <p class="stat-trend">موردون بحسابات مفتوحة</p>
    </article>
</section>

<?php if (user_can('suppliers.manage')): ?>
    <div class="suppliers-actions-bar">
        <button type="button" id="openSupplierModalBtn" class="primary-btn">إضافة مورد جديد</button>
    </div>
<?php else: ?>
    <div class="suppliers-permission-note">
        <span>صلاحياتك الحالية تتيح لك عرض بيانات الموردين فقط.</span>
    </div>
<?php endif; ?>

<section class="panel suppliers-panel">
    <header class="panel-header suppliers-panel-header">
        <span>تصفية الموردين</span>
    </header>
    <div class="panel-body">
        <form method="get" class="suppliers-filter-card">
            <div class="suppliers-filter-row">
                <div class="suppliers-filter-group suppliers-filter-search">
                    <label for="q">بحث سريع (اسم/مسؤول/هاتف/بريد/عنوان)</label>
                    <input
                        type="text"
                        id="q"
                        name="q"
                        value="<?= sanitize($q); ?>"
                        placeholder="ابحث باسم المورد أو هاتفه">
                </div>
                <div class="suppliers-filter-group">
                    <label for="due">الحالة</label>
                    <?php $dueSel = $due; ?>
                    <select id="due" name="due">
                        <option value="" <?= $dueSel === '' ? 'selected' : ''; ?>>الكل</option>
                        <option value="with" <?= $dueSel === 'with' ? 'selected' : ''; ?>>عليه مديونية</option>
                        <option value="cleared" <?= $dueSel === 'cleared' ? 'selected' : ''; ?>>غير مديون</option>
                    </select>
                </div>
                <div class="suppliers-filter-group suppliers-filter-actions">
                    <button type="submit" class="primary-btn">تطبيق</button>
                    <a class="secondary-btn" href="<?= $baseUrl ?>/suppliers.php">مسح الكل</a>
                </div>
            </div>

            <div class="suppliers-filter-row suppliers-filter-row--chips">
                <div class="suppliers-filter-chips">
                    <span class="chip-label">حالة سريعة</span>
                    <a class="suppliers-filter-chip <?= $dueSel === '' ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['due' => null]); ?>">الكل</a>
                    <a class="suppliers-filter-chip <?= $dueSel === 'with' ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['due' => 'with']); ?>">مديون</a>
                    <a class="suppliers-filter-chip <?= $dueSel === 'cleared' ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['due' => 'cleared']); ?>">غير مديون</a>
                </div>
            </div>

            <details class="suppliers-filter-advanced">
                <summary>فلترة متقدمة</summary>
                <div class="suppliers-filter-advanced-body">
                    <div class="filter-item">
                        <label for="min_due">أدنى متبقي</label>
                        <input type="number" step="0.01" id="min_due" name="min_due" value="<?= $minDue !== null ? sanitize((string) $minDue) : ''; ?>">
                    </div>
                    <div class="filter-item">
                        <label for="max_due">أقصى متبقي</label>
                        <input type="number" step="0.01" id="max_due" name="max_due" value="<?= $maxDue !== null ? sanitize((string) $maxDue) : ''; ?>">
                    </div>
                </div>
            </details>
        </form>
    </div>
</section>

<section class="panel suppliers-panel">
    <header class="panel-header suppliers-panel-header">
        <span>قائمة الموردين</span>
        <span class="suppliers-count">إجمالي الموردين: <?= number_format($totalRows); ?></span>
    </header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table class="suppliers-table">
                <thead>
                    <tr>
                        <th>المورد</th>
                        <th>بيانات التواصل</th>
                        <th>عدد الفواتير</th>
                        <th>إجمالي التعاملات</th>
                        <th>المدفوع</th>
                        <th>المتبقي</th>
                        <th>آخر تحديث</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$suppliersData): ?>
                        <tr class="empty-state">
                            <td colspan="8">لم يتم إضافة أي مورد حتى الآن.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($suppliersData as $supplier): ?>
                            <?php
                                $outstanding = max((float) $supplier['outstanding'], 0);
                                $outstandingClass = $outstanding > 0.01 ? 'supplier-outstanding--due' : 'supplier-outstanding--clear';
                                $statusLabel = $outstanding > 0.01 ? 'مديون' : 'مستقر';
                            ?>
                            <tr>
                                <td>
                                    <div class="supplier-name">
                                        <a class="supplier-link" href="<?= $baseUrl ?>/supplier.php?id=<?= (int) $supplier['id']; ?>"><?= sanitize($supplier['name']); ?></a>
                                        <span class="supplier-meta">المسؤول: <?= sanitize($supplier['contact_name'] ?? '—'); ?></span>
                                    </div>
                                </td>
                                <td class="supplier-communication">
                                    <?php if ($supplier['phone']): ?>
                                        <div><?= sanitize($supplier['phone']); ?></div>
                                    <?php endif; ?>
                                    <?php if ($supplier['email']): ?>
                                        <div><?= sanitize($supplier['email']); ?></div>
                                    <?php endif; ?>
                                    <?php if (!$supplier['phone'] && !$supplier['email']): ?>
                                        <span class="helper-text">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="supplier-amount"><?= number_format((int) $supplier['orders_count']); ?></td>
                                <td class="supplier-amount"><?= format_currency((float) $supplier['total_purchases']); ?></td>
                                <td class="supplier-amount"><?= format_currency((float) $supplier['total_paid']); ?></td>
                                <td class="supplier-amount <?= $outstandingClass; ?>">
                                    <span class="supplier-outstanding-value"><?= format_currency($outstanding); ?></span>
                                    <span class="supplier-status-pill <?= $outstandingClass; ?>"><?= $statusLabel; ?></span>
                                </td>
                                <td class="supplier-updated"><?= sanitize($supplier['updated_at'] ?? '—'); ?></td>
                                <td>
                                    <div class="table-actions suppliers-actions">
                                        <?php if (user_can('suppliers.manage')): ?>
                                            <button type="button" class="action-btn action-edit open-supplier-modal"
                                                    data-id="<?= (int) $supplier['id']; ?>"
                                                    data-name="<?= sanitize($supplier['name']); ?>"
                                                    data-contact_name="<?= sanitize($supplier['contact_name'] ?? ''); ?>"
                                                    data-phone="<?= sanitize($supplier['phone'] ?? ''); ?>"
                                                    data-email="<?= sanitize($supplier['email'] ?? ''); ?>"
                                                    data-address="<?= sanitize($supplier['address'] ?? ''); ?>"
                                                    data-notes="<?= sanitize($supplier['notes'] ?? ''); ?>"
                                            >تعديل</button>
                                            <button type="button" class="action-btn action-delete open-delete-modal"
                                                    data-delete-url="<?= $baseUrl ?>/suppliers.php"
                                                    data-item-id="<?= (int) $supplier['id'] ?>"
                                                    data-item-name="المورد: <?= sanitize($supplier['name']) ?>">حذف</button>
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
            <div class="suppliers-pagination">
                <span class="suppliers-pagination-info">صفحة <?= $page; ?> من <?= $totalPages; ?> · <?= number_format($totalRows); ?> مورد</span>
                <div class="suppliers-pagination-links">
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

<!-- Supplier Add/Edit Modal -->
<div id="supplierModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2 id="supplierModalTitle">إضافة مورد جديد</h2>
        </div>
        <form id="supplierForm" method="post">
            <div class="modal-body grid-two">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" id="supplierAction" value="create_supplier">
                <input type="hidden" name="supplier_id" id="supplierIdField" value="0">

                <div>
                    <label for="modalSupplierName">اسم المورد</label>
                    <input type="text" id="modalSupplierName" name="name" required>
                </div>
                <div>
                    <label for="modalContactName">اسم الشخص المسؤول</label>
                    <input type="text" id="modalContactName" name="contact_name">
                </div>
                <div>
                    <label for="modalSupplierPhone">رقم الهاتف</label>
                    <input type="text" id="modalSupplierPhone" name="phone">
                </div>
                <div>
                    <label for="modalSupplierEmail">البريد الإلكتروني</label>
                    <input type="email" id="modalSupplierEmail" name="email">
                </div>
                <div style="grid-column: 1 / -1;">
                    <label for="modalSupplierAddress">العنوان</label>
                    <input type="text" id="modalSupplierAddress" name="address">
                </div>
                <div style="grid-column: 1 / -1;">
                    <label for="modalSupplierNotes">ملاحظات</label>
                    <textarea id="modalSupplierNotes" name="notes" rows="3"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn" id="supplierSubmitBtn">إضافة المورد</button>
            </div>
        </form>
    </div>
</div>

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
                <input type="hidden" name="action" value="delete_supplier">
                <input type="hidden" name="supplier_id" id="deleteItemId">

                <p>هل أنت متأكد أنك تريد حذف العنصر التالي؟</p>
                <p><strong id="deleteItemName"></strong></p>
                <p class="helper-text">لا يمكن حذف المورد إذا كان مرتبطاً بفواتير. لا يمكن التراجع عن هذا الإجراء.</p>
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
