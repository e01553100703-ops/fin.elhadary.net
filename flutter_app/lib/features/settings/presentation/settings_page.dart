import 'dart:convert';
import 'dart:io';

import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:path_provider/path_provider.dart';
import 'package:share_plus/share_plus.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../settings_repository.dart';

class SettingsPage extends ConsumerStatefulWidget {
  const SettingsPage({super.key});

  @override
  ConsumerState<SettingsPage> createState() => _SettingsPageState();
}

class _SettingsPageState extends ConsumerState<SettingsPage> {
  late Future<SettingsOverviewEntity> _future;

  final _passwordFormKey = GlobalKey<FormState>();
  final _printingFormKey = GlobalKey<FormState>();
  final _newPasswordController = TextEditingController();
  final _confirmPasswordController = TextEditingController();
  final _companyNameController = TextEditingController();
  final _companyPhoneController = TextEditingController();
  final _companyAddressController = TextEditingController();
  final _printLogoUrlController = TextEditingController();
  final _labelPricePrefixController = TextEditingController();
  final _labelCurrencyController = TextEditingController();
  final _printCopiesController = TextEditingController();
  final _printMarginController = TextEditingController();
  final _thermalWidthController = TextEditingController();
  final _labelWidthController = TextEditingController();
  final _labelHeightController = TextEditingController();
  final _labelBarcodeHeightController = TextEditingController();
  final _labelCopiesController = TextEditingController();

  bool _savingPassword = false;
  bool _savingPrinting = false;
  bool _exportingBackup = false;
  bool _restoringBackup = false;
  bool _resettingData = false;
  String? _passwordError;
  String? _printingError;
  String? _maintenanceError;

  bool _printShowCompanyName = true;
  bool _printShowCompanyPhone = false;
  bool _printShowCompanyAddress = false;
  bool _printShowThanks = true;
  bool _printAutoprint = false;
  bool _labelShowCompanyName = false;
  bool _labelShowProductName = true;
  bool _labelShowSku = true;
  bool _labelShowPrice = false;
  String _printDefaultMode = 'a4';

  @override
  void initState() {
    super.initState();
    _future = _loadOverview();
  }

  @override
  void dispose() {
    _newPasswordController.dispose();
    _confirmPasswordController.dispose();
    _companyNameController.dispose();
    _companyPhoneController.dispose();
    _companyAddressController.dispose();
    _printLogoUrlController.dispose();
    _labelPricePrefixController.dispose();
    _labelCurrencyController.dispose();
    _printCopiesController.dispose();
    _printMarginController.dispose();
    _thermalWidthController.dispose();
    _labelWidthController.dispose();
    _labelHeightController.dispose();
    _labelBarcodeHeightController.dispose();
    _labelCopiesController.dispose();
    super.dispose();
  }

  Future<SettingsOverviewEntity> _loadOverview() async {
    final overview = await ref.read(settingsRepositoryProvider).fetchOverview();
    _hydratePrinting(overview.printing);
    return overview;
  }

  void _hydratePrinting(PrintingSettingsEntity printing) {
    _companyNameController.text = printing.companyName;
    _companyPhoneController.text = printing.companyPhone;
    _companyAddressController.text = printing.companyAddress;
    _printLogoUrlController.text = printing.printLogoUrl;
    _labelPricePrefixController.text = printing.labelPricePrefix;
    _labelCurrencyController.text = printing.labelCurrency;
    _printCopiesController.text = printing.printCopies.toString();
    _printMarginController.text = printing.printPageMarginMm.toString();
    _thermalWidthController.text = printing.printThermalWidthMm.toString();
    _labelWidthController.text = printing.labelDefaultWMm.toString();
    _labelHeightController.text = printing.labelDefaultHMm.toString();
    _labelBarcodeHeightController.text = printing.labelDefaultBarcodeHMm
        .toString();
    _labelCopiesController.text = printing.labelDefaultCopies.toString();
    _printShowCompanyName = printing.printShowCompanyName;
    _printShowCompanyPhone = printing.printShowCompanyPhone;
    _printShowCompanyAddress = printing.printShowCompanyAddress;
    _printShowThanks = printing.printShowThanks;
    _printAutoprint = printing.printAutoprint;
    _labelShowCompanyName = printing.labelShowCompanyName;
    _labelShowProductName = printing.labelShowProductName;
    _labelShowSku = printing.labelShowSku;
    _labelShowPrice = printing.labelShowPrice;
    _printDefaultMode = printing.printDefaultMode;
  }

  void _reload() {
    setState(() {
      _future = _loadOverview();
    });
  }

  Future<void> _openUserForm(String path) async {
    await context.push(path);
    if (mounted) {
      _reload();
    }
  }

  Future<void> _deleteUser(ManagedUserEntity user) async {
    final confirmed =
        await showDialog<bool>(
          context: context,
          builder: (context) => AlertDialog(
            title: const Text('حذف المستخدم'),
            content: Text('هل تريد حذف المستخدم ${user.fullName}؟'),
            actions: [
              TextButton(
                onPressed: () => Navigator.of(context).pop(false),
                child: const Text('إلغاء'),
              ),
              FilledButton(
                onPressed: () => Navigator.of(context).pop(true),
                child: const Text('حذف'),
              ),
            ],
          ),
        ) ??
        false;
    if (!confirmed) {
      return;
    }

    try {
      await ref.read(settingsRepositoryProvider).deleteUser(user.id);
      if (mounted) {
        _reload();
      }
    } catch (error) {
      if (!mounted) {
        return;
      }
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(error.toString())));
    }
  }

  Future<void> _changePassword() async {
    if (!_passwordFormKey.currentState!.validate()) {
      return;
    }

    setState(() {
      _savingPassword = true;
      _passwordError = null;
    });
    try {
      await ref
          .read(settingsRepositoryProvider)
          .changePassword(
            newPassword: _newPasswordController.text,
            confirmPassword: _confirmPasswordController.text,
          );
      _newPasswordController.clear();
      _confirmPasswordController.clear();
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('تم تغيير كلمة المرور بنجاح')),
        );
      }
    } catch (error) {
      setState(() {
        _passwordError = error.toString();
      });
    } finally {
      if (mounted) {
        setState(() {
          _savingPassword = false;
        });
      }
    }
  }

  Future<void> _savePrinting() async {
    if (!_printingFormKey.currentState!.validate()) {
      return;
    }

    setState(() {
      _savingPrinting = true;
      _printingError = null;
    });
    try {
      await ref.read(settingsRepositoryProvider).updatePrinting({
        'company_name': _companyNameController.text.trim(),
        'company_phone': _companyPhoneController.text.trim(),
        'company_address': _companyAddressController.text.trim(),
        'print_show_company_name': _printShowCompanyName,
        'print_show_company_phone': _printShowCompanyPhone,
        'print_show_company_address': _printShowCompanyAddress,
        'print_show_thanks': _printShowThanks,
        'print_logo_url': _printLogoUrlController.text.trim(),
        'print_default_mode': _printDefaultMode,
        'print_copies': int.tryParse(_printCopiesController.text.trim()) ?? 1,
        'print_page_margin_mm':
            int.tryParse(_printMarginController.text.trim()) ?? 10,
        'print_thermal_width_mm':
            int.tryParse(_thermalWidthController.text.trim()) ?? 80,
        'print_autoprint': _printAutoprint,
        'label_show_company_name': _labelShowCompanyName,
        'label_show_product_name': _labelShowProductName,
        'label_show_sku': _labelShowSku,
        'label_show_price': _labelShowPrice,
        'label_price_prefix': _labelPricePrefixController.text.trim(),
        'label_currency': _labelCurrencyController.text.trim(),
        'label_default_w_mm':
            int.tryParse(_labelWidthController.text.trim()) ?? 40,
        'label_default_h_mm':
            int.tryParse(_labelHeightController.text.trim()) ?? 30,
        'label_default_barcode_h_mm':
            int.tryParse(_labelBarcodeHeightController.text.trim()) ?? 20,
        'label_default_copies':
            int.tryParse(_labelCopiesController.text.trim()) ?? 1,
      });
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(const SnackBar(content: Text('تم حفظ إعدادات الطباعة')));
        _reload();
      }
    } catch (error) {
      setState(() {
        _printingError = error.toString();
      });
    } finally {
      if (mounted) {
        setState(() {
          _savingPrinting = false;
        });
      }
    }
  }

  void _showMessage(String message) {
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _exportBackup() async {
    setState(() {
      _exportingBackup = true;
      _maintenanceError = null;
    });
    try {
      final export = await ref.read(settingsRepositoryProvider).exportBackup();
      final directory = await getTemporaryDirectory();
      final file = File('${directory.path}/${export.filename}');
      await file.writeAsString(export.sql, flush: true);

      try {
        await SharePlus.instance.share(
          ShareParams(
            files: [XFile(file.path)],
            text: 'النسخة الاحتياطية ${export.filename}',
            subject: export.filename,
          ),
        );
      } catch (_) {
        if (mounted) {
          _showMessage('تم تجهيز النسخة في ${file.path}');
        }
      }

      if (mounted) {
        _showMessage('تم تجهيز النسخة الاحتياطية بنجاح.');
      }
    } catch (error) {
      setState(() {
        _maintenanceError = error.toString();
      });
    } finally {
      if (mounted) {
        setState(() {
          _exportingBackup = false;
        });
      }
    }
  }

  Future<void> _restoreBackup() async {
    final result = await FilePicker.platform.pickFiles(
      type: FileType.custom,
      allowedExtensions: const ['sql'],
      withData: true,
    );
    if (result == null || result.files.isEmpty) {
      return;
    }

    final picked = result.files.single;
    final bytes =
        picked.bytes ??
        (picked.path != null ? await File(picked.path!).readAsBytes() : null);
    if (bytes == null || bytes.isEmpty) {
      setState(() {
        _maintenanceError = 'تعذر قراءة ملف النسخة الاحتياطية.';
      });
      return;
    }

    setState(() {
      _restoringBackup = true;
      _maintenanceError = null;
    });

    try {
      final sql = utf8.decode(bytes, allowMalformed: true);
      await ref.read(settingsRepositoryProvider).restoreBackup(sql);
      if (mounted) {
        _showMessage('تمت استعادة النسخة الاحتياطية بنجاح.');
        _reload();
      }
    } catch (error) {
      setState(() {
        _maintenanceError = error.toString();
      });
    } finally {
      if (mounted) {
        setState(() {
          _restoringBackup = false;
        });
      }
    }
  }

  Future<void> _confirmResetData() async {
    final controller = TextEditingController();
    final password = await showDialog<String>(
      context: context,
      builder: (context) {
        return AlertDialog(
          title: const Text('إعادة تهيئة البيانات'),
          content: TextField(
            controller: controller,
            obscureText: true,
            decoration: const InputDecoration(labelText: 'كلمة مرور المسؤول'),
            onSubmitted: (value) => Navigator.of(context).pop(value.trim()),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(),
              child: const Text('إلغاء'),
            ),
            FilledButton(
              onPressed: () =>
                  Navigator.of(context).pop(controller.text.trim()),
              style: FilledButton.styleFrom(
                backgroundColor: const Color(0xFFB55D4C),
              ),
              child: const Text('تنفيذ'),
            ),
          ],
        );
      },
    );
    controller.dispose();

    if (!mounted || password == null || password.isEmpty) {
      return;
    }

    setState(() {
      _resettingData = true;
      _maintenanceError = null;
    });
    try {
      await ref.read(settingsRepositoryProvider).resetData(password);
      if (mounted) {
        _showMessage('تمت إعادة تهيئة البيانات.');
        _reload();
      }
    } catch (error) {
      setState(() {
        _maintenanceError = error.toString();
      });
    } finally {
      if (mounted) {
        setState(() {
          _resettingData = false;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<SettingsOverviewEntity>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل الإعدادات...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final overview = snapshot.data!;
        final users = overview.users;
        final maintenance = overview.maintenance;
        final printing = overview.printing;
        return RefreshIndicator(
          onRefresh: () async => _reload(),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'الإعدادات',
                subtitle:
                    'إدارة المستخدمين والصلاحيات وبيانات الطباعة الأساسية للنظام.',
                icon: Icons.settings_rounded,
                startColor: const Color(0xFF243B53),
                endColor: const Color(0xFF486581),
                action: IconButton(
                  onPressed: () => context.push('/logs'),
                  icon: const Icon(Icons.history_rounded, color: Colors.white),
                ),
                stats: [
                  IntroStat(
                    'المستخدمون',
                    formatCompactNumber(overview.summary.usersCount),
                  ),
                  IntroStat(
                    'المسؤولون',
                    formatCompactNumber(overview.summary.adminsCount),
                  ),
                  IntroStat(
                    'الصلاحيات',
                    formatCompactNumber(overview.summary.permissionsCount),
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
                          title: 'الوصول الإداري',
                          value:
                              '${formatCompactNumber(overview.summary.adminsCount)} مسؤول',
                          subtitle:
                              'إجمالي المستخدمين ${formatCompactNumber(overview.summary.usersCount)} وصلاحيات معرفة ${formatCompactNumber(overview.summary.permissionsCount)}',
                          progress: overview.summary.usersCount <= 0
                              ? 0
                              : (overview.summary.adminsCount /
                                        overview.summary.usersCount)
                                    .clamp(0.0, 1.0)
                                    .toDouble(),
                          icon: Icons.manage_accounts_rounded,
                          color: AppColors.brandSecondary,
                        ),
                      ),
                      SizedBox(
                        width: cardWidth,
                        child: SectionCard(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              const SectionHeader(
                                title: 'ملخص الإعدادات',
                                subtitle:
                                    'نظرة سريعة على وضع الطباعة والصيانة وملفات المستخدمين.',
                              ),
                              const SizedBox(height: 12),
                              Wrap(
                                spacing: 10,
                                runSpacing: 10,
                                children: [
                                  SoftBadge(
                                    label:
                                        printing.printDefaultMode == 'thermal'
                                        ? 'الطباعة الحرارية افتراضية'
                                        : 'طباعة A4 افتراضية',
                                    color: AppColors.info,
                                  ),
                                  SoftBadge(
                                    label:
                                        'حد النسخة ${maintenance.backupLimitMb} MB',
                                    color: AppColors.brandPrimary,
                                  ),
                                  SoftBadge(
                                    label:
                                        'المستخدمون ${formatCompactNumber(users.length)}',
                                    color: AppColors.success,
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
              SectionCard(
                child: Form(
                  key: _passwordFormKey,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const SectionHeader(
                        title: 'حسابي',
                        subtitle:
                            'تحديث كلمة المرور الخاصة بالمستخدم الحالي بشكل آمن.',
                      ),
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: _newPasswordController,
                        decoration: const InputDecoration(
                          labelText: 'كلمة المرور الجديدة',
                        ),
                        obscureText: true,
                        validator: (value) {
                          if (value == null || value.trim().isEmpty) {
                            return 'أدخل كلمة المرور الجديدة';
                          }
                          if (value.trim().length < 6) {
                            return 'يجب ألا تقل عن 6 أحرف';
                          }
                          return null;
                        },
                      ),
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: _confirmPasswordController,
                        decoration: const InputDecoration(
                          labelText: 'تأكيد كلمة المرور',
                        ),
                        obscureText: true,
                        validator: (value) {
                          if (value == null || value.trim().isEmpty) {
                            return 'أكد كلمة المرور';
                          }
                          if (value.trim() !=
                              _newPasswordController.text.trim()) {
                            return 'كلمتا المرور غير متطابقتين';
                          }
                          return null;
                        },
                      ),
                      if ((_passwordError ?? '').isNotEmpty) ...[
                        const SizedBox(height: 12),
                        _SettingsErrorBox(message: _passwordError!),
                      ],
                      const SizedBox(height: 16),
                      SizedBox(
                        width: double.infinity,
                        child: FilledButton(
                          onPressed: _savingPassword ? null : _changePassword,
                          child: _savingPassword
                              ? const SizedBox(
                                  width: 20,
                                  height: 20,
                                  child: CircularProgressIndicator(
                                    strokeWidth: 2,
                                  ),
                                )
                              : const Text('تغيير كلمة المرور'),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 18),
              const SectionHeader(
                title: 'المستخدمون',
                subtitle: 'إدارة حسابات الفريق والصلاحيات الخاصة بكل مستخدم.',
              ),
              const SizedBox(height: 12),
              FilledButton.icon(
                onPressed: () => _openUserForm('/settings/users/new'),
                icon: const Icon(Icons.person_add_alt_1_rounded),
                label: const Text('إضافة مستخدم جديد'),
              ),
              const SizedBox(height: 12),
              for (final user in users) ...[
                SectionCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Expanded(
                            child: Text(
                              user.fullName,
                              style: Theme.of(context).textTheme.titleMedium
                                  ?.copyWith(fontWeight: FontWeight.w700),
                            ),
                          ),
                          SoftBadge(
                            label: user.role == 'admin' ? 'مسؤول' : 'مبيعات',
                            color: user.role == 'admin'
                                ? const Color(0xFF243B53)
                                : const Color(0xFF486581),
                          ),
                        ],
                      ),
                      const SizedBox(height: 8),
                      Text(
                        '${user.username} • ${user.createdAt}',
                        style: Theme.of(context).textTheme.bodySmall?.copyWith(
                          color: const Color(0xFF61706F),
                        ),
                      ),
                      const SizedBox(height: 12),
                      Wrap(
                        spacing: 10,
                        runSpacing: 10,
                        children: user.permissions.take(6).map((permission) {
                          return SoftBadge(
                            label: permission,
                            color: const Color(0xFF486581),
                          );
                        }).toList(),
                      ),
                      const SizedBox(height: 12),
                      Row(
                        children: [
                          OutlinedButton.icon(
                            onPressed: () => _openUserForm(
                              '/settings/users/${user.id}/edit',
                            ),
                            icon: const Icon(Icons.edit_rounded),
                            label: const Text('تعديل'),
                          ),
                          const SizedBox(width: 10),
                          TextButton.icon(
                            onPressed: () => _deleteUser(user),
                            icon: const Icon(Icons.delete_outline_rounded),
                            label: const Text('حذف'),
                          ),
                        ],
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 12),
              ],
              const SizedBox(height: 18),
              const SectionHeader(
                title: 'إعدادات الطباعة',
                subtitle:
                    'ضبط بيانات الفواتير والملصقات وأبعاد الطباعة الافتراضية.',
              ),
              const SizedBox(height: 12),
              SectionCard(
                child: Form(
                  key: _printingFormKey,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const SectionHeader(
                        title: 'الهوية والطباعة',
                        subtitle:
                            'تحديث بيانات الطباعة الظاهرة على الفاتورة والملصقات.',
                      ),
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: _companyNameController,
                        decoration: const InputDecoration(
                          labelText: 'اسم الشركة / المتجر',
                        ),
                      ),
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: _companyPhoneController,
                        decoration: const InputDecoration(
                          labelText: 'رقم الهاتف',
                        ),
                      ),
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: _companyAddressController,
                        decoration: const InputDecoration(labelText: 'العنوان'),
                      ),
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: _printLogoUrlController,
                        decoration: const InputDecoration(
                          labelText: 'رابط الشعار',
                        ),
                      ),
                      const SizedBox(height: 12),
                      DropdownButtonFormField<String>(
                        initialValue: _printDefaultMode,
                        decoration: const InputDecoration(
                          labelText: 'الوضع الافتراضي',
                        ),
                        items: const [
                          DropdownMenuItem(value: 'a4', child: Text('A4')),
                          DropdownMenuItem(
                            value: 'thermal',
                            child: Text('حراري'),
                          ),
                        ],
                        onChanged: (value) =>
                            setState(() => _printDefaultMode = value ?? 'a4'),
                      ),
                      const SizedBox(height: 12),
                      _NumberField(
                        controller: _printCopiesController,
                        label: 'عدد النسخ',
                      ),
                      const SizedBox(height: 12),
                      _NumberField(
                        controller: _printMarginController,
                        label: 'هوامش الصفحة (مم)',
                      ),
                      const SizedBox(height: 12),
                      _NumberField(
                        controller: _thermalWidthController,
                        label: 'عرض الورق الحراري (مم)',
                      ),
                      const SizedBox(height: 14),
                      _ToggleWrap(
                        items: [
                          _ToggleItem(
                            'إظهار الاسم',
                            _printShowCompanyName,
                            (value) =>
                                setState(() => _printShowCompanyName = value),
                          ),
                          _ToggleItem(
                            'إظهار الهاتف',
                            _printShowCompanyPhone,
                            (value) =>
                                setState(() => _printShowCompanyPhone = value),
                          ),
                          _ToggleItem(
                            'إظهار العنوان',
                            _printShowCompanyAddress,
                            (value) => setState(
                              () => _printShowCompanyAddress = value,
                            ),
                          ),
                          _ToggleItem(
                            'إظهار الشكر',
                            _printShowThanks,
                            (value) => setState(() => _printShowThanks = value),
                          ),
                          _ToggleItem(
                            'طباعة تلقائية',
                            _printAutoprint,
                            (value) => setState(() => _printAutoprint = value),
                          ),
                        ],
                      ),
                      const SizedBox(height: 16),
                      Divider(color: Colors.grey.shade300),
                      const SizedBox(height: 16),
                      TextFormField(
                        controller: _labelPricePrefixController,
                        decoration: const InputDecoration(
                          labelText: 'بادئة السعر',
                        ),
                      ),
                      const SizedBox(height: 12),
                      TextFormField(
                        controller: _labelCurrencyController,
                        decoration: const InputDecoration(labelText: 'العملة'),
                      ),
                      const SizedBox(height: 12),
                      _NumberField(
                        controller: _labelWidthController,
                        label: 'عرض الملصق (مم)',
                      ),
                      const SizedBox(height: 12),
                      _NumberField(
                        controller: _labelHeightController,
                        label: 'ارتفاع الملصق (مم)',
                      ),
                      const SizedBox(height: 12),
                      _NumberField(
                        controller: _labelBarcodeHeightController,
                        label: 'ارتفاع الباركود (مم)',
                      ),
                      const SizedBox(height: 12),
                      _NumberField(
                        controller: _labelCopiesController,
                        label: 'عدد نسخ الملصق',
                      ),
                      const SizedBox(height: 14),
                      _ToggleWrap(
                        items: [
                          _ToggleItem(
                            'اسم الشركة على الملصق',
                            _labelShowCompanyName,
                            (value) =>
                                setState(() => _labelShowCompanyName = value),
                          ),
                          _ToggleItem(
                            'اسم المنتج',
                            _labelShowProductName,
                            (value) =>
                                setState(() => _labelShowProductName = value),
                          ),
                          _ToggleItem(
                            'SKU',
                            _labelShowSku,
                            (value) => setState(() => _labelShowSku = value),
                          ),
                          _ToggleItem(
                            'السعر',
                            _labelShowPrice,
                            (value) => setState(() => _labelShowPrice = value),
                          ),
                        ],
                      ),
                      if ((_printingError ?? '').isNotEmpty) ...[
                        const SizedBox(height: 12),
                        _SettingsErrorBox(message: _printingError!),
                      ],
                      const SizedBox(height: 16),
                      SizedBox(
                        width: double.infinity,
                        child: FilledButton(
                          onPressed: _savingPrinting ? null : _savePrinting,
                          child: _savingPrinting
                              ? const SizedBox(
                                  width: 20,
                                  height: 20,
                                  child: CircularProgressIndicator(
                                    strokeWidth: 2,
                                  ),
                                )
                              : const Text('حفظ إعدادات الطباعة'),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: 18),
              const SectionHeader(
                title: 'النسخ الاحتياطي والصيانة',
                subtitle:
                    'أدوات الحماية والصيانة الدورية وإعادة التهيئة عند الحاجة.',
              ),
              const SizedBox(height: 12),
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const SectionHeader(
                      title: 'أدوات الصيانة',
                      subtitle:
                          'تجهيز نسخة احتياطية SQL، استعادة نسخة موجودة، أو إعادة تهيئة البيانات التشغيلية.',
                    ),
                    const SizedBox(height: 14),
                    Wrap(
                      spacing: 10,
                      runSpacing: 10,
                      children: [
                        SoftBadge(
                          label: 'حد النسخة ${maintenance.backupLimitMb} MB',
                          color: const Color(0xFF315B63),
                        ),
                        SoftBadge(
                          label:
                              'سجلات ستتأثر ${formatCompactNumber(maintenance.resetRowsCount)}',
                          color: const Color(0xFFB55D4C),
                        ),
                      ],
                    ),
                    const SizedBox(height: 14),
                    Wrap(
                      spacing: 10,
                      runSpacing: 10,
                      children: [
                        FilledButton.icon(
                          onPressed: _exportingBackup ? null : _exportBackup,
                          icon: _exportingBackup
                              ? const SizedBox(
                                  width: 18,
                                  height: 18,
                                  child: CircularProgressIndicator(
                                    strokeWidth: 2,
                                  ),
                                )
                              : const Icon(Icons.download_rounded),
                          label: const Text('تجهيز نسخة احتياطية'),
                        ),
                        OutlinedButton.icon(
                          onPressed: _restoringBackup ? null : _restoreBackup,
                          icon: _restoringBackup
                              ? const SizedBox(
                                  width: 18,
                                  height: 18,
                                  child: CircularProgressIndicator(
                                    strokeWidth: 2,
                                  ),
                                )
                              : const Icon(Icons.upload_file_rounded),
                          label: const Text('استعادة نسخة SQL'),
                        ),
                        OutlinedButton.icon(
                          onPressed: _resettingData ? null : _confirmResetData,
                          style: OutlinedButton.styleFrom(
                            foregroundColor: const Color(0xFFB55D4C),
                          ),
                          icon: _resettingData
                              ? const SizedBox(
                                  width: 18,
                                  height: 18,
                                  child: CircularProgressIndicator(
                                    strokeWidth: 2,
                                  ),
                                )
                              : const Icon(Icons.warning_amber_rounded),
                          label: const Text('إعادة تهيئة البيانات'),
                        ),
                      ],
                    ),
                    if ((_maintenanceError ?? '').isNotEmpty) ...[
                      const SizedBox(height: 12),
                      _SettingsErrorBox(message: _maintenanceError!),
                    ],
                    const SizedBox(height: 16),
                    const SectionHeader(
                      title: 'الجداول المتأثرة عند إعادة التهيئة',
                      subtitle:
                          'عرض سريع لحجم البيانات التي ستُمسح إذا تم تنفيذ إعادة التهيئة.',
                    ),
                    const SizedBox(height: 12),
                    Wrap(
                      spacing: 10,
                      runSpacing: 10,
                      children: maintenance.targets
                          .map(
                            (target) => SoftBadge(
                              label:
                                  '${target.label} ${formatCompactNumber(target.count)}',
                              color: const Color(0xFF486581),
                            ),
                          )
                          .toList(),
                    ),
                  ],
                ),
              ),
            ],
          ),
        );
      },
    );
  }
}

class _NumberField extends StatelessWidget {
  const _NumberField({required this.controller, required this.label});

  final TextEditingController controller;
  final String label;

  @override
  Widget build(BuildContext context) {
    return TextFormField(
      controller: controller,
      decoration: InputDecoration(labelText: label),
      keyboardType: TextInputType.number,
      validator: (value) => (int.tryParse(value?.trim() ?? '') == null)
          ? 'أدخل رقمًا صحيحًا'
          : null,
    );
  }
}

class _SettingsErrorBox extends StatelessWidget {
  const _SettingsErrorBox({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: AppColors.danger.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(18),
        border: Border.all(color: AppColors.danger.withValues(alpha: 0.18)),
      ),
      child: Text(
        message,
        style: Theme.of(context).textTheme.bodyMedium?.copyWith(
          color: AppColors.danger,
          fontWeight: FontWeight.w600,
        ),
      ),
    );
  }
}

class _ToggleItem {
  const _ToggleItem(this.label, this.value, this.onChanged);

  final String label;
  final bool value;
  final ValueChanged<bool> onChanged;
}

class _ToggleWrap extends StatelessWidget {
  const _ToggleWrap({required this.items});

  final List<_ToggleItem> items;

  @override
  Widget build(BuildContext context) {
    return Wrap(
      spacing: 12,
      runSpacing: 12,
      children: items
          .map(
            (item) => FilterChip(
              label: Text(item.label),
              selected: item.value,
              onSelected: item.onChanged,
            ),
          )
          .toList(),
    );
  }
}
