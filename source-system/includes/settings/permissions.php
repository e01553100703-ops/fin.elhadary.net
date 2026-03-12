<?php
// Permissions fragment

$selectedUserId = (int) ($_GET['user'] ?? ($users[0]['id'] ?? 0));

?>
<style>
    .permissions-layout {
        display: flex;
        gap: 24px;
        align-items: flex-start;
    }
    .users-list-sidebar {
        flex: 0 0 240px;
        background: #fff;
        border: 1px solid var(--border);
        border-radius: 12px;
        padding: 8px;
    }
    .users-list-sidebar a {
        display: block;
        padding: 10px 12px;
        border-radius: 8px;
        text-decoration: none;
        color: var(--text-main);
        font-weight: 500;
    }
    .users-list-sidebar a:hover {
        background-color: #f8fafc;
    }
    .users-list-sidebar a.active {
        background-color: var(--primary-light);
        color: var(--primary);
        font-weight: 700;
    }
    .users-list-sidebar a .role {
        font-size: 12px;
        color: var(--text-muted);
        display: block;
    }
    .permissions-content {
        flex: 1;
    }
</style>

<section class="panel">
    <header class="panel-header">صلاحيات المستخدمين</header>
    <div class="panel-body">
        <p class="helper-text" style="margin-bottom:16px;">اختر مستخدماً من القائمة الجانبية لعرض وتعديل صلاحياته.</p>
        <div class="permissions-layout">
            <aside class="users-list-sidebar">
                <?php foreach ($users as $userItem): ?>
                    <a href="?tab=permissions&user=<?= (int) $userItem['id']; ?>" class="<?= $selectedUserId === (int) $userItem['id'] ? 'active' : ''; ?>">
                        <?= sanitize($userItem['full_name']); ?>
                        <span class="role"><?= $userItem['role'] === 'admin' ? 'مسؤول' : 'مستخدم عادي'; ?></span>
                    </a>
                <?php endforeach; ?>
            </aside>
            <div class="permissions-content">
                <?php
                    $selectedUser = null;
                    foreach ($users as $u) { if ((int)$u['id'] === $selectedUserId) { $selectedUser = $u; break; } }
                ?>
                <?php if ($selectedUser): ?>
                    <?php
                        $targetId = (int) $selectedUser['id'];
                        $isAdminRow = $selectedUser['role'] === 'admin';
                        $assignedPermissions = $userPermissionsMap[$targetId] ?? (DEFAULT_ROLE_PERMISSIONS[$selectedUser['role']] ?? []);
                        if ($isAdminRow) {
                            $assignedPermissions = array_keys(AVAILABLE_PERMISSIONS);
                        }
                    ?>
                    <form method="post" class="form-card">
                        <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                        <input type="hidden" name="action" value="update_permissions">
                        <input type="hidden" name="user_id" value="<?= $targetId; ?>">
                        <div class="form-header" style="display:flex; justify-content:space-between; align-items:center; gap:12px; margin-bottom:12px;">
                            <div>
                                <strong><?= sanitize($selectedUser['full_name']); ?></strong>
                                <span class="helper-text"> (<?= $selectedUser['role'] === 'admin' ? 'مسؤول' : 'مبيعات'; ?>)</span>
                            </div>
                            <span class="helper-text">اسم المستخدم: <?= sanitize($selectedUser['username']); ?></span>
                        </div>
                        <div class="permissions-grid">
                            <?php foreach (PERMISSION_GROUPS as $group): ?>
                                <div class="permission-group">
                                    <h4 class="permission-group-title"><?= sanitize($group['label']); ?></h4>
                                    <?php foreach ($group['permissions'] as $permissionKey): ?>
                                        <?php if (isset(AVAILABLE_PERMISSIONS[$permissionKey])): ?>
                                            <label class="permission-item">
                                                <input type="checkbox" name="permissions[]" value="<?= $permissionKey; ?>" <?= in_array($permissionKey, $assignedPermissions, true) ? 'checked' : ''; ?> <?= $isAdminRow ? 'disabled' : ''; ?>>
                                                <span><?= sanitize(AVAILABLE_PERMISSIONS[$permissionKey]); ?></span>
                                            </label>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($isAdminRow): ?>
                            <p class="helper-text" style="margin-top:12px;">المسؤول يمتلك جميع الصلاحيات بشكل افتراضي.</p>
                        <?php else: ?>
                            <div class="form-actions" style="margin-top:16px; justify-content:flex-end;">
                                <button type="submit" class="primary-btn">حفظ صلاحيات هذا المستخدم</button>
                            </div>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
