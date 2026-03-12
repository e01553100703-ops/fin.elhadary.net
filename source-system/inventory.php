<?php

require_once __DIR__ . '/includes/auth.php';

require_login();

$db = db();
$user = current_user();

if (is_post()) {
    if (!validate_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('error', 'انتهت صلاحية الجلسة. يرجى المحاولة مرة أخرى.');
        redirect('inventory.php');
    }

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'create_category':
                require_permission('inventory.manage');
                $name = trim($_POST['name'] ?? '');
                if ($name === '') { throw new RuntimeException('يرجى إدخال اسم التصنيف.'); }
                $stmt = $db->prepare('INSERT INTO categories (name) VALUES (:name)');
                $stmt->execute([':name' => $name]);
                set_flash('success', 'تم إضافة التصنيف.');
                break;

            case 'update_category':
                require_permission('inventory.manage');
                $id = (int) ($_POST['category_id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                if ($id <= 0 || $name === '') { throw new RuntimeException('بيانات غير صالحة لتحديث التصنيف.'); }
                $stmt = $db->prepare('UPDATE categories SET name = :name WHERE id = :id');
                $stmt->execute([':name' => $name, ':id' => $id]);
                set_flash('success', 'تم تحديث التصنيف.');
                break;

            case 'delete_category':
                require_permission('inventory.manage');
                $id = (int) ($_POST['category_id'] ?? 0);
                if ($id <= 0) { throw new RuntimeException('لم يتم تحديد التصنيف.'); }
                // فك الارتباط قبل الحذف
                $db->prepare('UPDATE products SET category_id = NULL WHERE category_id = :id')->execute([':id' => $id]);
                $db->prepare('DELETE FROM categories WHERE id = :id')->execute([':id' => $id]);
                set_flash('success', 'تم حذف التصنيف.');
                break;
            case 'transfer_product':
                require_permission('inventory.manage');
                $productId = (int) ($_POST['product_id'] ?? 0);
                $fromWarehouse = (int) ($_POST['from_warehouse_id'] ?? 0);
                $toWarehouse = (int) ($_POST['to_warehouse_id'] ?? 0);
                $moveQty = (int) ($_POST['move_quantity'] ?? 0);

                if ($productId <= 0 || $fromWarehouse <= 0 || $toWarehouse <= 0 || $moveQty <= 0) {
                    throw new RuntimeException('بيانات غير صالحة لعملية النقل.');
                }
                if ($fromWarehouse === $toWarehouse) {
                    throw new RuntimeException('الرجاء اختيار مخزن مختلف للنقل إليه.');
                }

                $stmt = $db->prepare('SELECT id, name, sku, unit_price, quantity, warehouse_id FROM products WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $productId]);
                $prod = $stmt->fetch();
                if (!$prod) {
                    throw new RuntimeException('المنتج غير موجود.');
                }
                if ((int)$prod['warehouse_id'] !== $fromWarehouse) {
                    throw new RuntimeException('المخزن المحدد لا يطابق مخزن المنتج الحالي.');
                }
                $available = (int) ($prod['quantity'] ?? 0);
                if ($moveQty > $available) {
                    throw new RuntimeException('الكمية المطلوب نقلها تتجاوز المتاح.');
                }

                $db->beginTransaction();
                try {
                    // 1) خصم من مخزن المصدر
                    $upd = $db->prepare('UPDATE products SET quantity = quantity - :qty WHERE id = :id');
                    $upd->execute([':qty' => $moveQty, ':id' => $productId]);

                    // 2) إضافة إلى مخزن الوجهة (إما تحديث صف موجود أو إنشاء صف جديد)
                    $destProductId = null;
                    $name = (string)$prod['name'];
                    $sku = $prod['sku'];
                    if ($sku !== null && $sku !== '') {
                        $find = $db->prepare('SELECT id FROM products WHERE warehouse_id = :w AND sku = :sku LIMIT 1');
                        $find->execute([':w' => $toWarehouse, ':sku' => $sku]);
                        $dest = $find->fetch();
                    } else {
                        $find = $db->prepare('SELECT id FROM products WHERE warehouse_id = :w AND name = :name LIMIT 1');
                        $find->execute([':w' => $toWarehouse, ':name' => $name]);
                        $dest = $find->fetch();
                    }

                    if ($dest && isset($dest['id'])) {
                        $destProductId = (int)$dest['id'];
                        $upd2 = $db->prepare('UPDATE products SET quantity = quantity + :qty, updated_at = NOW() WHERE id = :id');
                        $upd2->execute([':qty' => $moveQty, ':id' => $destProductId]);
                    } else {
                        $ins = $db->prepare('INSERT INTO products (warehouse_id, name, sku, unit_price, quantity, created_by) VALUES (:w, :name, :sku, :price, :qty, :uid)');
                        $ins->execute([
                            ':w' => $toWarehouse,
                            ':name' => $name,
                            ':sku' => $sku ?: null,
                            ':price' => $prod['unit_price'] !== null ? (float)$prod['unit_price'] : null,
                            ':qty' => $moveQty,
                            ':uid' => (int)$user['id']
                        ]);
                        $destProductId = (int) $db->lastInsertId();
                    }

                    $db->commit();
                    log_action($user['id'], 'transfer', 'product', $productId, [
                        'from' => $fromWarehouse,
                        'to' => $toWarehouse,
                        'qty' => $moveQty,
                        'dest_product_id' => $destProductId
                    ]);
                    set_flash('success', 'تم نقل الكمية بنجاح.');
                } catch (Throwable $e) {
                    $db->rollBack();
                    throw $e;
                }
                break;


            case 'delete_product':
                require_permission('inventory.manage');
                $productId = (int) ($_POST['product_id'] ?? 0);
                if ($productId <= 0) {
                    throw new RuntimeException('منتج غير محدد.');
                }

                // منع الحذف إذا كانت هناك علاقات بفواتير شراء/بيع
                $cnt1 = $db->prepare('SELECT COUNT(*) FROM sale_items WHERE product_id = :id');
                $cnt1->execute([':id' => $productId]);
                $salesRefs = (int) $cnt1->fetchColumn();
                $cnt2 = $db->prepare('SELECT COUNT(*) FROM purchase_items WHERE product_id = :id');
                $cnt2->execute([':id' => $productId]);
                $purchaseRefs = (int) $cnt2->fetchColumn();
                if ($salesRefs > 0 || $purchaseRefs > 0) {
                    throw new RuntimeException('لا يمكن حذف المنتج لوجود حركات مرتبطة به.');
                }

                $stmt = $db->prepare('DELETE FROM products WHERE id = :id');
                $stmt->execute([':id' => $productId]);
                log_action($user['id'], 'delete', 'product', $productId);
                set_flash('success', 'تم حذف المنتج بنجاح.');
                break;
            case 'create_warehouse':
                require_permission('inventory.manage');
                $name = trim($_POST['name'] ?? '');
                $managerId = (int) ($_POST['manager_id'] ?? 0);
                $phone = trim($_POST['phone'] ?? '');
                $location = trim($_POST['location'] ?? '');

                if ($name === '') {
                    throw new RuntimeException('يرجى إدخال اسم المخزن.');
                }

                $stmt = $db->prepare('INSERT INTO warehouses (name, manager_id, phone, location, created_by) VALUES (:name, :manager_id, :phone, :location, :created_by)');
                $stmt->execute([
                    ':name' => $name,
                    ':manager_id' => $managerId > 0 ? $managerId : null,
                    ':phone' => $phone ?: null,
                    ':location' => $location ?: null,
                    ':created_by' => $user['id']
                ]);

                log_action($user['id'], 'create', 'warehouse', (int) $db->lastInsertId(), ['name' => $name]);
                set_flash('success', 'تم إضافة المخزن بنجاح.');
                break;

            case 'update_warehouse':
                require_permission('inventory.manage');
                $id = (int) ($_POST['warehouse_id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                $managerId = (int) ($_POST['manager_id'] ?? 0);
                $phone = trim($_POST['phone'] ?? '');
                $location = trim($_POST['location'] ?? '');

                if ($id <= 0 || $name === '') {
                    throw new RuntimeException('بيانات غير صالحة لتحديث المخزن.');
                }

                $stmt = $db->prepare('UPDATE warehouses SET name = :name, manager_id = :manager_id, phone = :phone, location = :location WHERE id = :id');
                $stmt->execute([
                    ':id' => $id,
                    ':name' => $name,
                    ':manager_id' => $managerId > 0 ? $managerId : null,
                    ':phone' => $phone ?: null,
                    ':location' => $location ?: null
                ]);

                log_action($user['id'], 'update', 'warehouse', $id, ['name' => $name]);
                set_flash('success', 'تم تحديث بيانات المخزن.');
                redirect('inventory.php');
                break;

            case 'delete_warehouse':
                require_permission('inventory.manage');
                $id = (int) ($_POST['warehouse_id'] ?? 0);
                $transferTo = (int) ($_POST['transfer_to'] ?? 0);

                if ($id <= 0) {
                    throw new RuntimeException('لم يتم العثور على المخزن المطلوب.');
                }

                $productCountStmt = $db->prepare('SELECT COUNT(*) FROM products WHERE warehouse_id = :id');
                $productCountStmt->execute([':id' => $id]);
                $productCount = (int) $productCountStmt->fetchColumn();

                if ($productCount > 0) {
                    if ($transferTo <= 0 || $transferTo === $id) {
                        set_flash('error', 'لا يمكن حذف المخزن قبل نقل المنتجات إلى مخزن آخر.');
                        redirect('inventory.php?transfer=' . $id);
                    }

                    $transferStmt = $db->prepare('UPDATE products SET warehouse_id = :transfer_to WHERE warehouse_id = :id');
                    $transferStmt->execute([
                        ':transfer_to' => $transferTo,
                        ':id' => $id
                    ]);
                }

                $stmt = $db->prepare('DELETE FROM warehouses WHERE id = :id');
                $stmt->execute([':id' => $id]);

                log_action($user['id'], 'delete', 'warehouse', $id, ['transferred_to' => $transferTo ?: null]);
                set_flash('success', 'تم حذف المخزن بنجاح.');
                break;

            case 'create_product':
                require_permission('inventory.manage');

                $name = trim($_POST['name'] ?? '');
                $warehouseId = (int) ($_POST['warehouse_id'] ?? 0);
                $categoryId = (int) ($_POST['category_id'] ?? 0);
                $sku = trim($_POST['sku'] ?? '');
                $price = $_POST['unit_price'] ?? null;
                $quantity = $_POST['quantity'] ?? null;
                $lowStockThreshold = $_POST['low_stock_threshold'] ?? null;

                // If there's only one warehouse, auto-select it if none was chosen.
                $allWarehouses = $db->query('SELECT id FROM warehouses')->fetchAll();
                if ($warehouseId <= 0 && count($allWarehouses) === 1) {
                    $warehouseId = (int) $allWarehouses[0]['id'];
                }

                if ($name === '') {
                    throw new RuntimeException('يرجى إدخال البيانات الأساسية للمنتج.');
                }
                if ($warehouseId <= 0) {
                    throw new RuntimeException('يرجى اختيار المخزن.');
                }
                $warehouseCheck = $db->prepare('SELECT COUNT(*) FROM warehouses WHERE id = :id');
                $warehouseCheck->execute([':id' => $warehouseId]);
                if ((int) $warehouseCheck->fetchColumn() === 0) {
                    throw new RuntimeException('المخزن المحدد غير موجود.');
                }
                if ($categoryId > 0) {
                    $categoryCheck = $db->prepare('SELECT COUNT(*) FROM categories WHERE id = :id');
                    $categoryCheck->execute([':id' => $categoryId]);
                    if ((int) $categoryCheck->fetchColumn() === 0) {
                        throw new RuntimeException('التصنيف المحدد غير موجود.');
                    }
                } else {
                    $categoryId = 0;
                }
                if ($quantity !== null && $quantity !== '' && (float) $quantity < 0) {
                    throw new RuntimeException('الكمية لا يمكن أن تكون سالبة.');
                }
                if ($price !== null && $price !== '' && (float) $price < 0) {
                    throw new RuntimeException('سعر الوحدة لا يمكن أن يكون سالباً.');
                }

                $stmt = $db->prepare('INSERT INTO products (warehouse_id, category_id, name, sku, unit_price, quantity, low_stock_threshold, created_by) VALUES (:warehouse_id, :category_id, :name, :sku, :unit_price, :quantity, :low_stock_threshold, :created_by)');
                $stmt->execute([
                    ':warehouse_id' => $warehouseId,
                    ':category_id' => $categoryId > 0 ? $categoryId : null,
                    ':name' => $name,
                    ':sku' => $sku ?: null,
                    ':unit_price' => $price !== '' ? (float) $price : null,
                    ':quantity' => $quantity !== '' ? (int) $quantity : 0,
                    ':low_stock_threshold' => ($lowStockThreshold !== '' && $lowStockThreshold !== null) ? (int) $lowStockThreshold : null,
                    ':created_by' => $user['id']
                ]);

                log_action($user['id'], 'create', 'product', (int) $db->lastInsertId(), ['name' => $name]);
                set_flash('success', 'تم إضافة المنتج بنجاح.');
                break;

            case 'update_product':
                require_permission('inventory.manage');

                $id = (int) ($_POST['product_id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                $warehouseId = (int) ($_POST['warehouse_id'] ?? 0);
                $categoryId = (int) ($_POST['category_id'] ?? 0);
                $sku = trim($_POST['sku'] ?? '');
                $price = $_POST['unit_price'] ?? null;
                $quantity = $_POST['quantity'] ?? null;
                $lowStockThreshold = $_POST['low_stock_threshold'] ?? null;

                if ($id <= 0 || $name === '' || $warehouseId <= 0) {
                    throw new RuntimeException('بيانات غير صالحة لتعديل المنتج.');
                }

                $warehouseCheck = $db->prepare('SELECT COUNT(*) FROM warehouses WHERE id = :id');
                $warehouseCheck->execute([':id' => $warehouseId]);
                if ((int) $warehouseCheck->fetchColumn() === 0) {
                    throw new RuntimeException('المخزن المحدد غير موجود.');
                }
                if ($categoryId > 0) {
                    $categoryCheck = $db->prepare('SELECT COUNT(*) FROM categories WHERE id = :id');
                    $categoryCheck->execute([':id' => $categoryId]);
                    if ((int) $categoryCheck->fetchColumn() === 0) {
                        throw new RuntimeException('التصنيف المحدد غير موجود.');
                    }
                } else {
                    $categoryId = 0;
                }
                if ($quantity !== null && $quantity !== '' && (float) $quantity < 0) {
                    throw new RuntimeException('الكمية لا يمكن أن تكون سالبة.');
                }
                if ($price !== null && $price !== '' && (float) $price < 0) {
                    throw new RuntimeException('سعر الوحدة لا يمكن أن يكون سالباً.');
                }

                if (!has_role('admin')) {
                    // المندوب لا يمكنه نقل المنتج بين المخازن أو حذف المنتج
                    $ownerCheck = $db->prepare('SELECT warehouse_id FROM products WHERE id = :id');
                    $ownerCheck->execute([':id' => $id]);
                    $currentWarehouse = (int) $ownerCheck->fetchColumn();
                    if ($currentWarehouse !== $warehouseId) {
                        throw new RuntimeException('صلاحياتك لا تسمح بنقل المنتج إلى مخزن مختلف.');
                    }
                }

                $stmt = $db->prepare('UPDATE products SET name = :name, warehouse_id = :warehouse_id, category_id = :category_id, sku = :sku, unit_price = :unit_price, quantity = :quantity, low_stock_threshold = :low_stock_threshold WHERE id = :id');
                $stmt->execute([
                    ':id' => $id,
                    ':name' => $name,
                    ':warehouse_id' => $warehouseId,
                    ':category_id' => $categoryId > 0 ? $categoryId : null,
                    ':sku' => $sku ?: null,
                    ':unit_price' => ($price !== '' && $price !== null) ? (float) $price : null,
                    ':quantity' => ($quantity !== '' && $quantity !== null) ? (int) $quantity : null,
                    ':low_stock_threshold' => ($lowStockThreshold !== '' && $lowStockThreshold !== null) ? (int) $lowStockThreshold : null
                ]);

                log_action($user['id'], 'update', 'product', $id, ['name' => $name]);
                set_flash('success', 'تم تحديث بيانات المنتج.');
                redirect('inventory.php');
                break;

            case 'delete_product':
                require_permission('inventory.manage');
                $id = (int) ($_POST['product_id'] ?? 0);
                if ($id <= 0) {
                    throw new RuntimeException('لم يتم العثور على المنتج المطلوب.');
                }
                $stmt = $db->prepare('DELETE FROM products WHERE id = :id');
                $stmt->execute([':id' => $id]);
                log_action($user['id'], 'delete', 'product', $id);
                set_flash('success', 'تم حذف المنتج.');
                break;

            default:
                set_flash('error', 'إجراء غير معروف.');
        }
    } catch (RuntimeException $e) {
        set_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        set_flash('error', 'حدث خطأ غير متوقع: ' . $e->getMessage());
    }

    redirect('inventory.php');
}

$warehouseSearch = trim($_GET['warehouse_search'] ?? '');
$productSearch = trim($_GET['product_search'] ?? '');
$productWarehouseFilter = (int) ($_GET['product_warehouse'] ?? 0);
$productCategoryFilter = (int) ($_GET['product_category'] ?? 0);
$skuSearch = trim($_GET['sku_search'] ?? '');
$lowStockOnly = (string) ($_GET['low_stock'] ?? '') === '1';

$warehouseQuery = 'SELECT w.*, u.full_name as manager_name, (SELECT COUNT(*) FROM products p WHERE p.warehouse_id = w.id) AS product_count FROM warehouses w LEFT JOIN users u ON u.id = w.manager_id';
$warehouseParams = [];

if ($warehouseSearch !== '') {
    $warehouseQuery .= ' WHERE w.name LIKE :search OR w.location LIKE :search';
    $warehouseParams[':search'] = '%' . $warehouseSearch . '%';
}

$warehouseQuery .= ' ORDER BY w.created_at DESC';
$warehouseStmt = $db->prepare($warehouseQuery);
$warehouseStmt->execute($warehouseParams);
$warehouses = $warehouseStmt->fetchAll();

$allWarehousesStmt = $db->query('SELECT id, name FROM warehouses ORDER BY name ASC');
$warehousesForSelect = $allWarehousesStmt->fetchAll();

// Categories for selection
$categoriesForSelect = [];
try {
    $categoriesForSelect = $db->query('SELECT id, name FROM categories ORDER BY name ASC')->fetchAll();
} catch (Throwable $e) {
    $categoriesForSelect = [];
}
// Categories with counts for management UI
$categoriesList = [];
try {
    $categoriesList = $db->query('SELECT c.id, c.name, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count FROM categories c ORDER BY c.name ASC')->fetchAll();
} catch (Throwable $e) {
    $categoriesList = [];
}

$usersStmt = $db->query('SELECT id, full_name FROM users ORDER BY full_name ASC');
$usersForSelect = $usersStmt->fetchAll();

$productQuery = '
    SELECT 
        p.*, 
        w.name AS warehouse_name,
        c.name AS category_name,
        (
            SELECT SUM(pi.quantity * pi.unit_cost) / NULLIF(SUM(pi.quantity), 0)
            FROM purchase_items pi WHERE pi.product_id = p.id
        ) as avg_purchase_cost,
        (
            SELECT SUM(si.quantity * si.unit_price) / NULLIF(SUM(si.quantity), 0)
            FROM sale_items si WHERE si.product_id = p.id
        ) as avg_sale_price
    FROM products p INNER JOIN warehouses w ON w.id = p.warehouse_id LEFT JOIN categories c ON c.id = p.category_id WHERE 1=1';
$productParams = [];

if ($productSearch !== '') {
    $productQuery .= ' AND (p.name LIKE :product_search_name OR p.sku LIKE :product_search_sku)';
    $productParams[':product_search_name'] = '%' . $productSearch . '%';
    $productParams[':product_search_sku'] = '%' . $productSearch . '%';
}

if ($skuSearch !== '') {
    $productQuery .= ' AND p.sku LIKE :sku_search';
    $productParams[':sku_search'] = '%' . $skuSearch . '%';
}

if ($productWarehouseFilter > 0) {
    $productQuery .= ' AND p.warehouse_id = :warehouse_filter';
    $productParams[':warehouse_filter'] = $productWarehouseFilter;
}

if ($productCategoryFilter > 0) {
    $productQuery .= ' AND p.category_id = :category_filter';
    $productParams[':category_filter'] = $productCategoryFilter;
}

if ($lowStockOnly) {
    $productQuery .= ' AND p.low_stock_threshold IS NOT NULL AND p.quantity <= p.low_stock_threshold';
}

$productQuery .= ' ORDER BY p.updated_at DESC';
$productStmt = $db->prepare($productQuery);
$productStmt->execute($productParams);
$products = $productStmt->fetchAll();

$inventorySummaryStmt = $db->query("
    SELECT
        COUNT(DISTINCT w.id) as total_warehouses,
        COUNT(DISTINCT p.id) as total_products,
        COALESCE(SUM(p.quantity), 0) as total_quantity,
        COALESCE(SUM(p.quantity * p.unit_price), 0) as total_stock_value
    FROM warehouses w
    LEFT JOIN products p ON p.warehouse_id = w.id
");
$inventorySummary = $inventorySummaryStmt->fetch(PDO::FETCH_ASSOC);

$productsByWarehouse = [];
foreach ($products as $product) {
    $product['stock_value'] = ($product['unit_price'] !== null && $product['quantity'] !== null) ? (float) $product['unit_price'] * (int) $product['quantity'] : 0;
    $productsByWarehouse[$product['warehouse_id']][] = $product;
}

$warehouseToEdit = null;
$productToEdit = null;
$transferProduct = null;

$editWarehouseId = isset($_GET['edit_warehouse']) ? (int) $_GET['edit_warehouse'] : 0;
if ($editWarehouseId > 0) {
    $stmt = $db->prepare('SELECT * FROM warehouses WHERE id = :id');
    $stmt->execute([':id' => $editWarehouseId]);
    $warehouseToEdit = $stmt->fetch();
}

$editProductId = isset($_GET['edit_product']) ? (int) $_GET['edit_product'] : 0;
if ($editProductId > 0) {
    $stmt = $db->prepare('SELECT * FROM products WHERE id = :id');
    $stmt->execute([':id' => $editProductId]);
    $productToEdit = $stmt->fetch();
}

$transferProductId = isset($_GET['transfer_product']) ? (int) $_GET['transfer_product'] : 0;
if ($transferProductId > 0) {
    $stmt = $db->prepare('SELECT * FROM products WHERE id = :id');
    $stmt->execute([':id' => $transferProductId]);
    $transferProduct = $stmt->fetch();
}

$canManageInventory = user_can('inventory.manage');
$shouldOpenWarehouseModal = $canManageInventory && $warehouseToEdit !== null;
$shouldOpenProductModal = $canManageInventory && $productToEdit !== null;
$shouldOpenTransferModal = $canManageInventory && $transferProduct !== null;

$pageTitle = 'إدارة المخزون';
$headerTitle = 'إدارة المخازن والمنتجات';
$headerSubtitle = 'تحكم كامل بالمخزون مع صلاحيات للمستخدمين.';
$activePage = 'inventory';

include __DIR__ . '/includes/layout-start.php';
?>

<div class="inventory-page">
<section class="stats-grid inventory-stats">
    <article class="stat-card">
        <p class="stat-title">إجمالي المخازن</p>
        <p class="stat-value"><?= number_format($inventorySummary['total_warehouses']); ?></p>
    </article>
    <article class="stat-card">
        <p class="stat-title">إجمالي المنتجات</p>
        <p class="stat-value"><?= number_format($inventorySummary['total_products']); ?></p>
    </article>
    <article class="stat-card">
        <p class="stat-title">إجمالي الوحدات</p>
        <p class="stat-value"><?= number_format($inventorySummary['total_quantity']); ?></p>
    </article>
    <article class="stat-card">
        <p class="stat-title">إجمالي قيمة المخزون</p>
        <p class="stat-value"><?= format_currency($inventorySummary['total_stock_value']); ?></p>
    </article>
</section>

<section class="inventory-toolbar">
    <div class="inventory-search">
        <form method="get" class="inventory-search-form" action="<?= $baseUrl ?>/inventory.php">
            <label for="ps">بحث في المنتجات</label>
            <div class="inventory-search-row">
                <input type="text" id="ps" name="product_search" value="<?= sanitize($productSearch); ?>" placeholder="اسم / كود المنتج">
                <button type="submit" class="primary-btn">بحث</button>
            </div>
            <?php if ($lowStockOnly): ?>
                <input type="hidden" name="low_stock" value="1">
            <?php endif; ?>
        </form>
    </div>

    <?php if ($canManageInventory): ?>
        <div class="inventory-actions">
            <button type="button" id="openWarehouseModalBtn" class="primary-btn">إضافة مخزن جديد</button>
            <button type="button" id="openCategoryModalBtn" class="primary-btn">إضافة تصنيف</button>
            <button type="button" id="openCategoriesModalBtn" class="secondary-btn">عرض التصنيفات</button>
        </div>
    <?php endif; ?>
</section>

<?php foreach ($warehouses as $warehouse): ?>
    <?php
        $warehouseProducts = $productsByWarehouse[$warehouse['id']] ?? [];
        if ($lowStockOnly && empty($warehouseProducts)) {
            continue;
        }
        $warehouseStockValue = array_sum(array_column($warehouseProducts, 'stock_value'));
    ?>
    <section class="panel inventory-panel">
        <header class="panel-header warehouse-header">
            <div class="warehouse-title">
                <h2><?= sanitize($warehouse['name']); ?></h2>
                <span class="helper-text"><?= sanitize($warehouse['manager_name'] ?? 'بدون مسؤول'); ?></span>
            </div>
            <div class="warehouse-stats">
                <span><strong>عدد المنتجات:</strong> <?= count($warehouseProducts); ?></span>
                <span><strong>قيمة المخزون:</strong> <?= format_currency($warehouseStockValue); ?></span>
            </div>
            <div class="warehouse-actions">
                <?php if ($canManageInventory): ?>
                    <button type="button" class="primary-btn open-product-modal-for-warehouse" data-warehouse-id="<?= $warehouse['id']; ?>">إضافة منتج</button>
                    <a class="secondary-btn" href="<?= $baseUrl ?>/inventory.php?edit_warehouse=<?= (int) $warehouse['id']; ?>#warehouseModal">تعديل المخزن</a>
                <?php endif; ?>
            </div>
        </header>
        <div class="panel-body">
            <div class="table-wrapper">
                <table class="inventory-table">
                    <thead>
                        <tr>
                            <th>المنتج</th>
                            <th>التصنيف</th>
                            <th>SKU</th>
                            <th>الكمية</th>
                            <th>سعر الوحدة</th>
                            <th>متوسط الشراء</th>
                            <th>متوسط البيع</th>
                            <th>القيمة الإجمالية</th>
                            <th>الإجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($warehouseProducts)): ?>
                            <tr class="empty-state"><td colspan="9">لا توجد منتجات في هذا المخزن.</td></tr>
                        <?php else: ?>
                            <?php foreach ($warehouseProducts as $product): ?>
                                <?php
                                    $quantityValue = $product['quantity'];
                                    $quantityNumeric = $quantityValue !== null ? (float) $quantityValue : null;
                                    $quantityLabel = $quantityValue !== null ? number_format($quantityValue) : '—';
                                    $thresholdValue = $product['low_stock_threshold'];
                                    $stockBadge = '';
                                    $stockBadgeClass = '';
                                    $rowClass = '';

                                    if ($quantityNumeric !== null) {
                                        if ($quantityNumeric <= 0) {
                                            $stockBadge = 'نفد المخزون';
                                            $stockBadgeClass = 'inventory-badge--out';
                                            $rowClass = 'inventory-row--out';
                                        } elseif ($thresholdValue !== null && $quantityNumeric <= (float) $thresholdValue) {
                                            $stockBadge = 'تنبيه مخزون';
                                            $stockBadgeClass = 'inventory-badge--low';
                                            $rowClass = 'inventory-row--low';
                                        }
                                    }
                                ?>
                                <tr<?= $rowClass ? ' class="' . $rowClass . '"' : ''; ?>>
                                    <td><?= sanitize($product['name']); ?></td>
                                    <td><?= sanitize($product['category_name'] ?? '—'); ?></td>
                                    <td><?= sanitize($product['sku'] ?? '—'); ?></td>
                                    <td>
                                        <div class="inventory-qty">
                                            <span class="inventory-qty-value"><?= $quantityLabel; ?></span>
                                            <?php if ($stockBadge): ?>
                                                <span class="inventory-badge <?= $stockBadgeClass; ?>"><?= $stockBadge; ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td><?= $product['unit_price'] !== null ? format_currency((float) $product['unit_price']) : '—'; ?></td>
                                    <td><?= !empty($product['avg_purchase_cost']) ? format_currency((float) $product['avg_purchase_cost']) : '—'; ?></td>
                                    <td><?= !empty($product['avg_sale_price']) ? format_currency((float) $product['avg_sale_price']) : '—'; ?></td>
                                    <td><?= format_currency($product['stock_value']); ?></td>
                                    <td>
                                        <?php if ($canManageInventory): ?>
                                        <div class="table-actions">
                                            <a class="action-btn action-edit" href="<?= $baseUrl ?>/inventory.php?edit_product=<?= (int) $product['id']; ?>#productModal">تعديل</a>
                                            <?php if ((int)($product['quantity'] ?? 0) > 0): ?>
                                                <a class="action-btn" href="<?= $baseUrl ?>/inventory.php?transfer_product=<?= (int) $product['id']; ?>#transferModal">نقل</a>
                                            <?php else: ?>
                                                <span class="action-btn" style="opacity:.5; cursor:not-allowed;">نقل</span>
                                            <?php endif; ?>
                                            <a class="action-btn" href="<?= $baseUrl ?>/product_barcode.php?id=<?= (int) $product['id']; ?>" target="_blank">باركود</a>
                                            <a class="action-btn" href="<?= $baseUrl ?>/product_serials.php?id=<?= (int) $product['id']; ?>">عرض سيريل الاجهزه</a>
                                            <form action="<?= $baseUrl ?>/inventory.php" method="post" style="display:inline" onsubmit="return confirm('تأكيد حذف المنتج؟');">
                                                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                                                <input type="hidden" name="action" value="delete_product">
                                                <input type="hidden" name="product_id" value="<?= (int) $product['id']; ?>">
                                                <button type="submit" class="action-btn action-delete" style="color:#b91c1c;">حذف</button>
                                            </form>
                                        </div>
                                        <?php else: ?>
                                            <span>—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
<?php endforeach; ?>

<?php if ($canManageInventory): ?>
<!-- Category Add Modal -->
<div id="addCategoryModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>إضافة تصنيف</h2>
        </div>
        <form method="post" novalidate>
            <div class="modal-body">
                <div class="form-grid">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                    <input type="hidden" name="action" value="create_category">
                    <div>
                        <label for="newCategoryName">اسم التصنيف</label>
                        <input type="text" id="newCategoryName" name="name" placeholder="اسم التصنيف" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn">إضافة التصنيف</button>
            </div>
        </form>
    </div>
</div>

<!-- Categories Manage Modal -->
<div id="manageCategoriesModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>التصنيفات</h2>
        </div>
        <div class="modal-body">
            <?php if (empty($categoriesList)): ?>
                <p class="helper-text">لا توجد تصنيفات بعد.</p>
            <?php else: ?>
                <div class="table-wrapper categories-table-wrapper">
                    <table class="categories-table">
                        <thead>
                            <tr>
                                <th>التصنيف</th>
                                <th>عدد المنتجات</th>
                                <th>إجراءات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($categoriesList as $cat): ?>
                                <tr>
                                    <td>
                                        <form method="post" action="<?= $baseUrl ?>/inventory.php" class="category-edit-form">
                                            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                                            <input type="hidden" name="action" value="update_category">
                                            <input type="hidden" name="category_id" value="<?= (int)$cat['id']; ?>">
                                            <div class="category-edit-field">
                                                <input type="text" name="name" value="<?= sanitize($cat['name']); ?>" required>
                                                <button type="submit" class="action-btn">حفظ</button>
                                            </div>
                                        </form>
                                    </td>
                                    <td><?= (int) ($cat['product_count'] ?? 0); ?></td>
                                    <td>
                                        <form method="post" action="<?= $baseUrl ?>/inventory.php" class="category-delete-form" onsubmit="return confirm('حذف هذا التصنيف؟ سيتم إزالة ارتباطه من المنتجات.');">
                                            <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                                            <input type="hidden" name="action" value="delete_category">
                                            <input type="hidden" name="category_id" value="<?= (int)$cat['id']; ?>">
                                            <button type="submit" class="action-btn action-delete">حذف</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <div class="modal-footer">
            <button type="button" class="secondary-btn close-btn">إغلاق</button>
        </div>
    </div>
</div>

<!-- Warehouse Modal -->
<div id="warehouseModal" class="modal" <?= $shouldOpenWarehouseModal ? 'data-open-on-load="true"' : '' ?>>
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2 id="warehouseModalTitle"><?= $warehouseToEdit ? 'تحديث بيانات المخزن' : 'إضافة مخزن جديد'; ?></h2>
        </div>
        <form id="warehouseForm" method="post" novalidate>
            <div class="modal-body grid-two">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="<?= $warehouseToEdit ? 'update_warehouse' : 'create_warehouse'; ?>">
                <?php if ($warehouseToEdit): ?>
                    <input type="hidden" name="warehouse_id" value="<?= (int) $warehouseToEdit['id']; ?>">
                <?php endif; ?>
                <div>
                    <label for="warehouseName">اسم المخزن</label>
                    <input type="text" id="warehouseName" name="name" value="<?= sanitize($warehouseToEdit['name'] ?? ''); ?>" required>
                </div>
                <div>
                    <label for="warehouseManager">اسم المسؤول</label>
                    <select id="warehouseManager" name="manager_id">
                        <option value="0">غير محدد</option>
                        <?php foreach ($usersForSelect as $u): ?>
                            <option value="<?= (int) $u['id']; ?>" <?= ($warehouseToEdit && (int) $warehouseToEdit['manager_id'] === (int) $u['id']) ? 'selected' : ''; ?>>
                                <?= sanitize($u['full_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="warehousePhone">رقم التواصل</label>
                    <input type="tel" id="warehousePhone" name="phone" value="<?= sanitize($warehouseToEdit['phone'] ?? ''); ?>">
                </div>
                <div>
                    <label for="warehouseLocation">الموقع</label>
                    <input type="text" id="warehouseLocation" name="location" value="<?= sanitize($warehouseToEdit['location'] ?? ''); ?>">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn"><?= $warehouseToEdit ? 'تحديث المخزن' : 'إضافة المخزن'; ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Product Modal -->
<div id="productModal" class="modal" <?= $shouldOpenProductModal ? 'data-open-on-load="true"' : '' ?>>
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2 id="productModalTitle"><?= $productToEdit ? 'تحديث بيانات المنتج' : 'إضافة منتج جديد'; ?></h2>
        </div>
        <form id="productForm" method="post" novalidate>
            <div class="modal-body">
                <div class="form-grid">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                    <input type="hidden" name="action" value="<?= $productToEdit ? 'update_product' : 'create_product'; ?>">
                    <?php if ($productToEdit): ?>
                        <input type="hidden" name="product_id" value="<?= (int) $productToEdit['id']; ?>">
                    <?php endif; ?>
                    <div>
                        <label for="productName">اسم المنتج</label>
                        <input type="text" id="productName" name="name" value="<?= sanitize($productToEdit['name'] ?? ''); ?>" required>
                    </div>
                    <div>
                        <label for="productSku">الرمز (SKU)</label>
                        <input type="text" id="productSku" name="sku" value="<?= sanitize($productToEdit['sku'] ?? ''); ?>">
                    </div>
                    <div>
                        <label for="productCategory">التصنيف</label>
                        <select id="productCategory" name="category_id">
                            <option value="0">بدون تصنيف</option>
                            <?php foreach ($categoriesForSelect as $cat): ?>
                                <option value="<?= (int) $cat['id']; ?>" <?= ($productToEdit && (int)($productToEdit['category_id'] ?? 0) === (int)$cat['id']) ? 'selected' : ''; ?>><?= sanitize($cat['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="productPrice">سعر الوحدة (ج.م)</label>
                        <input type="number" id="productPrice" name="unit_price" step="0.01" min="0" value="<?= sanitize($productToEdit['unit_price'] ?? ''); ?>">
                    </div>
                    <div>
                        <label for="productQuantity">الكمية</label>
                        <input type="number" id="productQuantity" name="quantity" step="1" min="0" value="<?= sanitize($productToEdit['quantity'] ?? ''); ?>">
                    </div>
                    <div>
                        <label for="lowStockThreshold">حد التنبيه بانخفاض المخزون</label>
                        <input type="number" id="lowStockThreshold" name="low_stock_threshold" step="1" min="0" value="<?= sanitize($productToEdit['low_stock_threshold'] ?? ''); ?>" placeholder="اتركه فارغًا لتعطيل التنبيه">
                    </div>
                    <div>
                        <label for="productWarehouse">
                            المخزن
                            <?php if (count($warehousesForSelect) > 1): ?><span style="color:red;">*</span><?php endif; ?>
                        </label>
                        <select id="productWarehouse" name="warehouse_id" required>
                            <option value="">اختر المخزن</option>
                            <?php foreach ($warehousesForSelect as $option): ?>
                                <option value="<?= (int) $option['id']; ?>" <?= $productToEdit && (int) $productToEdit['warehouse_id'] === (int) $option['id'] ? 'selected' : ''; ?>>
                                    <?= sanitize($option['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn"><?= $productToEdit ? 'تحديث المنتج' : 'إضافة المنتج'; ?></button>
            </div>
        </form>
    </div>
</div>
<!-- Transfer Modal -->
<div id="transferModal" class="modal" <?= $shouldOpenTransferModal ? 'data-open-on-load="true"' : '' ?>>
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>نقل مخزون المنتج</h2>
        </div>
        <form id="transferForm" method="post" novalidate>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="transfer_product">
                <?php if ($transferProduct): ?>
                    <input type="hidden" name="product_id" value="<?= (int) $transferProduct['id']; ?>">
                    <input type="hidden" name="from_warehouse_id" value="<?= (int) $transferProduct['warehouse_id']; ?>">
                <?php endif; ?>
                <div class="form-grid">
                    <div>
                        <label>المنتج</label>
                        <input type="text" value="<?= sanitize($transferProduct['name'] ?? ''); ?>" readonly>
                    </div>
                    <div>
                        <label>المخزن الحالي</label>
                        <input type="text" value="<?php
                            $fromName = '';
                            if ($transferProduct) {
                                foreach ($warehousesForSelect as $w) { if ((int)$w['id'] === (int)$transferProduct['warehouse_id']) { $fromName = $w['name']; break; } }
                            }
                            echo sanitize($fromName);
                        ?>" readonly>
                    </div>
                    <div>
                        <label for="toWarehouse">المخزن الوجهة</label>
                        <select id="toWarehouse" name="to_warehouse_id" required>
                            <option value="">اختر المخزن</option>
                            <?php foreach ($warehousesForSelect as $w): $wid=(int)$w['id']; if ($transferProduct && $wid === (int)$transferProduct['warehouse_id']) continue; ?>
                                <option value="<?= $wid; ?>"><?= sanitize($w['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="moveQty">الكمية المراد نقلها (المتاح: <?= (int)($transferProduct['quantity'] ?? 0); ?>)</label>
                        <input type="number" id="moveQty" name="move_quantity" min="1" max="<?= (int)($transferProduct['quantity'] ?? 0); ?>" step="1" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn">نقل المخزون</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

</div>

<?php
include __DIR__ . '/includes/layout-end.php';
