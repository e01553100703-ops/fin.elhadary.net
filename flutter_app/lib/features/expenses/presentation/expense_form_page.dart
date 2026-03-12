import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/network/api_client.dart';
import '../../../shared/sync/sync_controller.dart';
import '../../../shared/widgets/states.dart';
import '../../sales/sales_repository.dart';
import '../expenses_repository.dart';

class ExpenseFormPage extends ConsumerStatefulWidget {
  const ExpenseFormPage({super.key, this.expenseId});

  final int? expenseId;

  @override
  ConsumerState<ExpenseFormPage> createState() => _ExpenseFormPageState();
}

class _ExpenseFormPageState extends ConsumerState<ExpenseFormPage> {
  final _formKey = GlobalKey<FormState>();
  final _titleController = TextEditingController();
  final _descriptionController = TextEditingController();
  final _amountController = TextEditingController();
  final _dateController = TextEditingController(
    text: DateTime.now().toIso8601String().split('T').first,
  );
  bool _saving = false;
  String? _error;
  String _priority = 'important';
  int? _cashAccountId;
  List<CashAccountEntity> _cashAccounts = const [];

  @override
  void initState() {
    super.initState();
    if (_canAccessForm) {
      WidgetsBinding.instance.addPostFrameCallback((_) => _loadMeta());
    }
  }

  bool get _editing => widget.expenseId != null;

  bool get _canAccessForm {
    final user = ref.read(authControllerProvider).user;
    return _editing ? (canManageExpenses(user) || canCreateExpense(user)) : canCreateExpense(user);
  }

  Future<void> _loadMeta() async {
    final cashAccounts = await ref
        .read(salesRepositoryProvider)
        .fetchCashAccounts();
    ExpenseEntity? expense;
    if (widget.expenseId != null) {
      expense = await ref
          .read(expensesRepositoryProvider)
          .fetchExpense(widget.expenseId!);
    }
    if (!mounted) {
      return;
    }
    setState(() {
      _cashAccounts = cashAccounts;
      _cashAccountId ??= cashAccounts.isNotEmpty ? cashAccounts.first.id : null;
      if (expense != null) {
        _titleController.text = expense.title;
        _descriptionController.text = expense.description;
        _amountController.text = expense.amount.toStringAsFixed(2);
        _dateController.text = expense.expenseDate;
        _priority = expense.priority;
        _cashAccountId = expense.cashAccountId;
      }
    });
  }

  @override
  void dispose() {
    _titleController.dispose();
    _descriptionController.dispose();
    _amountController.dispose();
    _dateController.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (!_formKey.currentState!.validate()) {
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    final payload = {
      'title': _titleController.text.trim(),
      'description': _descriptionController.text.trim(),
      'amount': double.tryParse(_amountController.text.trim()) ?? 0,
      'expense_date': _dateController.text.trim(),
      'priority': _priority,
      'cash_account_id': _cashAccountId ?? 0,
    };
    try {
      if (widget.expenseId == null) {
        await ref.read(expensesRepositoryProvider).createExpense(payload);
      } else {
        await ref
            .read(expensesRepositoryProvider)
            .updateExpense(widget.expenseId!, payload);
      }
      if (mounted) {
        context.pop();
      }
    } on ApiException catch (error) {
      if (widget.expenseId == null && error.isNetworkError) {
        await ref.read(syncControllerProvider.notifier).queueExpense(payload);
        if (!mounted) {
          return;
        }
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text(
              'تم حفظ المصروف محليًا وسيتم رفعه تلقائيًا عند عودة الاتصال.',
            ),
          ),
        );
        context.pop();
        return;
      }
      setState(() {
        _error = error.toString();
      });
    } catch (error) {
      setState(() {
        _error = error.toString();
      });
    } finally {
      if (mounted) {
        setState(() {
          _saving = false;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    if (!_canAccessForm) {
      return ForbiddenView(
        message: _editing
            ? 'صلاحياتك لا تسمح بتعديل المصروفات.'
            : 'صلاحياتك لا تسمح بتسجيل مصروف جديد.',
      );
    }
    final editing = _editing;

    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
      children: [
        PageIntroCard(
          title: editing ? 'تعديل مصروف' : 'تسجيل مصروف',
          subtitle: 'أدخل بيانات المصروف وحدد الصندوق الذي تم الصرف منه.',
          icon: editing ? Icons.edit_note_rounded : Icons.receipt_rounded,
          startColor: const Color(0xFF8E5C42),
          endColor: const Color(0xFFC07A52),
        ),
        const SizedBox(height: 16),
        SectionCard(
          child: Form(
            key: _formKey,
            child: Column(
              children: [
                TextFormField(
                  controller: _titleController,
                  decoration: const InputDecoration(labelText: 'عنوان المصروف'),
                  validator: (value) => (value == null || value.trim().isEmpty)
                      ? 'العنوان مطلوب'
                      : null,
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _amountController,
                  decoration: const InputDecoration(labelText: 'المبلغ'),
                  keyboardType: const TextInputType.numberWithOptions(
                    decimal: true,
                  ),
                  validator: (value) =>
                      ((double.tryParse(value?.trim() ?? '') ?? 0) <= 0)
                      ? 'أدخل مبلغًا صحيحًا'
                      : null,
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _dateController,
                  decoration: const InputDecoration(labelText: 'تاريخ الصرف'),
                ),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  initialValue: _priority,
                  decoration: const InputDecoration(labelText: 'درجة الأهمية'),
                  items: const [
                    DropdownMenuItem(
                      value: 'critical',
                      child: Text('مهم جدًا'),
                    ),
                    DropdownMenuItem(
                      value: 'important',
                      child: Text('متوسط الأهمية'),
                    ),
                    DropdownMenuItem(value: 'optional', child: Text('غير مهم')),
                  ],
                  onChanged: (value) =>
                      setState(() => _priority = value ?? 'important'),
                ),
                const SizedBox(height: 12),
                DropdownButtonFormField<int>(
                  initialValue: _cashAccountId,
                  decoration: const InputDecoration(labelText: 'الصندوق'),
                  items: _cashAccounts
                      .map(
                        (account) => DropdownMenuItem(
                          value: account.id,
                          child: Text(account.name),
                        ),
                      )
                      .toList(),
                  onChanged: (value) => setState(() => _cashAccountId = value),
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _descriptionController,
                  maxLines: 4,
                  decoration: const InputDecoration(labelText: 'الوصف'),
                ),
                if ((_error ?? '').isNotEmpty) ...[
                  const SizedBox(height: 14),
                  Container(
                    width: double.infinity,
                    padding: const EdgeInsets.all(14),
                    decoration: BoxDecoration(
                      color: Colors.red.shade50,
                      borderRadius: BorderRadius.circular(18),
                    ),
                    child: Text(
                      _error!,
                      style: TextStyle(color: Colors.red.shade700),
                    ),
                  ),
                ],
                const SizedBox(height: 18),
                SizedBox(
                  width: double.infinity,
                  child: FilledButton(
                    onPressed: _saving ? null : _save,
                    style: FilledButton.styleFrom(
                      padding: const EdgeInsets.symmetric(vertical: 16),
                    ),
                    child: _saving
                        ? const SizedBox(
                            width: 22,
                            height: 22,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          )
                        : Text(editing ? 'تحديث المصروف' : 'حفظ المصروف'),
                  ),
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }
}
