import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/offline/offline_models.dart';
import '../../../shared/sync/sync_controller.dart';
import '../../../shared/widgets/states.dart';
import '../expenses_repository.dart';

class ExpensesPage extends ConsumerStatefulWidget {
  const ExpensesPage({super.key});

  @override
  ConsumerState<ExpensesPage> createState() => _ExpensesPageState();
}

class _ExpensesPageState extends ConsumerState<ExpensesPage> {
  final _searchController = TextEditingController();
  String _priority = '';
  late Future<ExpensesListResult> _future;

  @override
  void initState() {
    super.initState();
    _future = canViewExpenses(ref.read(authControllerProvider).user)
        ? ref.read(expensesRepositoryProvider).fetchExpenses()
        : Future.error(StateError('ليس لديك صلاحية لعرض المصروفات.'));
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  void _load([String search = '']) {
    setState(() {
      _future = ref
          .read(expensesRepositoryProvider)
          .fetchExpenses(search: search, priority: _priority);
    });
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    if (!canViewExpenses(user)) {
      return const ForbiddenView(
        message: 'صلاحياتك لا تسمح بعرض المصروفات.',
      );
    }
    final syncState = ref.watch(syncControllerProvider);

    return FutureBuilder<ExpensesListResult>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل المصروفات...');
        }
        if (snapshot.hasError) {
          return ErrorView(message: snapshot.error.toString(), onRetry: _load);
        }

        final result = snapshot.data!;
        final queuedExpenses = syncState.queuedExpenses;

        return RefreshIndicator(
          onRefresh: () async {
            await ref.read(syncControllerProvider.notifier).syncNow();
            _load(_searchController.text.trim());
          },
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'المصروفات',
                subtitle:
                    'متابعة المصاريف حسب الأهمية والمبالغ المصروفة من الصناديق.',
                icon: Icons.receipt_rounded,
                startColor: const Color(0xFF8E5C42),
                endColor: const Color(0xFFC07A52),
                stats: [
                  IntroStat(
                    'إجمالي المصروفات',
                    formatCurrency(result.summary.totalAmount),
                  ),
                  IntroStat(
                    'حرج',
                    formatCurrency(result.summary.criticalTotal),
                  ),
                  IntroStat(
                    'متوسط',
                    formatCurrency(result.summary.importantTotal),
                  ),
                ],
              ),
              const SizedBox(height: 16),
              SearchField(
                controller: _searchController,
                hint: 'ابحث بعنوان المصروف أو الوصف',
                onSubmitted: _load,
              ),
              const SizedBox(height: 12),
              DropdownButtonFormField<String>(
                initialValue: _priority,
                decoration: const InputDecoration(
                  labelText: 'تصفية حسب الأهمية',
                ),
                items: const [
                  DropdownMenuItem(value: '', child: Text('كل الأولويات')),
                  DropdownMenuItem(value: 'critical', child: Text('مهم جدًا')),
                  DropdownMenuItem(
                    value: 'important',
                    child: Text('متوسط الأهمية'),
                  ),
                  DropdownMenuItem(value: 'optional', child: Text('غير مهم')),
                ],
                onChanged: (value) {
                  _priority = value ?? '';
                  _load(_searchController.text.trim());
                },
              ),
              const SizedBox(height: 12),
              if (canCreateExpense(user) || canManageExpenses(user))
                FilledButton.icon(
                  onPressed: () => context.push('/expenses/new'),
                  icon: const Icon(Icons.add_rounded),
                  label: const Text('تسجيل مصروف جديد'),
                ),
              if (syncState.pendingExpensesCount > 0 ||
                  syncState.conflictExpensesCount > 0) ...[
                const SizedBox(height: 16),
                SectionCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        syncState.syncing
                            ? 'جاري المزامنة...'
                            : 'حالة مزامنة المصروفات',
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
                                'بانتظار الرفع ${formatCompactNumber(syncState.pendingExpensesCount)}',
                            color: const Color(0xFF5A6F8C),
                          ),
                          if (syncState.conflictExpensesCount > 0)
                            SoftBadge(
                              label:
                                  'تعارضات ${formatCompactNumber(syncState.conflictExpensesCount)}',
                              color: const Color(0xFFB55D4C),
                            ),
                        ],
                      ),
                    ],
                  ),
                ),
              ],
              const SizedBox(height: 16),
              if (queuedExpenses.isNotEmpty) ...[
                Text(
                  'مصروفات محلية بانتظار المزامنة',
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: 12),
                for (final expense in queuedExpenses) ...[
                  _QueuedExpenseCard(expense: expense),
                  const SizedBox(height: 12),
                ],
              ],
              if (result.items.isEmpty && queuedExpenses.isEmpty)
                const SectionCard(
                  child: EmptyView(message: 'لا توجد مصروفات لعرضها حاليًا.'),
                )
              else
                for (final expense in result.items) ...[
                  _ExpenseCard(expense: expense),
                  const SizedBox(height: 12),
                ],
            ],
          ),
        );
      },
    );
  }
}

class _QueuedExpenseCard extends StatelessWidget {
  const _QueuedExpenseCard({required this.expense});

  final QueuedSyncOperation expense;

  @override
  Widget build(BuildContext context) {
    final badgeColor = expense.isConflict
        ? const Color(0xFFB55D4C)
        : const Color(0xFF5A6F8C);
    final badgeLabel = expense.isConflict ? 'تحتاج مراجعة' : 'بانتظار المزامنة';

    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: expense.isConflict
            ? const Color(0xFFFFF4EF)
            : const Color(0xFFF9F4EF),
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
                  expense.title,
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
            'مصروف محلي • ${expense.operationDate}',
            style: Theme.of(
              context,
            ).textTheme.bodySmall?.copyWith(color: const Color(0xFF61706F)),
          ),
          const SizedBox(height: 12),
          SoftBadge(
            label: formatCurrency(expense.totalAmount),
            color: const Color(0xFF8E5C42),
          ),
          if ((expense.lastError ?? '').isNotEmpty) ...[
            const SizedBox(height: 10),
            Text(
              expense.lastError!,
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

class _ExpenseCard extends StatelessWidget {
  const _ExpenseCard({required this.expense});

  final ExpenseEntity expense;

  Color _priorityColor(String priority) {
    switch (priority) {
      case 'critical':
        return const Color(0xFFB55D4C);
      case 'optional':
        return const Color(0xFF5A6F8C);
      default:
        return const Color(0xFF8E5C42);
    }
  }

  String _priorityLabel(String priority) {
    switch (priority) {
      case 'critical':
        return 'مهم جدًا';
      case 'optional':
        return 'غير مهم';
      default:
        return 'متوسط الأهمية';
    }
  }

  @override
  Widget build(BuildContext context) {
    final color = _priorityColor(expense.priority);

    return InkWell(
      borderRadius: BorderRadius.circular(28),
      onTap: () => context.push('/expenses/${expense.id}'),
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
                    expense.title,
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                SoftBadge(
                  label: _priorityLabel(expense.priority),
                  color: color,
                ),
              ],
            ),
            const SizedBox(height: 8),
            Text(
              '${expense.expenseDate} • ${expense.cashAccountName.isEmpty ? 'بدون صندوق' : expense.cashAccountName}',
              style: Theme.of(
                context,
              ).textTheme.bodySmall?.copyWith(color: const Color(0xFF61706F)),
            ),
            const SizedBox(height: 12),
            Wrap(
              spacing: 10,
              runSpacing: 10,
              children: [
                SoftBadge(label: formatCurrency(expense.amount), color: color),
                SoftBadge(
                  label: expense.userName,
                  color: const Color(0xFF5A6F8C),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
