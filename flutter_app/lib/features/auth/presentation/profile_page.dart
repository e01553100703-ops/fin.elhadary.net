import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/auth/permission_utils.dart';
import '../../../shared/server/server_capabilities.dart';
import '../../../shared/sync/sync_controller.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../auth_controller.dart';

class ProfilePage extends ConsumerWidget {
  const ProfilePage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final auth = ref.watch(authControllerProvider);
    final capabilitiesAsync = ref.watch(serverCapabilitiesProvider);
    final syncState = ref.watch(syncControllerProvider);
    final user = auth.user;
    if (user == null) {
      return const LoadingView(label: 'جاري تحميل الحساب...');
    }

    final openSettings = canOpenSettings(user);
    final viewLogs = canViewLogs(user);
    final manageSuppliers = canManageSuppliers(user);
    final manageEmployees = canManageEmployees(user);
    final openExpenses = canViewExpenses(user) || canCreateExpense(user);
    final viewReports = canViewReports(user);
    final openCash = canViewCash(user);
    final capabilities = capabilitiesAsync.maybeWhen(
      data: (value) => value,
      orElse: ServerCapabilities.all,
    );
    final adminLikeAccess =
        openSettings || viewLogs || manageSuppliers || manageEmployees;

    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
      children: [
        PageIntroCard(
          title: user.fullName,
          subtitle: 'لوحة الحساب الشخصي والوحدات المتاحة للمستخدم الحالي.',
          icon: Icons.account_circle_rounded,
          startColor: const Color(0xFF243B53),
          endColor: const Color(0xFF486581),
          stats: [
            IntroStat('اسم المستخدم', user.username),
            IntroStat('الدور', user.role),
            IntroStat(
              'الصلاحيات',
              formatCompactNumber(user.permissions.length),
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

            return Wrap(
              spacing: 14,
              runSpacing: 14,
              children: [
                SizedBox(
                  width: cardWidth,
                  child: ProgressInsightCard(
                    title: 'قوة الوصول',
                    value:
                        '${formatCompactNumber(user.permissions.length)} صلاحية',
                    subtitle: adminLikeAccess
                        ? 'هذا الحساب لديه صلاحيات تشغيلية أو إدارية واسعة.'
                        : 'هذا الحساب يعمل ضمن نطاق تشغيلي محدود.',
                    progress: (user.permissions.length / 12)
                        .clamp(0.0, 1.0)
                        .toDouble(),
                    icon: Icons.admin_panel_settings_rounded,
                    color: adminLikeAccess
                        ? AppColors.brandSecondary
                        : AppColors.info,
                  ),
                ),
                SizedBox(
                  width: cardWidth,
                  child: SectionCard(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const SectionHeader(
                          title: 'ملخص الحساب',
                          subtitle:
                              'نظرة سريعة على الدور الحالي والوحدات المتاحة من داخل التطبيق.',
                        ),
                        const SizedBox(height: 12),
                        Wrap(
                          spacing: 10,
                          runSpacing: 10,
                          children: [
                            SoftBadge(
                              label: user.role,
                              color: AppColors.brandPrimary,
                            ),
                            SoftBadge(
                              label: openCash ? 'وصول للصندوق' : 'بدون صندوق',
                              color: openCash
                                  ? AppColors.success
                                  : AppColors.warning,
                            ),
                            SoftBadge(
                              label: viewReports
                                  ? 'تقارير متاحة'
                                  : 'تقارير غير متاحة',
                              color: viewReports
                                  ? AppColors.info
                                  : AppColors.inkMuted,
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
                title: 'بيانات الحساب',
                subtitle:
                    'الهوية الحالية للمستخدم وعدد الصلاحيات الفعلية المرتبطة به.',
              ),
              const SizedBox(height: 10),
              InfoRow(label: 'الاسم', value: user.fullName),
              InfoRow(label: 'المستخدم', value: user.username),
              InfoRow(label: 'الدور', value: user.role),
              InfoRow(
                label: 'عدد الصلاحيات',
                value: formatCompactNumber(user.permissions.length),
              ),
            ],
          ),
        ),
        const SizedBox(height: 16),
        if (syncState.hasOperations) ...[
          SectionCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const SectionHeader(
                  title: 'حالة المزامنة',
                  subtitle:
                      'متابعة سريعة للعمليات المحلية والتعارضات قبل الانتقال إلى مركز المزامنة.',
                ),
                const SizedBox(height: 10),
                Wrap(
                  spacing: 10,
                  runSpacing: 10,
                  children: [
                    SoftBadge(
                      label:
                          'بانتظار الرفع ${formatCompactNumber(syncState.pendingCount)}',
                      color: AppColors.info,
                    ),
                    if (syncState.conflictCount > 0)
                      SoftBadge(
                        label:
                            'تعارضات ${formatCompactNumber(syncState.conflictCount)}',
                        color: AppColors.danger,
                      ),
                  ],
                ),
                const SizedBox(height: 12),
                FilledButton.tonal(
                  onPressed: () => context.push('/sync'),
                  child: const Text('فتح مركز المزامنة'),
                ),
              ],
            ),
          ),
          const SizedBox(height: 16),
        ],
        SectionCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const SectionHeader(
                title: 'أهم الصلاحيات',
                subtitle:
                    'الصلاحيات الأكثر تأثيرًا في الواجهة الحالية للمستخدم.',
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 10,
                runSpacing: 10,
                children: [
                  for (final permission in user.permissions.take(12))
                    SoftBadge(label: permission, color: AppColors.info),
                ],
              ),
            ],
          ),
        ),
        const SizedBox(height: 16),
        if (capabilitiesAsync.hasValue && capabilities.serverOutdated) ...[
          SectionCard(
            child: Row(
              children: [
                Icon(Icons.info_outline_rounded, color: Colors.orange.shade800),
                const SizedBox(width: 12),
                const Expanded(
                  child: Text(
                    'الخادم الحالي أقدم من نسخة التطبيق، لذلك تم إخفاء الوحدات غير المرفوعة عليه.',
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 16),
        ],
        SectionCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const SectionHeader(
                title: 'روابط سريعة',
                subtitle:
                    'انتقالات مباشرة إلى أهم الوحدات المرتبطة بالحساب والإدارة.',
              ),
              const SizedBox(height: 12),
              _AccountActionTile(
                icon: Icons.sync_rounded,
                title: 'مركز المزامنة',
                subtitle: 'متابعة العمليات المحلية والتعارضات',
                color: AppColors.info,
                onTap: () => context.push('/sync'),
              ),
              _AccountActionTile(
                icon: Icons.workspace_premium_rounded,
                title: 'معلومات الاشتراك',
                subtitle: 'عرض مدة الاشتراك وبيانات العميل الحالية',
                color: AppColors.brandSecondary,
                onTap: () => context.push('/subscription'),
              ),
              if (openCash)
                _AccountActionTile(
                  icon: Icons.account_balance_wallet_rounded,
                  title: 'الصناديق النقدية',
                  subtitle: 'متابعة الأرصدة والحركات اليومية',
                  color: AppColors.brandPrimary,
                  onTap: () => context.push('/cash'),
                ),
              if (capabilities.supports(ServerFeature.suppliers) &&
                  manageSuppliers)
                _AccountActionTile(
                  icon: Icons.local_shipping_rounded,
                  title: 'الموردون',
                  subtitle: 'إدارة الموردين ومتابعة مستحقاتهم',
                  color: const Color(0xFF6B4A7A),
                  onTap: () => context.push('/suppliers'),
                ),
              if (capabilities.supports(ServerFeature.employees) &&
                  manageEmployees)
                _AccountActionTile(
                  icon: Icons.badge_rounded,
                  title: 'الموظفون',
                  subtitle: 'إدارة الموظفين وحركات الرواتب',
                  color: const Color(0xFF315B63),
                  onTap: () => context.push('/employees'),
                ),
              if (capabilities.supports(ServerFeature.expenses) && openExpenses)
                _AccountActionTile(
                  icon: Icons.receipt_rounded,
                  title: 'المصروفات',
                  subtitle: 'تسجيل المصروفات ومراجعتها',
                  color: AppColors.danger,
                  onTap: () => context.push(
                    canViewExpenses(user) ? '/expenses' : '/expenses/new',
                  ),
                ),
              if (capabilities.supports(ServerFeature.reports) && viewReports)
                _AccountActionTile(
                  icon: Icons.analytics_rounded,
                  title: 'التقارير',
                  subtitle: 'ملخص الأداء المالي والتشغيلي',
                  color: AppColors.info,
                  onTap: () => context.push('/reports'),
                ),
              if (capabilities.supports(ServerFeature.chat))
                _AccountActionTile(
                  icon: Icons.forum_rounded,
                  title: 'الدردشة الداخلية',
                  subtitle: 'مراسلة سريعة بين مستخدمي النظام',
                  color: const Color(0xFF486581),
                  onTap: () => context.push('/chat'),
                ),
              if (openSettings && capabilities.supports(ServerFeature.settings))
                _AccountActionTile(
                  icon: Icons.settings_rounded,
                  title: 'الإعدادات',
                  subtitle: 'إدارة المستخدمين والطباعة',
                  color: const Color(0xFF243B53),
                  onTap: () => context.push('/settings'),
                ),
              if (viewLogs && capabilities.supports(ServerFeature.logs))
                _AccountActionTile(
                  icon: Icons.history_rounded,
                  title: 'سجل النشاط',
                  subtitle: 'مراجعة عمليات النظام',
                  color: AppColors.brandSecondary,
                  onTap: () => context.push('/logs'),
                ),
            ],
          ),
        ),
        const SizedBox(height: 16),
        FilledButton.icon(
          onPressed: () => ref.read(authControllerProvider.notifier).logout(),
          style: FilledButton.styleFrom(
            backgroundColor: AppColors.danger,
            foregroundColor: Colors.white,
            padding: const EdgeInsets.symmetric(vertical: 16),
          ),
          icon: const Icon(Icons.logout_rounded),
          label: const Text('تسجيل الخروج'),
        ),
      ],
    );
  }
}

class _AccountActionTile extends StatelessWidget {
  const _AccountActionTile({
    required this.icon,
    required this.title,
    required this.subtitle,
    required this.color,
    required this.onTap,
  });

  final IconData icon;
  final String title;
  final String subtitle;
  final Color color;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: InkWell(
        borderRadius: BorderRadius.circular(22),
        onTap: onTap,
        child: Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            color: color.withValues(alpha: 0.07),
            borderRadius: BorderRadius.circular(22),
            border: Border.all(color: color.withValues(alpha: 0.12)),
          ),
          child: Row(
            children: [
              Container(
                width: 46,
                height: 46,
                decoration: BoxDecoration(
                  color: color.withValues(alpha: 0.12),
                  borderRadius: BorderRadius.circular(16),
                ),
                alignment: Alignment.center,
                child: Icon(icon, color: color),
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      title,
                      style: Theme.of(context).textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w700,
                        color: AppColors.ink,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      subtitle,
                      style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                        color: AppColors.inkMuted,
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 12),
              Icon(Icons.arrow_forward_ios_rounded, size: 16, color: color),
            ],
          ),
        ),
      ),
    );
  }
}
