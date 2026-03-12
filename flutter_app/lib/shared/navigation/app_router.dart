import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../features/auth/auth_controller.dart';
import '../../features/auth/presentation/login_page.dart';
import '../../features/auth/presentation/profile_page.dart';
import '../../features/auth/presentation/splash_page.dart';
import '../../features/auth/presentation/subscription_info_page.dart';
import '../../features/app_update/presentation/force_update_page.dart';
import '../../features/clients/presentation/client_details_page.dart';
import '../../features/clients/presentation/client_form_page.dart';
import '../../features/clients/presentation/clients_page.dart';
import '../../features/chat/presentation/chat_page.dart';
import '../../features/dashboard/presentation/dashboard_page.dart';
import '../../features/cash/presentation/cash_account_details_page.dart';
import '../../features/cash/presentation/cash_accounts_page.dart';
import '../../features/employees/presentation/employee_details_page.dart';
import '../../features/employees/presentation/employee_form_page.dart';
import '../../features/employees/presentation/employee_payment_page.dart';
import '../../features/employees/presentation/employee_raise_page.dart';
import '../../features/employees/presentation/employees_page.dart';
import '../../features/expenses/presentation/expense_details_page.dart';
import '../../features/expenses/presentation/expense_form_page.dart';
import '../../features/expenses/presentation/expenses_page.dart';
import '../../features/logs/presentation/logs_page.dart';
import '../../features/invoices/presentation/invoice_print_page.dart';
import '../../features/products/presentation/product_details_page.dart';
import '../../features/products/presentation/product_serials_page.dart';
import '../../features/products/presentation/products_page.dart';
import '../../features/purchases/presentation/purchase_details_page.dart';
import '../../features/purchases/presentation/purchase_form_page.dart';
import '../../features/purchases/presentation/purchases_page.dart';
import '../../features/reports/presentation/reports_page.dart';
import '../../features/reports/presentation/report_details_page.dart';
import '../../features/sales/presentation/sale_details_page.dart';
import '../../features/sales/presentation/sale_form_page.dart';
import '../../features/sales/presentation/sales_page.dart';
import '../../features/settings/presentation/managed_user_form_page.dart';
import '../../features/settings/presentation/settings_page.dart';
import '../../features/suppliers/presentation/supplier_details_page.dart';
import '../../features/suppliers/presentation/supplier_form_page.dart';
import '../../features/suppliers/presentation/suppliers_page.dart';
import '../../features/sync/presentation/sync_center_page.dart';
import '../models/entities.dart';
import '../update/app_update_controller.dart';
import '../widgets/app_shell.dart';

final appRouterProvider = Provider<GoRouter>((ref) {
  final auth = ref.watch(authControllerProvider);
  final appUpdate = ref.watch(appUpdateControllerProvider);

  return GoRouter(
    initialLocation: '/splash',
    redirect: (context, state) {
      final path = state.uri.path;
      final isAuthRoute = path == '/login';
      final isSplash = path == '/splash';
      final isUpdateRoute = path == '/force-update';
      final authenticated = auth.status == SessionStatus.authenticated;
      final loading =
          auth.status == SessionStatus.initializing ||
          auth.status == SessionStatus.submitting;
      final forceUpdateRequired = appUpdate.isBlocking;

      if (forceUpdateRequired && !isUpdateRoute) {
        return '/force-update';
      }
      if (!forceUpdateRequired && isUpdateRoute) {
        if (loading) {
          return '/splash';
        }
        return authenticated ? '/dashboard' : '/login';
      }

      if (loading && !isSplash) {
        return '/splash';
      }
      if (!authenticated && !loading && !isAuthRoute) {
        return '/login';
      }
      if (authenticated && (isAuthRoute || isSplash)) {
        return '/dashboard';
      }
      return null;
    },
    routes: [
      GoRoute(
        path: '/force-update',
        builder: (context, state) => const ForceUpdatePage(),
      ),
      GoRoute(path: '/splash', builder: (context, state) => const SplashPage()),
      GoRoute(path: '/login', builder: (context, state) => const LoginPage()),
      ShellRoute(
        builder: (context, state, child) => AppShell(child: child),
        routes: [
          GoRoute(
            path: '/dashboard',
            builder: (context, state) => const DashboardPage(),
          ),
          GoRoute(
            path: '/clients',
            builder: (context, state) => const ClientsPage(),
            routes: [
              GoRoute(
                path: 'new',
                builder: (context, state) => const ClientFormPage(),
              ),
              GoRoute(
                path: ':id',
                builder: (context, state) => ClientDetailsPage(
                  clientId: int.parse(state.pathParameters['id']!),
                ),
                routes: [
                  GoRoute(
                    path: 'edit',
                    builder: (context, state) => ClientFormPage(
                      clientId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                ],
              ),
            ],
          ),
          GoRoute(
            path: '/products',
            builder: (context, state) => const ProductsPage(),
            routes: [
              GoRoute(
                path: ':id',
                builder: (context, state) => ProductDetailsPage(
                  productId: int.parse(state.pathParameters['id']!),
                ),
                routes: [
                  GoRoute(
                    path: 'serials',
                    builder: (context, state) => ProductSerialsPage(
                      productId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                ],
              ),
            ],
          ),
          GoRoute(
            path: '/sales',
            builder: (context, state) => const SalesPage(),
            routes: [
              GoRoute(
                path: 'new',
                builder: (context, state) => const SaleFormPage(),
              ),
              GoRoute(
                path: ':id',
                builder: (context, state) => SaleDetailsPage(
                  saleId: int.parse(state.pathParameters['id']!),
                ),
                routes: [
                  GoRoute(
                    path: 'edit',
                    builder: (context, state) => SaleFormPage(
                      saleId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                  GoRoute(
                    path: 'print',
                    builder: (context, state) => InvoicePrintPage(
                      invoiceType: 'sale',
                      invoiceId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                ],
              ),
            ],
          ),
          GoRoute(
            path: '/purchases',
            builder: (context, state) => const PurchasesPage(),
            routes: [
              GoRoute(
                path: 'new',
                builder: (context, state) => const PurchaseFormPage(),
              ),
              GoRoute(
                path: ':id',
                builder: (context, state) => PurchaseDetailsPage(
                  purchaseId: int.parse(state.pathParameters['id']!),
                ),
                routes: [
                  GoRoute(
                    path: 'edit',
                    builder: (context, state) => PurchaseFormPage(
                      purchaseId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                  GoRoute(
                    path: 'print',
                    builder: (context, state) => InvoicePrintPage(
                      invoiceType: 'purchase',
                      invoiceId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                ],
              ),
            ],
          ),
          GoRoute(
            path: '/cash',
            builder: (context, state) => const CashAccountsPage(),
            routes: [
              GoRoute(
                path: ':id',
                builder: (context, state) => CashAccountDetailsPage(
                  accountId: int.parse(state.pathParameters['id']!),
                  initialAccount: state.extra is CashAccountEntity
                      ? state.extra as CashAccountEntity
                      : null,
                ),
              ),
            ],
          ),
          GoRoute(
            path: '/suppliers',
            builder: (context, state) => const SuppliersPage(),
            routes: [
              GoRoute(
                path: 'new',
                builder: (context, state) => const SupplierFormPage(),
              ),
              GoRoute(
                path: ':id',
                builder: (context, state) => SupplierDetailsPage(
                  supplierId: int.parse(state.pathParameters['id']!),
                ),
                routes: [
                  GoRoute(
                    path: 'edit',
                    builder: (context, state) => SupplierFormPage(
                      supplierId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                ],
              ),
            ],
          ),
          GoRoute(
            path: '/employees',
            builder: (context, state) => const EmployeesPage(),
            routes: [
              GoRoute(
                path: 'new',
                builder: (context, state) => const EmployeeFormPage(),
              ),
              GoRoute(
                path: ':id',
                builder: (context, state) => EmployeeDetailsPage(
                  employeeId: int.parse(state.pathParameters['id']!),
                ),
                routes: [
                  GoRoute(
                    path: 'edit',
                    builder: (context, state) => EmployeeFormPage(
                      employeeId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                  GoRoute(
                    path: 'payment',
                    builder: (context, state) => EmployeePaymentPage(
                      employeeId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                  GoRoute(
                    path: 'raise',
                    builder: (context, state) => EmployeeRaisePage(
                      employeeId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                ],
              ),
            ],
          ),
          GoRoute(
            path: '/settings',
            builder: (context, state) => const SettingsPage(),
            routes: [
              GoRoute(
                path: 'users/new',
                builder: (context, state) => const ManagedUserFormPage(),
              ),
              GoRoute(
                path: 'users/:id/edit',
                builder: (context, state) => ManagedUserFormPage(
                  userId: int.parse(state.pathParameters['id']!),
                ),
              ),
            ],
          ),
          GoRoute(path: '/logs', builder: (context, state) => const LogsPage()),
          GoRoute(path: '/chat', builder: (context, state) => const ChatPage()),
          GoRoute(
            path: '/expenses',
            builder: (context, state) => const ExpensesPage(),
            routes: [
              GoRoute(
                path: 'new',
                builder: (context, state) => const ExpenseFormPage(),
              ),
              GoRoute(
                path: ':id',
                builder: (context, state) => ExpenseDetailsPage(
                  expenseId: int.parse(state.pathParameters['id']!),
                ),
                routes: [
                  GoRoute(
                    path: 'edit',
                    builder: (context, state) => ExpenseFormPage(
                      expenseId: int.parse(state.pathParameters['id']!),
                    ),
                  ),
                ],
              ),
            ],
          ),
          GoRoute(
            path: '/reports',
            builder: (context, state) => const ReportsPage(),
            routes: [
              GoRoute(
                path: ':key',
                builder: (context, state) =>
                    ReportDetailsPage(reportKey: state.pathParameters['key']!),
              ),
            ],
          ),
          GoRoute(
            path: '/sync',
            builder: (context, state) => const SyncCenterPage(),
          ),
          GoRoute(
            path: '/profile',
            builder: (context, state) => const ProfilePage(),
          ),
          GoRoute(
            path: '/subscription',
            builder: (context, state) => const SubscriptionInfoPage(),
          ),
        ],
      ),
    ],
  );
});
