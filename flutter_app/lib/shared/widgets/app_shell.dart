import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../features/auth/auth_controller.dart';
import '../auth/permission_utils.dart';
import '../theme/app_tokens.dart';

class AppShell extends ConsumerWidget {
  const AppShell({super.key, required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(authControllerProvider).user;
    final location = GoRouterState.of(context).uri.toString();
    final destinations = <_ShellDestination>[
      _ShellDestination(
        '/dashboard',
        Icons.space_dashboard_rounded,
        'الرئيسية',
        prefixes: ['/dashboard', '/reports', '/cash'],
      ),
      if (canManageClients(user))
        _ShellDestination(
          '/clients',
          Icons.groups_rounded,
          'العملاء',
          prefixes: ['/clients'],
        ),
      if (canManageInventory(user))
        _ShellDestination(
          '/products',
          Icons.inventory_2_rounded,
          'المنتجات',
          prefixes: ['/products'],
        ),
      if (canViewSales(user) || canCreateSales(user))
        _ShellDestination(
          canViewSales(user) ? '/sales' : '/sales/new',
          Icons.receipt_long_rounded,
          'المبيعات',
          prefixes: ['/sales'],
        ),
      if (canViewPurchases(user) || canCreatePurchases(user))
        _ShellDestination(
          canViewPurchases(user) ? '/purchases' : '/purchases/new',
          Icons.shopping_cart_checkout_rounded,
          'المشتريات',
          prefixes: ['/purchases'],
        ),
      _ShellDestination(
        '/profile',
        Icons.account_circle_rounded,
        'الحساب',
        prefixes: [
          '/profile',
          '/sync',
          '/chat',
          '/suppliers',
          '/expenses',
          '/employees',
          '/settings',
          '/logs',
        ],
      ),
    ];
    final currentIndex = destinations.indexWhere(
      (item) => item.matches(location),
    );

    return Scaffold(
      body: SafeArea(
        child: Container(
          decoration: const BoxDecoration(
            gradient: LinearGradient(
              colors: [AppColors.bgTop, AppColors.bgBottom],
              begin: Alignment.topCenter,
              end: Alignment.bottomCenter,
            ),
          ),
          child: child,
        ),
      ),
      bottomNavigationBar: NavigationBar(
        selectedIndex: currentIndex >= 0 ? currentIndex : 0,
        onDestinationSelected: (index) => context.go(destinations[index].path),
        destinations: [
          for (final item in destinations)
            NavigationDestination(icon: Icon(item.icon), label: item.label),
        ],
      ),
    );
  }
}

class _ShellDestination {
  const _ShellDestination(this.path, this.icon, this.label, {this.prefixes = const []});

  final String path;
  final IconData icon;
  final String label;
  final List<String> prefixes;

  bool matches(String location) {
    for (final prefix in prefixes) {
      if (location.startsWith(prefix)) {
        return true;
      }
    }
    return false;
  }
}
