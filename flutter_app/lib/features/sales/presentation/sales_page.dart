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
import '../sales_repository.dart';

class SalesPage extends ConsumerStatefulWidget {
  const SalesPage({super.key});

  @override
  ConsumerState<SalesPage> createState() => _SalesPageState();
}

class _SalesPageState extends ConsumerState<SalesPage> {
  final _searchController = TextEditingController();
  late Future<PaginatedList<SaleEntity>> _future;
  _SalesFilter _filter = _SalesFilter.all;

  @override
  void initState() {
    super.initState();
    _future = canViewSales(ref.read(authControllerProvider).user)
        ? ref.read(salesRepositoryProvider).fetchSales()
        : Future.error(StateError('ليس لديك صلاحية لعرض المبيعات.'));
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  void _load([String search = '']) {
    setState(() {
      _future = ref.read(salesRepositoryProvider).fetchSales(search: search);
    });
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    final syncState = ref.watch(syncControllerProvider);
    final currentUser = auth.user;
    if (!canViewSales(currentUser)) {
      return const ForbiddenView(message: 'صلاحياتك لا تسمح بعرض المبيعات.');
    }

    return FutureBuilder<PaginatedList<SaleEntity>>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل المبيعات...');
        }
        if (snapshot.hasError) {
          return ErrorView(message: snapshot.error.toString(), onRetry: _load);
        }

        final result = snapshot.data!;
        final totalAmount = result.items.fold<double>(
          0,
          (sum, sale) => sum + sale.amount,
        );
        final totalPaid = result.items.fold<double>(
          0,
          (sum, sale) => sum + sale.amountPaid,
        );
        final queuedSales = syncState.queuedSales;
        final canEdit = canEditSales(currentUser);
        final canCreate = canCreateSales(currentUser);
        final sales = result.items
            .where((sale) => _matchesSaleFilter(sale, _filter))
            .toList();
        final dueAmount = sales.fold<double>(
          0,
          (sum, sale) => sum + (sale.amount - sale.amountPaid),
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
                title: 'المبيعات',
                subtitle:
                    'متابعة فواتير البيع، المبالغ المدفوعة، والعملاء المرتبطين بكل فاتورة.',
                icon: Icons.receipt_long_rounded,
                startColor: const Color(0xFF7B4E24),
                endColor: const Color(0xFFD58B28),
                stats: [
                  IntroStat('عدد الفواتير', formatCompactNumber(result.total)),
                  IntroStat('إجمالي المبيعات', formatCurrency(totalAmount)),
                  IntroStat('المدفوع', formatCurrency(totalPaid)),
                ],
              ),
              const SizedBox(height: 16),
              SearchField(
                controller: _searchController,
                hint: 'ابحث باسم العميل أو المنتج',
                onSubmitted: _load,
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 10,
                runSpacing: 10,
                children: [
                  ChoiceChip(
                    label: const Text('الكل'),
                    selected: _filter == _SalesFilter.all,
                    onSelected: (_) =>
                        setState(() => _filter = _SalesFilter.all),
                  ),
                  ChoiceChip(
                    label: const Text('غير مدفوعة'),
                    selected: _filter == _SalesFilter.pending,
                    onSelected: (_) =>
                        setState(() => _filter = _SalesFilter.pending),
                  ),
                  ChoiceChip(
                    label: const Text('سداد جزئي'),
                    selected: _filter == _SalesFilter.partial,
                    onSelected: (_) =>
                        setState(() => _filter = _SalesFilter.partial),
                  ),
                  ChoiceChip(
                    label: const Text('مدفوعة'),
                    selected: _filter == _SalesFilter.paid,
                    onSelected: (_) => setState(() => _filter = _SalesFilter.paid),
                  ),
                ],
              ),
              const SizedBox(height: 12),
              if (canCreate)
                FilledButton.icon(
                  onPressed: () => context.push('/sales/new'),
                  icon: const Icon(Icons.add_rounded),
                  label: const Text('إضافة فاتورة بيع'),
                ),
              if (syncState.pendingSalesCount > 0 ||
                  syncState.conflictSalesCount > 0) ...[
                const SizedBox(height: 16),
                SectionCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        syncState.syncing
                            ? 'جاري المزامنة...'
                            : 'حالة المزامنة',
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
                                'بانتظار الرفع ${formatCompactNumber(syncState.pendingSalesCount)}',
                            color: const Color(0xFF5A6F8C),
                          ),
                          if (syncState.conflictSalesCount > 0)
                            SoftBadge(
                              label:
                                  'تعارضات ${formatCompactNumber(syncState.conflictSalesCount)}',
                              color: const Color(0xFFB55D4C),
                            ),
                        ],
                      ),
                      if ((syncState.lastMessage ?? '').isNotEmpty) ...[
                        const SizedBox(height: 10),
                        Text(
                          syncState.lastMessage!,
                          style: Theme.of(context).textTheme.bodySmall
                              ?.copyWith(color: const Color(0xFF61706F)),
                        ),
                      ],
                    ],
                  ),
                ),
              ],
              const SizedBox(height: 16),
              if (sales.isNotEmpty)
                SectionCard(
                  child: Row(
                    children: [
                      Expanded(
                        child: MetricTile(
                          title: 'الفواتير المعروضة',
                          value: formatCompactNumber(sales.length),
                          color: const Color(0xFF7B4E24),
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
              if (sales.isNotEmpty) const SizedBox(height: 16),
              if (queuedSales.isNotEmpty) ...[
                Text(
                  'فواتير محلية بانتظار المزامنة',
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: 12),
                for (final sale in queuedSales) ...[
                  _QueuedSaleCard(sale: sale),
                  const SizedBox(height: 12),
                ],
              ],
              if (sales.isEmpty && queuedSales.isEmpty)
                const SectionCard(
                  child: EmptyView(message: 'لا توجد فواتير مطابقة للفلاتر.'),
                )
              else
                for (final sale in sales) ...[
                  _SaleCard(
                    sale: sale,
                    canEdit: canEdit,
                    onEdit: canEdit
                        ? () async {
                            await context.push('/sales/${sale.id}/edit');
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

  bool _matchesSaleFilter(SaleEntity sale, _SalesFilter filter) {
    final status = sale.status.trim().toLowerCase();
    final due = sale.amount - sale.amountPaid;

    switch (filter) {
      case _SalesFilter.all:
        return true;
      case _SalesFilter.pending:
        return due > 0.01 && (status.contains('pending') || status.contains('غير'));
      case _SalesFilter.partial:
        return due > 0.01 &&
            (status.contains('partial') || status.contains('جزئي'));
      case _SalesFilter.paid:
        return due <= 0.01 || status.contains('paid') || status.contains('مدفوع');
    }
  }
}

class _QueuedSaleCard extends StatelessWidget {
  const _QueuedSaleCard({required this.sale});

  final QueuedSyncOperation sale;

  @override
  Widget build(BuildContext context) {
    final badgeColor = sale.isConflict
        ? const Color(0xFFB55D4C)
        : const Color(0xFF5A6F8C);
    final badgeLabel = sale.isConflict ? 'تحتاج مراجعة' : 'بانتظار المزامنة';

    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: sale.isConflict
            ? const Color(0xFFFFF4EF)
            : const Color(0xFFF4F8FB),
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
                  sale.title.isNotEmpty ? sale.title : 'عميل محلي',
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
            'فاتورة محلية • ${sale.operationDate}',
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
                label: 'الإجمالي ${formatCurrency(sale.totalAmount)}',
                color: const Color(0xFF1B6D60),
              ),
              SoftBadge(
                label: 'عدد البنود ${formatCompactNumber(sale.itemCount)}',
                color: const Color(0xFF5A6F8C),
              ),
            ],
          ),
          if ((sale.lastError ?? '').isNotEmpty) ...[
            const SizedBox(height: 10),
            Text(
              sale.lastError!,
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

class _SaleCard extends StatelessWidget {
  const _SaleCard({
    required this.sale,
    required this.canEdit,
    this.onEdit,
  });

  final SaleEntity sale;
  final bool canEdit;
  final Future<void> Function()? onEdit;

  @override
  Widget build(BuildContext context) {
    final due = sale.amount - sale.amountPaid;
    final paidRatio = sale.amount <= 0
        ? 0.0
        : (sale.amountPaid / sale.amount).clamp(0.0, 1.0);

    return InkWell(
      borderRadius: BorderRadius.circular(28),
      onTap: () => context.push('/sales/${sale.id}'),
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
                    sale.clientName.isNotEmpty
                        ? sale.clientName
                        : 'عميل غير محدد',
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                SoftBadge(
                  label: sale.status.isEmpty ? 'غير محدد' : sale.status,
                ),
              ],
            ),
            const SizedBox(height: 8),
            Text(
              'فاتورة #${sale.id} • ${sale.saleDate}',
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
                  label: 'الإجمالي ${formatCurrency(sale.amount)}',
                  color: const Color(0xFF1B6D60),
                ),
                SoftBadge(
                  label: 'المدفوع ${formatCurrency(sale.amountPaid)}',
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
                  'نسبة التحصيل',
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

enum _SalesFilter {
  all,
  pending,
  partial,
  paid,
}
