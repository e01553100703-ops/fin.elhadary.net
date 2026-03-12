import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/widgets/states.dart';
import '../employees_repository.dart';

class EmployeeRaisePage extends ConsumerStatefulWidget {
  const EmployeeRaisePage({super.key, required this.employeeId});

  final int employeeId;

  @override
  ConsumerState<EmployeeRaisePage> createState() => _EmployeeRaisePageState();
}

class _EmployeeRaisePageState extends ConsumerState<EmployeeRaisePage> {
  final _formKey = GlobalKey<FormState>();
  final _increaseController = TextEditingController();

  bool _loading = true;
  bool _saving = false;
  String? _error;
  EmployeeEntity? _employee;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadEmployee());
  }

  Future<void> _loadEmployee() async {
    try {
      final employee = await ref
          .read(employeesRepositoryProvider)
          .fetchEmployee(widget.employeeId);
      if (!mounted) {
        return;
      }
      setState(() {
        _employee = employee;
        _loading = false;
      });
    } catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _error = error.toString();
        _loading = false;
      });
    }
  }

  @override
  void dispose() {
    _increaseController.dispose();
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
      await ref
          .read(employeesRepositoryProvider)
          .raiseSalary(
            widget.employeeId,
            double.tryParse(_increaseController.text.trim()) ?? 0,
          );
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
      return const LoadingView(label: 'جاري تحميل بيانات الموظف...');
    }
    if (_employee == null) {
      return ErrorView(
        message: _error ?? 'تعذر تحميل بيانات الموظف.',
        onRetry: _loadEmployee,
      );
    }

    final currentSalary = _employee!.salary;
    final increase = double.tryParse(_increaseController.text.trim()) ?? 0;
    final nextSalary = currentSalary + increase;

    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
      children: [
        PageIntroCard(
          title: 'زيادة راتب',
          subtitle:
              'تحديث راتب ${_employee!.name} مع حفظ قيمة الزيادة وتاريخها.',
          icon: Icons.trending_up_rounded,
          startColor: const Color(0xFF315B63),
          endColor: const Color(0xFF4C8B92),
          stats: [
            IntroStat('الراتب الحالي', formatCurrency(currentSalary)),
            IntroStat('الراتب بعد الزيادة', formatCurrency(nextSalary)),
          ],
        ),
        const SizedBox(height: 16),
        SectionCard(
          child: Form(
            key: _formKey,
            child: Column(
              children: [
                TextFormField(
                  controller: _increaseController,
                  decoration: const InputDecoration(labelText: 'قيمة الزيادة'),
                  keyboardType: const TextInputType.numberWithOptions(
                    decimal: true,
                  ),
                  onChanged: (_) => setState(() {}),
                  validator: (value) =>
                      ((double.tryParse(value?.trim() ?? '') ?? 0) <= 0)
                      ? 'أدخل قيمة زيادة صحيحة'
                      : null,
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
                        : const Text('تأكيد الزيادة'),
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
