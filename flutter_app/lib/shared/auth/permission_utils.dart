import '../models/entities.dart';

bool isAdminUser(AppUser? user) => user?.role == 'admin';

bool userHasPermission(AppUser? user, String permission) {
  if (isAdminUser(user)) {
    return true;
  }
  return user?.permissions.contains(permission) ?? false;
}

bool userHasAnyPermission(AppUser? user, Iterable<String> permissions) {
  if (isAdminUser(user)) {
    return true;
  }
  final values = user?.permissions ?? const <String>[];
  for (final permission in permissions) {
    if (values.contains(permission)) {
      return true;
    }
  }
  return false;
}

bool canManageClients(AppUser? user) => userHasPermission(user, 'clients.manage');

bool canManageInventory(AppUser? user) =>
    userHasPermission(user, 'inventory.manage');

bool canViewCash(AppUser? user) => userHasPermission(user, 'cash.view');

bool canTransferCash(AppUser? user) =>
    userHasPermission(user, 'cash.transfer');

bool canViewSales(AppUser? user) =>
    userHasAnyPermission(user, ['sales.view', 'sales.manage']);

bool canCreateSales(AppUser? user) => userHasPermission(user, 'sales.create');

bool canEditSales(AppUser? user) =>
    userHasAnyPermission(user, ['sales.edit', 'sales.manage']);

bool canPrintSale(AppUser? user, SaleEntity sale) =>
    canViewSales(user) && (isAdminUser(user) || user?.id == sale.userId);

bool canViewPurchases(AppUser? user) =>
    userHasAnyPermission(user, ['purchases.view', 'purchases.manage']);

bool canCreatePurchases(AppUser? user) =>
    userHasPermission(user, 'purchases.create');

bool canEditPurchases(AppUser? user) =>
    userHasPermission(user, 'purchases.manage');

bool canPrintPurchase(AppUser? user, PurchaseEntity purchase) =>
    canViewPurchases(user) &&
    (isAdminUser(user) || user?.id == purchase.userId);

bool canViewExpenses(AppUser? user) =>
    userHasAnyPermission(user, ['expenses.view', 'expenses.manage']);

bool canCreateExpense(AppUser? user) =>
    userHasPermission(user, 'expenses.create');

bool canManageExpenses(AppUser? user) =>
    userHasPermission(user, 'expenses.manage');

bool canEditExpense(AppUser? user, ExpenseEntity expense) =>
    canManageExpenses(user) ||
    (user != null && user.id == expense.userId && canCreateExpense(user));

bool canManageSuppliers(AppUser? user) =>
    userHasPermission(user, 'suppliers.manage');

bool canManageEmployees(AppUser? user) =>
    userHasPermission(user, 'employees.manage');

bool canViewReports(AppUser? user) => userHasPermission(user, 'reports.view');

bool canViewLogs(AppUser? user) =>
    userHasPermission(user, 'system.view_logs');

bool canOpenSettings(AppUser? user) => isAdminUser(user);
