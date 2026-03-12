<?php
require_once __DIR__ . '/includes/auth.php';

require_login();
require_permission('inventory.manage');

$db = db();
$baseUrl = rtrim($GLOBALS['config']['base_url'], '/');

$productId = (int) ($_GET['id'] ?? 0);
if ($productId <= 0) {
    http_response_code(400);
    exit('منتج غير صالح.');
}

// Handle edit/delete actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. حاول مرة أخرى.');
        header('Location: ' . $baseUrl . '/product_serials.php?id=' . $productId);
        exit;
    }
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'update_serial') {
            $barcodeId = (int) ($_POST['barcode_id'] ?? 0);
            $code = trim((string) ($_POST['code'] ?? ''));
            if ($barcodeId <= 0 || $code === '') {
                throw new RuntimeException('يرجى إدخال كود صحيح.');
            }
            $stmt = $db->prepare('UPDATE product_barcodes SET code = :code WHERE id = :id AND product_id = :pid LIMIT 1');
            $stmt->execute([':code' => $code, ':id' => $barcodeId, ':pid' => $productId]);
            set_flash('success', 'تم تحديث كود القطعة.');
        } elseif ($action === 'delete_serial') {
            $barcodeId = (int) ($_POST['barcode_id'] ?? 0);
            if ($barcodeId <= 0) {
                throw new RuntimeException('لم يتم تحديد الكود المطلوب حذفه.');
            }
            $stmt = $db->prepare('DELETE FROM product_barcodes WHERE id = :id AND product_id = :pid');
            $stmt->execute([':id' => $barcodeId, ':pid' => $productId]);
            set_flash('success', 'تم حذف كود القطعة.');
        } elseif ($action === 'add_serial') {
            $code = trim((string)($_POST['code'] ?? ''));
            if ($code === '') {
                throw new RuntimeException('يرجى إدخال كود الباركود.');
            }
            // Ensure table exists for safety
            $db->exec("CREATE TABLE IF NOT EXISTS product_barcodes (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                product_id INT UNSIGNED NOT NULL,
                code VARCHAR(191) NOT NULL UNIQUE,
                warehouse_id INT UNSIGNED DEFAULT NULL,
                status ENUM('in_stock','sold') NOT NULL DEFAULT 'in_stock',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_pb_product (product_id),
                INDEX idx_pb_wh (warehouse_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            // Fetch product warehouse to link
            $pstmt = $db->prepare('SELECT warehouse_id FROM products WHERE id = :id LIMIT 1');
            $pstmt->execute([':id' => $productId]);
            $whId = (int)($pstmt->fetchColumn() ?: 0);

            $ins = $db->prepare('INSERT INTO product_barcodes (product_id, code, warehouse_id) VALUES (:pid, :code, :wh)');
            $ins->execute([':pid' => $productId, ':code' => $code, ':wh' => $whId ?: null]);
            set_flash('success', 'تمت إضافة الباركود بنجاح.');
        }
    } catch (Throwable $e) {
        set_flash('error', 'تعذر تنفيذ العملية: ' . $e->getMessage());
    }
    header('Location: ' . $baseUrl . '/product_serials.php?id=' . $productId);
    exit;
}

// Ensure table exists (idempotent)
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

// In case the table exists without new columns, try to add them
try { $db->exec('ALTER TABLE product_barcodes ADD COLUMN sold_at DATETIME NULL AFTER status'); } catch (Throwable $e) {}
try { $db->exec('ALTER TABLE product_barcodes ADD COLUMN sale_id INT UNSIGNED NULL AFTER sold_at'); } catch (Throwable $e) {}

$prodStmt = $db->prepare('SELECT p.*, c.name AS category_name, w.name AS warehouse_name FROM products p LEFT JOIN categories c ON c.id = p.category_id LEFT JOIN warehouses w ON w.id = p.warehouse_id WHERE p.id = :id LIMIT 1');
$prodStmt->execute([':id' => $productId]);
$product = $prodStmt->fetch(PDO::FETCH_ASSOC);
if (!$product) {
    http_response_code(404);
    exit('المنتج غير موجود.');
}

$q = trim((string)($_GET['q'] ?? ''));
$st = $_GET['status'] ?? '';

$sql = 'SELECT b.*, w.name AS warehouse_name, s.sale_date FROM product_barcodes b LEFT JOIN warehouses w ON w.id = b.warehouse_id LEFT JOIN sales s ON s.id = b.sale_id WHERE b.product_id = :pid';
$params = [':pid' => $productId];
if ($q !== '') { $sql .= ' AND b.code LIKE :q'; $params[':q'] = '%' . $q . '%'; }
if ($st === 'in_stock' || $st === 'sold') { $sql .= ' AND b.status = :st'; $params[':st'] = $st; }
$sql .= ' ORDER BY b.created_at DESC, b.id DESC';
$stmt = $db->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Stats: total, in_stock, sold
$statsStmt = $db->prepare('SELECT 
    COUNT(*) AS total,
    SUM(status = "in_stock") AS in_stock,
    SUM(status = "sold") AS sold
  FROM product_barcodes WHERE product_id = :pid');
$statsStmt->execute([':pid' => $productId]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'in_stock' => 0, 'sold' => 0];

$pageTitle = 'سيريال/باركود القطع - ' . (string)($product['name'] ?? '');
$headerTitle = 'عرض سيريال الأجهزة للمنتج';
$headerSubtitle = (string)($product['name'] ?? '');
$activePage = 'inventory';

include __DIR__ . '/includes/layout-start.php';
?>
<style>
    .serials-summary { display:flex; gap:16px; flex-wrap:wrap; margin: 6px 0 12px; }
    .serials-summary .item { background:#fff; border:1px solid var(--border); border-radius:12px; padding:12px 16px; min-width:140px; box-shadow: var(--shadow); }
    .serials-summary .item .label { color: var(--text-muted); font-size: 12px; margin-bottom:4px; }
    .serials-summary .item .value { font-weight:800; font-size:18px; }
    .serials-toolbar { display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end; background:#f8fafc; border:1px solid var(--border); padding:12px; border-radius:12px; margin-bottom:12px; }
    .code-chip { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', monospace; background:#0b2545; color:#fff; padding:4px 8px; border-radius:6px; display:inline-block; }
    .status-badge { padding:4px 10px; border-radius:999px; font-weight:700; font-size:12px; }
    .status-badge.in_stock { background:#dcfce7; color:#15803d; }
    .status-badge.sold { background:#fee2e2; color:#b91c1c; }
    .serials-table-actions .action-btn { margin-inline-start:6px; }
</style>
<section class="panel">
    <header class="panel-header">بيانات المنتج</header>
    <div class="panel-body">
        <div class="grid-two">
            <div>
                <div class="helper-text">الاسم</div>
                <div><strong><?= sanitize($product['name'] ?? ''); ?></strong></div>
            </div>
            <div>
                <div class="helper-text">المخزن</div>
                <div><?= sanitize($product['warehouse_name'] ?? ''); ?></div>
            </div>
            <div>
                <div class="helper-text">SKU</div>
                <div><?= sanitize($product['sku'] ?? ''); ?></div>
            </div>
            <div>
                <div class="helper-text">التصنيف</div>
                <div><?= sanitize($product['category_name'] ?? '—'); ?></div>
            </div>
        </div>
    </div>
    <div class="panel-body">
        <div class="serials-summary">
            <div class="item"><div class="label">عدد السيريالات</div><div class="value"><?= (int)($stats['total'] ?? 0); ?></div></div>
            <div class="item"><div class="label">المتاح</div><div class="value"><?= (int)($stats['in_stock'] ?? 0); ?></div></div>
            <div class="item"><div class="label">المباع</div><div class="value"><?= (int)($stats['sold'] ?? 0); ?></div></div>
        </div>
        <div class="serials-toolbar">
            <form method="post" action="<?= $baseUrl ?>/product_serials.php?id=<?= (int)$productId; ?>" class="grid-two" style="gap:8px; align-items:end;">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="add_serial">
                <div>
                    <label for="addCode">إضافة باركود من هنا</label>
                    <input type="text" id="addCode" name="code" placeholder="امسح/اكتب كود القطعة" autocomplete="off">
                </div>
                <div>
                    <button type="submit" class="secondary-btn" style="margin-top:24px;">إضافة</button>
                </div>
            </form>
            <form method="get" class="filters-inline" style="margin-bottom:0;">
                <input type="hidden" name="id" value="<?= (int)$productId; ?>">
                <div class="filter-item">
                    <label for="q">بحث</label>
                    <input type="text" id="q" name="q" value="<?= sanitize($q); ?>" placeholder="ابحث بالكود">
                </div>
                <div class="filter-item">
                    <label for="status">الحالة</label>
                    <select id="status" name="status">
                        <option value="" <?= $st === '' ? 'selected' : ''; ?>>الكل</option>
                        <option value="in_stock" <?= $st === 'in_stock' ? 'selected' : ''; ?>>متاح</option>
                        <option value="sold" <?= $st === 'sold' ? 'selected' : ''; ?>>مباع</option>
                    </select>
                </div>
                <div class="filter-actions">
                    <button type="submit" class="primary-btn">تصفية</button>
                    <a class="secondary-btn" href="<?= $baseUrl ?>/product_serials.php?id=<?= (int)$productId; ?>">إعادة التعيين</a>
                </div>
            </form>
        </div>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>الكود</th>
                        <th>الحالة</th>
                        <th>تاريخ البيع</th>
                        <th>المخزن</th>
                        <th>تاريخ الإضافة</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$rows): ?>
                        <tr class="empty-state"><td colspan="5">لا توجد أكواد مسجلة لهذا المنتج.</td></tr>
                    <?php else: foreach ($rows as $r): ?>
                        <tr>
                            <td>
                                <form method="post" action="<?= $baseUrl ?>/product_serials.php?id=<?= (int)$productId; ?>" class="grid-two" style="gap:6px; align-items:center;">
                                    <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                                    <input type="hidden" name="action" value="update_serial">
                                    <input type="hidden" name="barcode_id" value="<?= (int)$r['id']; ?>">
                                    <input type="text" name="code" value="<?= sanitize($r['code']); ?>" style="min-width:280px;">
                                    <button type="submit" class="action-btn">حفظ</button>
                                    <span class="code-chip" title="انسخ الكود"><?= sanitize($r['code']); ?></span>
                                    <button type="button" class="action-btn" onclick="navigator.clipboard.writeText('<?= sanitize($r['code']); ?>')">نسخ</button>
                                </form>
                            </td>
                            <td><span class="status-badge <?= $r['status'] === 'sold' ? 'sold' : 'in_stock'; ?>"><?= $r['status'] === 'sold' ? 'مباع' : 'متاح'; ?></span></td>
                            <td><?= !empty($r['sold_at']) ? sanitize($r['sold_at']) : (isset($r['sale_date']) && $r['sale_date'] ? sanitize($r['sale_date']) : '—'); ?></td>
                            <td><?= sanitize($r['warehouse_name'] ?? '—'); ?></td>
                            <td><?= sanitize($r['created_at']); ?></td>
                            <td>
                                <form method="post" action="<?= $baseUrl ?>/product_serials.php?id=<?= (int)$productId; ?>" onsubmit="return confirm('حذف هذا الكود؟');" style="display:inline;">
                                    <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                                    <input type="hidden" name="action" value="delete_serial">
                                    <input type="hidden" name="barcode_id" value="<?= (int)$r['id']; ?>">
                                    <button type="submit" class="action-btn action-delete" style="color:#b91c1c;">حذف</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <div class="form-actions" style="margin-top:12px;">
            <a class="secondary-btn" href="<?= $baseUrl ?>/inventory.php">رجوع لصفحة المخازن</a>
        </div>
    </div>
</section>

<?php include __DIR__ . '/includes/layout-end.php'; ?>
