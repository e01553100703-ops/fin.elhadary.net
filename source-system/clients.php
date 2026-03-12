<?php

require_once __DIR__ . '/includes/auth.php';

require_login();

$db = db();
$user = current_user();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');
$isAdmin = has_role('admin');

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. حاول مرة أخرى.');
        redirect('clients.php');
    }

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'create_client':
                require_permission('clients.manage');
                $name = trim($_POST['name'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $address = trim($_POST['address'] ?? '');
                $notes = trim($_POST['notes'] ?? '');

                if ($name === '') {
                    throw new RuntimeException('يرجى إدخال اسم العميل.');
                }

                $stmt = $db->prepare('INSERT INTO clients (name, phone, email, address, notes) VALUES (:name, :phone, :email, :address, :notes)');
                $stmt->execute([
                    ':name' => $name,
                    ':phone' => $phone ?: null,
                    ':email' => $email ?: null,
                    ':address' => $address ?: null,
                    ':notes' => $notes ?: null
                ]);

                log_action($user['id'], 'create', 'client', (int) $db->lastInsertId(), ['name' => $name]);
                set_flash('success', 'تم إضافة العميل بنجاح.');
                break;

            case 'update_client':
                require_permission('clients.manage');
                $clientId = (int) ($_POST['client_id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $address = trim($_POST['address'] ?? '');
                $notes = trim($_POST['notes'] ?? '');

                if ($clientId <= 0 || $name === '') {
                    throw new RuntimeException('بيانات العميل غير صالحة.');
                }

                $stmt = $db->prepare('UPDATE clients SET name = :name, phone = :phone, email = :email, address = :address, notes = :notes WHERE id = :id');
                $stmt->execute([
                    ':name' => $name,
                    ':phone' => $phone ?: null,
                    ':email' => $email ?: null,
                    ':address' => $address ?: null,
                    ':notes' => $notes ?: null,
                    ':id' => $clientId
                ]);

                log_action($user['id'], 'update', 'client', $clientId, ['name' => $name]);
                set_flash('success', 'تم تحديث بيانات العميل.');
                break;

            case 'delete_client':
                require_permission('clients.manage');
                $clientId = (int) ($_POST['client_id'] ?? 0);
                if ($clientId <= 0) {
                    throw new RuntimeException('العميل المحدد غير موجود.');
                }
                $db->prepare('DELETE FROM clients WHERE id = :id')->execute([':id' => $clientId]);
                log_action($user['id'], 'delete', 'client', $clientId);
                set_flash('success', 'تم حذف العميل.');
                break;

            default:
                set_flash('error', 'إجراء غير معروف.');
        }
    } catch (RuntimeException $e) {
        set_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        set_flash('error', 'حدث خطأ غير متوقع: ' . $e->getMessage());
    }

    redirect('clients.php');
}

// --- Filters for clients list ---
$q = trim((string) ($_GET['q'] ?? ''));
$due = (string) ($_GET['due'] ?? ''); // '', 'with', 'cleared'
$minDue = isset($_GET['min_due']) && $_GET['min_due'] !== '' ? (float) $_GET['min_due'] : null;
$maxDue = isset($_GET['max_due']) && $_GET['max_due'] !== '' ? (float) $_GET['max_due'] : null;

if ($minDue !== null && $maxDue !== null && $minDue > $maxDue) {
    [$minDue, $maxDue] = [$maxDue, $minDue];
}

$perPage = 20;
$page = max(1, (int) ($_GET['page'] ?? 1));

$baseSql = "
    FROM clients c
    LEFT JOIN (
        SELECT client_id,
               SUM(amount) AS total_amount,
               SUM(amount_paid) AS paid_amount
        FROM sales
        GROUP BY client_id
    ) s ON s.client_id = c.id
    WHERE 1=1
";
$selectSql = "
    SELECT
        c.*,
        COALESCE(s.total_amount, 0) AS total_sales,
        COALESCE(s.paid_amount, 0) AS total_paid_sales,
        COALESCE(s.total_amount, 0) - COALESCE(s.paid_amount, 0) AS outstanding
";
$summarySelectSql = "
    SELECT
        c.id,
        COALESCE(s.total_amount, 0) AS total_sales,
        COALESCE(s.paid_amount, 0) AS total_paid_sales,
        COALESCE(s.total_amount, 0) - COALESCE(s.paid_amount, 0) AS outstanding
";
$params = [];
if ($q !== '') {
    $baseSql .= " AND (
        c.name LIKE :q_name
        OR c.phone LIKE :q_phone
        OR c.email LIKE :q_email
        OR c.address LIKE :q_address
    )";
    $likeValue = '%' . $q . '%';
    $params[':q_name'] = $likeValue;
    $params[':q_phone'] = $likeValue;
    $params[':q_email'] = $likeValue;
    $params[':q_address'] = $likeValue;
}
$having = [];
if ($due === 'with') { $having[] = 'outstanding > 0'; }
elseif ($due === 'cleared') { $having[] = 'outstanding = 0'; }
if ($minDue !== null) { $having[] = 'outstanding >= :min_due'; $params[':min_due'] = $minDue; }
if ($maxDue !== null) { $having[] = 'outstanding <= :max_due'; $params[':max_due'] = $maxDue; }
$groupSql = " GROUP BY c.id";
$havingSql = $having ? " HAVING " . implode(' AND ', $having) : '';

$summaryStmt = $db->prepare("
    SELECT
        COUNT(*) AS clients_count,
        COALESCE(SUM(total_sales), 0) AS total_sales,
        COALESCE(SUM(total_paid_sales), 0) AS total_paid,
        COALESCE(SUM(outstanding), 0) AS total_outstanding
    FROM (
        {$summarySelectSql}
        {$baseSql}
        {$groupSql}
        {$havingSql}
    ) summary
");
foreach ($params as $k => $v) {
    $summaryStmt->bindValue($k, $v);
}
$summaryStmt->execute();
$summary = $summaryStmt->fetch() ?: [
    'clients_count' => 0,
    'total_sales' => 0,
    'total_paid' => 0,
    'total_outstanding' => 0
];

$totalRows = (int) ($summary['clients_count'] ?? 0);
$totalPages = max(1, (int) ceil($totalRows / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$clientsDataStmt = $db->prepare("
    {$selectSql}
    {$baseSql}
    {$groupSql}
    {$havingSql}
    ORDER BY c.created_at DESC
    LIMIT :limit OFFSET :offset
");
foreach ($params as $k => $v) {
    $clientsDataStmt->bindValue($k, $v);
}
$clientsDataStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$clientsDataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$clientsDataStmt->execute();
$clientsData = $clientsDataStmt->fetchAll();

$statusLabels = [
    'pending' => 'قيد السداد',
    'partial' => 'سداد جزئي',
    'paid' => 'مدفوعة بالكامل'
];

$salesByClient = [];
if ($clientsData) {
    $clientIds = array_map('intval', array_column($clientsData, 'id'));
    $clientIds = array_values(array_filter($clientIds));
    if ($clientIds) {
        $placeholders = implode(',', array_fill(0, count($clientIds), '?'));
        $recentSalesStmt = $db->prepare("
            SELECT id, client_id, sale_date, amount, amount_paid, status
            FROM sales
            WHERE client_id IN ($placeholders)
            ORDER BY sale_date DESC, id DESC
        ");
        $recentSalesStmt->execute($clientIds);
        while ($saleRow = $recentSalesStmt->fetch(PDO::FETCH_ASSOC)) {
            $cid = (int) $saleRow['client_id'];
            if (!isset($salesByClient[$cid])) {
                $salesByClient[$cid] = [];
            }
            if (count($salesByClient[$cid]) >= 5) {
                continue;
            }
            $salesByClient[$cid][] = $saleRow;
        }
    }
}

$paginationParams = [
    'q' => $q,
    'due' => $due,
    'min_due' => $minDue,
    'max_due' => $maxDue
];
$paginationParams = array_filter($paginationParams, static fn($value) => $value !== null && $value !== '');
$paginationBase = $baseUrl . '/clients.php';
$buildPageUrl = static function (int $targetPage) use ($paginationBase, $paginationParams): string {
    $params = $paginationParams;
    $params['page'] = $targetPage;
    return $paginationBase . ($params ? '?' . http_build_query($params) : '');
};
$filterBaseParams = $paginationParams;
$buildFilterUrl = static function (array $overrides) use ($baseUrl, $filterBaseParams): string {
    $params = array_merge($filterBaseParams, $overrides);
    $params = array_filter($params, static fn($value) => $value !== null && $value !== '');
    return $baseUrl . '/clients.php' . ($params ? '?' . http_build_query($params) : '');
};

$clientFormOpen = isset($_POST['action']) && $_POST['action'] === 'create_client';
if ($isAdmin && $totalRows === 0) {
    $clientFormOpen = true;
}

$pageTitle = 'إدارة العملاء';
$headerTitle = 'إدارة العملاء والأرصدة';
$headerSubtitle = 'إضافة العملاء والمتابعة التفصيلية.';
$activePage = 'clients';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="clients-page">
<section class="stats-grid clients-stats">
    <article class="stat-card stat-card--count">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">👥</span>
            <p class="stat-title">عدد العملاء</p>
        </div>
        <p class="stat-value"><?= number_format((int) ($summary['clients_count'] ?? 0)); ?></p>
        <p class="stat-trend">إجمالي العملاء المسجلين</p>
    </article>
    <article class="stat-card stat-card--sales">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">🧾</span>
            <p class="stat-title">إجمالي الفواتير</p>
        </div>
        <p class="stat-value"><?= format_currency((float) ($summary['total_sales'] ?? 0)); ?></p>
        <p class="stat-trend">إجمالي تعاملات العملاء</p>
    </article>
    <article class="stat-card stat-card--paid">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">✅</span>
            <p class="stat-title">إجمالي المدفوع</p>
        </div>
        <p class="stat-value"><?= format_currency((float) ($summary['total_paid'] ?? 0)); ?></p>
        <p class="stat-trend">مدفوعات تم تحصيلها</p>
    </article>
    <article class="stat-card stat-card--due">
        <div class="stat-head">
            <span class="stat-emoji" aria-hidden="true">⏳</span>
            <p class="stat-title">إجمالي المتبقي</p>
        </div>
        <p class="stat-value"><?= format_currency((float) ($summary['total_outstanding'] ?? 0)); ?></p>
        <p class="stat-trend">مبالغ تحتاج متابعة</p>
    </article>
</section>

<?php if ($isAdmin && user_can('clients.manage')): ?>
    <div class="clients-actions-bar">
        <button type="button" id="openClientModalBtn" class="primary-btn">إضافة عميل</button>
    </div>
<?php endif; ?>

<section class="panel clients-panel">
    <header class="panel-header clients-panel-header">
        <span>تصفية العملاء</span>
    </header>
    <div class="panel-body">
        <form method="get" class="clients-filter-card">
            <div class="clients-filter-row">
                <div class="clients-filter-group clients-filter-search">
                    <label for="q">بحث سريع (اسم/هاتف/بريد/عنوان)</label>
                    <input
                        type="text"
                        id="q"
                        name="q"
                        value="<?= sanitize($q); ?>"
                        placeholder="ابحث باسم العميل أو رقم الهاتف أو البريد">
                </div>
                <div class="clients-filter-group">
                    <label for="due">الحالة</label>
                    <?php $dueSel = $due; ?>
                    <select id="due" name="due">
                        <option value="" <?= $dueSel === '' ? 'selected' : ''; ?>>الكل</option>
                        <option value="with" <?= $dueSel === 'with' ? 'selected' : ''; ?>>مديون</option>
                        <option value="cleared" <?= $dueSel === 'cleared' ? 'selected' : ''; ?>>غير مديون</option>
                    </select>
                </div>
                <div class="clients-filter-group clients-filter-actions">
                    <button type="submit" class="primary-btn">تطبيق</button>
                    <a class="secondary-btn" href="<?= $baseUrl ?>/clients.php">مسح الكل</a>
                </div>
            </div>

            <div class="clients-filter-row clients-filter-row--chips">
                <div class="clients-filter-chips">
                    <span class="chip-label">حالة سريعة</span>
                    <a class="clients-filter-chip <?= $dueSel === '' ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['due' => null]); ?>">الكل</a>
                    <a class="clients-filter-chip <?= $dueSel === 'with' ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['due' => 'with']); ?>">مديون</a>
                    <a class="clients-filter-chip <?= $dueSel === 'cleared' ? 'is-active' : ''; ?>" href="<?= $buildFilterUrl(['due' => 'cleared']); ?>">غير مديون</a>
                </div>
            </div>

            <details class="clients-filter-advanced">
                <summary>فلترة متقدمة</summary>
                <div class="clients-filter-advanced-body">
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

<?php if ($isAdmin): ?>
<!-- Add Client Modal -->
<div id="addClientModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>إضافة عميل جديد</h2>
        </div>
        <form id="clientForm" method="post" novalidate>
            <div class="modal-body grid-two">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                    <input type="hidden" name="action" value="create_client">
                    <div>
                        <label for="clientName">اسم العميل</label>
                        <input type="text" id="clientName" name="name" required>
                    </div>
                    <div>
                        <label for="clientPhone">رقم الهاتف</label>
                        <input type="text" id="clientPhone" name="phone">
                    </div>
                    <div>
                        <label for="clientEmail">البريد الإلكتروني</label>
                        <input type="email" id="clientEmail" name="email">
                    </div>
                    <div>
                        <label for="clientAddress">العنوان</label>
                        <input type="text" id="clientAddress" name="address">
                    </div>
                    <div style="grid-column:1/-1;">
                        <label for="clientNotes">ملاحظات</label>
                        <textarea id="clientNotes" name="notes" rows="3"></textarea>
                    </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn">حفظ العميل</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<section class="panel clients-panel">
    <header class="panel-header">قائمة العملاء</header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table class="clients-table">
                <thead>
                    <tr>
                        <th>العميل</th>
                        <th>الهاتف</th>
                        <th>البريد</th>
                        <th>إجمالي الفواتير</th>
                        <th>المدفوع</th>
                        <th>المتبقي</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$clientsData): ?>
                        <tr class="empty-state">
                            <td colspan="7">لا يوجد عملاء مسجلين حالياً.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($clientsData as $client): ?>
                            <?php
                                $outstanding = (float) $client['outstanding'];
                                $outstandingClass = $outstanding > 0.01 ? 'client-outstanding--due' : 'client-outstanding--clear';
                            ?>
                            <tr>
                                <td>
                                    <div class="client-name-wrapper">
                                    <a class="client-name-title" href="<?= $baseUrl ?>/client.php?id=<?= (int) $client['id']; ?>"><?= sanitize($client['name']); ?></a>
                                        <?php $recentSales = $salesByClient[(int) $client['id']] ?? []; ?>
                                        <?php if ($recentSales): ?>
                                            <ul class="client-sales-list">
                                                <?php foreach ($recentSales as $saleRow): ?>
                                                    <?php
                                                        $remaining = max(0.0, (float) $saleRow['amount'] - (float) $saleRow['amount_paid']);
                                                        $statusKey = (string) ($saleRow['status'] ?? '');
                                                        $statusLabel = $statusLabels[$statusKey] ?? $statusKey;
                                                    ?>
                                                    <li>
                                                        <span class="client-sale-date"><?= sanitize($saleRow['sale_date'] ?? ''); ?></span>
                                                        <span class="client-sale-amount"><?= format_currency((float) $saleRow['amount']); ?></span>
                                                        <?php if ($remaining > 0.01): ?>
                                                            <span class="client-sale-remaining">متبقي <?= format_currency($remaining); ?></span>
                                                        <?php endif; ?>
                                                        <span class="client-sale-status"><?= sanitize($statusLabel); ?></span>
                                                        <a class="client-sale-link" href="<?= $baseUrl ?>/sale_create.php?id=<?= (int) $saleRow['id']; ?>">عرض</a>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php else: ?>
                                            <span class="helper-text">لا توجد فواتير مسجلة بعد.</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="client-phone"><?= sanitize($client['phone'] ?? '—'); ?></td>
                                <td class="client-email"><?= sanitize($client['email'] ?? '—'); ?></td>
                                <td class="client-amount"><?= format_currency((float) $client['total_sales']); ?></td>
                                <td class="client-amount"><?= format_currency((float) $client['total_paid_sales']); ?></td>
                                <td class="client-amount client-outstanding <?= $outstandingClass; ?>"><?= format_currency($outstanding); ?></td>
                                <td>
                                    <div class="table-actions clients-actions">
                                        <?php if ($isAdmin): ?>
                                            <a class="action-btn action-edit" href="<?= $baseUrl ?>/clients.php?edit=<?= (int) $client['id']; ?>#client-edit-form">تعديل</a>
                                            <form method="post" onsubmit="return confirm('تأكيد حذف العميل؟ سيتم حذف جميع عملياته والسدادات المرتبطة به.');">
                                                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                                                <input type="hidden" name="action" value="delete_client">
                                                <input type="hidden" name="client_id" value="<?= (int) $client['id']; ?>">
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
        <?php if ($totalPages > 1): ?>
            <?php
                $window = 2;
                $startPage = max(1, $page - $window);
                $endPage = min($totalPages, $page + $window);
            ?>
            <div class="clients-pagination">
                <span class="clients-pagination-info">صفحة <?= $page; ?> من <?= $totalPages; ?> · <?= number_format($totalRows); ?> عميل</span>
                <div class="clients-pagination-links">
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

<?php
if ($isAdmin && isset($_GET['edit'])):
    $editId = (int) $_GET['edit'];
    $editStmt = $db->prepare('SELECT * FROM clients WHERE id = :id');
    $editStmt->execute([':id' => $editId]);
    $editingClient = $editStmt->fetch();
    if ($editingClient):
?>
<section class="panel clients-panel" id="client-edit-form">
    <header class="panel-header">تعديل بيانات العميل</header>
    <div class="panel-body">
        <form method="post" class="grid-two" novalidate>
            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
            <input type="hidden" name="action" value="update_client">
            <input type="hidden" name="client_id" value="<?= (int) $editingClient['id']; ?>">
            <div>
                <label for="editClientName">اسم العميل</label>
                <input type="text" id="editClientName" name="name" value="<?= sanitize($editingClient['name']); ?>" required>
            </div>
            <div>
                <label for="editClientPhone">رقم الهاتف</label>
                <input type="text" id="editClientPhone" name="phone" value="<?= sanitize($editingClient['phone']); ?>">
            </div>
            <div>
                <label for="editClientEmail">البريد الإلكتروني</label>
                <input type="email" id="editClientEmail" name="email" value="<?= sanitize($editingClient['email']); ?>">
            </div>
            <div>
                <label for="editClientAddress">العنوان</label>
                <input type="text" id="editClientAddress" name="address" value="<?= sanitize($editingClient['address']); ?>">
            </div>
            <div style="grid-column:1/-1;">
                <label for="editClientNotes">ملاحظات</label>
                <textarea id="editClientNotes" name="notes" rows="3"><?= sanitize($editingClient['notes']); ?></textarea>
            </div>
            <div class="form-actions" style="grid-column:1/-1; justify-content:flex-end;">
                <button type="submit" class="primary-btn">تحديث العميل</button>
            </div>
        </form>
    </div>
</section>
<?php
    endif;
endif;
?>

</div>

<?php
include __DIR__ . '/includes/layout-end.php';
