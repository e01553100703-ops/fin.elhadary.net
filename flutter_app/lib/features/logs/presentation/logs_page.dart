import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../logs_repository.dart';

class LogsPage extends ConsumerStatefulWidget {
  const LogsPage({super.key});

  @override
  ConsumerState<LogsPage> createState() => _LogsPageState();
}

class _LogsPageState extends ConsumerState<LogsPage> {
  final _searchController = TextEditingController();
  final _dateFromController = TextEditingController();
  final _dateToController = TextEditingController();

  int _userId = 0;
  String _action = '';
  String _entity = '';
  late Future<LogsListResult> _future;

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  @override
  void dispose() {
    _searchController.dispose();
    _dateFromController.dispose();
    _dateToController.dispose();
    super.dispose();
  }

  Future<LogsListResult> _load() {
    return ref
        .read(logsRepositoryProvider)
        .fetchLogs(
          search: _searchController.text.trim(),
          userId: _userId,
          action: _action,
          entity: _entity,
          dateFrom: _dateFromController.text.trim(),
          dateTo: _dateToController.text.trim(),
        );
  }

  void _reload() {
    setState(() {
      _future = _load();
    });
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<LogsListResult>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل السجل...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final result = snapshot.data!;
        final deleteCount = result.summary.deleteCount;
        final totalActions = result.summary.totalLogs <= 0
            ? 1
            : result.summary.totalLogs;
        final updateRatio = (result.summary.updateCount / totalActions)
            .clamp(0.0, 1.0)
            .toDouble();

        return RefreshIndicator(
          onRefresh: () async => _reload(),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'سجل النشاط',
                subtitle:
                    'مراجعة عمليات الإنشاء والتعديل والحذف ودخول المستخدمين داخل النظام.',
                icon: Icons.history_rounded,
                startColor: const Color(0xFF3B3F58),
                endColor: const Color(0xFF60658A),
                stats: [
                  IntroStat(
                    'إجمالي السجلات',
                    formatCompactNumber(result.summary.totalLogs),
                  ),
                  IntroStat(
                    'إنشاء',
                    formatCompactNumber(result.summary.createCount),
                  ),
                  IntroStat(
                    'تحديث',
                    formatCompactNumber(result.summary.updateCount),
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
                          title: 'حجم التحديثات',
                          value:
                              '${formatCompactNumber(result.summary.updateCount)} سجل',
                          subtitle:
                              'من إجمالي ${formatCompactNumber(result.summary.totalLogs)} عملية مرصودة',
                          progress: updateRatio,
                          icon: Icons.track_changes_rounded,
                          color: AppColors.info,
                        ),
                      ),
                      SizedBox(
                        width: cardWidth,
                        child: SectionCard(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              const SectionHeader(
                                title: 'ملخص السجل',
                                subtitle:
                                    'نظرة سريعة على أكثر أنواع العمليات تسجيلًا في الفترة الحالية.',
                              ),
                              const SizedBox(height: 12),
                              Wrap(
                                spacing: 10,
                                runSpacing: 10,
                                children: [
                                  SoftBadge(
                                    label:
                                        'حذف ${formatCompactNumber(deleteCount)}',
                                    color: AppColors.danger,
                                  ),
                                  SoftBadge(
                                    label:
                                        'إنشاء ${formatCompactNumber(result.summary.createCount)}',
                                    color: AppColors.success,
                                  ),
                                  SoftBadge(
                                    label:
                                        'تحديث ${formatCompactNumber(result.summary.updateCount)}',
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
              SearchField(
                controller: _searchController,
                hint: 'ابحث في التفاصيل أو المستخدم',
                onSubmitted: (_) => _reload(),
              ),
              const SizedBox(height: 12),
              const SectionHeader(
                title: 'فلاتر السجل',
                subtitle:
                    'حدد المستخدم أو نوع العملية أو التاريخ للوصول السريع إلى السجلات المطلوبة.',
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 12,
                runSpacing: 12,
                children: [
                  SizedBox(
                    width: 220,
                    child: DropdownButtonFormField<int>(
                      initialValue: _userId,
                      decoration: const InputDecoration(labelText: 'المستخدم'),
                      items: [
                        const DropdownMenuItem(value: 0, child: Text('الكل')),
                        ...result.filters.users.map(
                          (user) => DropdownMenuItem(
                            value: user.id,
                            child: Text(user.fullName),
                          ),
                        ),
                      ],
                      onChanged: (value) {
                        _userId = value ?? 0;
                        _reload();
                      },
                    ),
                  ),
                  SizedBox(
                    width: 220,
                    child: DropdownButtonFormField<String>(
                      initialValue: _action,
                      decoration: const InputDecoration(labelText: 'الإجراء'),
                      items: result.filters.actions
                          .map(
                            (item) => DropdownMenuItem(
                              value: item.key,
                              child: Text(item.label),
                            ),
                          )
                          .toList(),
                      onChanged: (value) {
                        _action = value ?? '';
                        _reload();
                      },
                    ),
                  ),
                  SizedBox(
                    width: 220,
                    child: DropdownButtonFormField<String>(
                      initialValue: _entity,
                      decoration: const InputDecoration(labelText: 'الكيان'),
                      items: result.filters.entities
                          .map(
                            (item) => DropdownMenuItem(
                              value: item.key,
                              child: Text(item.label),
                            ),
                          )
                          .toList(),
                      onChanged: (value) {
                        _entity = value ?? '';
                        _reload();
                      },
                    ),
                  ),
                  SizedBox(
                    width: 180,
                    child: TextFormField(
                      controller: _dateFromController,
                      decoration: const InputDecoration(labelText: 'من تاريخ'),
                      onFieldSubmitted: (_) => _reload(),
                    ),
                  ),
                  SizedBox(
                    width: 180,
                    child: TextFormField(
                      controller: _dateToController,
                      decoration: const InputDecoration(labelText: 'إلى تاريخ'),
                      onFieldSubmitted: (_) => _reload(),
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 16),
              if (result.items.isEmpty)
                const SectionCard(
                  child: EmptyView(
                    message: 'لا توجد سجلات مطابقة لخيارات التصفية الحالية.',
                  ),
                )
              else
                for (final log in result.items) ...[
                  _LogCard(log: log),
                  const SizedBox(height: 12),
                ],
            ],
          ),
        );
      },
    );
  }
}

class _LogCard extends StatelessWidget {
  const _LogCard({required this.log});

  final AuditLogEntity log;

  @override
  Widget build(BuildContext context) {
    final color = _actionColor(log.action);
    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: AppRadius.card,
        boxShadow: AppShadows.card,
        border: Border.all(color: color.withValues(alpha: 0.12)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                width: 42,
                height: 42,
                decoration: BoxDecoration(
                  color: color.withValues(alpha: 0.1),
                  borderRadius: BorderRadius.circular(14),
                ),
                alignment: Alignment.center,
                child: Icon(_actionIcon(log.action), color: color),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Text(
                  '${log.actionLabel} • ${log.entityLabel}',
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
              SoftBadge(label: log.userName, color: color),
            ],
          ),
          const SizedBox(height: 8),
          Text(
            '${log.createdAt}${log.entityId != null ? ' • #${log.entityId}' : ''}',
            style: Theme.of(
              context,
            ).textTheme.bodySmall?.copyWith(color: AppColors.inkMuted),
          ),
          if (log.details.isNotEmpty) ...[
            const SizedBox(height: 12),
            for (final entry in log.details.entries)
              Container(
                width: double.infinity,
                margin: const EdgeInsets.only(bottom: 8),
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(
                  color: AppColors.bgTop.withValues(alpha: 0.7),
                  borderRadius: BorderRadius.circular(16),
                ),
                child: Text(
                  '${entry.key}: ${entry.value}',
                  style: Theme.of(
                    context,
                  ).textTheme.bodyMedium?.copyWith(color: AppColors.ink),
                ),
              ),
          ],
        ],
      ),
    );
  }
}

Color _actionColor(String action) => switch (action) {
  'delete' => AppColors.danger,
  'create' => AppColors.success,
  'login' => AppColors.brandPrimary,
  _ => AppColors.info,
};

IconData _actionIcon(String action) => switch (action) {
  'delete' => Icons.delete_outline_rounded,
  'create' => Icons.add_task_rounded,
  'login' => Icons.login_rounded,
  _ => Icons.edit_note_rounded,
};
