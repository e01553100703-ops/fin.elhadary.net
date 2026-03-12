document.addEventListener('DOMContentLoaded', function () {
    // Sidebar mobile toggle
    (function(){
        try {
            var sidebar = document.querySelector('.sidebar');
            var toggleBtn = document.getElementById('sidebarToggleBtn');
            var overlay = document.getElementById('sidebar-overlay');
            var appShell = document.querySelector('.app-shell');
            if (!sidebar || !toggleBtn || !overlay) return;

            function isMobile(){ return window.matchMedia('(max-width: 860px)').matches; }

            var lastIsMobile = isMobile();
            var isExpanded = lastIsMobile ? false : true;

            function syncState(){
                var mobile = isMobile();

                if (mobile) {
                    if (appShell) {
                        appShell.classList.remove('sidebar-collapsed');
                    }
                    if (isExpanded) {
                        sidebar.classList.add('is-open');
                        overlay.style.display = 'block';
                        document.body.style.overflow = 'hidden';
                    } else {
                        sidebar.classList.remove('is-open');
                        overlay.style.display = 'none';
                        document.body.style.overflow = '';
                    }
                } else {
                    sidebar.classList.remove('is-open');
                    overlay.style.display = 'none';
                    document.body.style.overflow = '';
                    if (appShell) {
                        if (isExpanded) {
                            appShell.classList.remove('sidebar-collapsed');
                        } else {
                            appShell.classList.add('sidebar-collapsed');
                        }
                    }
                }

                toggleBtn.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
                toggleBtn.setAttribute('aria-label', isExpanded ? 'إخفاء القائمة' : 'إظهار القائمة');
            }

            syncState();

            toggleBtn.addEventListener('click', function(){
                isExpanded = !isExpanded;
                syncState();
            });

            overlay.addEventListener('click', function(){
                if (!isExpanded) return;
                isExpanded = false;
                syncState();
            });

            document.addEventListener('keydown', function(e){
                if (e.key === 'Escape' && isExpanded && isMobile()) {
                    isExpanded = false;
                    syncState();
                }
            });

            window.addEventListener('resize', function(){
                if (window.__sb_rid) cancelAnimationFrame(window.__sb_rid);
                window.__sb_rid = requestAnimationFrame(function(){
                    var mobileNow = isMobile();
                    if (mobileNow && !lastIsMobile) {
                        isExpanded = false;
                    }
                    lastIsMobile = mobileNow;
                    syncState();
                });
            });
        } catch (e) { /* ignore */ }
    })();
    // Collapsible form sections
    document.querySelectorAll('.toggle-form-btn').forEach(function (button) {
        const targetSelector = button.dataset.target;
        const target = document.querySelector(targetSelector);
        if (!target) return;

        button.addEventListener('click', function () {
            const isOpen = target.classList.toggle('is-open');
            target.hidden = !isOpen;
            button.setAttribute('aria-expanded', isOpen);
            const openText = button.dataset.openText || 'إخفاء';
            const closedText = button.dataset.closedText || 'إظهار';
            button.textContent = isOpen ? openText : closedText;
        });
    });

    // Generic Modal Handler
    function initializeModal(modalId, openBtnId) {
        const modal = document.getElementById(modalId);
        const openBtn = document.getElementById(openBtnId);

        if (!modal) return;

        const closeBtns = modal.querySelectorAll('.close-btn');

        if (openBtn) {
            openBtn.onclick = function() {
                modal.style.display = "block";
            }
        }

        closeBtns.forEach(btn => {
            btn.onclick = function() {
                modal.style.display = "none";
                // If it was an edit modal, redirect to clean the URL
                if (modal.dataset.openOnLoad) {
                    window.location.href = window.location.pathname;
                }
            }
        });

        window.onclick = function(event) {
            if (event.target == modal) {
                modal.style.display = "none";
                if (modal.dataset.openOnLoad) {
                    window.location.href = window.location.pathname;
                }
            }
        }

        // Open modal on page load if it has the data attribute
        if (modal.dataset.openOnLoad === 'true') {
            modal.style.display = 'block';
        }
    }

    // Initialize all modals
    initializeModal('addClientModal', 'openClientModalBtn');
    initializeModal('warehouseModal', 'openWarehouseModalBtn');
    initializeModal('productModal', 'openProductModalBtn');
    initializeModal('addCategoryModal', 'openCategoryModalBtn');
    initializeModal('manageCategoriesModal', 'openCategoriesModalBtn');
    initializeModal('employeeModal', 'openEmployeeModalBtn');
    initializeModal('addUserModal', 'openAddUserModalBtn');
    initializeModal('cashAccountModal', 'openCashAccountModalBtn');
    // Inventory transfer modal
    initializeModal('transferModal', null);

    const salaryModal = document.getElementById('salaryIncreaseModal');
    if (salaryModal) {
        const nameField = document.getElementById('salaryEmployeeName');
        const idField = document.getElementById('salaryEmployeeId');
        const currentField = document.getElementById('salaryCurrent');
        const increaseField = document.getElementById('salaryIncrease');
        const newField = document.getElementById('salaryNew');

        const formatCurrency = (val) => Number(val || 0).toLocaleString('ar-EG', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }) + ' ج.م';

        const updateNewSalary = () => {
            const base = parseFloat(salaryModal.dataset.currentSalary || '0');
            const inc = parseFloat((increaseField && increaseField.value) ? increaseField.value : '0');
            const next = base + (Number.isFinite(inc) ? inc : 0);
            if (newField) {
                newField.value = formatCurrency(Math.max(0, next));
            }
        };

        document.body.addEventListener('click', function (e) {
            const trigger = e.target.closest('.open-salary-modal');
            if (!trigger) return;

            const empId = trigger.dataset.employeeId || '';
            const empName = trigger.dataset.name || '';
            const currentSalary = parseFloat(trigger.dataset.salary || '0');

            if (idField) idField.value = empId;
            if (nameField) nameField.value = empName;
            if (currentField) currentField.value = formatCurrency(currentSalary);
            if (increaseField) increaseField.value = '';
            salaryModal.dataset.currentSalary = currentSalary.toFixed(2);
            updateNewSalary();

            salaryModal.style.display = 'block';
        });

        if (increaseField) {
            increaseField.addEventListener('input', updateNewSalary);
        }

        initializeModal('salaryIncreaseModal', null);
    }

    const quickPaymentModal = document.getElementById('quickPaymentModal');
    if (quickPaymentModal) {
        const nameField = document.getElementById('quickPaymentEmployeeName');
        const idField = document.getElementById('quickPaymentEmployeeId');
        const typeField = document.getElementById('quickPaymentType');
        const typeLabel = document.getElementById('quickPaymentTypeLabel');
        const balanceField = document.getElementById('quickPaymentBalance');
        const amountField = document.getElementById('quickPaymentAmount');
        const dateField = document.getElementById('quickPaymentDate');

        const formatCurrency = (val) => Number(val || 0).toLocaleString('ar-EG', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }) + ' ج.م';

        const typeLabelText = (type) => type === 'deduction' ? 'خصم' : 'سحب/سلفة';

        document.body.addEventListener('click', function (e) {
            const trigger = e.target.closest('.open-quick-payment');
            if (!trigger) return;

            const empId = trigger.dataset.employeeId || '';
            const empName = trigger.dataset.name || '';
            const balance = parseFloat(trigger.dataset.balance || '0');
            const type = trigger.dataset.type || 'withdrawal';
            const today = new Date().toISOString().slice(0, 10);

            if (idField) idField.value = empId;
            if (nameField) nameField.value = empName;
            if (typeField) typeField.value = type;
            if (typeLabel) typeLabel.value = typeLabelText(type);
            if (balanceField) balanceField.value = formatCurrency(balance);
            if (amountField) amountField.value = '';
            if (dateField) dateField.value = today;

            quickPaymentModal.style.display = 'block';
        });

        initializeModal('quickPaymentModal', null);
    }

    // Edit User Modal specific logic
    const editUserModal = document.getElementById('editUserModal');
    if (editUserModal) {
        document.body.addEventListener('click', function(e) {
            if (e.target.classList.contains('open-user-edit-modal')) {
                const button = e.target;
                document.getElementById('editUserId').value = button.dataset.userId;
                document.getElementById('editUsername').value = button.dataset.username;
                document.getElementById('editFullName').value = button.dataset.fullname;
                document.getElementById('editUserRole').value = button.dataset.role;
                
                // Also set the user ID for the password reset form
                document.getElementById('resetPasswordUserId').value = button.dataset.userId;

                editUserModal.style.display = 'block';
            }
        });
        // Initialize the modal functionality (closing, etc.)
        // We pass `null` for the open button ID because it's handled by the event delegate above.
        initializeModal('editUserModal', null);
    }

    // Supplier Add/Edit Modal Logic
    const supplierModal = document.getElementById('supplierModal');
    if (supplierModal) {
        const openBtn = document.getElementById('openSupplierModalBtn');
        const editBtns = document.querySelectorAll('.open-supplier-modal');
        const form = document.getElementById('supplierForm');
        const title = document.getElementById('supplierModalTitle');
        const actionInput = document.getElementById('supplierAction');
        const idField = document.getElementById('supplierIdField');
        const submitBtn = document.getElementById('supplierSubmitBtn');

        const openModalForEdit = (btn) => {
            title.textContent = 'تحديث بيانات المورد';
            submitBtn.textContent = 'تحديث المورد';
            actionInput.value = 'update_supplier';
            idField.value = btn.dataset.id;
            document.getElementById('modalSupplierName').value = btn.dataset.name;
            document.getElementById('modalContactName').value = btn.dataset.contact_name;
            document.getElementById('modalSupplierPhone').value = btn.dataset.phone;
            document.getElementById('modalSupplierEmail').value = btn.dataset.email;
            document.getElementById('modalSupplierAddress').value = btn.dataset.address;
            document.getElementById('modalSupplierNotes').value = btn.dataset.notes;
            supplierModal.style.display = 'block';
        };

        if (openBtn) {
            openBtn.addEventListener('click', () => {
                form.reset();
                title.textContent = 'إضافة مورد جديد';
                submitBtn.textContent = 'إضافة المورد';
                actionInput.value = 'create_supplier';
                idField.value = '0';
                supplierModal.style.display = 'block';
            });
        }
        editBtns.forEach(btn => btn.addEventListener('click', () => openModalForEdit(btn)));
        initializeModal('supplierModal', null);
    }

    // Payment Modal specific logic
    const paymentModal = document.getElementById('paymentModal');
    if (paymentModal) {
        document.body.addEventListener('click', function(e) {
            if (e.target.classList.contains('open-payment-modal')) {
                const orderId = e.target.dataset.orderId;
                const orderNumber = e.target.dataset.orderNumber;
                const totalAmount = parseFloat(e.target.dataset.totalAmount);
                const paidAmount = parseFloat(e.target.dataset.paidAmount);
                const dueAmount = totalAmount - paidAmount;

                document.getElementById('paymentOrderId').value = orderId;
                document.getElementById('paymentModalTitle').textContent = `تسجيل سداد للفاتورة #${orderNumber}`;
                document.getElementById('modalTotalAmount').textContent = totalAmount.toFixed(2) + ' ج.م';
                document.getElementById('modalDueAmount').textContent = dueAmount.toFixed(2) + ' ج.م';
                const amountInput = document.getElementById('paymentAmountPaid');
                amountInput.value = dueAmount > 0 ? dueAmount.toFixed(2) : '0.00';
                amountInput.max = dueAmount.toFixed(2);

                paymentModal.style.display = 'block';
            }
        });
        initializeModal('paymentModal', null); // Initialize without an open button, it's handled by delegation
    }

    // Special handler for opening product modal with a pre-selected warehouse
    document.querySelectorAll('.open-product-modal-for-warehouse').forEach(button => {
        button.addEventListener('click', function() {
            const warehouseId = this.dataset.warehouseId;
            const productModal = document.getElementById('productModal');
            const warehouseSelect = document.getElementById('productWarehouse');
            if (productModal && warehouseSelect) {
                warehouseSelect.value = warehouseId;
                productModal.style.display = 'block';
            }
        });
    });

    // Generic Delete Confirmation Modal Handler
    const deleteModal = document.getElementById('deleteConfirmationModal');
    if (deleteModal) {
        document.body.addEventListener('click', function(e) {
            if (e.target.classList.contains('open-delete-modal')) {
                const button = e.target;
                const form = deleteModal.querySelector('form');
                const itemIdInput = deleteModal.querySelector('#deleteItemId');
                const itemNameEl = deleteModal.querySelector('#deleteItemName');

                if (form && itemIdInput && itemNameEl) {
                    const itemId = button.dataset.itemId;
                    const itemName = button.dataset.itemName || 'هذا العنصر';
                    const deleteUrl = button.dataset.deleteUrl || window.location.href;

                    form.action = deleteUrl;
                    itemIdInput.value = itemId;
                    itemNameEl.textContent = itemName;

                    deleteModal.style.display = 'block';
                }
            }
        });
        initializeModal('deleteConfirmationModal', null);
    }

    // Specific handler for the expenses delete modal (which has a different structure)
    const deleteExpenseModal = document.getElementById('deleteExpenseModal');
    if (deleteExpenseModal) {
        document.body.addEventListener('click', function(e) {
            if (e.target.classList.contains('open-delete-modal') && e.target.dataset.expenseId) {
                document.getElementById('deleteExpenseId').value = e.target.dataset.expenseId;
                document.getElementById('deleteExpenseTitle').textContent = e.target.dataset.expenseTitle;
                deleteExpenseModal.style.display = 'block';
            }
        });
        initializeModal('deleteExpenseModal', null);
    }

});
