import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/server/server_capabilities.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../sales_repository.dart';

class SaleDetailsPage extends ConsumerStatefulWidget {
  const SaleDetailsPage({super.key, required this.saleId});

  final int saleId;

  @override
  ConsumerState<SaleDetailsPage> createState() => _SaleDetailsPageState();
}

class _SaleDetailsPageState extends ConsumerState<SaleDetailsPage> {
  late Future<SaleEntity> _future;

  @override
  void initState() {
    super.initState();
    _future = canViewSales(ref.read(authControllerProvider).user)
        ? ref.read(salesRepositoryProvider).fetchSale(widget.saleId)
        : Future.error(StateError('ليس لديك صلاحية لعرض الفاتورة.'));
  }

  void _reload() {
    setState(() {
      _future = ref.read(salesRepositoryProvider).fetchSale(widget.saleId);
    });
  }

  Future<void> _openEdit(SaleEntity sale) async {
    await context.push('/sales/${sale.id}/edit');
    if (!mounted) {
      return;
    }
    _reload();
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    final capabilities = ref
        .watch(serverCapabilitiesProvider)
        .maybeWhen(data: (value) => value, orElse: ServerCapabilities.all);
    if (!canViewSales(auth.user)) {
      return const ForbiddenView(
        message: 'صلاحياتك لا تسمح بعرض تفاصيل فاتورة البيع.',
      );
    }

    return FutureBuilder<SaleEntity>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل الفاتورة...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final sale = snapshot.data!;
        final user = auth.user;
        final canEdit = canEditSales(user);
        final canPrint =
            capabilities.supports(ServerFeature.invoicePrint) &&
            canPrintSale(user, sale);
        final outstanding = (sale.amount - sale.amountPaid)
            .clamp(0.0, sale.amount)
            .toDouble();
        final paidRatio = sale.amount <= 0
            ? 0.0
            : (sale.amountPaid / sale.amount).clamp(0.0, 1.0).toDouble();
        final averageItemValue = sale.items.isEmpty
            ? 0.0
            : sale.amount / sale.items.length;

        return ListView(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
          children: [
            PageIntroCard(
              title: 'فاتورة بيع #${sale.id}',
              subtitle: 'بيانات الفاتورة، العميل، والمبالغ المدفوعة والمتبقية.',
              icon: Icons.receipt_long_rounded,
              startColor: const Color(0xFF7B4E24),
              endColor: const Color(0xFFD58B28),
              action: Wrap(
                spacing: 6,
                children: [
                  if (canEdit)
                    IconButton(
                      onPressed: () => _openEdit(sale),
                      icon: const Icon(Icons.edit_rounded, color: Colors.white),
                    ),
                  if (canPrint)
                    IconButton(
                      onPressed: () => context.push('/sales/${sale.id}/print'),
                      icon: const Icon(
                        Icons.print_rounded,
                        color: Colors.white,
                      ),
                    ),
                ],
              ),
              stats: [
                IntroStat('الإجمالي', formatCurrency(sale.amount)),
                IntroStat('المدفوع', formatCurrency(sale.amountPaid)),
                IntroStat('المتبقي', formatCurrency(outstanding)),
              ],
            ),
            const SizedBox(height: 16),
            LayoutBuilder(
              builder: (context, constraints) {
                final compact = constraints.maxWidth < 760;
                final cardWidth = compact
                    ? constraints.maxWidth
                    : (constraints.maxWidth - 14) / 2;

                return Wrap(
                  spacing: 14,
                  runSpacing: 14,
                  children: [
                    SizedBox(
                      width: cardWidth,
                      child: ProgressInsightCard(
                        title: 'نسبة التحصيل',
                        value:
                            '${formatCompactNumber((paidRatio * 100).round())}٪',
                        subtitle:
                            'تم تحصيل ${formatCurrency(sale.amountPaid)} من أصل ${formatCurrency(sale.amount)}',
                        progress: paidRatio,
                        icon: Icons.trending_up_rounded,
                        color: AppColors.success,
                      ),
                    ),
                    SizedBox(
                      width: cardWidth,
                      child: ProgressInsightCard(
                        title: 'المتبقي للتحصيل',
                        value: formatCurrency(outstanding),
                        subtitle:
                            'متوسط قيمة البند ${formatCurrency(averageItemValue)}',
                        progress: sale.amount <= 0
                            ? 0
                            : (outstanding / sale.amount).clamp(0.0, 1.0),
                        icon: Icons.account_balance_wallet_rounded,
                        color: outstanding > 0.01
                            ? AppColors.warning
                            : AppColors.brandPrimary,
                      ),
                    ),
                  ],
                );
              },
            ),
            const SizedBox(height: 16),
            SectionCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  SectionHeader(
                    title: 'ملخص الفاتورة',
                    subtitle:
                        'هوية العميل، حالة السداد، والبيانات التشغيلية الأساسية.',
                    trailing: SoftBadge(
                      label: sale.status.isEmpty ? 'غير محدد' : sale.status,
                      color: outstanding > 0.01
                          ? AppColors.warning
                          : AppColors.success,
                    ),
                  ),
                  const SizedBox(height: 10),
                  InfoRow(label: 'العميل', value: sale.clientName),
                  InfoRow(label: 'المستخدم', value: sale.userName),
                  InfoRow(label: 'التاريخ', value: sale.saleDate),
                  InfoRow(
                    label: 'عدد البنود',
                    value: formatCompactNumber(sale.itemsCount),
                  ),
                  InfoRow(
                    label: 'حالة السداد',
                    value: outstanding > 0.01 ? 'يوجد متبقي' : 'مسددة بالكامل',
                  ),
                ],
              ),
            ),
            if (sale.notes.trim().isNotEmpty) ...[
              const SizedBox(height: 16),
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const SectionHeader(
                      title: 'ملاحظات الفاتورة',
                      subtitle: 'أي توضيحات إضافية مرتبطة بعملية البيع.',
                    ),
                    const SizedBox(height: 12),
                    Container(
                      width: double.infinity,
                      padding: const EdgeInsets.all(16),
                      decoration: BoxDecoration(
                        color: AppColors.bgTop.withValues(alpha: 0.75),
                        borderRadius: BorderRadius.circular(18),
                      ),
                      child: Text(
                        sale.notes,
                        style: Theme.of(context).textTheme.bodyLarge?.copyWith(
                          color: AppColors.ink,
                          height: 1.5,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ],
            if (canEdit) ...[
              const SizedBox(height: 16),
              FilledButton.tonalIcon(
                onPressed: () => _openEdit(sale),
                icon: const Icon(Icons.edit_rounded),
                label: const Text('تعديل الفاتورة'),
              ),
            ],
            const SizedBox(height: 16),
            SectionHeader(
              title: 'بنود الفاتورة',
              subtitle: 'تفصيل الأصناف والكميات والأسعار داخل الفاتورة.',
              trailing: SoftBadge(
                label: '${formatCompactNumber(sale.items.length)} بند',
                color: AppColors.info,
              ),
            ),
            const SizedBox(height: 12),
            for (var index = 0; index < sale.items.length; index++) ...[
              _SaleLineCard(item: sale.items[index], index: index + 1),
              const SizedBox(height: 12),
            ],
          ],
        );
      },
    );
  }
}

class _SaleLineCard extends StatelessWidget {
  const _SaleLineCard({required this.item, required this.index});

  final InvoiceItemEntity item;
  final int index;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: AppRadius.card,
        boxShadow: AppShadows.card,
        border: Border.all(color: AppColors.borderSoft),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                width: 46,
                height: 46,
                decoration: BoxDecoration(
                  color: AppColors.brandPrimary.withValues(alpha: 0.1),
                  borderRadius: BorderRadius.circular(16),
                ),
                alignment: Alignment.center,
                child: Text(
                  formatCompactNumber(index),
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(
                    color: AppColors.brandPrimary,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      item.productName,
                      style: Theme.of(context).textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w800,
                        color: AppColors.ink,
                      ),
                    ),
                    if (item.sku.trim().isNotEmpty) ...[
                      const SizedBox(height: 4),
                      Text(
                        'SKU: ${item.sku}',
                        style: Theme.of(context).textTheme.bodySmall?.copyWith(
                          color: AppColors.inkMuted,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              const SizedBox(width: 12),
              Column(
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  Text(
                    formatCurrency(item.lineTotal),
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w800,
                      color: AppColors.danger,
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    'إجمالي البند',
                    style: Theme.of(
                      context,
                    ).textTheme.bodySmall?.copyWith(color: AppColors.inkMuted),
                  ),
                ],
              ),
            ],
          ),
          const SizedBox(height: 14),
          Wrap(
            spacing: 10,
            runSpacing: 10,
            children: [
              SoftBadge(
                label: 'الكمية ${formatCompactNumber(item.quantity)}',
                color: AppColors.brandPrimary,
              ),
              SoftBadge(
                label: 'السعر ${formatCurrency(item.unitPrice)}',
                color: AppColors.success,
              ),
              SoftBadge(
                label:
                    'الوصف ${item.description.trim().isEmpty ? 'غير مضاف' : 'متوفر'}',
                color: item.description.trim().isEmpty
                    ? AppColors.info
                    : AppColors.brandSecondary,
              ),
            ],
          ),
          if (item.description.trim().isNotEmpty) ...[
            const SizedBox(height: 12),
            Text(
              item.description,
              style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                color: AppColors.inkMuted,
                height: 1.45,
              ),
            ),
          ],
        ],
      ),
    );
  }
}
