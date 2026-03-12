import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/widgets/states.dart';
import '../products_repository.dart';

class ProductSerialsPage extends ConsumerStatefulWidget {
  const ProductSerialsPage({super.key, required this.productId});

  final int productId;

  @override
  ConsumerState<ProductSerialsPage> createState() => _ProductSerialsPageState();
}

class _ProductSerialsPageState extends ConsumerState<ProductSerialsPage> {
  final _searchController = TextEditingController();
  String _status = '';
  late Future<ProductSerialsResult> _future;

  @override
  void initState() {
    super.initState();
    _future = canManageInventory(ref.read(authControllerProvider).user)
        ? _loadSerials()
        : Future.error(StateError('ليس لديك صلاحية لإدارة السيريالات.'));
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  Future<ProductSerialsResult> _loadSerials() {
    return ref
        .read(productsRepositoryProvider)
        .fetchSerials(
          productId: widget.productId,
          search: _searchController.text.trim(),
          status: _status,
        );
  }

  void _reload() {
    setState(() {
      _future = _loadSerials();
    });
  }

  Future<void> _copyCode(String code) async {
    await Clipboard.setData(ClipboardData(text: code));
    if (!mounted) {
      return;
    }
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(const SnackBar(content: Text('تم نسخ الكود.')));
  }

  Future<String?> _showCodeDialog({
    required String title,
    required String actionLabel,
    String initialValue = '',
  }) async {
    final controller = TextEditingController(text: initialValue);

    final result = await showDialog<String>(
      context: context,
      builder: (context) {
        return AlertDialog(
          title: Text(title),
          content: TextField(
            controller: controller,
            autofocus: true,
            decoration: const InputDecoration(
              labelText: 'كود القطعة',
              hintText: 'امسح أو اكتب الكود',
            ),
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
              child: Text(actionLabel),
            ),
          ],
        );
      },
    );

    controller.dispose();
    return result;
  }

  Future<void> _createSerial() async {
    final code = await _showCodeDialog(
      title: 'إضافة سيريال جديد',
      actionLabel: 'إضافة',
    );
    if (!mounted || code == null || code.isEmpty) {
      return;
    }

    try {
      await ref
          .read(productsRepositoryProvider)
          .createSerial(productId: widget.productId, code: code);
      if (!mounted) {
        return;
      }
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('تمت إضافة السيريال بنجاح.')),
      );
      _reload();
    } catch (error) {
      if (!mounted) {
        return;
      }
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(error.toString())));
    }
  }

  Future<void> _editSerial(ProductSerialEntity serial) async {
    final code = await _showCodeDialog(
      title: 'تعديل كود القطعة',
      actionLabel: 'حفظ',
      initialValue: serial.code,
    );
    if (!mounted || code == null || code.isEmpty || code == serial.code) {
      return;
    }

    try {
      await ref
          .read(productsRepositoryProvider)
          .updateSerial(
            productId: widget.productId,
            serialId: serial.id,
            code: code,
          );
      if (!mounted) {
        return;
      }
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(const SnackBar(content: Text('تم تحديث السيريال.')));
      _reload();
    } catch (error) {
      if (!mounted) {
        return;
      }
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(error.toString())));
    }
  }

  Future<void> _deleteSerial(ProductSerialEntity serial) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) {
        return AlertDialog(
          title: const Text('حذف السيريال'),
          content: Text('سيتم حذف الكود ${serial.code} نهائيًا.'),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(context).pop(false),
              child: const Text('إلغاء'),
            ),
            FilledButton(
              onPressed: () => Navigator.of(context).pop(true),
              style: FilledButton.styleFrom(
                backgroundColor: const Color(0xFFB55D4C),
              ),
              child: const Text('حذف'),
            ),
          ],
        );
      },
    );

    if (!mounted || confirmed != true) {
      return;
    }

    try {
      await ref
          .read(productsRepositoryProvider)
          .deleteSerial(productId: widget.productId, serialId: serial.id);
      if (!mounted) {
        return;
      }
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(const SnackBar(content: Text('تم حذف السيريال.')));
      _reload();
    } catch (error) {
      if (!mounted) {
        return;
      }
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(error.toString())));
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    if (!canManageInventory(user)) {
      return const ForbiddenView(
        message: 'صلاحياتك لا تسمح بإدارة سيريالات المنتجات.',
      );
    }

    return FutureBuilder<ProductSerialsResult>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل سيريالات المنتج...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final result = snapshot.data!;
        final product = result.product;

        return RefreshIndicator(
          onRefresh: () async => _reload(),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'سيريالات ${product.name}',
                subtitle:
                    'إدارة أكواد القطع الفردية، متابعة حالتها، وتعديلها بسرعة من شاشة واحدة.',
                icon: Icons.qr_code_2_rounded,
                startColor: const Color(0xFF315B63),
                endColor: const Color(0xFF4C8B92),
                action: IconButton(
                  onPressed: _createSerial,
                  icon: const Icon(Icons.add_rounded, color: Colors.white),
                ),
                stats: [
                  IntroStat(
                    'الإجمالي',
                    formatCompactNumber(result.summary.total),
                  ),
                  IntroStat(
                    'المتاح',
                    formatCompactNumber(result.summary.inStock),
                  ),
                  IntroStat('المباع', formatCompactNumber(result.summary.sold)),
                ],
              ),
              const SizedBox(height: 16),
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    SearchField(
                      controller: _searchController,
                      hint: 'ابحث بالكود',
                      onSubmitted: (_) => _reload(),
                    ),
                    const SizedBox(height: 14),
                    Wrap(
                      spacing: 10,
                      runSpacing: 10,
                      children: [
                        _StatusChip(
                          label: 'الكل',
                          selected: _status.isEmpty,
                          onTap: () {
                            _status = '';
                            _reload();
                          },
                        ),
                        _StatusChip(
                          label: 'متاح',
                          selected: _status == 'in_stock',
                          color: const Color(0xFF0F5F52),
                          onTap: () {
                            _status = 'in_stock';
                            _reload();
                          },
                        ),
                        _StatusChip(
                          label: 'مباع',
                          selected: _status == 'sold',
                          color: const Color(0xFFB55D4C),
                          onTap: () {
                            _status = 'sold';
                            _reload();
                          },
                        ),
                        FilledButton.icon(
                          onPressed: _createSerial,
                          icon: const Icon(Icons.qr_code_rounded),
                          label: const Text('إضافة سيريال'),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 16),
              if (result.items.isEmpty)
                const SectionCard(
                  child: EmptyView(
                    message: 'لا توجد أكواد مسجلة لهذا المنتج حتى الآن.',
                  ),
                )
              else
                for (final serial in result.items) ...[
                  _SerialCard(
                    serial: serial,
                    onCopy: () => _copyCode(serial.code),
                    onEdit: () => _editSerial(serial),
                    onDelete: () => _deleteSerial(serial),
                  ),
                  const SizedBox(height: 12),
                ],
            ],
          ),
        );
      },
    );
  }
}

class _StatusChip extends StatelessWidget {
  const _StatusChip({
    required this.label,
    required this.selected,
    required this.onTap,
    this.color = const Color(0xFF315B63),
  });

  final String label;
  final bool selected;
  final VoidCallback onTap;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return ChoiceChip(
      label: Text(label),
      selected: selected,
      onSelected: (_) => onTap(),
      selectedColor: color.withValues(alpha: 0.16),
      labelStyle: Theme.of(context).textTheme.bodyMedium?.copyWith(
        color: selected ? color : const Color(0xFF61706F),
        fontWeight: FontWeight.w700,
      ),
      side: BorderSide(
        color: selected
            ? color.withValues(alpha: 0.35)
            : const Color(0xFFE0E3DF),
      ),
    );
  }
}

class _SerialCard extends StatelessWidget {
  const _SerialCard({
    required this.serial,
    required this.onCopy,
    required this.onEdit,
    required this.onDelete,
  });

  final ProductSerialEntity serial;
  final VoidCallback onCopy;
  final VoidCallback onEdit;
  final VoidCallback onDelete;

  Color get _statusColor => serial.status == 'sold'
      ? const Color(0xFFB55D4C)
      : const Color(0xFF0F5F52);

  String get _statusLabel => serial.status == 'sold' ? 'مباع' : 'متاح';

  @override
  Widget build(BuildContext context) {
    final subtitleParts = <String>[
      if (serial.warehouseName.isNotEmpty) serial.warehouseName,
      if (serial.createdAt.isNotEmpty) 'أضيف ${serial.createdAt}',
    ];

    return SectionCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    SelectableText(
                      serial.code,
                      style: Theme.of(context).textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                    const SizedBox(height: 8),
                    Text(
                      subtitleParts.isEmpty
                          ? 'بدون بيانات إضافية'
                          : subtitleParts.join(' • '),
                      style: Theme.of(context).textTheme.bodySmall?.copyWith(
                        color: const Color(0xFF61706F),
                      ),
                    ),
                  ],
                ),
              ),
              SoftBadge(label: _statusLabel, color: _statusColor),
            ],
          ),
          if (serial.saleId != null ||
              serial.soldAt.isNotEmpty ||
              serial.saleDate.isNotEmpty) ...[
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                if (serial.saleId != null)
                  SoftBadge(
                    label: 'فاتورة #${serial.saleId}',
                    color: const Color(0xFF5A6F8C),
                  ),
                if (serial.soldAt.isNotEmpty)
                  SoftBadge(
                    label: 'بيع ${serial.soldAt}',
                    color: const Color(0xFF8E6742),
                  )
                else if (serial.saleDate.isNotEmpty)
                  SoftBadge(
                    label: 'تاريخ البيع ${serial.saleDate}',
                    color: const Color(0xFF8E6742),
                  ),
              ],
            ),
          ],
          const SizedBox(height: 14),
          Wrap(
            spacing: 10,
            runSpacing: 10,
            children: [
              OutlinedButton.icon(
                onPressed: onCopy,
                icon: const Icon(Icons.copy_rounded),
                label: const Text('نسخ'),
              ),
              OutlinedButton.icon(
                onPressed: onEdit,
                icon: const Icon(Icons.edit_rounded),
                label: const Text('تعديل'),
              ),
              OutlinedButton.icon(
                onPressed: onDelete,
                icon: const Icon(Icons.delete_outline_rounded),
                style: OutlinedButton.styleFrom(
                  foregroundColor: const Color(0xFFB55D4C),
                ),
                label: const Text('حذف'),
              ),
            ],
          ),
        ],
      ),
    );
  }
}
