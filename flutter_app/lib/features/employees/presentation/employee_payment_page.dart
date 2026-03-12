import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/widgets/states.dart';
import '../../sales/sales_repository.dart';
import '../employees_repository.dart';

class EmployeePaymentPage extends ConsumerStatefulWidget {
  const EmployeePaymentPage({super.key, required this.employeeId});

  final int employeeId;

  @override
  ConsumerState<EmployeePaymentPage> createState() =>
      _EmployeePaymentPageState();
}

class _EmployeePaymentPageState extends ConsumerState<EmployeePaymentPage> {
  final _formKey = GlobalKey<FormState>();
  final _amountController = TextEditingController();
  final _dateController = TextEditingController(
    text: DateTime.now().toIso8601String().split('T').first,
  );
  final _referenceController = TextEditingController();
  final _notesController = TextEditingController();

  bool _loading = true;
  bool _saving = false;
  String? _error;
  String _type = 'salary';
  int? _cashAccountId;
  String _employeeName = '';
  List<CashAccountEntity> _cashAccounts = const [];

  bool get _requiresCashAccount => _type != 'deduction';

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadMeta());
  }

  Future<void> _loadMeta() async {
    try {
      final results = await Future.wait([
        ref.read(employeesRepositoryProvider).fetchEmployee(widget.employeeId),
        ref.read(salesRepositoryProvider).fetchCashAccounts(),
      ]);
      final employee = results[0] as EmployeeEntity;
      final cashAccounts = results[1] as List<CashAccountEntity>;
      if (!mounted) {
        return;
      }
      setState(() {
        _employeeName = employee.name;
        _cashAccounts = cashAccounts;
        _cashAccountId = cashAccounts.length == 1
            ? cashAccounts.first.id
            : null;
        _loading = false;
      });
    } catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _loading = false;
        _error = error.toString();
      });
    }
  }

  @override
  void dispose() {
    _amountController.dispose();
    _dateController.dispose();
    _referenceController.dispose();
    _notesController.dispose();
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

    try {
      final payload = {
        'amount': double.tryParse(_amountController.text.trim()) ?? 0,
        'payment_date': _dateController.text.trim(),
        'type': _type,
        'reference': _referenceController.text.trim(),
        'notes': _notesController.text.trim(),
        'cash_account_id': _requiresCashAccount ? (_cashAccountId ?? 0) : 0,
      };
      await ref
          .read(employeesRepositoryProvider)
          .addPayment(widget.employeeId, payload);
      if (mounted) {
        context.pop();
      }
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
    if (_loading) {
      return const LoadingView(label: 'جاري تجهيز بيانات الحركة...');
    }
    if ((_error ?? '').isNotEmpty && _employeeName.isEmpty) {
      return ErrorView(message: _error!, onRetry: _loadMeta);
    }

    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
      children: [
        PageIntroCard(
          title: 'حركة مالية للموظف',
          subtitle: _employeeName.isEmpty
              ? 'تسجيل راتب أو سلفة أو خصم.'
              : 'تسجيل حركة للموظف: $_employeeName',
          icon: Icons.payments_rounded,
          startColor: const Color(0xFF315B63),
          endColor: const Color(0xFF5A6F8C),
        ),
        const SizedBox(height: 16),
        SectionCard(
          child: Form(
            key: _formKey,
            child: Column(
              children: [
                DropdownButtonFormField<String>(
                  initialValue: _type,
                  decoration: const InputDecoration(labelText: 'نوع الحركة'),
                  items: const [
                    DropdownMenuItem(value: 'salary', child: Text('راتب')),
                    DropdownMenuItem(
                      value: 'withdrawal',
                      child: Text('سلفة / سحب'),
                    ),
                    DropdownMenuItem(value: 'deduction', child: Text('خصم')),
                    DropdownMenuItem(value: 'bonus', child: Text('حافز')),
                    DropdownMenuItem(value: 'commission', child: Text('عمولة')),
                  ],
                  onChanged: (value) {
                    setState(() {
                      _type = value ?? 'salary';
                    });
                  },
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
                  decoration: const InputDecoration(labelText: 'تاريخ الحركة'),
                ),
                if (_requiresCashAccount) ...[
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
                    onChanged: (value) =>
                        setState(() => _cashAccountId = value),
                    validator: (value) => _requiresCashAccount && value == null
                        ? 'اختر الصندوق'
                        : null,
                  ),
                ],
                const SizedBox(height: 12),
                TextFormField(
                  controller: _referenceController,
                  decoration: const InputDecoration(labelText: 'مرجع الحركة'),
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _notesController,
                  maxLines: 4,
                  decoration: const InputDecoration(labelText: 'ملاحظات'),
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
                        : const Text('حفظ الحركة'),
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
