import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../reports_repository.dart';

class ReportsPage extends ConsumerStatefulWidget {
  const ReportsPage({super.key});

  @override
  ConsumerState<ReportsPage> createState() => _ReportsPageState();
}

class _ReportsPageState extends ConsumerState<ReportsPage> {
  late Future<ReportsOverviewEntity> _future;
  late final TextEditingController _dateFromController;
  late final TextEditingController _dateToController;

  @override
  void initState() {
    super.initState();
    final now = DateTime.now();
    final firstDay = DateTime(now.year, now.month, 1);
    final lastDay = DateTime(now.year, now.month + 1, 0);
    _dateFromController = TextEditingController(text: _formatDate(firstDay));
    _dateToController = TextEditingController(text: _formatDate(lastDay));
    _future = _loadOverview();
  }

  @override
  void dispose() {
    _dateFromController.dispose();
    _dateToController.dispose();
    super.dispose();
  }

  String _formatDate(DateTime date) => date.toIso8601String().split('T').first;

  Future<ReportsOverviewEntity> _loadOverview() {
    return ref
        .read(reportsRepositoryProvider)
        .fetchOverview(
          dateFrom: _dateFromController.text.trim(),
          dateTo: _dateToController.text.trim(),
        );
  }

  void _reload() {
    setState(() {
      _future = _loadOverview();
    });
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<ReportsOverviewEntity>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل التقارير...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final report = snapshot.data!;
        final salesTotal = report.sales['total_amount'] ?? 0;
        final salesPaid = report.sales['total_paid'] ?? 0;
        final collectionRate = ((report.clients['collection_rate'] ?? 0) / 100)
            .clamp(0.0, 1.0);
        final purchaseTotal = report.purchases['total_amount'] ?? 0;
        final expensesTotal = report.expenses['total_amount'] ?? 0;
        final estimatedNet = salesTotal - purchaseTotal - expensesTotal;

        return RefreshIndicator(
          onRefresh: () async => _reload(),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'التقارير',
                subtitle:
                    'مركز تحليلي موحّد يجمّع البيع والشراء والمصروفات والذمم في شاشة واحدة.',
                icon: Icons.analytics_rounded,
                startColor: const Color(0xFF243B53),
                endColor: const Color(0xFF486581),
                stats: [
                  IntroStat('من', report.filters.dateFrom),
                  IntroStat('إلى', report.filters.dateTo),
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
                          title: 'قوة التحصيل',
                          value:
                              '${formatCompactNumber((collectionRate * 100).round())}٪',
                          subtitle:
                              'تم تحصيل ${formatCurrency(salesPaid)} من مبيعات بقيمة ${formatCurrency(salesTotal)}',
                          progress: collectionRate.toDouble(),
                          icon: Icons.payments_rounded,
                          color: collectionRate >= 0.75
                              ? AppColors.success
                              : AppColors.warning,
                        ),
                      ),
                      SizedBox(
                        width: cardWidth,
                        child: SectionCard(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              const SectionHeader(
                                title: 'ملخص الفترة',
                                subtitle:
                                    'نظرة سريعة على اتجاه الربحية والمصروفات خلال الفترة الحالية.',
                              ),
                              const SizedBox(height: 12),
                              Wrap(
                                spacing: 10,
                                runSpacing: 10,
                                children: [
                                  SoftBadge(
                                    label:
                                        'صافي تقديري ${formatCurrency(estimatedNet)}',
                                    color: estimatedNet >= 0
                                        ? AppColors.success
                                        : AppColors.danger,
                                  ),
                                  SoftBadge(
                                    label:
                                        'المشتريات ${formatCurrency(purchaseTotal)}',
                                    color: AppColors.brandSecondary,
                                  ),
                                  SoftBadge(
                                    label:
                                        'المصروفات ${formatCurrency(expensesTotal)}',
                                    color: AppColors.info,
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
                      title: 'فلاتر التقرير',
                      subtitle:
                          'حدد الفترة الزمنية ثم حدّث المؤشرات والملخصات المعروضة.',
                    ),
                    const SizedBox(height: 12),
                    TextFormField(
                      controller: _dateFromController,
                      decoration: const InputDecoration(labelText: 'من تاريخ'),
                    ),
                    const SizedBox(height: 12),
                    TextFormField(
                      controller: _dateToController,
                      decoration: const InputDecoration(labelText: 'إلى تاريخ'),
                    ),
                    const SizedBox(height: 14),
                    SizedBox(
                      width: double.infinity,
                      child: FilledButton.icon(
                        onPressed: _reload,
                        icon: const Icon(Icons.filter_alt_rounded),
                        label: const Text('تحديث التقارير'),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 18),
              const SectionHeader(
                title: 'التقارير التفصيلية',
                subtitle:
                    'انتقل إلى تقرير متخصص لعرض الجداول التفصيلية والفرز والتحليل الكامل.',
              ),
              const SizedBox(height: 12),
              LayoutBuilder(
                builder: (context, constraints) {
                  final columns = constraints.maxWidth >= 980
                      ? 4
                      : constraints.maxWidth >= 640
                      ? 2
                      : 1;
                  const spacing = 12.0;
                  final width =
                      (constraints.maxWidth - ((columns - 1) * spacing)) /
                      columns;

                  return Wrap(
                    spacing: spacing,
                    runSpacing: spacing,
                    children:
                        const [
                              _ReportLinkCard(
                                label: 'المبيعات',
                                route: '/reports/sales',
                                icon: Icons.point_of_sale_rounded,
                                color: AppColors.brandSecondary,
                              ),
                              _ReportLinkCard(
                                label: 'المشتريات',
                                route: '/reports/purchases',
                                icon: Icons.shopping_cart_checkout_rounded,
                                color: Color(0xFF6B4A7A),
                              ),
                              _ReportLinkCard(
                                label: 'المصروفات',
                                route: '/reports/expenses',
                                icon: Icons.receipt_long_rounded,
                                color: AppColors.danger,
                              ),
                              _ReportLinkCard(
                                label: 'المنتجات',
                                route: '/reports/products',
                                icon: Icons.inventory_2_rounded,
                                color: AppColors.brandPrimary,
                              ),
                              _ReportLinkCard(
                                label: 'العملاء',
                                route: '/reports/clients',
                                icon: Icons.groups_rounded,
                                color: AppColors.info,
                              ),
                              _ReportLinkCard(
                                label: 'الموردون',
                                route: '/reports/suppliers',
                                icon: Icons.local_shipping_rounded,
                                color: Color(0xFF486581),
                              ),
                              _ReportLinkCard(
                                label: 'الأرباح',
                                route: '/reports/profit',
                                icon: Icons.trending_up_rounded,
                                color: AppColors.success,
                              ),
                              _ReportLinkCard(
                                label: 'ربحية الفواتير',
                                route: '/reports/invoice-profit',
                                icon: Icons.stacked_line_chart_rounded,
                                color: Color(0xFF315B63),
                              ),
                            ]
                            .map((card) => SizedBox(width: width, child: card))
                            .toList(),
                  );
                },
              ),
              const SizedBox(height: 18),
              const SectionHeader(
                title: 'المبيعات',
                subtitle: 'أداء البيع والتحصيل خلال الفترة المحددة.',
              ),
              const SizedBox(height: 12),
              _MetricGrid(
                items: [
                  _MetricData(
                    'إجمالي المبيعات',
                    formatCurrency(salesTotal),
                    AppColors.brandSecondary,
                  ),
                  _MetricData(
                    'المحصل',
                    formatCurrency(salesPaid),
                    AppColors.success,
                  ),
                  _MetricData(
                    'المتبقي',
                    formatCurrency(report.sales['outstanding'] ?? 0),
                    AppColors.danger,
                  ),
                  _MetricData(
                    'عدد الفواتير',
                    formatCompactNumber(report.sales['sales_count'] ?? 0),
                    AppColors.info,
                  ),
                ],
              ),
              const SizedBox(height: 18),
              const SectionHeader(
                title: 'المشتريات',
                subtitle: 'متابعة الشراء وسداد الموردين بشكل مجمّع.',
              ),
              const SizedBox(height: 12),
              _MetricGrid(
                items: [
                  _MetricData(
                    'إجمالي المشتريات',
                    formatCurrency(report.purchases['total_amount'] ?? 0),
                    const Color(0xFF6B4A7A),
                  ),
                  _MetricData(
                    'المدفوع',
                    formatCurrency(report.purchases['total_paid'] ?? 0),
                    AppColors.info,
                  ),
                  _MetricData(
                    'المتبقي',
                    formatCurrency(report.purchases['outstanding'] ?? 0),
                    AppColors.danger,
                  ),
                  _MetricData(
                    'عدد الفواتير',
                    formatCompactNumber(report.purchases['orders_count'] ?? 0),
                    const Color(0xFF8C6BB1),
                  ),
                ],
              ),
              const SizedBox(height: 18),
              const SectionHeader(
                title: 'المصروفات',
                subtitle: 'توزيع الإنفاق حسب درجة الأولوية.',
              ),
              const SizedBox(height: 12),
              _MetricGrid(
                items: [
                  _MetricData(
                    'إجمالي المصروفات',
                    formatCurrency(report.expenses['total_amount'] ?? 0),
                    const Color(0xFF8E5C42),
                  ),
                  _MetricData(
                    'مهم جدًا',
                    formatCurrency(report.expenses['critical_total'] ?? 0),
                    AppColors.danger,
                  ),
                  _MetricData(
                    'متوسط',
                    formatCurrency(report.expenses['important_total'] ?? 0),
                    AppColors.brandSecondary,
                  ),
                  _MetricData(
                    'غير مهم',
                    formatCurrency(report.expenses['optional_total'] ?? 0),
                    AppColors.info,
                  ),
                ],
              ),
              const SizedBox(height: 18),
              const SectionHeader(
                title: 'العملاء والموردون',
                subtitle: 'صورة سريعة للذمم ومتوسطات التعامل التجاري.',
              ),
              const SizedBox(height: 12),
              _MetricGrid(
                items: [
                  _MetricData(
                    'العملاء النشطون',
                    formatCompactNumber(report.clients['active_clients'] ?? 0),
                    AppColors.brandPrimary,
                  ),
                  _MetricData(
                    'معدل التحصيل',
                    '${(report.clients['collection_rate'] ?? 0).toStringAsFixed(1)}%',
                    AppColors.brandSecondary,
                  ),
                  _MetricData(
                    'عدد الموردين',
                    formatCompactNumber(
                      report.suppliers['suppliers_count'] ?? 0,
                    ),
                    const Color(0xFF6B4A7A),
                  ),
                  _MetricData(
                    'متوسط طلب شراء',
                    formatCurrency(report.suppliers['average_order'] ?? 0),
                    AppColors.info,
                  ),
                ],
              ),
              const SizedBox(height: 18),
              const SectionHeader(
                title: 'المنتجات',
                subtitle: 'حركة الكميات وقيمة المبيعات على مستوى الأصناف.',
              ),
              const SizedBox(height: 12),
              _MetricGrid(
                items: [
                  _MetricData(
                    'مشتريات الكمية',
                    formatCompactNumber(
                      report.products['purchased_quantity'] ?? 0,
                    ),
                    const Color(0xFF6B4A7A),
                  ),
                  _MetricData(
                    'مبيعات الكمية',
                    formatCompactNumber(report.products['sold_quantity'] ?? 0),
                    AppColors.success,
                  ),
                  _MetricData(
                    'قيمة البيع',
                    formatCurrency(report.products['sales_value'] ?? 0),
                    AppColors.brandSecondary,
                  ),
                  _MetricData(
                    'صافي الحركة',
                    formatCompactNumber(report.products['net_movement'] ?? 0),
                    AppColors.info,
                  ),
                ],
              ),
              const SizedBox(height: 18),
              _RankSection(
                title: 'أفضل العملاء',
                subtitle: 'العملاء الأعلى أداءً خلال الفترة الحالية.',
                items: report.topClients,
                color: AppColors.brandPrimary,
              ),
              const SizedBox(height: 14),
              _RankSection(
                title: 'أفضل الموردين',
                subtitle: 'الموردون الأكثر تعاملًا أو الأعلى قيمة.',
                items: report.topSuppliers,
                color: const Color(0xFF6B4A7A),
              ),
              const SizedBox(height: 14),
              _RankSection(
                title: 'أفضل المنتجات',
                subtitle: 'المنتجات الأعلى مبيعًا أو الأعلى أثرًا على الحركة.',
                items: report.topProducts,
                color: AppColors.brandSecondary,
              ),
            ],
          ),
        );
      },
    );
  }
}

class _MetricData {
  const _MetricData(this.title, this.value, this.color);

  final String title;
  final String value;
  final Color color;
}

class _MetricGrid extends StatelessWidget {
  const _MetricGrid({required this.items});

  final List<_MetricData> items;

  @override
  Widget build(BuildContext context) {
    return LayoutBuilder(
      builder: (context, constraints) {
        final columns = constraints.maxWidth >= 900
            ? 4
            : constraints.maxWidth >= 600
            ? 2
            : 1;
        const spacing = 12.0;
        final width =
            (constraints.maxWidth - ((columns - 1) * spacing)) / columns;

        return Wrap(
          spacing: spacing,
          runSpacing: spacing,
          children: [
            for (final item in items)
              SizedBox(
                width: width,
                child: Container(
                  padding: const EdgeInsets.all(18),
                  decoration: BoxDecoration(
                    color: Colors.white,
                    borderRadius: AppRadius.card,
                    boxShadow: AppShadows.card,
                    border: Border.all(
                      color: item.color.withValues(alpha: 0.14),
                    ),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        item.title,
                        style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                          color: AppColors.inkMuted,
                        ),
                      ),
                      const SizedBox(height: 12),
                      Text(
                        item.value,
                        style: Theme.of(context).textTheme.titleLarge?.copyWith(
                          fontWeight: FontWeight.w800,
                          color: item.color,
                        ),
                      ),
                    ],
                  ),
                ),
              ),
          ],
        );
      },
    );
  }
}

class _ReportLinkCard extends StatelessWidget {
  const _ReportLinkCard({
    required this.label,
    required this.route,
    required this.icon,
    required this.color,
  });

  final String label;
  final String route;
  final IconData icon;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return InkWell(
      borderRadius: BorderRadius.circular(22),
      onTap: () => context.push(route),
      child: Container(
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: color.withValues(alpha: 0.08),
          borderRadius: BorderRadius.circular(22),
          border: Border.all(color: color.withValues(alpha: 0.12)),
        ),
        child: Row(
          children: [
            Container(
              width: 44,
              height: 44,
              decoration: BoxDecoration(
                color: color.withValues(alpha: 0.12),
                borderRadius: BorderRadius.circular(16),
              ),
              alignment: Alignment.center,
              child: Icon(icon, color: color),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Text(
                label,
                style: Theme.of(context).textTheme.titleMedium?.copyWith(
                  color: AppColors.ink,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ),
            Icon(Icons.arrow_forward_ios_rounded, size: 15, color: color),
          ],
        ),
      ),
    );
  }
}

class _RankSection extends StatelessWidget {
  const _RankSection({
    required this.title,
    required this.subtitle,
    required this.items,
    required this.color,
  });

  final String title;
  final String subtitle;
  final List<ReportRankItem> items;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return SectionCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SectionHeader(title: title, subtitle: subtitle),
          const SizedBox(height: 12),
          if (items.isEmpty)
            const EmptyView(message: 'لا توجد بيانات كافية لهذه القائمة.')
          else
            for (var index = 0; index < items.length; index++) ...[
              _RankRow(item: items[index], index: index + 1, color: color),
              if (index != items.length - 1) const Divider(height: 24),
            ],
        ],
      ),
    );
  }
}

class _RankRow extends StatelessWidget {
  const _RankRow({
    required this.item,
    required this.index,
    required this.color,
  });

  final ReportRankItem item;
  final int index;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Container(
          width: 40,
          height: 40,
          decoration: BoxDecoration(
            color: color.withValues(alpha: 0.1),
            borderRadius: BorderRadius.circular(14),
          ),
          alignment: Alignment.center,
          child: Text(
            formatCompactNumber(index),
            style: Theme.of(context).textTheme.titleSmall?.copyWith(
              color: color,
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
                item.name,
                style: Theme.of(context).textTheme.titleSmall?.copyWith(
                  fontWeight: FontWeight.w800,
                  color: AppColors.ink,
                ),
              ),
              const SizedBox(height: 8),
              Wrap(
                spacing: 10,
                runSpacing: 10,
                children: [
                  SoftBadge(
                    label:
                        '${item.primaryLabel}: ${formatCurrency(item.primaryValue)}',
                    color: color,
                  ),
                  if (item.secondaryLabel.isNotEmpty)
                    SoftBadge(
                      label:
                          '${item.secondaryLabel}: ${item.secondaryLabel == 'الكمية' ? formatCompactNumber(item.secondaryValue) : formatCurrency(item.secondaryValue)}',
                      color: AppColors.info,
                    ),
                ],
              ),
            ],
          ),
        ),
      ],
    );
  }
}
