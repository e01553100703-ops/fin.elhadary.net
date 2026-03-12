import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/server/server_capabilities.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../purchases_repository.dart';

class PurchaseDetailsPage extends ConsumerStatefulWidget {
  const PurchaseDetailsPage({super.key, required this.purchaseId});

  final int purchaseId;

  @override
  ConsumerState<PurchaseDetailsPage> createState() =>
      _PurchaseDetailsPageState();
}

class _PurchaseDetailsPageState extends ConsumerState<PurchaseDetailsPage> {
  late Future<PurchaseEntity> _future;

  @override
  void initState() {
    super.initState();
    _future = canViewPurchases(ref.read(authControllerProvider).user)
        ? ref.read(purchasesRepositoryProvider).fetchPurchase(widget.purchaseId)
        : Future.error(StateError('ليس لديك صلاحية لعرض الفاتورة.'));
  }

  void _reload() {
    setState(() {
      _future = ref
          .read(purchasesRepositoryProvider)
          .fetchPurchase(widget.purchaseId);
    });
  }

  Future<void> _openEdit(PurchaseEntity purchase) async {
    await context.push('/purchases/${purchase.id}/edit');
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
    if (!canViewPurchases(auth.user)) {
      return const ForbiddenView(
        message: 'صلاحياتك لا تسمح بعرض تفاصيل فاتورة الشراء.',
      );
    }

    return FutureBuilder<PurchaseEntity>(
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

        final purchase = snapshot.data!;
        final user = auth.user;
        final canEdit = canEditPurchases(user);
        final canPrint =
            capabilities.supports(ServerFeature.invoicePrint) &&
            canPrintPurchase(user, purchase);
        final outstanding = (purchase.totalAmount - purchase.amountPaid)
            .clamp(0.0, purchase.totalAmount)
            .toDouble();
        final paidRatio = purchase.totalAmount <= 0
            ? 0.0
            : (purchase.amountPaid / purchase.totalAmount)
                  .clamp(0.0, 1.0)
                  .toDouble();
        final averageItemValue = purchase.items.isEmpty
            ? 0.0
            : purchase.totalAmount / purchase.items.length;

        return ListView(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
          children: [
            PageIntroCard(
              title: 'فاتورة شراء ${purchase.orderNumber}',
              subtitle:
                  'بيانات المورد، المبالغ المدفوعة، والبنود الداخلة للمخزن.',
              icon: Icons.shopping_cart_checkout_rounded,
              startColor: const Color(0xFF6B4A7A),
              endColor: const Color(0xFF8C6BB1),
              action: Wrap(
                spacing: 6,
                children: [
                  if (canEdit)
                    IconButton(
                      onPressed: () => _openEdit(purchase),
                      icon: const Icon(Icons.edit_rounded, color: Colors.white),
                    ),
                  if (canPrint)
                    IconButton(
                      onPressed: () =>
                          context.push('/purchases/${purchase.id}/print'),
                      icon: const Icon(
                        Icons.print_rounded,
                        color: Colors.white,
                      ),
                    ),
                ],
              ),
              stats: [
                IntroStat('الإجمالي', formatCurrency(purchase.totalAmount)),
                IntroStat('المدفوع', formatCurrency(purchase.amountPaid)),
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
                        title: 'نسبة السداد',
                        value:
                            '${formatCompactNumber((paidRatio * 100).round())}٪',
                        subtitle:
                            'تم سداد ${formatCurrency(purchase.amountPaid)} من أصل ${formatCurrency(purchase.totalAmount)}',
                        progress: paidRatio,
                        icon: Icons.payments_rounded,
                        color: AppColors.brandPrimary,
                      ),
                    ),
                    SizedBox(
                      width: cardWidth,
                      child: ProgressInsightCard(
                        title: 'المتبقي للمورد',
                        value: formatCurrency(outstanding),
                        subtitle:
                            'متوسط قيمة البند ${formatCurrency(averageItemValue)}',
                        progress: purchase.totalAmount <= 0
                            ? 0
                            : (outstanding / purchase.totalAmount).clamp(
                                0.0,
                                1.0,
                              ),
                        icon: Icons.inventory_2_rounded,
                        color: outstanding > 0.01
                            ? AppColors.warning
                            : AppColors.success,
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
                        'بيانات المورد والمخزن والتشغيل المالي لهذه الفاتورة.',
                    trailing: SoftBadge(
                      label: purchase.paymentStatus.isEmpty
                          ? 'غير محدد'
                          : purchase.paymentStatus,
                      color: outstanding > 0.01
                          ? AppColors.warning
                          : AppColors.success,
                    ),
                  ),
                  const SizedBox(height: 10),
                  InfoRow(label: 'المورد', value: purchase.supplierName),
                  InfoRow(label: 'المخزن', value: purchase.warehouseName),
                  InfoRow(label: 'المستخدم', value: purchase.userName),
                  InfoRow(label: 'التاريخ', value: purchase.orderDate),
                  InfoRow(label: 'الاستحقاق', value: purchase.dueDate),
                  InfoRow(
                    label: 'عدد البنود',
                    value: formatCompactNumber(purchase.items.length),
                  ),
                  InfoRow(
                    label: 'حالة السداد',
                    value: outstanding > 0.01 ? 'يوجد متبقي' : 'مسددة بالكامل',
                  ),
                ],
              ),
            ),
            if (purchase.notes.trim().isNotEmpty) ...[
              const SizedBox(height: 16),
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const SectionHeader(
                      title: 'ملاحظات الفاتورة',
                      subtitle: 'ملحوظات مرتبطة بعملية الشراء أو التوريد.',
                    ),
                    const SizedBox(height: 12),
                    Container(
                      width: double.infinity,
                      padding: const EdgeInsets.all(16),
                      decoration: BoxDecoration(
                        color: const Color(0xFFF1ECF7),
                        borderRadius: BorderRadius.circular(18),
                      ),
                      child: Text(
                        purchase.notes,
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
                onPressed: () => _openEdit(purchase),
                icon: const Icon(Icons.edit_rounded),
                label: const Text('تعديل الفاتورة'),
              ),
            ],
            const SizedBox(height: 16),
            SectionHeader(
              title: 'بنود الفاتورة',
              subtitle: 'الأصناف الواردة والكميات والتكلفة الإجمالية لكل بند.',
              trailing: SoftBadge(
                label: '${formatCompactNumber(purchase.items.length)} بند',
                color: AppColors.info,
              ),
            ),
            const SizedBox(height: 12),
            for (var index = 0; index < purchase.items.length; index++) ...[
              _PurchaseLineCard(item: purchase.items[index], index: index + 1),
              const SizedBox(height: 12),
            ],
          ],
        );
      },
    );
  }
}

class _PurchaseLineCard extends StatelessWidget {
  const _PurchaseLineCard({required this.item, required this.index});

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
                  color: const Color(0xFF6B4A7A).withValues(alpha: 0.1),
                  borderRadius: BorderRadius.circular(16),
                ),
                alignment: Alignment.center,
                child: Text(
                  formatCompactNumber(index),
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(
                    color: const Color(0xFF6B4A7A),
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
                color: const Color(0xFF6B4A7A),
              ),
              SoftBadge(
                label: 'التكلفة ${formatCurrency(item.unitPrice)}',
                color: AppColors.info,
              ),
              SoftBadge(
                label: item.description.trim().isEmpty
                    ? 'بدون وصف إضافي'
                    : 'يوجد وصف',
                color: item.description.trim().isEmpty
                    ? AppColors.brandSecondary
                    : AppColors.success,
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
