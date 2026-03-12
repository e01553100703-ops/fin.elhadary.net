import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../clients_repository.dart';

class ClientDetailsPage extends ConsumerStatefulWidget {
  const ClientDetailsPage({super.key, required this.clientId});

  final int clientId;

  @override
  ConsumerState<ClientDetailsPage> createState() => _ClientDetailsPageState();
}

class _ClientDetailsPageState extends ConsumerState<ClientDetailsPage> {
  late Future<ClientEntity> _future;

  @override
  void initState() {
    super.initState();
    _future = canManageClients(ref.read(authControllerProvider).user)
        ? ref.read(clientsRepositoryProvider).fetchClient(widget.clientId)
        : Future.error(StateError('ليس لديك صلاحية لعرض العميل.'));
  }

  void _reload() {
    setState(() {
      _future = ref
          .read(clientsRepositoryProvider)
          .fetchClient(widget.clientId);
    });
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    if (!canManageClients(user)) {
      return const ForbiddenView(
        message: 'صلاحياتك لا تسمح بعرض تفاصيل العميل.',
      );
    }

    return FutureBuilder<ClientEntity>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل بيانات العميل...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final client = snapshot.data!;
        final canOpenSales = canViewSales(user);
        final collectionRatio = client.totalSales <= 0
            ? 0.0
            : (client.totalPaidSales / client.totalSales)
                  .clamp(0.0, 1.0)
                  .toDouble();
        final averageSale = client.sales.isEmpty
            ? 0.0
            : client.totalSales / client.sales.length;

        return ListView(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
          children: [
            PageIntroCard(
              title: client.name,
              subtitle:
                  'تفاصيل العميل، بيانات التواصل، والحالة المالية المرتبطة به.',
              icon: Icons.person_pin_circle_rounded,
              startColor: const Color(0xFF0F5F52),
              endColor: const Color(0xFF2C8B78),
              action: IconButton(
                onPressed: () => context.push('/clients/${client.id}/edit'),
                icon: const Icon(Icons.edit_rounded, color: Colors.white),
              ),
              stats: [
                IntroStat('إجمالي المبيعات', formatCurrency(client.totalSales)),
                IntroStat('المدفوع', formatCurrency(client.totalPaidSales)),
                IntroStat('المتبقي', formatCurrency(client.outstanding)),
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
                            '${formatCompactNumber((collectionRatio * 100).round())}٪',
                        subtitle:
                            'تم تحصيل ${formatCurrency(client.totalPaidSales)} من أصل ${formatCurrency(client.totalSales)}',
                        progress: collectionRatio,
                        icon: Icons.account_balance_wallet_rounded,
                        color: client.outstanding > 0.01
                            ? AppColors.warning
                            : AppColors.success,
                      ),
                    ),
                    SizedBox(
                      width: cardWidth,
                      child: SectionCard(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            const SectionHeader(
                              title: 'ملخص العلاقة',
                              subtitle:
                                  'نظرة سريعة على نشاط العميل وسرعة تحصيل الفواتير.',
                            ),
                            const SizedBox(height: 12),
                            Wrap(
                              spacing: 10,
                              runSpacing: 10,
                              children: [
                                SoftBadge(
                                  label:
                                      '${formatCompactNumber(client.sales.length)} فاتورة',
                                  color: AppColors.info,
                                ),
                                SoftBadge(
                                  label:
                                      'متوسط الفاتورة ${formatCurrency(averageSale)}',
                                  color: AppColors.brandSecondary,
                                ),
                                SoftBadge(
                                  label: client.outstanding > 0.01
                                      ? 'يوجد متبقي مستحق'
                                      : 'الحساب متوازن',
                                  color: client.outstanding > 0.01
                                      ? AppColors.warning
                                      : AppColors.success,
                                ),
                              ],
                            ),
                          ],
                        ),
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
                  const SectionHeader(
                    title: 'بيانات التواصل',
                    subtitle:
                        'معلومات العميل الأساسية للوصول السريع والمتابعة.',
                  ),
                  const SizedBox(height: 10),
                  InfoRow(label: 'الهاتف', value: client.phone),
                  InfoRow(label: 'البريد', value: client.email),
                  InfoRow(label: 'العنوان', value: client.address),
                ],
              ),
            ),
            if (client.notes.trim().isNotEmpty) ...[
              const SizedBox(height: 16),
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const SectionHeader(
                      title: 'ملاحظات العميل',
                      subtitle: 'أي توضيحات أو تفاصيل محفوظة على الملف.',
                    ),
                    const SizedBox(height: 12),
                    Container(
                      width: double.infinity,
                      padding: const EdgeInsets.all(16),
                      decoration: BoxDecoration(
                        color: AppColors.bgTop.withValues(alpha: 0.72),
                        borderRadius: BorderRadius.circular(18),
                      ),
                      child: Text(
                        client.notes,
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
            const SizedBox(height: 18),
            SectionHeader(
              title: 'فواتير العميل',
              subtitle: 'سجل المبيعات المرتبط بهذا العميل مع حالة كل فاتورة.',
              trailing: SoftBadge(
                label: '${formatCompactNumber(client.sales.length)} فاتورة',
                color: AppColors.info,
              ),
            ),
            const SizedBox(height: 12),
            if (client.sales.isEmpty)
              const SectionCard(
                child: EmptyView(
                  message: 'لا توجد فواتير مسجلة لهذا العميل حتى الآن.',
                ),
              )
            else
              ...client.sales.map((sale) {
                final due = sale.amount - sale.amountPaid;
                final saleRatio = sale.amount <= 0
                    ? 0.0
                    : (sale.amountPaid / sale.amount)
                          .clamp(0.0, 1.0)
                          .toDouble();
                return Padding(
                  padding: const EdgeInsets.only(bottom: 12),
                  child: InkWell(
                    onTap: canOpenSales
                        ? () => context.push('/sales/${sale.id}')
                        : null,
                    borderRadius: AppRadius.card,
                    child: Container(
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
                              Expanded(
                                child: Text(
                                  'فاتورة #${sale.id}',
                                  style: Theme.of(context).textTheme.titleMedium
                                      ?.copyWith(
                                        fontWeight: FontWeight.w800,
                                        color: AppColors.ink,
                                      ),
                                ),
                              ),
                              SoftBadge(
                                label: sale.status.isEmpty
                                    ? 'غير محدد'
                                    : sale.status,
                                color: due > 0.01
                                    ? AppColors.warning
                                    : AppColors.success,
                              ),
                            ],
                          ),
                          const SizedBox(height: 10),
                          ClipRRect(
                            borderRadius: BorderRadius.circular(999),
                            child: LinearProgressIndicator(
                              minHeight: 8,
                              value: saleRatio,
                              backgroundColor: AppColors.info.withValues(
                                alpha: 0.12,
                              ),
                              valueColor: AlwaysStoppedAnimation<Color>(
                                due > 0.01
                                    ? AppColors.warning
                                    : AppColors.success,
                              ),
                            ),
                          ),
                          const SizedBox(height: 12),
                          Wrap(
                            spacing: 10,
                            runSpacing: 10,
                            children: [
                              SoftBadge(
                                label:
                                    'الإجمالي ${formatCurrency(sale.amount)}',
                                color: AppColors.brandSecondary,
                              ),
                              SoftBadge(
                                label:
                                    'المدفوع ${formatCurrency(sale.amountPaid)}',
                                color: AppColors.success,
                              ),
                              SoftBadge(
                                label: 'المتبقي ${formatCurrency(due)}',
                                color: AppColors.danger,
                              ),
                              SoftBadge(
                                label:
                                    'عدد البنود ${formatCompactNumber(sale.itemsCount)}',
                                color: AppColors.info,
                              ),
                            ],
                          ),
                          const SizedBox(height: 12),
                          InfoRow(label: 'التاريخ', value: sale.saleDate),
                          InfoRow(label: 'المستخدم', value: sale.userName),
                          if (sale.notes.trim().isNotEmpty)
                            InfoRow(label: 'ملاحظات', value: sale.notes),
                          if (canOpenSales) ...[
                            const SizedBox(height: 8),
                            Align(
                              alignment: Alignment.centerLeft,
                              child: Text(
                                'اضغط لعرض التفاصيل',
                                style: Theme.of(context).textTheme.bodySmall
                                    ?.copyWith(color: AppColors.inkMuted),
                              ),
                            ),
                          ],
                        ],
                      ),
                    ),
                  ),
                );
              }),
          ],
        );
      },
    );
  }
}
