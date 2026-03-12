<?php
// Users management fragment (create user + list)
?>

<section class="panel">
    <header class="panel-header">
        <span>المستخدمون المسجلون</span>
        <button type="button" id="openAddUserModalBtn" class="primary-btn">إضافة مستخدم جديد</button>
    </header>
    <div class="panel-body">
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>اسم المستخدم</th>
                        <th>الاسم الكامل</th>
                        <th>الدور</th>
                        <th>تاريخ الإنشاء</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $row): ?>
                        <tr>
                            <td><?= sanitize($row['username']); ?></td>
                            <td><?= sanitize($row['full_name']); ?></td>
                            <td><?= $row['role'] === 'admin' ? 'مسؤول' : 'مبيعات'; ?></td>
                            <td><?= sanitize($row['created_at']); ?></td>
                            <td>
                                <div class="table-actions">
                                    <?php if ((int) $row['id'] === (int) $user['id']): ?>
                                        <span class="helper-text">هذا هو حسابك الحالي</span>
                                    <?php else: ?>
                                        <button type="button" class="action-btn action-edit open-user-edit-modal"
                                                data-user-id="<?= (int) $row['id']; ?>"
                                                data-username="<?= sanitize($row['username']); ?>"
                                                data-fullname="<?= sanitize($row['full_name']); ?>"
                                                data-role="<?= sanitize($row['role']); ?>">
                                            تعديل
                                        </button>
                                        <button type="button" class="action-btn action-delete open-delete-modal"
                                                data-delete-url="<?= $baseUrl ?>/settings.php?tab=users"
                                                data-item-id="<?= (int) $row['id'] ?>"
                                                data-item-name="المستخدم: <?= sanitize($row['full_name']) ?>">حذف</button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<!-- Add User Modal -->
<div id="addUserModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>إضافة مستخدم جديد</h2>
        </div>
        <form id="addUserForm" method="post">
            <div class="modal-body grid-two">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="create_user">
                <div>
                    <label for="newUsername">اسم المستخدم</label>
                    <input type="text" id="newUsername" name="username" required>
                </div>
                <div>
                    <label for="newFullName">الاسم الكامل</label>
                    <input type="text" id="newFullName" name="full_name" required>
                </div>
                <div>
                    <label for="newUserPassword">كلمة المرور المؤقتة</label>
                    <input type="password" id="newUserPassword" name="password" minlength="6" required>
                </div>
                <div>
                    <label for="newUserRole">الدور</label>
                    <select id="newUserRole" name="role">
                        <option value="sales">موظف مبيعات</option>
                        <option value="admin">مسؤول</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer"><button type="submit" class="primary-btn">إنشاء المستخدم</button></div>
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
                <input type="hidden" name="action" value="delete_user">
                <input type="hidden" name="user_id" id="deleteItemId">

                <p>هل أنت متأكد أنك تريد حذف العنصر التالي؟</p>
                <p><strong id="deleteItemName"></strong></p>
                <p class="helper-text">لا يمكن حذف المستخدم إذا كان مرتبطاً بأي عمليات. لا يمكن التراجع عن هذا الإجراء.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
                <button type="submit" class="primary-btn danger-btn">نعم، قم بالحذف</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit User Modal -->
<div id="editUserModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close-btn">&times;</span>
            <h2>تعديل بيانات المستخدم</h2>
        </div>
        <form id="editUserForm" method="post">
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="update_user">
                <input type="hidden" name="user_id" id="editUserId">

                <div class="grid-two">
                    <div>
                        <label for="editUsername">اسم المستخدم</label>
                        <input type="text" id="editUsername" name="username" required>
                    </div>
                    <div>
                        <label for="editFullName">الاسم الكامل</label>
                        <input type="text" id="editFullName" name="full_name" required>
                    </div>
                    <div>
                        <label for="editUserRole">الدور</label>
                        <select id="editUserRole" name="role">
                            <option value="sales">موظف مبيعات</option>
                            <option value="admin">مسؤول</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer" style="justify-content: space-between;">
                <button type="submit" class="primary-btn">حفظ التعديلات</button>
                <button type="button" class="secondary-btn close-btn">إلغاء</button>
            </div>
        </form>

        <hr style="margin: 20px 0; border-color: var(--border);">

        <form id="resetPasswordForm" method="post">
            <div class="modal-body">
                <h4>تعيين كلمة مرور جديدة</h4>
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="action" value="reset_password">
                <input type="hidden" name="user_id" id="resetPasswordUserId">
                <div class="grid-two" style="margin-top: 16px;">
                    <div>
                        <label for="resetNewPassword">كلمة المرور الجديدة</label>
                        <input type="password" id="resetNewPassword" name="new_password" minlength="6" required>
                    </div>
                    <div>
                        <label for="resetConfirmPassword">تأكيد كلمة المرور</label>
                        <input type="password" id="resetConfirmPassword" name="confirm_password" minlength="6" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer" style="justify-content: flex-start;">
                <button type="submit" class="secondary-btn">تحديث كلمة المرور</button>
            </div>
        </form>
    </div>
</div>
