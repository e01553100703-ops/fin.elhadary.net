import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../shared/config/app_config.dart';
import '../../../shared/storage/auth_storage.dart';
import '../auth_controller.dart';

class LoginPage extends ConsumerStatefulWidget {
  const LoginPage({super.key});

  @override
  ConsumerState<LoginPage> createState() => _LoginPageState();
}

class _LoginPageState extends ConsumerState<LoginPage> {
  final _formKey = GlobalKey<FormState>();
  final _codeController = TextEditingController();
  final _usernameController = TextEditingController();
  final _passwordController = TextEditingController();

  static const _arabicDigits = {
    '٠': '0',
    '١': '1',
    '٢': '2',
    '٣': '3',
    '٤': '4',
    '٥': '5',
    '٦': '6',
    '٧': '7',
    '٨': '8',
    '٩': '9',
  };

  @override
  void initState() {
    super.initState();
    Future.microtask(_restoreLoginHints);
  }

  Future<void> _restoreLoginHints() async {
    final hints = await ref.read(authStorageProvider).readLoginHints();
    if (!mounted) {
      return;
    }
    _codeController.text = _normalizeCode(hints.$1 ?? '');
    _usernameController.text = hints.$2 ?? '';
  }

  String _normalizeCode(String value) {
    final buffer = StringBuffer();
    for (final rune in value.trim().runes) {
      final char = String.fromCharCode(rune);
      buffer.write(_arabicDigits[char] ?? char);
    }
    return buffer.toString();
  }

  @override
  void dispose() {
    _codeController.dispose();
    _usernameController.dispose();
    _passwordController.dispose();
    super.dispose();
  }

  Future<void> _openRegister() async {
    final uri = Uri.parse(AppConfig.registerUrl);
    if (!await launchUrl(uri, mode: LaunchMode.externalApplication) && mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('تعذر فتح صفحة إنشاء الحساب.')),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    final isLoading = auth.status == SessionStatus.submitting;

    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            children: [
              Expanded(
                child: ListView(
                  children: [
                    const SizedBox(height: 28),
                    Container(
                      padding: const EdgeInsets.all(24),
                      decoration: BoxDecoration(
                        gradient: const LinearGradient(
                          colors: [Color(0xFF0F5F52), Color(0xFF1E7A68)],
                        ),
                        borderRadius: BorderRadius.circular(30),
                      ),
                      child: const Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Icon(Icons.assessment_rounded, color: Colors.white, size: 42),
                          SizedBox(height: 18),
                          Text(
                            'دخول النظام المحاسبي',
                            style: TextStyle(
                              color: Colors.white,
                              fontSize: 28,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                          SizedBox(height: 10),
                          Text(
                            'تسجيل الدخول للوصول إلى لوحة التحكم والعملاء والمبيعات والمشتريات.',
                            style: TextStyle(color: Colors.white70, fontSize: 15),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 24),
                    Form(
                      key: _formKey,
                      child: Column(
                        children: [
                          TextFormField(
                            controller: _codeController,
                            keyboardType: TextInputType.number,
                            maxLength: 3,
                            decoration: const InputDecoration(
                              labelText: 'الكود',
                              prefixIcon: Icon(Icons.pin_outlined),
                              counterText: '',
                            ),
                            onChanged: (value) {
                              final normalized = _normalizeCode(value);
                              if (normalized == value) {
                                return;
                              }
                              _codeController.value = TextEditingValue(
                                text: normalized,
                                selection: TextSelection.collapsed(offset: normalized.length),
                              );
                            },
                            validator: (value) {
                              final code = _normalizeCode(value ?? '');
                              if (code.isEmpty) {
                                return 'الكود مطلوب';
                              }
                              if (!RegExp(r'^\d{3}$').hasMatch(code)) {
                                return 'الكود يجب أن يكون 3 أرقام';
                              }
                              return null;
                            },
                          ),
                          const SizedBox(height: 16),
                          TextFormField(
                            controller: _usernameController,
                            decoration: const InputDecoration(
                              labelText: 'اسم المستخدم',
                              prefixIcon: Icon(Icons.person_outline_rounded),
                            ),
                            validator: (value) => (value == null || value.trim().isEmpty)
                                ? 'اسم المستخدم مطلوب'
                                : null,
                          ),
                          const SizedBox(height: 16),
                          TextFormField(
                            controller: _passwordController,
                            obscureText: true,
                            decoration: const InputDecoration(
                              labelText: 'كلمة المرور',
                              prefixIcon: Icon(Icons.lock_outline_rounded),
                            ),
                            validator: (value) => (value == null || value.trim().isEmpty)
                                ? 'كلمة المرور مطلوبة'
                                : null,
                          ),
                          const SizedBox(height: 18),
                          if ((auth.error ?? '').isNotEmpty)
                            Container(
                              width: double.infinity,
                              padding: const EdgeInsets.all(14),
                              margin: const EdgeInsets.only(bottom: 16),
                              decoration: BoxDecoration(
                                color: Colors.red.shade50,
                                borderRadius: BorderRadius.circular(16),
                              ),
                              child: Text(
                                auth.error!,
                                style: TextStyle(color: Colors.red.shade800),
                              ),
                            ),
                          SizedBox(
                            width: double.infinity,
                            child: FilledButton(
                              onPressed: isLoading
                                  ? null
                                  : () async {
                                      if (!_formKey.currentState!.validate()) {
                                        return;
                                      }
                                      await ref.read(authControllerProvider.notifier).login(
                                            _normalizeCode(_codeController.text),
                                            _usernameController.text.trim(),
                                            _passwordController.text,
                                          );
                                    },
                              style: FilledButton.styleFrom(
                                padding: const EdgeInsets.symmetric(vertical: 18),
                              ),
                              child: isLoading
                                  ? const SizedBox(
                                      width: 22,
                                      height: 22,
                                      child: CircularProgressIndicator(strokeWidth: 2),
                                    )
                                  : const Text('تسجيل الدخول'),
                            ),
                          ),
                          const SizedBox(height: 12),
                          SizedBox(
                            width: double.infinity,
                            child: OutlinedButton(
                              onPressed: _openRegister,
                              style: OutlinedButton.styleFrom(
                                padding: const EdgeInsets.symmetric(vertical: 18),
                              ),
                              child: const Text('إنشاء حساب'),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
