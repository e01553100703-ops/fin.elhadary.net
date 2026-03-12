import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/widgets/states.dart';
import '../employees_repository.dart';

class EmployeeFormPage extends ConsumerStatefulWidget {
  const EmployeeFormPage({super.key, this.employeeId});

  final int? employeeId;

  @override
  ConsumerState<EmployeeFormPage> createState() => _EmployeeFormPageState();
}

class _EmployeeFormPageState extends ConsumerState<EmployeeFormPage> {
  final _formKey = GlobalKey<FormState>();
  final _nameController = TextEditingController();
  final _phoneController = TextEditingController();
  final _jobTitleController = TextEditingController();
  final _salaryController = TextEditingController();
  final _payDayController = TextEditingController(text: '1');
  final _hireDateController = TextEditingController(
    text: DateTime.now().toIso8601String().split('T').first,
  );
  final _notesController = TextEditingController();

  String _status = 'active';
  bool _saving = false;
  bool _loading = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    if (widget.employeeId != null) {
      WidgetsBinding.instance.addPostFrameCallback((_) => _loadEmployee());
    }
  }

  Future<void> _loadEmployee() async {
    setState(() {
      _loading = true;
    });
    try {
      final employee = await ref
          .read(employeesRepositoryProvider)
          .fetchEmployee(widget.employeeId!);
      if (!mounted) {
        return;
      }
      _nameController.text = employee.name;
      _phoneController.text = employee.phone;
      _jobTitleController.text = employee.jobTitle;
      _salaryController.text = employee.salary.toStringAsFixed(2);
      _payDayController.text = employee.payDay.toString();
      _hireDateController.text = employee.hireDate.isNotEmpty
          ? employee.hireDate
          : _hireDateController.text;
      _notesController.text = employee.notes;
      _status = employee.status;
    } catch (error) {
      _error = error.toString();
    } finally {
      if (mounted) {
        setState(() {
          _loading = false;
        });
      }
    }
  }

  @override
  void dispose() {
    _nameController.dispose();
    _phoneController.dispose();
    _jobTitleController.dispose();
    _salaryController.dispose();
    _payDayController.dispose();
    _hireDateController.dispose();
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
        'name': _nameController.text.trim(),
        'phone': _phoneController.text.trim(),
        'job_title': _jobTitleController.text.trim(),
        'salary': double.tryParse(_salaryController.text.trim()) ?? 0,
        'pay_day': int.tryParse(_payDayController.text.trim()) ?? 1,
        'hire_date': _hireDateController.text.trim(),
        'status': _status,
        'notes': _notesController.text.trim(),
      };

      if (widget.employeeId == null) {
        await ref.read(employeesRepositoryProvider).createEmployee(payload);
      } else {
        await ref
            .read(employeesRepositoryProvider)
            .updateEmployee(widget.employeeId!, payload);
      }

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
    final editing = widget.employeeId != null;

    if (_loading) {
      return const LoadingView(label: 'جاري تحميل بيانات الموظف...');
    }

    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
      children: [
        PageIntroCard(
          title: editing ? 'تعديل الموظف' : 'إضافة موظف',
          subtitle:
              'أدخل البيانات الأساسية للموظف حتى تبدأ متابعة الرواتب والحركات المرتبطة به.',
          icon: editing
              ? Icons.edit_note_rounded
              : Icons.person_add_alt_1_rounded,
          startColor: const Color(0xFF315B63),
          endColor: const Color(0xFF4C8B92),
        ),
        const SizedBox(height: 16),
        SectionCard(
          child: Form(
            key: _formKey,
            child: Column(
              children: [
                TextFormField(
                  controller: _nameController,
                  decoration: const InputDecoration(labelText: 'اسم الموظف'),
                  validator: (value) => (value == null || value.trim().isEmpty)
                      ? 'الاسم مطلوب'
                      : null,
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _jobTitleController,
                  decoration: const InputDecoration(labelText: 'الوظيفة'),
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _phoneController,
                  decoration: const InputDecoration(labelText: 'الهاتف'),
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _salaryController,
                  decoration: const InputDecoration(labelText: 'الراتب'),
                  keyboardType: const TextInputType.numberWithOptions(
                    decimal: true,
                  ),
                  validator: (value) =>
                      ((double.tryParse(value?.trim() ?? '') ?? -1) < 0)
                      ? 'أدخل راتبًا صحيحًا'
                      : null,
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _payDayController,
                  decoration: const InputDecoration(
                    labelText: 'يوم الصرف من الشهر',
                  ),
                  keyboardType: TextInputType.number,
                  validator: (value) {
                    final day = int.tryParse(value?.trim() ?? '');
                    if (day == null || day < 1 || day > 31) {
                      return 'يجب أن يكون بين 1 و31';
                    }
                    return null;
                  },
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _hireDateController,
                  decoration: const InputDecoration(labelText: 'تاريخ التعيين'),
                ),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  initialValue: _status,
                  decoration: const InputDecoration(labelText: 'الحالة'),
                  items: const [
                    DropdownMenuItem(value: 'active', child: Text('نشط')),
                    DropdownMenuItem(value: 'inactive', child: Text('غير نشط')),
                  ],
                  onChanged: (value) =>
                      setState(() => _status = value ?? 'active'),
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
                        : Text(editing ? 'تحديث الموظف' : 'حفظ الموظف'),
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
