<?php

require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('system.view_logs');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

// Pagination
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$perPage = 50;
$offset = ($page - 1) * $perPage;

// Get total number of logs
$totalLogs = (int) $db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
$totalPages = ceil($totalLogs / $perPage);

// Fetch logs for the current page
$logsStmt = $db->prepare('
    SELECT
        al.id,
        al.user_id,
        u.full_name AS user_name,
        al.action,
        al.entity AS entity_type,
        al.entity_id,
        al.details,
        al.created_at
    FROM audit_log al
    LEFT JOIN users u ON u.id = al.user_id
    ORDER BY al.created_at DESC
    LIMIT :limit OFFSET :offset
');
$logsStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$logsStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$logsStmt->execute();
$logs = $logsStmt->fetchAll();

// ---- Filters and re-query with conditions ----
$fUser = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
$fAction = trim($_GET['action_filter'] ?? '');
$fEntity = trim($_GET['entity'] ?? '');
$fFrom = trim($_GET['date_from'] ?? '');
$fTo = trim($_GET['date_to'] ?? '');
$fQ = trim($_GET['q'] ?? '');

$where = [];
$params = [];
if ($fUser > 0) { $where[] = 'al.user_id = :user_id'; $params[':user_id'] = $fUser; }
if ($fAction !== '') { $where[] = 'al.action = :action'; $params[':action'] = $fAction; }
if ($fEntity !== '') { $where[] = 'al.entity = :entity'; $params[':entity'] = $fEntity; }
if ($fFrom !== '') { $where[] = 'DATE(al.created_at) >= :from'; $params[':from'] = $fFrom; }
if ($fTo !== '') { $where[] = 'DATE(al.created_at) <= :to'; $params[':to'] = $fTo; }
if ($fQ !== '') { $where[] = '(al.details LIKE :q OR u.full_name LIKE :q)'; $params[':q'] = '%'.$fQ.'%'; }
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// Recompute totals and page
$countSql = 'SELECT COUNT(*) FROM audit_log al LEFT JOIN users u ON u.id = al.user_id ' . $whereSql;
$countStmt = $db->prepare($countSql);
foreach ($params as $k => $v) { $countStmt->bindValue($k, $v); }
$countStmt->execute();
$totalLogs = (int) $countStmt->fetchColumn();
$totalPages = (int) ceil(max($totalLogs, 0) / $perPage);

// Fetch filtered logs
$logsSql = 'SELECT al.id, al.user_id, u.full_name AS user_name, al.action, al.entity AS entity_type, al.entity_id, al.details, al.created_at FROM audit_log al LEFT JOIN users u ON u.id = al.user_id ' . $whereSql . ' ORDER BY al.created_at DESC LIMIT :limit OFFSET :offset';
$logsStmt = $db->prepare($logsSql);
foreach ($params as $k => $v) { $logsStmt->bindValue($k, $v); }
$logsStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$logsStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$logsStmt->execute();
$logs = $logsStmt->fetchAll();

// Users for filter dropdown and page query suffix
$usersList = $db->query('SELECT id, full_name FROM users ORDER BY full_name ASC')->fetchAll();
$qs = $_GET; unset($qs['page']);
$pageQuerySuffix = http_build_query($qs);

function format_log_action(string $action): string
{
    $map = [
        'create' => 'إنشاء',
        'update' => 'تحديث',
        'delete' => 'حذف',
        'login' => 'تسجيل دخول',
        'logout' => 'تسجيل خروج',
        'transfer' => 'نقل',
        'update_status' => 'تحديث الحالة'
    ];
    return $map[$action] ?? $action;
}

function format_log_entity(string $type, ?int $id, string $baseUrl): string
{
    $map = [
        'sale' => 'فاتورة بيع',
        'purchase_order' => 'فاتورة شراء',
        'product' => 'منتج',
        'client' => 'عميل',
        'supplier' => 'مورد',
        'expense' => 'مصروف',
        'cash_account' => 'صندوق نقدي',
        'cash_transaction' => 'حركة نقدية',
        'warehouse' => 'مخزن',
        'user' => 'مستخدم',
        'role' => 'صلاحية',
        'task' => 'مهمة',
        'cash' => 'نقدية'
    ];
    $label = $map[$type] ?? $type;

    if ($id) {
        $url = '#';
        switch ($type) {
            case 'sale': $url = "{$baseUrl}/sale_create.php?id={$id}"; break;
            case 'purchase_order': $url = "{$baseUrl}/purchase_edit.php?id={$id}"; break;
            case 'client': $url = "{$baseUrl}/client.php?id={$id}"; break;
            case 'supplier': $url = "{$baseUrl}/supplier.php?id={$id}"; break;
            case 'expense': $url = "{$baseUrl}/expense_create.php?id={$id}"; break;
        }
        if ($url !== '#') {
            return "<a href='{$url}' target='_blank'>{$label} #{$id}</a>";
        }
        return "{$label} #{$id}";
    }

    return $label;
}

function format_log_details(?string $detailsJson): string
{
    if (empty($detailsJson)) {
        return '—';
    }
    $details = json_decode($detailsJson, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($details)) {
        return sanitize($detailsJson);
    }

    $output = '<ul class="log-details-list">';
    foreach ($details as $key => $value) {
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        $output .= '<li><strong>' . sanitize($key) . ':</strong> ' . sanitize((string)$value) . '</li>';
    }
    $output .= '</ul>';
    return $output;
}

$pageTitle = 'سجل النشاط';
$headerTitle = 'سجل نشاط النظام';
$headerSubtitle = 'عرض جميع الإجراءات التي تمت في النظام بواسطة المستخدمين.';
$activePage = 'logs';

include __DIR__ . '/includes/layout-start.php';
?>

<style>
    .log-details-list { list-style: none; padding: 0; margin: 0; font-size: 12px; color: #64748b; }
    .log-details-list li { margin-bottom: 4px; }
</style>

<section class="panel">
    <header class="panel-header">سجل النشاط</header>
    <div class="panel-body">
        <form method="get" class="filters-inline" style="margin-bottom:12px;">
            <div class="filter-item">
                <label for="fUser">المستخدم</label>
                <select id="fUser" name="user_id">
                    <option value="0">الكل</option>
                    <?php if (!empty($usersList)) foreach ($usersList as $u): ?>
                        <option value="<?= (int)$u['id']; ?>" <?= (isset($fUser) && $fUser === (int)$u['id']) ? 'selected' : ''; ?>><?= sanitize($u['full_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="fAction">الإجراء</label>
                <select id="fAction" name="action_filter">
                    <?php $actOptions = ['', 'create','update','delete','login','logout','transfer','update_status']; ?>
                    <?php foreach ($actOptions as $opt): ?>
                        <option value="<?= $opt; ?>" <?= (isset($fAction) && $fAction === $opt) ? 'selected' : ''; ?>><?= $opt === '' ? 'الكل' : sanitize(format_log_action($opt)); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="fEntity">الكيان</label>
                <select id="fEntity" name="entity">
                    <?php $entOptions = ['', 'sale','purchase_order','product','client','supplier','expense','cash_account','cash_transaction','warehouse','user','role','task','cash']; ?>
                    <?php foreach ($entOptions as $e): ?>
                        <option value="<?= $e; ?>" <?= (isset($fEntity) && $fEntity === $e) ? 'selected' : ''; ?>><?= $e === '' ? 'الكل' : sanitize($e); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item">
                <label for="fFrom">من تاريخ</label>
                <input type="date" id="fFrom" name="date_from" value="<?= sanitize($fFrom ?? ''); ?>">
            </div>
            <div class="filter-item">
                <label for="fTo">إلى تاريخ</label>
                <input type="date" id="fTo" name="date_to" value="<?= sanitize($fTo ?? ''); ?>">
            </div>
            <div class="filter-item">
                <label for="fQ">بحث</label>
                <input type="text" id="fQ" name="q" value="<?= sanitize($fQ ?? ''); ?>" placeholder="تفاصيل/مستخدم">
            </div>
            <div class="filter-actions">
                <button type="submit" class="primary-btn">تصفية</button>
                <a class="secondary-btn" href="<?= $baseUrl ?>/logs.php">إعادة التعيين</a>
            </div>
        </form>
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>التاريخ والوقت</th>
                        <th>المستخدم</th>
                        <th>الإجراء</th>
                        <th>الكيان</th>
                        <th>التفاصيل</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr class="empty-state">
                            <td colspan="5">لا توجد سجلات لعرضها.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td><?= sanitize($log['created_at']); ?></td>
                                <td><?= sanitize($log['user_name'] ?? 'نظام'); ?></td>
                                <td><?= format_log_action($log['action']); ?></td>
                                <td><?= format_log_entity($log['entity_type'], (int)$log['entity_id'], $baseUrl); ?></td>
                                <td><?= format_log_details($log['details']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                    <a href="?page=<?= $i; ?><?= !empty($pageQuerySuffix) ? '&' . $pageQuerySuffix : '' ?>" class="<?= $page === $i ? 'active' : ''; ?>"><?= $i; ?></a>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php
include __DIR__ . '/includes/layout-end.php';

?>
