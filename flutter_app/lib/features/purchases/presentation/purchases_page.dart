import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/offline/offline_models.dart';
import '../../../shared/sync/sync_controller.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../purchases_repository.dart';

class PurchasesPage extends ConsumerStatefulWidget {
  const PurchasesPage({super.key});

  @override
  ConsumerState<PurchasesPage> createState() => _PurchasesPageState();
}

class _PurchasesPageState extends ConsumerState<PurchasesPage> {
  final _searchController = TextEditingController();
  late Future<PaginatedList<PurchaseEntity>> _future;
  _PurchasesFilter _filter = _PurchasesFilter.all;

  @override
  void initState() {
    super.initState();
    _future = canViewPurchases(ref.read(authControllerProvider).user)
        ? ref.read(purchasesRepositoryProvider).fetchPurchases()
        : Future.error(StateError('ليس لديك صلاحية لعرض المشتريات.'));
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  void _load([String search = '']) {
    setState(() {
      _future = ref
          .read(purchasesRepositoryProvider)
          .fetchPurchases(search: search);
    });
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    final syncState = ref.watch(syncControllerProvider);
    final currentUser = auth.user;
    if (!canViewPurchases(currentUser)) {
      return const ForbiddenView(message: 'صلاحياتك لا تسمح بعرض المشتريات.');
    }

    return FutureBuilder<PaginatedList<PurchaseEntity>>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل المشتريات...');
        }
        if (snapshot.hasError) {
          return ErrorView(message: snapshot.error.toString(), onRetry: _load);
        }

        final result = snapshot.data!;
        final totalAmount = result.items.fold<double>(
          0,
          (sum, purchase) => sum + purchase.totalAmount,
        );
        final totalPaid = result.items.fold<double>(
          0,
          (sum, purchase) => sum + purchase.amountPaid,
        );
        final queuedPurchases = syncState.queuedPurchases;
        final canEdit = canEditPurchases(currentUser);
        final canCreate = canCreatePurchases(currentUser);
        final purchases = result.items
            .where((purchase) => _matchesPurchaseFilter(purchase, _filter))
            .toList();
        final dueAmount = purchases.fold<double>(
          0,
          (sum, purchase) => sum + (purchase.totalAmount - purchase.amountPaid),
        );

        return RefreshIndicator(
          onRefresh: () async {
            await ref.read(syncControllerProvider.notifier).syncNow();
            _load(_searchController.text.trim());
          },
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'المشتريات',
                subtitle:
                    'مراجعة فواتير الشراء، الموردين، وحالة السداد في مكان واحد.',
                icon: Icons.shopping_cart_checkout_rounded,
                startColor: const Color(0xFF6B4A7A),
                endColor: const Color(0xFF8C6BB1),
                stats: [
                  IntroStat('عدد الفواتير', formatCompactNumber(result.total)),
                  IntroStat('إجمالي المشتريات', formatCurrency(totalAmount)),
                  IntroStat('المدفوع', formatCurrency(totalPaid)),
                ],
              ),
              const SizedBox(height: 16),
              SearchField(
                controller: _searchController,
                hint: 'ابحث برقم الفاتورة أو المورد',
                onSubmitted: _load,
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 10,
                runSpacing: 10,
                children: [
                  ChoiceChip(
                    label: const Text('الكل'),
                    selected: _filter == _PurchasesFilter.all,
                    onSelected: (_) =>
                        setState(() => _filter = _PurchasesFilter.all),
                  ),
                  ChoiceChip(
                    label: const Text('معلقة'),
                    selected: _filter == _PurchasesFilter.pending,
                    onSelected: (_) =>
                        setState(() => _filter = _PurchasesFilter.pending),
                  ),
                  ChoiceChip(
                    label: const Text('سداد جزئي'),
                    selected: _filter == _PurchasesFilter.partial,
                    onSelected: (_) =>
                        setState(() => _filter = _PurchasesFilter.partial),
                  ),
                  ChoiceChip(
                    label: const Text('مدفوعة'),
                    selected: _filter == _PurchasesFilter.paid,
                    onSelected: (_) =>
                        setState(() => _filter = _PurchasesFilter.paid),
                  ),
                ],
              ),
              const SizedBox(height: 12),
              if (canCreate)
                FilledButton.icon(
                  onPressed: () => context.push('/purchases/new'),
                  icon: const Icon(Icons.add_rounded),
                  label: const Text('إضافة فاتورة شراء'),
                ),
              if (syncState.pendingPurchasesCount > 0 ||
                  syncState.conflictPurchasesCount > 0) ...[
                const SizedBox(height: 16),
                SectionCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        syncState.syncing
                            ? 'جاري المزامنة...'
                            : 'حالة مزامنة المشتريات',
                        style: Theme.of(context).textTheme.titleMedium
                            ?.copyWith(fontWeight: FontWeight.w700),
                      ),
                      const SizedBox(height: 12),
                      Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: [
                          FilledButton.tonal(
                            onPressed: syncState.syncing
                                ? null
                                : () => ref
                                      .read(syncControllerProvider.notifier)
                                      .syncNow(),
                            child: const Text('مزامنة الآن'),
                          ),
                          OutlinedButton(
                            onPressed: () => context.push('/sync'),
                            child: const Text('إدارة المزامنة'),
                          ),
                        ],
                      ),
                      const SizedBox(height: 12),
                      Wrap(
                        spacing: 10,
                        runSpacing: 10,
                        children: [
                          SoftBadge(
                            label:
                                'بانتظار الرفع ${formatCompactNumber(syncState.pendingPurchasesCount)}',
                            color: const Color(0xFF5A6F8C),
                          ),
                          if (syncState.conflictPurchasesCount > 0)
                            SoftBadge(
                              label:
                                  'تعارضات ${formatCompactNumber(syncState.conflictPurchasesCount)}',
                              color: const Color(0xFFB55D4C),
                            ),
                        ],
                      ),
                    ],
                  ),
                ),
              ],
              const SizedBox(height: 16),
              if (purchases.isNotEmpty)
                SectionCard(
                  child: Row(
                    children: [
                      Expanded(
                        child: MetricTile(
                          title: 'الفواتير المعروضة',
                          value: formatCompactNumber(purchases.length),
                          color: const Color(0xFF6B4A7A),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: MetricTile(
                          title: 'المتبقي',
                          value: formatCurrency(dueAmount),
                          color: AppColors.danger,
                        ),
                      ),
                    ],
                  ),
                ),
              if (purchases.isNotEmpty) const SizedBox(height: 16),
              if (queuedPurchases.isNotEmpty) ...[
                Text(
                  'فواتير شراء محلية بانتظار المزامنة',
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: 12),
                for (final purchase in queuedPurchases) ...[
                  _QueuedPurchaseCard(purchase: purchase),
                  const SizedBox(height: 12),
                ],
              ],
              if (purchases.isEmpty && queuedPurchases.isEmpty)
                const SectionCard(
                  child: EmptyView(message: 'لا توجد فواتير مطابقة للفلاتر.'),
                )
              else
                for (final purchase in purchases) ...[
                  _PurchaseCard(
                    purchase: purchase,
                    canEdit: canEdit,
                    onEdit: canEdit
                        ? () async {
                            await context.push('/purchases/${purchase.id}/edit');
                            if (!mounted) {
                              return;
                            }
                            _load(_searchController.text.trim());
                          }
                        : null,
                  ),
                  const SizedBox(height: 12),
                ],
            ],
          ),
        );
      },
    );
  }

  bool _matchesPurchaseFilter(
    PurchaseEntity purchase,
    _PurchasesFilter filter,
  ) {
    final status = purchase.paymentStatus.trim().toLowerCase();
    final due = purchase.totalAmount - purchase.amountPaid;

    switch (filter) {
      case _PurchasesFilter.all:
        return true;
      case _PurchasesFilter.pending:
        return due > 0.01 &&
            (status.contains('pending') || status.contains('معلق'));
      case _PurchasesFilter.partial:
        return due > 0.01 &&
            (status.contains('partial') || status.contains('جزئي'));
      case _PurchasesFilter.paid:
        return due <= 0.01 || status.contains('paid') || status.contains('مدفوع');
    }
  }
}

class _QueuedPurchaseCard extends StatelessWidget {
  const _QueuedPurchaseCard({required this.purchase});

  final QueuedSyncOperation purchase;

  @override
  Widget build(BuildContext context) {
    final badgeColor = purchase.isConflict
        ? const Color(0xFFB55D4C)
        : const Color(0xFF5A6F8C);
    final badgeLabel = purchase.isConflict
        ? 'تحتاج مراجعة'
        : 'بانتظار المزامنة';

    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: purchase.isConflict
            ? const Color(0xFFFFF4EF)
            : const Color(0xFFF6F2FB),
        borderRadius: BorderRadius.circular(28),
        border: Border.all(color: const Color(0x12000000)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  purchase.title,
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
              SoftBadge(label: badgeLabel, color: badgeColor),
            ],
          ),
          const SizedBox(height: 8),
          Text(
            'شراء محلي • ${purchase.operationDate}',
            style: Theme.of(
              context,
            ).textTheme.bodySmall?.copyWith(color: const Color(0xFF61706F)),
          ),
          const SizedBox(height: 12),
          Wrap(
            spacing: 10,
            runSpacing: 10,
            children: [
              SoftBadge(
                label: 'الإجمالي ${formatCurrency(purchase.totalAmount)}',
                color: const Color(0xFF6B4A7A),
              ),
              SoftBadge(
                label: 'عدد البنود ${formatCompactNumber(purchase.itemCount)}',
                color: const Color(0xFF5A6F8C),
              ),
            ],
          ),
          if ((purchase.lastError ?? '').isNotEmpty) ...[
            const SizedBox(height: 10),
            Text(
              purchase.lastError!,
              style: Theme.of(
                context,
              ).textTheme.bodySmall?.copyWith(color: const Color(0xFF8A4E23)),
            ),
          ],
        ],
      ),
    );
  }
}

class _PurchaseCard extends StatelessWidget {
  const _PurchaseCard({
    required this.purchase,
    required this.canEdit,
    this.onEdit,
  });

  final PurchaseEntity purchase;
  final bool canEdit;
  final Future<void> Function()? onEdit;

  @override
  Widget build(BuildContext context) {
    final due = purchase.totalAmount - purchase.amountPaid;
    final paidRatio = purchase.totalAmount <= 0
        ? 0.0
        : (purchase.amountPaid / purchase.totalAmount).clamp(0.0, 1.0);

    return InkWell(
      borderRadius: BorderRadius.circular(28),
      onTap: () => context.push('/purchases/${purchase.id}'),
      child: Container(
        padding: const EdgeInsets.all(18),
        decoration: BoxDecoration(
          color: Colors.white,
          borderRadius: BorderRadius.circular(28),
          boxShadow: const [
            BoxShadow(
              color: Color(0x12000000),
              blurRadius: 18,
              offset: Offset(0, 10),
            ),
          ],
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    purchase.supplierName.isNotEmpty
                        ? purchase.supplierName
                        : 'مورد غير محدد',
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                SoftBadge(
                  label: purchase.paymentStatus.isEmpty
                      ? 'غير محدد'
                      : purchase.paymentStatus,
                  color: const Color(0xFF6B4A7A),
                ),
              ],
            ),
            const SizedBox(height: 8),
            Text(
              '${purchase.orderNumber} • ${purchase.orderDate}',
              style: Theme.of(
                context,
              ).textTheme.bodySmall?.copyWith(color: const Color(0xFF61706F)),
            ),
            const SizedBox(height: 14),
            Wrap(
              spacing: 10,
              runSpacing: 10,
              children: [
                SoftBadge(
                  label: 'الإجمالي ${formatCurrency(purchase.totalAmount)}',
                  color: const Color(0xFF6B4A7A),
                ),
                SoftBadge(
                  label: 'المدفوع ${formatCurrency(purchase.amountPaid)}',
                  color: const Color(0xFF5A6F8C),
                ),
                SoftBadge(
                  label: 'المتبقي ${formatCurrency(due)}',
                  color: const Color(0xFFB55D4C),
                ),
              ],
            ),
            const SizedBox(height: 12),
            Row(
              children: [
                Text(
                  'نسبة السداد',
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: AppColors.inkMuted,
                  ),
                ),
                const Spacer(),
                Text(
                  '${(paidRatio * 100).toStringAsFixed(0)}%',
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    fontWeight: FontWeight.w700,
                    color: AppColors.ink,
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            ClipRRect(
              borderRadius: BorderRadius.circular(999),
              child: LinearProgressIndicator(
                minHeight: 8,
                value: paidRatio,
                backgroundColor: const Color(0xFFE8EFEA),
                valueColor: AlwaysStoppedAnimation<Color>(
                  due > 0.01 ? AppColors.warning : AppColors.success,
                ),
              ),
            ),
            if (canEdit) ...[
              const SizedBox(height: 14),
              Align(
                alignment: Alignment.centerRight,
                child: OutlinedButton.icon(
                  onPressed: onEdit,
                  icon: const Icon(Icons.edit_rounded),
                  label: const Text('تعديل'),
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

enum _PurchasesFilter {
  all,
  pending,
  partial,
  paid,
}
