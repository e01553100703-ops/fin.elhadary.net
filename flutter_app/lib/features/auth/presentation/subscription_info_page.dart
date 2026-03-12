import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../subscription_repository.dart';

class SubscriptionInfoPage extends ConsumerStatefulWidget {
  const SubscriptionInfoPage({super.key});

  @override
  ConsumerState<SubscriptionInfoPage> createState() =>
      _SubscriptionInfoPageState();
}

class _SubscriptionInfoPageState extends ConsumerState<SubscriptionInfoPage> {
  late Future<SubscriptionOverviewEntity?> _future;

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  Future<SubscriptionOverviewEntity?> _load() {
    return ref.read(subscriptionRepositoryProvider).fetchSubscription();
  }

  void _reload() {
    setState(() {
      _future = _load();
    });
  }

  String _formatDate(String raw) {
    if (raw.trim().isEmpty) {
      return 'غير محدد';
    }
    try {
      return DateFormat('dd MMMM yyyy', 'ar').format(DateTime.parse(raw));
    } catch (_) {
      return raw;
    }
  }

  Color _subscriptionColor(SubscriptionOverviewEntity subscription) {
    if (subscription.expired) {
      return const Color(0xFFB55D4C);
    }
    if ((subscription.remainingDays ?? 0) <= 7) {
      return const Color(0xFFB7791F);
    }
    return const Color(0xFF0F5F52);
  }

  String _remainingLabel(SubscriptionOverviewEntity subscription) {
    if (subscription.expired) {
      return 'انتهى الاشتراك';
    }
    final remaining = subscription.remainingDays;
    if (remaining == null) {
      return 'المدة غير محددة';
    }
    if (remaining == 0) {
      return 'ينتهي اليوم';
    }
    return 'متبقي $remaining يوم';
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<SubscriptionOverviewEntity?>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل معلومات الاشتراك...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final subscription = snapshot.data;
        if (subscription == null) {
          return const EmptyView(
            message: 'لا توجد معلومات اشتراك متاحة لهذا الحساب.',
          );
        }

        return RefreshIndicator(
          onRefresh: () async => _reload(),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'معلومات الاشتراك',
                subtitle:
                    'عرض تفاصيل اشتراك العميل الحالي ومدة الصلاحية المتبقية.',
                icon: Icons.workspace_premium_rounded,
                startColor: const Color(0xFF243B53),
                endColor: const Color(0xFF486581),
                stats: [
                  IntroStat('الحالة', subscription.statusLabel),
                  IntroStat(
                    'المتبقي',
                    subscription.remainingDays == null
                        ? 'غير محدد'
                        : '${subscription.remainingDays} يوم',
                  ),
                  IntroStat(
                    'كود العميل',
                    subscription.clientCode.isEmpty
                        ? 'غير محدد'
                        : subscription.clientCode,
                  ),
                ],
              ),
              const SizedBox(height: 16),
              LayoutBuilder(
                builder: (context, constraints) {
                  final compact = constraints.maxWidth < 760;
                  final cardWidth = compact
                      ? constraints.maxWidth
                      : (constraints.maxWidth - 14) / 2;
                  final totalDays = (subscription.totalDays ?? 0).toDouble();
                  final remaining = (subscription.remainingDays ?? 0)
                      .toDouble();
                  final progress = totalDays <= 0
                      ? 0.0
                      : (remaining / totalDays).clamp(0.0, 1.0).toDouble();

                  return Wrap(
                    spacing: 14,
                    runSpacing: 14,
                    children: [
                      SizedBox(
                        width: cardWidth,
                        child: ProgressInsightCard(
                          title: 'المدة المتبقية',
                          value: _remainingLabel(subscription),
                          subtitle:
                              'الحالة الحالية: ${subscription.statusLabel}',
                          progress: subscription.expired ? 0 : progress,
                          icon: Icons.timer_outlined,
                          color: _subscriptionColor(subscription),
                        ),
                      ),
                      SizedBox(
                        width: cardWidth,
                        child: SectionCard(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              const SectionHeader(
                                title: 'ملخص الاشتراك',
                                subtitle:
                                    'نظرة سريعة على الكود والعميل وتاريخ انتهاء الخدمة.',
                              ),
                              const SizedBox(height: 12),
                              Wrap(
                                spacing: 10,
                                runSpacing: 10,
                                children: [
                                  SoftBadge(
                                    label: subscription.clientCode.isEmpty
                                        ? 'بدون كود'
                                        : 'الكود ${subscription.clientCode}',
                                    color: AppColors.info,
                                  ),
                                  SoftBadge(
                                    label: subscription.expired
                                        ? 'منتهي'
                                        : 'نشط',
                                    color: _subscriptionColor(subscription),
                                  ),
                                  SoftBadge(
                                    label: (subscription.totalDays ?? 0) > 0
                                        ? 'مدة ${subscription.totalDays} يوم'
                                        : 'المدة غير محددة',
                                    color: AppColors.brandSecondary,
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
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Expanded(
                          child: SectionHeader(
                            title: 'تفاصيل الاشتراك',
                            subtitle:
                                'البيانات الفعلية الخاصة باشتراك العميل والحساب الحالي.',
                          ),
                        ),
                        const SizedBox(width: 12),
                        SoftBadge(
                          label: _remainingLabel(subscription),
                          color: _subscriptionColor(subscription),
                        ),
                      ],
                    ),
                    const SizedBox(height: 14),
                    InfoRow(
                      label: 'اسم العميل / الشركة',
                      value: subscription.companyName.isEmpty
                          ? 'غير محدد'
                          : subscription.companyName,
                    ),
                    InfoRow(
                      label: 'رقم الهاتف',
                      value: subscription.phoneNumber.isEmpty
                          ? 'غير محدد'
                          : subscription.phoneNumber,
                    ),
                    InfoRow(
                      label: 'كود العميل',
                      value: subscription.clientCode.isEmpty
                          ? 'غير محدد'
                          : subscription.clientCode,
                    ),
                    InfoRow(
                      label: 'بداية الاشتراك',
                      value: _formatDate(subscription.subscriptionStartDate),
                    ),
                    InfoRow(
                      label: 'نهاية الاشتراك',
                      value: _formatDate(subscription.subscriptionEndDate),
                    ),
                    InfoRow(
                      label: 'مدة الاشتراك',
                      value: (subscription.totalDays ?? 0) > 0
                          ? '${subscription.totalDays} يوم'
                          : 'غير محدد',
                    ),
                  ],
                ),
              ),
            ],
          ),
        );
      },
    );
  }
}
