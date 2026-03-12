import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/offline/offline_models.dart';
import '../../../shared/sync/sync_controller.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';

class SyncCenterPage extends ConsumerWidget {
  const SyncCenterPage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final syncState = ref.watch(syncControllerProvider);
    final operations = [...syncState.operations]
      ..sort((left, right) {
        final leftRank = _statusRank(left.status);
        final rightRank = _statusRank(right.status);
        if (leftRank != rightRank) {
          return leftRank.compareTo(rightRank);
        }
        return right.updatedAt.compareTo(left.updatedAt);
      });
    final totalOperations = syncState.operations.length;
    final pendingRatio = totalOperations <= 0
        ? 0.0
        : (syncState.pendingCount / totalOperations).clamp(0.0, 1.0).toDouble();

    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
      children: [
        PageIntroCard(
          title: 'المزامنة',
          subtitle:
              'متابعة العمليات المحلية المعلقة، معرفة التعارضات، وإعادة رفعها عند استقرار الاتصال.',
          icon: Icons.sync_rounded,
          startColor: const Color(0xFF355070),
          endColor: const Color(0xFF6D597A),
          action: FilledButton.tonal(
            onPressed: syncState.syncing
                ? null
                : () => ref.read(syncControllerProvider.notifier).syncNow(),
            child: Text(syncState.syncing ? 'جاري الرفع' : 'مزامنة الآن'),
          ),
          stats: [
            IntroStat('معلقة', formatCompactNumber(syncState.pendingCount)),
            IntroStat('متعارضة', formatCompactNumber(syncState.conflictCount)),
            IntroStat('آخر مزامنة', _formatLastSync(syncState.lastSyncAt)),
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
                    title: 'جاهزية المزامنة',
                    value:
                        '${formatCompactNumber(syncState.pendingCount)} عملية',
                    subtitle: syncState.syncing
                        ? 'التطبيق يرفع البيانات الآن إلى الخادم.'
                        : 'العمليات المعلقة ستُرفع تلقائيًا أو يدويًا عند الطلب.',
                    progress: pendingRatio,
                    icon: Icons.sync_problem_rounded,
                    color: syncState.conflictCount > 0
                        ? AppColors.danger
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
                          title: 'ملخص الحالة',
                          subtitle:
                              'عدد العمليات المعلقة والمتعارضة وما إذا كانت هناك مزامنة جارية الآن.',
                        ),
                        const SizedBox(height: 12),
                        Wrap(
                          spacing: 10,
                          runSpacing: 10,
                          children: [
                            SoftBadge(
                              label:
                                  'الإجمالي ${formatCompactNumber(totalOperations)}',
                              color: AppColors.brandPrimary,
                            ),
                            SoftBadge(
                              label:
                                  'بانتظار ${formatCompactNumber(syncState.pendingCount)}',
                              color: AppColors.info,
                            ),
                            SoftBadge(
                              label:
                                  'تعارضات ${formatCompactNumber(syncState.conflictCount)}',
                              color: syncState.conflictCount > 0
                                  ? AppColors.danger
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
                title: 'ملخص سريع',
                subtitle:
                    'آخر رسالة من النظام، إمكانية إعادة المزامنة، والوصول إلى شاشة الإدارة التفصيلية.',
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 10,
                runSpacing: 10,
                children: [
                  SoftBadge(
                    label:
                        'إجمالي العمليات ${formatCompactNumber(syncState.operations.length)}',
                    color: const Color(0xFF355070),
                  ),
                  SoftBadge(
                    label:
                        'بانتظار الرفع ${formatCompactNumber(syncState.pendingCount)}',
                    color: const Color(0xFF5A6F8C),
                  ),
                  if (syncState.conflictCount > 0)
                    SoftBadge(
                      label:
                          'تحتاج مراجعة ${formatCompactNumber(syncState.conflictCount)}',
                      color: const Color(0xFFB55D4C),
                    ),
                ],
              ),
              if ((syncState.lastMessage ?? '').isNotEmpty) ...[
                const SizedBox(height: 12),
                Text(
                  syncState.lastMessage!,
                  style: Theme.of(
                    context,
                  ).textTheme.bodySmall?.copyWith(color: AppColors.inkMuted),
                ),
              ],
              if (syncState.conflictCount > 0) ...[
                const SizedBox(height: 12),
                FilledButton.tonalIcon(
                  onPressed: syncState.syncing
                      ? null
                      : () => ref
                            .read(syncControllerProvider.notifier)
                            .retryConflicts(),
                  icon: const Icon(Icons.refresh_rounded),
                  label: const Text('إعادة محاولة التعارضات'),
                ),
              ],
            ],
          ),
        ),
        const SizedBox(height: 16),
        if (operations.isEmpty)
          const SectionCard(
            child: EmptyView(
              message:
                  'لا توجد عمليات محلية معلقة. كل البيانات مرفوعة على السيرفر.',
            ),
          )
        else ...[
          for (final operation in operations) ...[
            _SyncOperationCard(operation: operation),
            const SizedBox(height: 12),
          ],
        ],
      ],
    );
  }
}

class _SyncOperationCard extends ConsumerWidget {
  const _SyncOperationCard({required this.operation});

  final QueuedSyncOperation operation;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final syncState = ref.watch(syncControllerProvider);
    final statusColor = _statusColor(operation.status);
    final moduleColor = _moduleColor(operation.kind);

    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: operation.isConflict
            ? AppColors.danger.withValues(alpha: 0.06)
            : AppColors.surface,
        borderRadius: AppRadius.card,
        boxShadow: AppShadows.card,
        border: Border.all(color: moduleColor.withValues(alpha: 0.16)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      operation.title,
                      style: Theme.of(context).textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                    const SizedBox(height: 6),
                    Text(
                      '${operation.kindLabel} • ${operation.operationDate.isEmpty ? 'بدون تاريخ' : operation.operationDate}',
                      style: Theme.of(context).textTheme.bodySmall?.copyWith(
                        color: AppColors.inkMuted,
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 12),
              Column(
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  SoftBadge(label: operation.kindLabel, color: moduleColor),
                  const SizedBox(height: 8),
                  SoftBadge(label: operation.statusLabel, color: statusColor),
                ],
              ),
            ],
          ),
          const SizedBox(height: 12),
          Wrap(
            spacing: 10,
            runSpacing: 10,
            children: [
              SoftBadge(
                label: 'الإجمالي ${formatCurrency(operation.totalAmount)}',
                color: const Color(0xFF1B6D60),
              ),
              SoftBadge(
                label: 'عدد البنود ${formatCompactNumber(operation.itemCount)}',
                color: const Color(0xFF5A6F8C),
              ),
              SoftBadge(
                label: 'محاولات ${formatCompactNumber(operation.attempts)}',
                color: const Color(0xFF7C6F64),
              ),
            ],
          ),
          if ((operation.lastError ?? '').isNotEmpty) ...[
            const SizedBox(height: 12),
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: AppColors.danger.withValues(alpha: 0.08),
                borderRadius: BorderRadius.circular(16),
              ),
              child: Text(
                operation.lastError!,
                style: Theme.of(
                  context,
                ).textTheme.bodySmall?.copyWith(color: AppColors.danger),
              ),
            ),
          ],
          const SizedBox(height: 14),
          Wrap(
            spacing: 10,
            runSpacing: 10,
            children: [
              FilledButton.tonalIcon(
                onPressed: syncState.syncing || operation.isSyncing
                    ? null
                    : () => ref
                          .read(syncControllerProvider.notifier)
                          .retryOperation(operation.localId),
                icon: const Icon(Icons.sync_rounded),
                label: Text(
                  operation.isConflict ? 'إعادة المحاولة' : 'رفع الآن',
                ),
              ),
              OutlinedButton.icon(
                onPressed: () => context.push(operation.routePath),
                icon: const Icon(Icons.open_in_new_rounded),
                label: const Text('فتح القسم'),
              ),
              TextButton.icon(
                onPressed: syncState.syncing
                    ? null
                    : () => _confirmDiscard(context, ref),
                icon: const Icon(Icons.delete_outline_rounded),
                label: const Text('حذف المحلي'),
              ),
            ],
          ),
        ],
      ),
    );
  }

  Future<void> _confirmDiscard(BuildContext context, WidgetRef ref) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('حذف العملية المحلية'),
        content: Text(
          'سيتم حذف "${operation.title}" من قائمة المزامنة ولن تُرفع إلى السيرفر. هل تريد المتابعة؟',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('إلغاء'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            style: FilledButton.styleFrom(
              backgroundColor: const Color(0xFFB55D4C),
            ),
            child: const Text('حذف'),
          ),
        ],
      ),
    );

    if (confirmed == true && context.mounted) {
      await ref
          .read(syncControllerProvider.notifier)
          .discardOperation(operation.localId);
    }
  }
}

int _statusRank(String status) => switch (status) {
  'conflict' => 0,
  'syncing' => 1,
  _ => 2,
};

Color _statusColor(String status) => switch (status) {
  'conflict' => const Color(0xFFB55D4C),
  'syncing' => const Color(0xFF355070),
  _ => const Color(0xFF5A6F8C),
};

Color _moduleColor(String kind) => switch (kind) {
  'sale' => const Color(0xFFD58B28),
  'purchase' => const Color(0xFF8C6BB1),
  'expense' => const Color(0xFFC07A52),
  'cash_transaction' || 'cash_transfer' => const Color(0xFF2F7D8C),
  _ => const Color(0xFF486581),
};

String _formatLastSync(String? value) {
  if (value == null || value.isEmpty) {
    return '—';
  }
  final normalized = value.replaceFirst('T', ' ');
  return normalized.length > 16 ? normalized.substring(0, 16) : normalized;
}
