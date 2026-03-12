import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/widgets/states.dart';
import '../clients_repository.dart';

class ClientFormPage extends ConsumerStatefulWidget {
  const ClientFormPage({super.key, this.clientId});

  final int? clientId;

  @override
  ConsumerState<ClientFormPage> createState() => _ClientFormPageState();
}

class _ClientFormPageState extends ConsumerState<ClientFormPage> {
  final _formKey = GlobalKey<FormState>();
  final _nameController = TextEditingController();
  final _phoneController = TextEditingController();
  final _emailController = TextEditingController();
  final _addressController = TextEditingController();
  final _notesController = TextEditingController();
  bool _saving = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    if (widget.clientId != null &&
        canManageClients(ref.read(authControllerProvider).user)) {
      WidgetsBinding.instance.addPostFrameCallback((_) async {
        final client = await ref.read(clientsRepositoryProvider).fetchClient(widget.clientId!);
        if (!mounted) {
          return;
        }
        _nameController.text = client.name;
        _phoneController.text = client.phone;
        _emailController.text = client.email;
        _addressController.text = client.address;
        _notesController.text = client.notes;
        setState(() {});
      });
    }
  }

  @override
  void dispose() {
    _nameController.dispose();
    _phoneController.dispose();
    _emailController.dispose();
    _addressController.dispose();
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
        'email': _emailController.text.trim(),
        'address': _addressController.text.trim(),
        'notes': _notesController.text.trim(),
      };
      if (widget.clientId == null) {
        await ref.read(clientsRepositoryProvider).createClient(payload);
      } else {
        await ref.read(clientsRepositoryProvider).updateClient(widget.clientId!, payload);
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
    final user = ref.watch(authControllerProvider).user;
    if (!canManageClients(user)) {
      return const ForbiddenView(
        message: 'صلاحياتك لا تسمح بإضافة أو تعديل العملاء.',
      );
    }

    final isEditing = widget.clientId != null;

    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
      children: [
        PageIntroCard(
          title: isEditing ? 'تعديل العميل' : 'إضافة عميل جديد',
          subtitle: 'أدخل بيانات العميل الأساسية ثم احفظها لتظهر مباشرة في النظام.',
          icon: isEditing ? Icons.edit_note_rounded : Icons.person_add_alt_1_rounded,
          startColor: const Color(0xFF0F5F52),
          endColor: const Color(0xFF2C8B78),
          stats: [
            IntroStat('الحالة', isEditing ? 'تعديل' : 'إضافة'),
            IntroStat('الاسم', _nameController.text.trim().isEmpty ? 'عميل جديد' : _nameController.text.trim()),
          ],
        ),
        const SizedBox(height: 16),
        SectionCard(
          child: Form(
            key: _formKey,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'البيانات الأساسية',
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w700,
                      ),
                ),
                const SizedBox(height: 14),
                TextFormField(
                  controller: _nameController,
                  decoration: const InputDecoration(labelText: 'اسم العميل'),
                  validator: (value) => (value == null || value.trim().isEmpty) ? 'الاسم مطلوب' : null,
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _phoneController,
                  decoration: const InputDecoration(labelText: 'الهاتف'),
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _emailController,
                  decoration: const InputDecoration(labelText: 'البريد الإلكتروني'),
                ),
                const SizedBox(height: 12),
                TextFormField(
                  controller: _addressController,
                  decoration: const InputDecoration(labelText: 'العنوان'),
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
                        : Text(isEditing ? 'تحديث العميل' : 'حفظ العميل'),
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
