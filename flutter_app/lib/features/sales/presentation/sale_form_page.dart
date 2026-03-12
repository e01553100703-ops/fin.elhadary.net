import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/network/api_client.dart';
import '../../../shared/scanner/barcode_scanner_page.dart';
import '../../../shared/sync/sync_controller.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/suggesting_text_field.dart';
import '../../../shared/widgets/states.dart';
import '../../clients/clients_repository.dart';
import '../../products/products_repository.dart';
import '../sales_repository.dart';

class SaleFormPage extends ConsumerStatefulWidget {
  const SaleFormPage({super.key, this.saleId});

  final int? saleId;

  @override
  ConsumerState<SaleFormPage> createState() => _SaleFormPageState();
}

class _SaleFormPageState extends ConsumerState<SaleFormPage> {
  final _formKey = GlobalKey<FormState>();
  final _clientNameController = TextEditingController();
  final _notesController = TextEditingController();
  final _dateController = TextEditingController(
    text: DateTime.now().toIso8601String().split('T').first,
  );
  final _amountPaidController = TextEditingController(text: '0');
  bool _loading = true;
  bool _saving = false;
  String? _error;
  int? _clientId;
  int? _cashAccountId;
  List<ProductEntity> _products = const [];
  List<ClientEntity> _clients = const [];
  List<CashAccountEntity> _cashAccounts = const [];
  final List<_EditableItem> _items = [_EditableItem()];

  @override
  void initState() {
    super.initState();
    if (_canAccessForm) {
      WidgetsBinding.instance.addPostFrameCallback((_) => _loadInitialData());
    } else {
      _loading = false;
    }
  }

  bool get _isEditing => widget.saleId != null;
  bool get _canAccessForm {
    final user = ref.read(authControllerProvider).user;
    return _isEditing ? canEditSales(user) : canCreateSales(user);
  }

  void _syncSelectedClientFromText(String value) {
    final normalized = value.trim().toLowerCase();
    if (normalized.isEmpty) {
      if (_clientId != null) {
        setState(() {
          _clientId = null;
        });
      }
      return;
    }

    int? nextId;
    for (final client in _clients) {
      if (client.name.trim().toLowerCase() == normalized) {
        nextId = client.id;
        break;
      }
    }
    if (_clientId != nextId) {
      setState(() {
        _clientId = nextId;
      });
    }
  }

  Future<void> _loadInitialData() async {
    try {
      final productsFuture = ref
          .read(productsRepositoryProvider)
          .fetchProducts();
      final clientsFuture = ref.read(clientsRepositoryProvider).fetchClients();
      final cashAccountsFuture = ref
          .read(salesRepositoryProvider)
          .fetchCashAccounts();
      final saleFuture = _isEditing
          ? ref.read(salesRepositoryProvider).fetchSale(widget.saleId!)
          : Future.value(null);

      final results = await Future.wait<dynamic>([
        productsFuture,
        clientsFuture,
        cashAccountsFuture,
        saleFuture,
      ]);
      final products = results[0] as PaginatedList<ProductEntity>;
      final clients = results[1] as PaginatedList<ClientEntity>;
      final cashAccounts = results[2] as List<CashAccountEntity>;
      final sale = results[3] as SaleEntity?;

      if (!mounted) {
        return;
      }

      for (final item in _items) {
        item.dispose();
      }

      _items
        ..clear()
        ..addAll(
          sale != null && sale.items.isNotEmpty
              ? sale.items
                    .map(
                      (item) => _EditableItem(
                        productId: item.productId,
                        quantityController: TextEditingController(
                          text: item.quantity.toString(),
                        ),
                        priceController: TextEditingController(
                          text: item.unitPrice.toString(),
                        ),
                      ),
                    )
                    .toList()
              : [_EditableItem()],
        );

      _clientId = sale?.clientId;
      _cashAccountId = sale?.cashAccountId;
      _clientNameController.text = sale?.clientName ?? '';
      _notesController.text = sale?.notes ?? '';
      _dateController.text = sale?.saleDate ?? _dateController.text;
      _amountPaidController.text = (sale?.amountPaid ?? 0).toString();

      setState(() {
        _products = products.items;
        _clients = clients.items;
        _cashAccounts = cashAccounts;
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
    _clientNameController.dispose();
    _notesController.dispose();
    _dateController.dispose();
    _amountPaidController.dispose();
    for (final item in _items) {
      item.dispose();
    }
    super.dispose();
  }

  double get _invoiceTotal =>
      _items.fold<double>(0, (sum, item) => sum + item.lineTotal);

  int get _activeItemsCount => _items
      .where(
        (item) =>
            item.productId != null &&
            (double.tryParse(item.quantityController.text) ?? 0) > 0,
      )
      .length;

  Future<void> _scanBarcodeAndAddProduct() async {
    final scannedCode = await Navigator.of(context).push<String>(
      MaterialPageRoute(builder: (_) => const BarcodeScannerPage()),
    );
    if (!mounted || scannedCode == null || scannedCode.trim().isEmpty) {
      return;
    }

    try {
      final lookup = await ref
          .read(productsRepositoryProvider)
          .lookupByBarcode(scannedCode.trim());
      if (!mounted) {
        return;
      }

      setState(() {
        if (_products.every((product) => product.id != lookup.product.id)) {
          _products = [..._products, lookup.product];
        }

        _EditableItem? existingItem;
        for (final item in _items) {
          if (item.productId == lookup.product.id) {
            existingItem = item;
            break;
          }
        }

        if (existingItem != null) {
          final currentQty =
              double.tryParse(existingItem.quantityController.text) ?? 0;
          existingItem.quantityController.text = (currentQty + 1)
              .toStringAsFixed(0);
          if ((double.tryParse(existingItem.priceController.text) ?? 0) <= 0) {
            existingItem.priceController.text = lookup.product.unitPrice
                .toString();
          }
        } else {
          _EditableItem targetItem = _items.firstWhere(
            (item) => item.productId == null,
            orElse: () {
              final item = _EditableItem();
              _items.add(item);
              return item;
            },
          );

          targetItem.productId = lookup.product.id;
          targetItem.quantityController.text = '1';
          targetItem.priceController.text = lookup.product.unitPrice.toString();
        }
      });

      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text('تمت إضافة ${lookup.product.name} من خلال الباركود.'),
        ),
      );
    } catch (error) {
      if (!mounted) {
        return;
      }
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(error.toString())));
    }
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
      'client_id': _clientId ?? 0,
      'client_name': _clientNameController.text.trim(),
      'amount_paid': double.tryParse(_amountPaidController.text.trim()) ?? 0,
      'sale_date': _dateController.text.trim(),
      'cash_account_id': _cashAccountId ?? 0,
      'notes': _notesController.text.trim(),
      'items': _items
          .where((item) => item.productId != null)
          .map(
            (item) => {
              'product_id': item.productId,
              'quantity': double.tryParse(item.quantityController.text) ?? 0,
              'unit_price': double.tryParse(item.priceController.text) ?? 0,
              'line_total': item.lineTotal,
            },
          )
          .toList(),
    };
    try {
      if (_isEditing) {
        await ref
            .read(salesRepositoryProvider)
            .updateSale(widget.saleId!, payload);
      } else {
        await ref.read(salesRepositoryProvider).createSale(payload);
      }
      if (mounted) {
        context.pop(true);
      }
    } on ApiException catch (error) {
      if (!_isEditing && error.isNetworkError) {
        await ref.read(syncControllerProvider.notifier).queueSale(payload);
        if (!mounted) {
          return;
        }
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text(
              'تم حفظ الفاتورة محليًا وسيتم رفعها تلقائيًا عند عودة الاتصال.',
            ),
          ),
        );
        context.pop(true);
        return;
      }

      setState(() {
        _error = _isEditing && error.isNetworkError
            ? 'يتطلب تعديل الفاتورة اتصالًا بالإنترنت.'
            : error.toString();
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
    final user = ref.watch(authControllerProvider).user;
    final allowed = _isEditing ? canEditSales(user) : canCreateSales(user);
    if (!allowed) {
      return ForbiddenView(
        message: _isEditing
            ? 'صلاحياتك لا تسمح بتعديل فواتير البيع.'
            : 'صلاحياتك لا تسمح بإنشاء فواتير البيع.',
      );
    }

    if (_loading) {
      return LoadingView(
        label: _isEditing
            ? 'جاري تحميل بيانات الفاتورة...'
            : 'جاري تجهيز الفاتورة...',
      );
    }

    final amountPaid = double.tryParse(_amountPaidController.text.trim()) ?? 0;
    final remaining = (_invoiceTotal - amountPaid)
        .clamp(0.0, _invoiceTotal)
        .toDouble();
    final paidRatio = _invoiceTotal <= 0
        ? 0.0
        : (amountPaid / _invoiceTotal).clamp(0.0, 1.0).toDouble();

    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
      children: [
        PageIntroCard(
          title: _isEditing ? 'تعديل فاتورة بيع' : 'إنشاء فاتورة بيع',
          subtitle: _isEditing
              ? 'حدّث العميل والبنود والمبلغ المدفوع ثم احفظ التعديلات.'
              : 'اختر العميل والبنود وحدد المبلغ المدفوع قبل حفظ الفاتورة.',
          icon: Icons.receipt_long_rounded,
          startColor: const Color(0xFF7B4E24),
          endColor: const Color(0xFFD58B28),
          stats: [
            IntroStat('عدد البنود', formatCompactNumber(_items.length)),
            IntroStat('إجمالي الفاتورة', formatCurrency(_invoiceTotal)),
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
                    title: 'ملخص السداد',
                    value: formatCurrency(amountPaid),
                    subtitle:
                        'المتبقي ${formatCurrency(remaining)} من إجمالي ${formatCurrency(_invoiceTotal)}',
                    progress: paidRatio,
                    icon: Icons.payments_rounded,
                    color: remaining > 0.01
                        ? AppColors.warning
                        : AppColors.success,
                  ),
                ),
                SizedBox(
                  width: cardWidth,
                  child: SectionCard(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        SectionHeader(
                          title: 'جاهزية الحفظ',
                          subtitle: _isEditing
                              ? 'الفاتورة ستُحدث مباشرة على الخادم عند الحفظ.'
                              : 'تأكد من اكتمال البيانات الأساسية قبل حفظ الفاتورة.',
                        ),
                        const SizedBox(height: 12),
                        Wrap(
                          spacing: 10,
                          runSpacing: 10,
                          children: [
                            SoftBadge(
                              label: _clientId != null
                                  ? 'عميل مرتبط'
                                  : 'اسم يدوي',
                              color: _clientId != null
                                  ? AppColors.success
                                  : AppColors.brandSecondary,
                            ),
                            SoftBadge(
                              label:
                                  '${formatCompactNumber(_activeItemsCount)} بند صالح',
                              color: AppColors.info,
                            ),
                            SoftBadge(
                              label: _cashAccountId != null
                                  ? 'صندوق محدد'
                                  : 'بدون صندوق',
                              color: _cashAccountId != null
                                  ? AppColors.brandPrimary
                                  : AppColors.warning,
                            ),
                            SoftBadge(
                              label: _isEditing
                                  ? 'وضع تعديل مباشر'
                                  : 'وضع إنشاء',
                              color: AppColors.accent,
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
        Form(
          key: _formKey,
          child: Column(
            children: [
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const SectionHeader(
                      title: 'بيانات الفاتورة',
                      subtitle:
                          'اختر العميل وحدد التاريخ والمبلغ المدفوع والصندوق المستلم.',
                    ),
                    const SizedBox(height: 14),
                    SuggestingTextField<ClientEntity>(
                      controller: _clientNameController,
                      labelText: 'اسم العميل',
                      hintText: 'ابدأ كتابة الاسم وسيظهر اقتراح العملاء',
                      options: _clients,
                      displayStringForOption: (client) => client.name,
                      onSelected: (client) {
                        setState(() {
                          _clientId = client.id;
                          _clientNameController.text = client.name;
                        });
                      },
                      onChanged: _syncSelectedClientFromText,
                      validator: (value) {
                        if (value == null || value.trim().isEmpty) {
                          return 'اسم العميل مطلوب';
                        }
                        return null;
                      },
                    ),
                    if (_clientId != null) ...[
                      const SizedBox(height: 10),
                      SoftBadge(
                        label: 'سيتم الربط مع عميل موجود #$_clientId',
                        color: const Color(0xFF0F5F52),
                      ),
                    ],
                    const SizedBox(height: 12),
                    TextFormField(
                      controller: _dateController,
                      decoration: const InputDecoration(
                        labelText: 'تاريخ الفاتورة',
                      ),
                    ),
                    const SizedBox(height: 12),
                    TextFormField(
                      controller: _amountPaidController,
                      decoration: const InputDecoration(
                        labelText: 'المبلغ المدفوع',
                      ),
                    ),
                    const SizedBox(height: 12),
                    DropdownButtonFormField<int>(
                      initialValue: _cashAccountId,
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
                      decoration: const InputDecoration(
                        labelText: 'الصندوق المستلم',
                      ),
                    ),
                    const SizedBox(height: 12),
                    TextFormField(
                      controller: _notesController,
                      maxLines: 3,
                      decoration: const InputDecoration(labelText: 'ملاحظات'),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 16),
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Expanded(
                          child: SectionHeader(
                            title: 'بنود الفاتورة',
                            subtitle:
                                'أضف المنتجات يدويًا أو بالباركود وسيُحسب الإجمالي تلقائيًا.',
                          ),
                        ),
                        const SizedBox(width: 12),
                        SoftBadge(
                          label: 'الإجمالي ${formatCurrency(_invoiceTotal)}',
                          color: AppColors.danger,
                        ),
                      ],
                    ),
                    const SizedBox(height: 14),
                    Align(
                      alignment: Alignment.centerRight,
                      child: FilledButton.tonalIcon(
                        onPressed: _scanBarcodeAndAddProduct,
                        icon: const Icon(Icons.qr_code_scanner_rounded),
                        label: const Text('إضافة بالباركود'),
                      ),
                    ),
                    const SizedBox(height: 12),
                    for (var i = 0; i < _items.length; i++) ...[
                      _ItemEditor(
                        key: ValueKey('sale_item_$i'),
                        item: _items[i],
                        products: _products,
                        onChanged: () => setState(() {}),
                        onRemove: _items.length == 1
                            ? null
                            : () {
                                setState(() {
                                  _items.removeAt(i).dispose();
                                });
                              },
                      ),
                      const SizedBox(height: 12),
                    ],
                    OutlinedButton.icon(
                      onPressed: () =>
                          setState(() => _items.add(_EditableItem())),
                      icon: const Icon(Icons.add_rounded),
                      label: const Text('إضافة بند'),
                    ),
                  ],
                ),
              ),
              if ((_error ?? '').isNotEmpty) ...[
                const SizedBox(height: 16),
                Container(
                  width: double.infinity,
                  padding: const EdgeInsets.all(14),
                  decoration: BoxDecoration(
                    color: AppColors.danger.withValues(alpha: 0.08),
                    borderRadius: BorderRadius.circular(18),
                    border: Border.all(
                      color: AppColors.danger.withValues(alpha: 0.18),
                    ),
                  ),
                  child: Text(
                    _error!,
                    style: const TextStyle(color: AppColors.danger),
                  ),
                ),
              ],
              const SizedBox(height: 16),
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
                      : Text(_isEditing ? 'حفظ التعديلات' : 'حفظ الفاتورة'),
                ),
              ),
            ],
          ),
        ),
      ],
    );
  }
}

class _EditableItem {
  _EditableItem({
    this.productId,
    TextEditingController? quantityController,
    TextEditingController? priceController,
  }) : quantityController =
           quantityController ?? TextEditingController(text: '1'),
       priceController = priceController ?? TextEditingController(text: '0');

  int? productId;
  final TextEditingController quantityController;
  final TextEditingController priceController;

  double get lineTotal =>
      (double.tryParse(quantityController.text) ?? 0) *
      (double.tryParse(priceController.text) ?? 0);

  void dispose() {
    quantityController.dispose();
    priceController.dispose();
  }
}

class _ItemEditor extends StatelessWidget {
  const _ItemEditor({
    super.key,
    required this.item,
    required this.products,
    required this.onChanged,
    this.onRemove,
  });

  final _EditableItem item;
  final List<ProductEntity> products;
  final VoidCallback onChanged;
  final VoidCallback? onRemove;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: const Color(0xFFF7FAF8),
        borderRadius: BorderRadius.circular(22),
        border: Border.all(color: const Color(0x140F5F52)),
      ),
      child: Column(
        children: [
          DropdownButtonFormField<int>(
            initialValue: item.productId,
            items: products
                .map(
                  (product) => DropdownMenuItem(
                    value: product.id,
                    child: Text(product.name),
                  ),
                )
                .toList(),
            onChanged: (value) {
              item.productId = value;
              if (value != null) {
                item.priceController.text = products
                    .firstWhere((element) => element.id == value)
                    .unitPrice
                    .toString();
              }
              onChanged();
            },
            decoration: const InputDecoration(labelText: 'المنتج'),
          ),
          const SizedBox(height: 12),
          TextFormField(
            controller: item.quantityController,
            decoration: const InputDecoration(labelText: 'الكمية'),
            onChanged: (_) => onChanged(),
          ),
          const SizedBox(height: 12),
          TextFormField(
            controller: item.priceController,
            decoration: const InputDecoration(labelText: 'سعر الوحدة'),
            onChanged: (_) => onChanged(),
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              SoftBadge(
                label: 'الإجمالي ${formatCurrency(item.lineTotal)}',
                color: const Color(0xFFB55D4C),
              ),
              const Spacer(),
              if (onRemove != null)
                TextButton.icon(
                  onPressed: onRemove,
                  icon: const Icon(Icons.delete_outline_rounded),
                  label: const Text('حذف البند'),
                ),
            ],
          ),
        ],
      ),
    );
  }
}
