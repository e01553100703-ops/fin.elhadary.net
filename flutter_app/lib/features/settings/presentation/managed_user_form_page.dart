import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/widgets/states.dart';
import '../settings_repository.dart';

class ManagedUserFormPage extends ConsumerStatefulWidget {
  const ManagedUserFormPage({super.key, this.userId});

  final int? userId;

  @override
  ConsumerState<ManagedUserFormPage> createState() =>
      _ManagedUserFormPageState();
}

class _ManagedUserFormPageState extends ConsumerState<ManagedUserFormPage> {
  final _formKey = GlobalKey<FormState>();
  final _usernameController = TextEditingController();
  final _fullNameController = TextEditingController();
  final _passwordController = TextEditingController();
  final _confirmPasswordController = TextEditingController();

  bool _loading = true;
  bool _saving = false;
  String? _error;
  String _role = 'sales';
  List<PermissionGroupEntity> _permissionGroups = const [];
  Set<String> _selectedPermissions = <String>{};

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadData());
  }

  Future<void> _loadData() async {
    try {
      final overview = await ref
          .read(settingsRepositoryProvider)
          .fetchOverview();
      ManagedUserEntity? managedUser;
      if (widget.userId != null) {
        managedUser = await ref
            .read(settingsRepositoryProvider)
            .fetchUser(widget.userId!);
      }

      if (!mounted) {
        return;
      }

      setState(() {
        _permissionGroups = overview.permissionGroups;
        if (managedUser != null) {
          _usernameController.text = managedUser.username;
          _fullNameController.text = managedUser.fullName;
          _role = managedUser.role;
          _selectedPermissions = managedUser.permissions.toSet();
        } else {
          _selectedPermissions = overview.permissionGroups
              .expand((group) => group.permissions)
              .take(3)
              .map((permission) => permission.key)
              .toSet();
        }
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
    _usernameController.dispose();
    _fullNameController.dispose();
    _passwordController.dispose();
    _confirmPasswordController.dispose();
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
      if (widget.userId == null) {
        final user = await ref.read(settingsRepositoryProvider).createUser({
          'username': _usernameController.text.trim(),
          'full_name': _fullNameController.text.trim(),
          'role': _role,
          'password': _passwordController.text,
        });
        await ref
            .read(settingsRepositoryProvider)
            .updatePermissions(
              user.id,
              _role == 'admin' ? const [] : _selectedPermissions.toList(),
            );
      } else {
        await ref.read(settingsRepositoryProvider).updateUser(widget.userId!, {
          'username': _usernameController.text.trim(),
          'full_name': _fullNameController.text.trim(),
          'role': _role,
        });
        await ref
            .read(settingsRepositoryProvider)
            .updatePermissions(
              widget.userId!,
              _role == 'admin' ? const [] : _selectedPermissions.toList(),
            );
        if (_passwordController.text.trim().isNotEmpty) {
          await ref
              .read(settingsRepositoryProvider)
              .resetUserPassword(
                id: widget.userId!,
                newPassword: _passwordController.text,
                confirmPassword: _confirmPasswordController.text,
              );
        }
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
    final editing = widget.userId != null;

    if (_loading) {
      return const LoadingView(label: 'جاري تحميل بيانات المستخدم...');
    }
    if ((_error ?? '').isNotEmpty && _permissionGroups.isEmpty) {
      return ErrorView(message: _error!, onRetry: _loadData);
    }

    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
      children: [
        PageIntroCard(
          title: editing ? 'تعديل المستخدم' : 'إضافة مستخدم',
          subtitle:
              'إدارة بيانات المستخدم وكلمة المرور والصلاحيات من مكان واحد.',
          icon: editing
              ? Icons.manage_accounts_rounded
              : Icons.person_add_alt_1_rounded,
          startColor: const Color(0xFF243B53),
          endColor: const Color(0xFF486581),
        ),
        const SizedBox(height: 16),
        SectionCard(
          child: Form(
            key: _formKey,
            child: Column(
              children: [
                TextFormField(
                  controller: _usernameController,
                  decoration: const InputDecoration(labelText: 'اسم المستخدم'),
                  validator: (value) => (value == null || value.trim().isEmpty)
                      ? 'اسم المستخدم مطلوب'
                      : null,
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _fullNameController,
                  decoration: const InputDecoration(labelText: 'الاسم الكامل'),
                  validator: (value) => (value == null || value.trim().isEmpty)
                      ? 'الاسم الكامل مطلوب'
                      : null,
                ),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  initialValue: _role,
                  decoration: const InputDecoration(labelText: 'الدور'),
                  items: const [
                    DropdownMenuItem(
                      value: 'sales',
                      child: Text('موظف مبيعات'),
                    ),
                    DropdownMenuItem(value: 'admin', child: Text('مسؤول')),
                  ],
                  onChanged: (value) =>
                      setState(() => _role = value ?? 'sales'),
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _passwordController,
                  decoration: InputDecoration(
                    labelText: editing
                        ? 'كلمة مرور جديدة (اختياري)'
                        : 'كلمة المرور',
                  ),
                  obscureText: true,
                  validator: (value) {
                    if (!editing && (value == null || value.isEmpty)) {
                      return 'كلمة المرور مطلوبة';
                    }
                    if ((value ?? '').isNotEmpty && (value ?? '').length < 6) {
                      return 'يجب ألا تقل عن 6 أحرف';
                    }
                    return null;
                  },
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _confirmPasswordController,
                  decoration: InputDecoration(
                    labelText: editing
                        ? 'تأكيد كلمة المرور الجديدة'
                        : 'تأكيد كلمة المرور',
                  ),
                  obscureText: true,
                  validator: (value) {
                    if (_passwordController.text.isNotEmpty &&
                        value != _passwordController.text) {
                      return 'كلمتا المرور غير متطابقتين';
                    }
                    return null;
                  },
                ),
                const SizedBox(height: 16),
                Align(
                  alignment: Alignment.centerRight,
                  child: Text(
                    'الصلاحيات',
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                const SizedBox(height: 12),
                if (_role == 'admin')
                  const Align(
                    alignment: Alignment.centerRight,
                    child: Text('حساب المسؤول يمتلك جميع الصلاحيات تلقائيًا.'),
                  )
                else
                  for (final group in _permissionGroups) ...[
                    Align(
                      alignment: Alignment.centerRight,
                      child: Text(
                        group.label,
                        style: Theme.of(context).textTheme.bodyLarge?.copyWith(
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ),
                    const SizedBox(height: 8),
                    Wrap(
                      spacing: 10,
                      runSpacing: 10,
                      children: [
                        for (final permission in group.permissions)
                          FilterChip(
                            label: Text(permission.label),
                            selected: _selectedPermissions.contains(
                              permission.key,
                            ),
                            onSelected: (selected) {
                              setState(() {
                                if (selected) {
                                  _selectedPermissions.add(permission.key);
                                } else {
                                  _selectedPermissions.remove(permission.key);
                                }
                              });
                            },
                          ),
                      ],
                    ),
                    const SizedBox(height: 14),
                  ],
                if ((_error ?? '').isNotEmpty) ...[
                  const SizedBox(height: 8),
                  Text(_error!, style: TextStyle(color: Colors.red.shade700)),
                ],
                const SizedBox(height: 18),
                SizedBox(
                  width: double.infinity,
                  child: FilledButton(
                    onPressed: _saving ? null : _save,
                    child: _saving
                        ? const SizedBox(
                            width: 20,
                            height: 20,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          )
                        : Text(editing ? 'حفظ التعديلات' : 'إنشاء المستخدم'),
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
