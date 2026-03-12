import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/server/server_capabilities.dart';
import '../../../shared/sync/sync_controller.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../dashboard_repository.dart';

class DashboardPage extends ConsumerStatefulWidget {
  const DashboardPage({super.key});

  @override
  ConsumerState<DashboardPage> createState() => _DashboardPageState();
}

class _DashboardPageState extends ConsumerState<DashboardPage> {
  late Future<DashboardData> _future;

  @override
  void initState() {
    super.initState();
    _future = ref.read(dashboardRepositoryProvider).fetchDashboard();
  }

  void _reload() {
    setState(() {
      _future = ref.read(dashboardRepositoryProvider).fetchDashboard();
    });
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    final capabilitiesAsync = ref.watch(serverCapabilitiesProvider);
    final syncState = ref.watch(syncControllerProvider);

    return FutureBuilder<DashboardData>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل لوحة التحكم...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final dashboard = snapshot.data!;
        final metrics = _buildMetrics(dashboard.cards);
        final highlights = _buildHighlights(dashboard.cards);
        final comparisonData = _buildComparisonData(dashboard.cards);
        final liquidityData = _buildLiquidityData(dashboard.cards);
        final currentUser = auth.user;
        final openSettings = canOpenSettings(currentUser);
        final viewLogs = canViewLogs(currentUser);
        final manageSuppliers = canManageSuppliers(currentUser);
        final manageEmployees = canManageEmployees(currentUser);
        final openExpenses =
            canViewExpenses(currentUser) || canCreateExpense(currentUser);
        final viewReports = canViewReports(currentUser);
        final openCash = canViewCash(currentUser);
        final capabilities = capabilitiesAsync.maybeWhen(
          data: (value) => value,
          orElse: ServerCapabilities.all,
        );
        final companyName = dashboard.companyName.trim().isNotEmpty
            ? dashboard.companyName.trim()
            : (auth.user?.fullName.trim().isNotEmpty == true
                  ? auth.user!.fullName.trim()
                  : 'مستخدم النظام');

        return RefreshIndicator(
          onRefresh: () async => _reload(),
          child: ListView(
            padding: EdgeInsets.fromLTRB(
              MediaQuery.sizeOf(context).width < 420 ? 16 : 20,
              20,
              MediaQuery.sizeOf(context).width < 420 ? 16 : 20,
              28,
            ),
            children: [
              _HeroSection(
                companyName: companyName,
                role: dashboard.role,
                highlights: highlights,
              ),
              const SizedBox(height: 20),
              _VisualAnalyticsSection(
                comparisonData: comparisonData,
                liquidityData: liquidityData,
              ),
              if (syncState.hasOperations) ...[
                const SizedBox(height: 16),
                SectionCard(
                  child: Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              syncState.conflictCount > 0
                                  ? 'هناك عمليات تحتاج مراجعة'
                                  : 'هناك عمليات محفوظة محليًا',
                              style: Theme.of(context).textTheme.titleMedium
                                  ?.copyWith(fontWeight: FontWeight.w700),
                            ),
                            const SizedBox(height: 6),
                            Text(
                              syncState.conflictCount > 0
                                  ? 'بعض العمليات لم تُرفع بسبب تعارض وتحتاج تدخلًا من شاشة المزامنة.'
                                  : 'التطبيق يحتفظ بعمليات لم تُرفع بعد وسيكمل مزامنتها عند استقرار الاتصال.',
                              style: Theme.of(context).textTheme.bodySmall
                                  ?.copyWith(color: const Color(0xFF61706F)),
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(width: 12),
                      FilledButton.tonal(
                        onPressed: () => context.push('/sync'),
                        child: const Text('فتح المزامنة'),
                      ),
                    ],
                  ),
                ),
              ],
              if (capabilitiesAsync.hasValue &&
                  capabilities.serverOutdated) ...[
                const SizedBox(height: 16),
                SectionCard(
                  child: Row(
                    children: [
                      Icon(
                        Icons.info_outline_rounded,
                        color: Colors.orange.shade800,
                      ),
                      const SizedBox(width: 12),
                      const Expanded(
                        child: Text(
                          'الخادم يعمل بنسخة أقدم من mobile-api. بعض الوحدات مخفية مؤقتًا حتى يتم تحديث ملفات السيرفر.',
                        ),
                      ),
                    ],
                  ),
                ),
              ],
              const SizedBox(height: 20),
              Text(
                'وصول سريع',
                style: Theme.of(
                  context,
                ).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 6),
              Text(
                'اختصارات لأهم الوحدات الإضافية داخل النظام.',
                style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                  color: const Color(0xFF5C6968),
                ),
              ),
              const SizedBox(height: 12),
              LayoutBuilder(
                builder: (context, constraints) {
                  final width = constraints.maxWidth;
                  final compactMobile = width < 420;
                  final columns = width >= 900
                      ? 4
                      : width >= 640
                      ? 3
                      : compactMobile
                      ? 2
                      : 2;
                  const spacing = 12.0;
                  final itemWidth =
                      (width - ((columns - 1) * spacing)) / columns;

                  final tiles = <Widget>[
                    _QuickLinkCard(
                      title: 'المزامنة',
                      subtitle: syncState.conflictCount > 0
                          ? 'إدارة التعارضات والعمليات المحلية'
                          : 'متابعة الرفع التلقائي والحالة الحالية',
                      icon: Icons.sync_rounded,
                      color: const Color(0xFF355070),
                      badgeLabel: syncState.hasOperations
                          ? '${formatCompactNumber(syncState.operations.length)} عملية'
                          : null,
                      compact: compactMobile,
                      onTap: () => context.push('/sync'),
                    ),
                    if (openCash)
                      _QuickLinkCard(
                        title: 'الصناديق',
                        subtitle: 'الأرصدة والحركات والتحويلات',
                        icon: Icons.account_balance_wallet_rounded,
                        color: const Color(0xFF1D4D72),
                        compact: compactMobile,
                        onTap: () => context.push('/cash'),
                      ),
                    if (capabilities.supports(ServerFeature.suppliers) &&
                        manageSuppliers)
                      _QuickLinkCard(
                        title: 'الموردون',
                        subtitle: 'ملفات الموردين ومستحقاتهم',
                        icon: Icons.local_shipping_rounded,
                        color: const Color(0xFF6B4A7A),
                        compact: compactMobile,
                        onTap: () => context.push('/suppliers'),
                      ),
                    if (capabilities.supports(ServerFeature.employees) &&
                        manageEmployees)
                      _QuickLinkCard(
                        title: 'الموظفون',
                        subtitle: 'ملفات الموظفين والرواتب',
                        icon: Icons.badge_rounded,
                        color: const Color(0xFF315B63),
                        compact: compactMobile,
                        onTap: () => context.push('/employees'),
                      ),
                    if (capabilities.supports(ServerFeature.expenses) &&
                        openExpenses)
                      _QuickLinkCard(
                        title: 'المصروفات',
                        subtitle: 'المصاريف المسجلة وحالتها',
                        icon: Icons.receipt_rounded,
                        color: const Color(0xFF8E5C42),
                        compact: compactMobile,
                        onTap: () => context.push(
                          canViewExpenses(currentUser)
                              ? '/expenses'
                              : '/expenses/new',
                        ),
                      ),
                    if (capabilities.supports(ServerFeature.reports) &&
                        viewReports)
                      _QuickLinkCard(
                        title: 'التقارير',
                        subtitle: 'ملخص الأداء المالي والتشغيلي',
                        icon: Icons.analytics_rounded,
                        color: const Color(0xFF243B53),
                        compact: compactMobile,
                        onTap: () => context.push('/reports'),
                      ),
                    if (capabilities.supports(ServerFeature.chat))
                      _QuickLinkCard(
                        title: 'الدردشة',
                        subtitle: 'رسائل الفريق والتنبيهات الداخلية',
                        icon: Icons.forum_rounded,
                        color: const Color(0xFF486581),
                        compact: compactMobile,
                        onTap: () => context.push('/chat'),
                      ),
                    if (openSettings &&
                        capabilities.supports(ServerFeature.settings))
                      _QuickLinkCard(
                        title: 'الإعدادات',
                        subtitle: 'المستخدمون والطباعة',
                        icon: Icons.settings_rounded,
                        color: const Color(0xFF486581),
                        compact: compactMobile,
                        onTap: () => context.push('/settings'),
                      ),
                    if (viewLogs && capabilities.supports(ServerFeature.logs))
                      _QuickLinkCard(
                        title: 'السجل',
                        subtitle: 'مراجعة آخر العمليات',
                        icon: Icons.history_rounded,
                        color: const Color(0xFF3B3F58),
                        compact: compactMobile,
                        onTap: () => context.push('/logs'),
                      ),
                    _QuickLinkCard(
                      title: 'الحساب',
                      subtitle: 'الملف الشخصي والصلاحيات',
                      icon: Icons.account_circle_rounded,
                      color: const Color(0xFF486581),
                      compact: compactMobile,
                      onTap: () => context.push('/profile'),
                    ),
                  ];

                  return Wrap(
                    spacing: spacing,
                    runSpacing: spacing,
                    children: [
                      for (final tile in tiles)
                        SizedBox(width: itemWidth, child: tile),
                    ],
                  );
                },
              ),
              const SizedBox(height: 20),
              Text(
                'تفاصيل المؤشرات',
                style: Theme.of(
                  context,
                ).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 6),
              Text(
                'كل بطاقة تشرح الرقم ومعناه داخل النظام.',
                style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                  color: const Color(0xFF5C6968),
                ),
              ),
              const SizedBox(height: 16),
              LayoutBuilder(
                builder: (context, constraints) {
                  final columns = _columnCountForWidth(constraints.maxWidth);
                  const spacing = 14.0;
                  final itemWidth =
                      (constraints.maxWidth - ((columns - 1) * spacing)) /
                      columns;

                  return Wrap(
                    spacing: spacing,
                    runSpacing: spacing,
                    children: [
                      for (final metric in metrics)
                        SizedBox(
                          width: itemWidth,
                          child: _MetricCard(metric: metric),
                        ),
                    ],
                  );
                },
              ),
            ],
          ),
        );
      },
    );
  }

  int _columnCountForWidth(double width) {
    if (width >= 1180) {
      return 3;
    }
    if (width >= 760) {
      return 2;
    }
    return 1;
  }

  List<_DashboardMetric> _buildMetrics(Map<String, dynamic> cards) {
    const orderedKeys = [
      'total_cash',
      'stock_value',
      'sales_this_month',
      'purchases_this_month',
      'monthly_expenses',
      'outstanding_receivables',
      'outstanding_payables',
      'sales_today',
      'sales_this_week',
      'managed_cash_account',
    ];

    final metrics = <_DashboardMetric>[];
    for (final key in orderedKeys) {
      if (cards.containsKey(key)) {
        metrics.add(_toMetric(key, cards[key]));
      }
    }

    for (final entry in cards.entries) {
      if (orderedKeys.contains(entry.key)) {
        continue;
      }
      metrics.add(_toMetric(entry.key, entry.value));
    }

    return metrics;
  }

  List<_HighlightMetric> _buildHighlights(Map<String, dynamic> cards) {
    final cash = _toMetric('total_cash', cards['total_cash']);
    final receivables = _toMetric(
      'outstanding_receivables',
      cards['outstanding_receivables'],
    );
    final payables = _toMetric(
      'outstanding_payables',
      cards['outstanding_payables'],
    );

    return [
      _HighlightMetric(
        title: 'النقدية المتاحة',
        value: cash.formattedValue,
        icon: Icons.account_balance_wallet_rounded,
      ),
      _HighlightMetric(
        title: 'مستحقات العملاء',
        value: receivables.formattedValue,
        icon: Icons.payments_rounded,
      ),
      _HighlightMetric(
        title: 'مستحقات الموردين',
        value: payables.formattedValue,
        icon: Icons.local_shipping_rounded,
      ),
    ];
  }

  List<_ComparisonDatum> _buildComparisonData(Map<String, dynamic> cards) {
    final sales = _extractNumericValue(cards['sales_this_month']) ?? 0;
    final purchases = _extractNumericValue(cards['purchases_this_month']) ?? 0;
    final expenses = _extractNumericValue(cards['monthly_expenses']) ?? 0;

    return [
      _ComparisonDatum(
        label: 'المبيعات',
        value: sales,
        color: const Color(0xFF2F7D6B),
      ),
      _ComparisonDatum(
        label: 'المشتريات',
        value: purchases,
        color: const Color(0xFF857157),
      ),
      _ComparisonDatum(
        label: 'المصروفات',
        value: expenses,
        color: AppColors.danger,
      ),
    ];
  }

  List<_DonutDatum> _buildLiquidityData(Map<String, dynamic> cards) {
    final cash = _extractNumericValue(cards['total_cash']) ?? 0;
    final receivables =
        _extractNumericValue(cards['outstanding_receivables']) ?? 0;
    final payables = _extractNumericValue(cards['outstanding_payables']) ?? 0;

    return [
      _DonutDatum(label: 'نقدية', value: cash, color: AppColors.brandPrimary),
      _DonutDatum(label: 'تحصيلات', value: receivables, color: AppColors.info),
      _DonutDatum(label: 'التزامات', value: payables, color: AppColors.warning),
    ];
  }

  _DashboardMetric _toMetric(String key, dynamic rawValue) {
    final spec = _dashboardSpecs[key] ?? _fallbackSpec(key);
    final numericValue = _extractNumericValue(rawValue);
    final labelValue = _extractLabelValue(rawValue);
    final formattedValue = spec.isCurrency && numericValue != null
        ? formatCurrency(numericValue)
        : numericValue != null
        ? NumberFormat.decimalPattern('ar').format(numericValue)
        : (labelValue.isNotEmpty ? labelValue : 'غير متاح');

    var note = spec.note;
    if (key == 'managed_cash_account' && rawValue is Map<String, dynamic>) {
      final accountName = rawValue['name']?.toString() ?? '';
      if (accountName.trim().isNotEmpty) {
        note = 'الحساب: $accountName';
      }
    }

    return _DashboardMetric(
      title: spec.title,
      description: spec.description,
      note: note,
      formattedValue: formattedValue,
      icon: spec.icon,
      color: spec.color,
    );
  }

  double? _extractNumericValue(dynamic rawValue) {
    if (rawValue is num) {
      return rawValue.toDouble();
    }
    if (rawValue is Map<String, dynamic>) {
      final balance = rawValue['balance'];
      if (balance is num) {
        return balance.toDouble();
      }
      if (balance != null) {
        return double.tryParse(balance.toString());
      }
      final amount = rawValue['amount'];
      if (amount is num) {
        return amount.toDouble();
      }
      if (amount != null) {
        return double.tryParse(amount.toString());
      }
    }
    if (rawValue != null) {
      return double.tryParse(rawValue.toString());
    }
    return null;
  }

  String _extractLabelValue(dynamic rawValue) {
    if (rawValue is Map<String, dynamic>) {
      return rawValue['name']?.toString() ?? '';
    }
    return rawValue?.toString() ?? '';
  }
}

class _VisualAnalyticsSection extends StatelessWidget {
  const _VisualAnalyticsSection({
    required this.comparisonData,
    required this.liquidityData,
  });

  final List<_ComparisonDatum> comparisonData;
  final List<_DonutDatum> liquidityData;

  @override
  Widget build(BuildContext context) {
    final titleStyle = Theme.of(
      context,
    ).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w700);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text('التحليل البصري', style: titleStyle),
        const SizedBox(height: 6),
        Text(
          'رسوم سريعة تساعدك تقرأ الاتجاهات المالية بدون الدخول في التقارير التفصيلية.',
          style: Theme.of(
            context,
          ).textTheme.bodyMedium?.copyWith(color: AppColors.inkMuted),
        ),
        const SizedBox(height: 12),
        LayoutBuilder(
          builder: (context, constraints) {
            final isWide = constraints.maxWidth >= 920;
            final compactMobile = constraints.maxWidth < 420;
            if (isWide) {
              return Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Expanded(
                    child: _ComparisonChartCard(
                      data: comparisonData,
                      compact: false,
                    ),
                  ),
                  const SizedBox(width: 14),
                  Expanded(
                    child: _LiquidityDonutCard(
                      data: liquidityData,
                      compact: false,
                    ),
                  ),
                ],
              );
            }
            return Column(
              children: [
                _ComparisonChartCard(
                  data: comparisonData,
                  compact: compactMobile,
                ),
                const SizedBox(height: 14),
                _LiquidityDonutCard(
                  data: liquidityData,
                  compact: compactMobile,
                ),
              ],
            );
          },
        ),
      ],
    );
  }
}

class _ComparisonChartCard extends StatelessWidget {
  const _ComparisonChartCard({required this.data, required this.compact});

  final List<_ComparisonDatum> data;
  final bool compact;

  @override
  Widget build(BuildContext context) {
    final maxValue = data.fold<double>(0, (carry, item) {
      return math.max(carry, item.value);
    });
    final hasData = maxValue > 0;

    return Container(
      padding: EdgeInsets.all(compact ? 14 : 18),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(28),
        border: Border.all(color: const Color(0x1A2F7D6B)),
        boxShadow: AppShadows.card,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            'مقارنة الشهر الحالي',
            style: Theme.of(
              context,
            ).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700),
          ),
          const SizedBox(height: 4),
          Text(
            'مبيعات مقابل مشتريات ومصروفات.',
            style: Theme.of(
              context,
            ).textTheme.bodySmall?.copyWith(color: AppColors.inkMuted),
          ),
          SizedBox(height: compact ? 12 : 18),
          SizedBox(
            height: compact ? 148 : 190,
            child: hasData
                ? Row(
                    crossAxisAlignment: CrossAxisAlignment.end,
                    children: [
                      for (var i = 0; i < data.length; i++) ...[
                        if (i > 0) const SizedBox(width: 12),
                        Expanded(
                          child: _AnimatedBar(
                            label: data[i].label,
                            value: data[i].value,
                            maxValue: maxValue,
                            color: data[i].color,
                          ),
                        ),
                      ],
                    ],
                  )
                : const Center(child: Text('لا توجد بيانات كافية لعرض الرسم.')),
          ),
        ],
      ),
    );
  }
}

class _AnimatedBar extends StatelessWidget {
  const _AnimatedBar({
    required this.label,
    required this.value,
    required this.maxValue,
    required this.color,
  });

  final String label;
  final double value;
  final double maxValue;
  final Color color;

  @override
  Widget build(BuildContext context) {
    final ratio = maxValue <= 0 ? 0.0 : (value / maxValue).clamp(0.0, 1.0);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          formatCurrency(value),
          textAlign: TextAlign.center,
          style: Theme.of(context).textTheme.labelSmall?.copyWith(
            fontWeight: FontWeight.w700,
            color: AppColors.ink,
          ),
        ),
        const SizedBox(height: 8),
        Expanded(
          child: Container(
            padding: const EdgeInsets.fromLTRB(8, 8, 8, 10),
            decoration: BoxDecoration(
              color: const Color(0xFFF5F8F6),
              borderRadius: BorderRadius.circular(18),
            ),
            child: Align(
              alignment: Alignment.bottomCenter,
              child: TweenAnimationBuilder<double>(
                tween: Tween<double>(begin: 0, end: ratio),
                duration: const Duration(milliseconds: 650),
                curve: Curves.easeOutCubic,
                builder: (context, animatedRatio, child) {
                  return FractionallySizedBox(
                    heightFactor: animatedRatio,
                    child: Container(
                      decoration: BoxDecoration(
                        gradient: LinearGradient(
                          colors: [color, color.withValues(alpha: 0.68)],
                          begin: Alignment.topCenter,
                          end: Alignment.bottomCenter,
                        ),
                        borderRadius: BorderRadius.circular(14),
                      ),
                    ),
                  );
                },
              ),
            ),
          ),
        ),
        const SizedBox(height: 8),
        Text(
          label,
          textAlign: TextAlign.center,
          style: Theme.of(
            context,
          ).textTheme.bodySmall?.copyWith(color: AppColors.inkMuted),
        ),
      ],
    );
  }
}

class _LiquidityDonutCard extends StatelessWidget {
  const _LiquidityDonutCard({required this.data, required this.compact});

  final List<_DonutDatum> data;
  final bool compact;

  @override
  Widget build(BuildContext context) {
    final total = data.fold<double>(0, (carry, item) => carry + item.value);

    return Container(
      padding: EdgeInsets.all(compact ? 14 : 18),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(28),
        border: Border.all(color: const Color(0x1A486581)),
        boxShadow: AppShadows.card,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            'توزيع السيولة',
            style: Theme.of(
              context,
            ).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700),
          ),
          const SizedBox(height: 4),
          Text(
            'صورة سريعة للسيولة والتحصيلات والالتزامات.',
            style: Theme.of(
              context,
            ).textTheme.bodySmall?.copyWith(color: AppColors.inkMuted),
          ),
          SizedBox(height: compact ? 10 : 12),
          Row(
            children: [
              SizedBox(
                width: compact ? 128 : 170,
                height: compact ? 128 : 170,
                child: Stack(
                  alignment: Alignment.center,
                  children: [
                    CustomPaint(
                      size: Size.square(compact ? 128 : 170),
                      painter: _DonutPainter(data: data, total: total),
                    ),
                    Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(
                          'الإجمالي',
                          style: Theme.of(context).textTheme.bodySmall
                              ?.copyWith(color: AppColors.inkMuted),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          formatCurrency(total),
                          textAlign: TextAlign.center,
                          style: Theme.of(context).textTheme.titleSmall
                              ?.copyWith(fontWeight: FontWeight.w800),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
              SizedBox(width: compact ? 10 : 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    for (final item in data)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 10),
                        child: Row(
                          children: [
                            Container(
                              width: 10,
                              height: 10,
                              decoration: BoxDecoration(
                                color: item.color,
                                borderRadius: BorderRadius.circular(99),
                              ),
                            ),
                            const SizedBox(width: 8),
                            Expanded(
                              child: Text(
                                item.label,
                                style: Theme.of(context).textTheme.bodyMedium,
                              ),
                            ),
                            Text(
                              formatCurrency(item.value),
                              style: Theme.of(context).textTheme.labelMedium
                                  ?.copyWith(
                                    fontWeight: FontWeight.w700,
                                    color: AppColors.ink,
                                  ),
                            ),
                          ],
                        ),
                      ),
                  ],
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _DonutPainter extends CustomPainter {
  const _DonutPainter({required this.data, required this.total});

  final List<_DonutDatum> data;
  final double total;

  @override
  void paint(Canvas canvas, Size size) {
    final stroke = size.width * 0.18;
    final radius = (size.shortestSide / 2) - (stroke / 2);
    final center = Offset(size.width / 2, size.height / 2);
    final rect = Rect.fromCircle(center: center, radius: radius);
    final bgPaint = Paint()
      ..color = const Color(0xFFF0F4F2)
      ..style = PaintingStyle.stroke
      ..strokeWidth = stroke
      ..strokeCap = StrokeCap.round;

    canvas.drawArc(rect, 0, math.pi * 2, false, bgPaint);

    if (total <= 0) {
      return;
    }

    var start = -math.pi / 2;
    for (final item in data) {
      if (item.value <= 0) {
        continue;
      }
      final sweep = (item.value / total) * math.pi * 2;
      final paint = Paint()
        ..color = item.color
        ..style = PaintingStyle.stroke
        ..strokeWidth = stroke
        ..strokeCap = StrokeCap.round;
      canvas.drawArc(rect, start, sweep, false, paint);
      start += sweep;
    }
  }

  @override
  bool shouldRepaint(covariant _DonutPainter oldDelegate) {
    if (oldDelegate.total != total || oldDelegate.data.length != data.length) {
      return true;
    }
    for (var i = 0; i < data.length; i++) {
      if (data[i].value != oldDelegate.data[i].value ||
          data[i].color != oldDelegate.data[i].color) {
        return true;
      }
    }
    return false;
  }
}

class _ComparisonDatum {
  const _ComparisonDatum({
    required this.label,
    required this.value,
    required this.color,
  });

  final String label;
  final double value;
  final Color color;
}

class _DonutDatum {
  const _DonutDatum({
    required this.label,
    required this.value,
    required this.color,
  });

  final String label;
  final double value;
  final Color color;
}

class _QuickLinkCard extends StatelessWidget {
  const _QuickLinkCard({
    required this.title,
    required this.subtitle,
    required this.icon,
    required this.color,
    required this.onTap,
    required this.compact,
    this.badgeLabel,
  });

  final String title;
  final String subtitle;
  final IconData icon;
  final Color color;
  final VoidCallback onTap;
  final bool compact;
  final String? badgeLabel;

  @override
  Widget build(BuildContext context) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(24),
      child: Container(
        padding: EdgeInsets.all(compact ? 12 : 16),
        decoration: BoxDecoration(
          color: Colors.white,
          borderRadius: BorderRadius.circular(24),
          border: Border.all(color: color.withValues(alpha: 0.12)),
          boxShadow: AppShadows.card,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Container(
              padding: EdgeInsets.all(compact ? 8 : 10),
              decoration: BoxDecoration(
                color: color.withValues(alpha: 0.12),
                borderRadius: BorderRadius.circular(16),
              ),
              child: Icon(icon, color: color, size: compact ? 18 : 22),
            ),
            SizedBox(height: compact ? 10 : 12),
            Text(
              title,
              style: Theme.of(context).textTheme.titleMedium?.copyWith(
                fontWeight: FontWeight.w700,
                fontSize: compact ? 14 : null,
              ),
            ),
            SizedBox(height: compact ? 2 : 4),
            Text(
              subtitle,
              maxLines: compact ? 2 : 3,
              overflow: TextOverflow.ellipsis,
              style: Theme.of(context).textTheme.bodySmall?.copyWith(
                color: const Color(0xFF61706F),
                fontSize: compact ? 11 : null,
              ),
            ),
            if ((badgeLabel ?? '').isNotEmpty) ...[
              SizedBox(height: compact ? 10 : 12),
              SoftBadge(label: badgeLabel!, color: color),
            ],
          ],
        ),
      ),
    );
  }
}

class _HeroSection extends StatelessWidget {
  const _HeroSection({
    required this.companyName,
    required this.role,
    required this.highlights,
  });

  final String companyName;
  final String role;
  final List<_HighlightMetric> highlights;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final now = DateFormat('dd MMMM yyyy - HH:mm', 'ar').format(DateTime.now());
    final compact = MediaQuery.sizeOf(context).width < 420;

    return Container(
      padding: EdgeInsets.all(compact ? 16 : 22),
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(30),
        gradient: const LinearGradient(
          colors: [Color(0xFF0F5F52), Color(0xFF1D7C69), Color(0xFFCF9A42)],
          begin: Alignment.topRight,
          end: Alignment.bottomLeft,
        ),
        boxShadow: const [
          BoxShadow(
            color: Color(0x220F5F52),
            blurRadius: 24,
            offset: Offset(0, 14),
          ),
        ],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                padding: const EdgeInsets.all(12),
                constraints: BoxConstraints.tightFor(
                  width: compact ? 44 : null,
                  height: compact ? 44 : null,
                ),
                decoration: BoxDecoration(
                  color: Colors.white.withValues(alpha: 0.14),
                  borderRadius: BorderRadius.circular(18),
                ),
                child: const Icon(
                  Icons.insights_rounded,
                  color: Colors.white,
                  size: 24,
                ),
              ),
              const Spacer(),
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 12,
                  vertical: 8,
                ),
                decoration: BoxDecoration(
                  color: Colors.white.withValues(alpha: 0.14),
                  borderRadius: BorderRadius.circular(20),
                ),
                child: Text(
                  role == 'admin' ? 'مدير النظام' : 'مستخدم',
                  style: theme.textTheme.labelLarge?.copyWith(
                    color: Colors.white,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
            ],
          ),
          SizedBox(height: compact ? 12 : 18),
          Text(
            'أهلاً $companyName',
            style: theme.textTheme.headlineSmall?.copyWith(
              color: Colors.white,
              fontWeight: FontWeight.w700,
              fontSize: compact ? 24 : null,
            ),
          ),
          SizedBox(height: compact ? 6 : 8),
          Text(
            'هذا ملخص سريع لأهم الأرقام التي تحتاج تتابعها الآن.',
            style: theme.textTheme.bodyLarge?.copyWith(
              color: Colors.white.withValues(alpha: 0.88),
              fontSize: compact ? 14 : null,
            ),
          ),
          SizedBox(height: compact ? 8 : 10),
          Text(
            'آخر تحديث: $now',
            style: theme.textTheme.bodySmall?.copyWith(
              color: Colors.white.withValues(alpha: 0.78),
            ),
          ),
          SizedBox(height: compact ? 12 : 18),
          Wrap(
            spacing: compact ? 8 : 12,
            runSpacing: compact ? 8 : 12,
            children: [
              for (final item in highlights)
                _HighlightChip(
                  title: item.title,
                  value: item.value,
                  icon: item.icon,
                ),
            ],
          ),
        ],
      ),
    );
  }
}

class _HighlightChip extends StatelessWidget {
  const _HighlightChip({
    required this.title,
    required this.value,
    required this.icon,
  });

  final String title;
  final String value;
  final IconData icon;

  @override
  Widget build(BuildContext context) {
    final compact = MediaQuery.sizeOf(context).width < 420;
    return Container(
      constraints: BoxConstraints(minWidth: compact ? 140 : 170),
      padding: EdgeInsets.symmetric(
        horizontal: compact ? 10 : 14,
        vertical: compact ? 10 : 14,
      ),
      decoration: BoxDecoration(
        color: Colors.white.withValues(alpha: 0.12),
        borderRadius: BorderRadius.circular(22),
        border: Border.all(color: Colors.white.withValues(alpha: 0.12)),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Container(
            padding: EdgeInsets.all(compact ? 8 : 10),
            decoration: BoxDecoration(
              color: Colors.white.withValues(alpha: 0.14),
              borderRadius: BorderRadius.circular(16),
            ),
            child: Icon(icon, color: Colors.white, size: compact ? 18 : 20),
          ),
          SizedBox(width: compact ? 8 : 12),
          Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                title,
                style: TextStyle(
                  color: Colors.white70,
                  fontSize: compact ? 11 : 12,
                  fontWeight: FontWeight.w500,
                ),
              ),
              const SizedBox(height: 4),
              Text(
                value,
                style: TextStyle(
                  color: Colors.white,
                  fontSize: compact ? 14 : 16,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _MetricCard extends StatelessWidget {
  const _MetricCard({required this.metric});

  final _DashboardMetric metric;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final compact = MediaQuery.sizeOf(context).width < 420;

    return Container(
      padding: EdgeInsets.all(compact ? 14 : 18),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(28),
        border: Border.all(color: metric.color.withValues(alpha: 0.12)),
        boxShadow: const [
          BoxShadow(
            color: Color(0x12000000),
            blurRadius: 22,
            offset: Offset(0, 10),
          ),
        ],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                padding: EdgeInsets.all(compact ? 10 : 12),
                decoration: BoxDecoration(
                  color: metric.color.withValues(alpha: 0.12),
                  borderRadius: BorderRadius.circular(18),
                ),
                child: Icon(
                  metric.icon,
                  color: metric.color,
                  size: compact ? 20 : 24,
                ),
              ),
              SizedBox(width: compact ? 10 : 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      metric.title,
                      style: theme.textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w700,
                        fontSize: compact ? 15 : null,
                      ),
                    ),
                    SizedBox(height: compact ? 2 : 4),
                    Text(
                      metric.description,
                      maxLines: compact ? 2 : 3,
                      overflow: TextOverflow.ellipsis,
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: const Color(0xFF61706F),
                        fontSize: compact ? 11 : null,
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
          SizedBox(height: compact ? 12 : 18),
          Container(
            width: double.infinity,
            padding: EdgeInsets.symmetric(
              horizontal: compact ? 12 : 14,
              vertical: compact ? 12 : 16,
            ),
            decoration: BoxDecoration(
              color: const Color(0xFFF8FAF7),
              borderRadius: BorderRadius.circular(20),
            ),
            child: Text(
              metric.formattedValue,
              style: theme.textTheme.headlineSmall?.copyWith(
                fontWeight: FontWeight.w800,
                color: const Color(0xFF172426),
                fontSize: compact ? 22 : null,
              ),
            ),
          ),
          if (metric.note.isNotEmpty) ...[
            const SizedBox(height: 12),
            Text(
              metric.note,
              style: theme.textTheme.bodySmall?.copyWith(
                color: const Color(0xFF61706F),
              ),
            ),
          ],
        ],
      ),
    );
  }
}

class _DashboardMetric {
  const _DashboardMetric({
    required this.title,
    required this.description,
    required this.note,
    required this.formattedValue,
    required this.icon,
    required this.color,
  });

  final String title;
  final String description;
  final String note;
  final String formattedValue;
  final IconData icon;
  final Color color;
}

class _HighlightMetric {
  const _HighlightMetric({
    required this.title,
    required this.value,
    required this.icon,
  });

  final String title;
  final String value;
  final IconData icon;
}

class _MetricSpec {
  const _MetricSpec({
    required this.title,
    required this.description,
    required this.note,
    required this.icon,
    required this.color,
    this.isCurrency = true,
  });

  final String title;
  final String description;
  final String note;
  final IconData icon;
  final Color color;
  final bool isCurrency;
}

const _dashboardSpecs = <String, _MetricSpec>{
  'total_cash': _MetricSpec(
    title: 'النقدية المتاحة',
    description: 'إجمالي الرصيد النقدي المتاح الآن في الصناديق.',
    note: 'هذا الرقم يساعدك تعرف السيولة الحالية بسرعة.',
    icon: Icons.account_balance_wallet_rounded,
    color: Color(0xFF0F5F52),
  ),
  'stock_value': _MetricSpec(
    title: 'قيمة المخزون',
    description: 'إجمالي قيمة البضاعة الموجودة في المخزن حاليًا.',
    note: 'كلما زاد الرقم زادت قيمة البضاعة المتاحة للبيع.',
    icon: Icons.inventory_rounded,
    color: Color(0xFF4A7A6D),
  ),
  'sales_this_month': _MetricSpec(
    title: 'مبيعات الشهر',
    description: 'إجمالي قيمة المبيعات المسجلة خلال الشهر الحالي.',
    note: 'مفيد لمتابعة حركة البيع الشهرية.',
    icon: Icons.trending_up_rounded,
    color: Color(0xFFD58B28),
  ),
  'purchases_this_month': _MetricSpec(
    title: 'مشتريات الشهر',
    description: 'إجمالي قيمة المشتريات التي دخلت خلال الشهر الحالي.',
    note: 'مفيد لمقارنة الشراء مع المبيعات.',
    icon: Icons.shopping_cart_checkout_rounded,
    color: Color(0xFF857157),
  ),
  'monthly_expenses': _MetricSpec(
    title: 'مصروفات الشهر',
    description: 'كل المصروفات التي تم تسجيلها خلال هذا الشهر.',
    note: 'استخدمه لمراقبة المصاريف التشغيلية.',
    icon: Icons.receipt_long_rounded,
    color: Color(0xFFB55D4C),
  ),
  'outstanding_receivables': _MetricSpec(
    title: 'مستحقات العملاء',
    description: 'مبالغ على العملاء لم يتم تحصيلها بعد.',
    note: 'الرقم العالي يعني تحصيلات مؤجلة.',
    icon: Icons.payments_rounded,
    color: Color(0xFF1B6D60),
  ),
  'outstanding_payables': _MetricSpec(
    title: 'مستحقات الموردين',
    description: 'مبالغ للموردين لم يتم سدادها بعد.',
    note: 'تابعه لتفادي تأخر السداد.',
    icon: Icons.local_shipping_rounded,
    color: Color(0xFF8E6742),
  ),
  'sales_today': _MetricSpec(
    title: 'مبيعات اليوم',
    description: 'إجمالي قيمة المبيعات المسجلة اليوم فقط.',
    note: 'يعطيك صورة سريعة عن أداء اليوم.',
    icon: Icons.today_rounded,
    color: Color(0xFF357266),
  ),
  'sales_this_week': _MetricSpec(
    title: 'مبيعات الأسبوع',
    description: 'إجمالي قيمة المبيعات منذ بداية الأسبوع الحالي.',
    note: 'مفيد لمتابعة الأداء الأسبوعي.',
    icon: Icons.date_range_rounded,
    color: Color(0xFF967345),
  ),
  'managed_cash_account': _MetricSpec(
    title: 'الصندوق المُدار',
    description: 'الرصيد الحالي للصندوق المرتبط بالمستخدم.',
    note: 'يعرض الرصيد المباشر للحساب المسؤول عنه المستخدم.',
    icon: Icons.point_of_sale_rounded,
    color: Color(0xFF5A6F8C),
  ),
};

_MetricSpec _fallbackSpec(String key) {
  return _MetricSpec(
    title: key.replaceAll('_', ' '),
    description: 'بيان إضافي قادم من النظام.',
    note: '',
    icon: Icons.analytics_rounded,
    color: const Color(0xFF6B7C7A),
    isCurrency: false,
  );
}
