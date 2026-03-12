import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/widgets/states.dart';
import '../expenses_repository.dart';

class ExpenseDetailsPage extends ConsumerStatefulWidget {
  const ExpenseDetailsPage({super.key, required this.expenseId});

  final int expenseId;

  @override
  ConsumerState<ExpenseDetailsPage> createState() => _ExpenseDetailsPageState();
}

class _ExpenseDetailsPageState extends ConsumerState<ExpenseDetailsPage> {
  late Future<ExpenseEntity> _future;

  @override
  void initState() {
    super.initState();
    _future = canViewExpenses(ref.read(authControllerProvider).user)
        ? ref.read(expensesRepositoryProvider).fetchExpense(widget.expenseId)
        : Future.error(StateError('ليس لديك صلاحية لعرض المصروف.'));
  }

  void _reload() {
    setState(() {
      _future = ref.read(expensesRepositoryProvider).fetchExpense(widget.expenseId);
    });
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
    final user = ref.watch(authControllerProvider).user;
    if (!canViewExpenses(user)) {
      return const ForbiddenView(
        message: 'صلاحياتك لا تسمح بعرض تفاصيل المصروف.',
      );
    }

    return FutureBuilder<ExpenseEntity>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل بيانات المصروف...');
        }
        if (snapshot.hasError) {
          return ErrorView(message: snapshot.error.toString(), onRetry: _reload);
        }

        final expense = snapshot.data!;
        final editable = canEditExpense(user, expense);

        return ListView(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
          children: [
            PageIntroCard(
              title: expense.title,
              subtitle: 'تفاصيل المصروف، الصندوق المستخدم، والمستخدم الذي قام بالتسجيل.',
              icon: Icons.receipt_rounded,
              startColor: const Color(0xFF8E5C42),
              endColor: const Color(0xFFC07A52),
              action: editable
                  ? IconButton(
                      onPressed: () => context.push('/expenses/${expense.id}/edit'),
                      icon: const Icon(Icons.edit_rounded, color: Colors.white),
                    )
                  : null,
              stats: [
                IntroStat('القيمة', formatCurrency(expense.amount)),
                IntroStat('الأهمية', _priorityLabel(expense.priority)),
              ],
            ),
            const SizedBox(height: 16),
            SectionCard(
              child: Column(
                children: [
                  InfoRow(label: 'التاريخ', value: expense.expenseDate),
                  InfoRow(label: 'الأهمية', value: _priorityLabel(expense.priority)),
                  InfoRow(label: 'الصندوق', value: expense.cashAccountName),
                  InfoRow(label: 'المستخدم', value: expense.userName),
                  InfoRow(label: 'الوصف', value: expense.description),
                ],
              ),
            ),
          ],
        );
      },
    );
  }
}
