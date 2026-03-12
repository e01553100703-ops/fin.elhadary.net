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
import '../../products/products_repository.dart';
import '../../sales/sales_repository.dart';
import '../../suppliers/suppliers_repository.dart';
import '../purchases_repository.dart';

class PurchaseFormPage extends ConsumerStatefulWidget {
  const PurchaseFormPage({super.key, this.purchaseId});

  final int? purchaseId;

  @override
  ConsumerState<PurchaseFormPage> createState() => _PurchaseFormPageState();
}

class _PurchaseFormPageState extends ConsumerState<PurchaseFormPage> {
  final _formKey = GlobalKey<FormState>();
  final _supplierNameController = TextEditingController();
  final _notesController = TextEditingController();
  final _orderDateController = TextEditingController(
    text: DateTime.now().toIso8601String().split('T').first,
  );
  final _dueDateController = TextEditingController();
  final _amountPaidController = TextEditingController(text: '0');
  bool _loading = true;
  bool _saving = false;
  String? _error;
  int? _cashAccountId;
  int? _warehouseId;
  List<ProductEntity> _products = const [];
  List<SupplierEntity> _suppliers = const [];
  List<CashAccountEntity> _cashAccounts = const [];
  final List<_PurchaseItem> _items = [_PurchaseItem()];

  @override
  void initState() {
    super.initState();
    if (_canAccessForm) {
      WidgetsBinding.instance.addPostFrameCallback((_) => _loadInitialData());
    } else {
      _loading = false;
    }
  }

  bool get _isEditing => widget.purchaseId != null;
  bool get _canAccessForm {
    final user = ref.read(authControllerProvider).user;
    return _isEditing ? canEditPurchases(user) : canCreatePurchases(user);
  }

  Future<List<SupplierEntity>> _loadSuppliersSafely() async {
    try {
      return (await ref.read(suppliersRepositoryProvider).fetchSuppliers())
          .items;
    } catch (_) {
      return const [];
    }
  }

  void _syncSelectedSupplierFromText(String value) {
    final normalized = value.trim().toLowerCase();
    if (normalized.isEmpty) {
      return;
    }

    for (final supplier in _suppliers) {
      if (supplier.name.trim().toLowerCase() == normalized) {
        if (_supplierNameController.text != supplier.name) {
          _supplierNameController.text = supplier.name;
          _supplierNameController.selection = TextSelection.fromPosition(
            TextPosition(offset: _supplierNameController.text.length),
          );
        }
        return;
      }
    }
  }

  Future<void> _loadInitialData() async {
    try {
      final productsFuture = ref
          .read(productsRepositoryProvider)
          .fetchProducts();
      final suppliersFuture = _loadSuppliersSafely();
      final cashAccountsFuture = ref
          .read(salesRepositoryProvider)
          .fetchCashAccounts();
      final purchaseFuture = _isEditing
          ? ref
                .read(purchasesRepositoryProvider)
                .fetchPurchase(widget.purchaseId!)
          : Future.value(null);

      final results = await Future.wait<dynamic>([
        productsFuture,
        suppliersFuture,
        cashAccountsFuture,
        purchaseFuture,
      ]);
      final products = results[0] as PaginatedList<ProductEntity>;
      final suppliers = results[1] as List<SupplierEntity>;
      final cashAccounts = results[2] as List<CashAccountEntity>;
      final purchase = results[3] as PurchaseEntity?;

      if (!mounted) {
        return;
      }

      for (final item in _items) {
        item.dispose();
      }

      _items
        ..clear()
        ..addAll(
          purchase != null && purchase.items.isNotEmpty
              ? purchase.items
                    .map(
                      (item) => _PurchaseItem(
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
              : [_PurchaseItem()],
        );

      _supplierNameController.text = purchase?.supplierName ?? '';
      _notesController.text = purchase?.notes ?? '';
      _orderDateController.text =
          purchase?.orderDate ?? _orderDateController.text;
      _dueDateController.text = purchase?.dueDate ?? '';
      _amountPaidController.text = (purchase?.amountPaid ?? 0).toString();
      _cashAccountId = purchase?.cashAccountId;
      _warehouseId = purchase?.warehouseId;

      setState(() {
        _products = products.items;
        _suppliers = suppliers;
        _cashAccounts = cashAccounts;
        _warehouseId ??= _warehouseOptions.isNotEmpty
            ? _warehouseOptions.first.$1
            : null;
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

  List<(int, String)> get _warehouseOptions {
    final seen = <int>{};
    final result = <(int, String)>[];
    for (final product in _products) {
      final warehouseId = product.warehouseId;
      if (warehouseId == null || seen.contains(warehouseId)) {
        continue;
      }
      seen.add(warehouseId);
      result.add((warehouseId, product.warehouseName));
    }
    return result;
  }

  @override
  void dispose() {
    _supplierNameController.dispose();
    _notesController.dispose();
    _orderDateController.dispose();
    _dueDateController.dispose();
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

        if (_warehouseId == null && lookup.product.warehouseId != null) {
          _warehouseId = lookup.product.warehouseId;
        }

        _PurchaseItem? existingItem;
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
          final targetItem = _items.firstWhere(
            (item) => item.productId == null,
            orElse: () {
              final item = _PurchaseItem();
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
      'supplier_name': _supplierNameController.text.trim(),
      'warehouse_id': _warehouseId ?? 0,
      'order_date': _orderDateController.text.trim(),
      'due_date': _dueDateController.text.trim(),
      'amount_paid': double.tryParse(_amountPaidController.text.trim()) ?? 0,
      'cash_account_id': _cashAccountId ?? 0,
      'notes': _notesController.text.trim(),
      'items': _items
          .where((item) => item.productId != null)
          .map(
            (item) => {
              'product_id': item.productId,
              'quantity': double.tryParse(item.quantityController.text) ?? 0,
              'unit_cost': double.tryParse(item.priceController.text) ?? 0,
              'line_total': item.lineTotal,
            },
          )
          .toList(),
    };
    try {
      if (_isEditing) {
        await ref
            .read(purchasesRepositoryProvider)
            .updatePurchase(widget.purchaseId!, payload);
      } else {
        await ref.read(purchasesRepositoryProvider).createPurchase(payload);
      }
      if (mounted) {
        context.pop(true);
      }
    } on ApiException catch (error) {
      if (!_isEditing && error.isNetworkError) {
        await ref.read(syncControllerProvider.notifier).queuePurchase(payload);
        if (!mounted) {
          return;
        }
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text(
              'تم حفظ فاتورة الشراء محليًا وسيتم رفعها تلقائيًا عند عودة الاتصال.',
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
    final allowed = _isEditing
        ? canEditPurchases(user)
        : canCreatePurchases(user);
    if (!allowed) {
      return ForbiddenView(
        message: _isEditing
            ? 'صلاحياتك لا تسمح بتعديل فواتير الشراء.'
            : 'صلاحياتك لا تسمح بإنشاء فواتير الشراء.',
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
          title: _isEditing ? 'تعديل فاتورة شراء' : 'إنشاء فاتورة شراء',
          subtitle: _isEditing
              ? 'حدّث المورد والبنود والمدفوع ثم احفظ التعديلات.'
              : 'سجل بيانات المورد والبنود الداخلة وحدد المدفوع قبل الحفظ.',
          icon: Icons.shopping_cart_checkout_rounded,
          startColor: const Color(0xFF6B4A7A),
          endColor: const Color(0xFF8C6BB1),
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
                              ? 'سيتم تعديل فاتورة الشراء مباشرة على الخادم.'
                              : 'راجع المورد والمخزن والبنود قبل حفظ الفاتورة.',
                        ),
                        const SizedBox(height: 12),
                        Wrap(
                          spacing: 10,
                          runSpacing: 10,
                          children: [
                            SoftBadge(
                              label: _supplierNameController.text.trim().isEmpty
                                  ? 'مورد غير محدد'
                                  : 'مورد محدد',
                              color: _supplierNameController.text.trim().isEmpty
                                  ? AppColors.warning
                                  : AppColors.success,
                            ),
                            SoftBadge(
                              label:
                                  '${formatCompactNumber(_activeItemsCount)} بند صالح',
                              color: AppColors.info,
                            ),
                            SoftBadge(
                              label: _warehouseId != null
                                  ? 'مخزن محدد'
                                  : 'بدون مخزن',
                              color: _warehouseId != null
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
                          'حدد المورد والمخزن والتواريخ والصندوق قبل اعتماد عملية الشراء.',
                    ),
                    const SizedBox(height: 14),
                    SuggestingTextField<SupplierEntity>(
                      controller: _supplierNameController,
                      labelText: 'اسم المورد',
                      hintText: 'ابدأ كتابة الاسم وسيظهر اقتراح الموردين',
                      options: _suppliers,
                      displayStringForOption: (supplier) => supplier.name,
                      onSelected: (supplier) {
                        _supplierNameController.text = supplier.name;
                        _supplierNameController.selection =
                            TextSelection.fromPosition(
                              TextPosition(
                                offset: _supplierNameController.text.length,
                              ),
                            );
                      },
                      onChanged: _syncSelectedSupplierFromText,
                      validator: (value) {
                        if (value == null || value.trim().isEmpty) {
                          return 'اسم المورد مطلوب';
                        }
                        return null;
                      },
                    ),
                    const SizedBox(height: 12),
                    DropdownButtonFormField<int>(
                      initialValue: _warehouseId,
                      items: _warehouseOptions
                          .map(
                            (warehouse) => DropdownMenuItem(
                              value: warehouse.$1,
                              child: Text(warehouse.$2),
                            ),
                          )
                          .toList(),
                      onChanged: (value) =>
                          setState(() => _warehouseId = value),
                      decoration: const InputDecoration(labelText: 'المخزن'),
                    ),
                    const SizedBox(height: 12),
                    TextFormField(
                      controller: _orderDateController,
                      decoration: const InputDecoration(
                        labelText: 'تاريخ الفاتورة',
                      ),
                    ),
                    const SizedBox(height: 12),
                    TextFormField(
                      controller: _dueDateController,
                      decoration: const InputDecoration(
                        labelText: 'تاريخ الاستحقاق',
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
                      decoration: const InputDecoration(labelText: 'الصندوق'),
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
                                'أضف الأصناف الواردة أو استخدم الباركود وسيتم احتساب التكلفة تلقائيًا.',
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
                      _PurchaseItemEditor(
                        key: ValueKey('purchase_item_$i'),
                        item: _items[i],
                        products: _products
                            .where(
                              (product) => product.warehouseId == _warehouseId,
                            )
                            .toList(),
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
                          setState(() => _items.add(_PurchaseItem())),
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

class _PurchaseItem {
  _PurchaseItem({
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

class _PurchaseItemEditor extends StatefulWidget {
  const _PurchaseItemEditor({
    super.key,
    required this.item,
    required this.products,
    required this.onChanged,
    this.onRemove,
  });

  final _PurchaseItem item;
  final List<ProductEntity> products;
  final VoidCallback onChanged;
  final VoidCallback? onRemove;

  @override
  State<_PurchaseItemEditor> createState() => _PurchaseItemEditorState();
}

class _PurchaseItemEditorState extends State<_PurchaseItemEditor> {
  int? _productId;

  @override
  void initState() {
    super.initState();
    _productId = widget.item.productId;
  }

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: const Color(0xFFF8F6FB),
        borderRadius: BorderRadius.circular(22),
        border: Border.all(color: const Color(0x146B4A7A)),
      ),
      child: Column(
        children: [
          DropdownButtonFormField<int>(
            initialValue: _productId,
            items: widget.products
                .map(
                  (product) => DropdownMenuItem(
                    value: product.id,
                    child: Text(product.name),
                  ),
                )
                .toList(),
            onChanged: (value) {
              setState(() {
                _productId = value;
              });
              widget.item.productId = value;
              if (value != null) {
                final selected = widget.products.firstWhere(
                  (product) => product.id == value,
                );
                widget.item.priceController.text = selected.unitPrice
                    .toString();
              }
              widget.onChanged();
            },
            decoration: const InputDecoration(labelText: 'المنتج'),
          ),
          const SizedBox(height: 12),
          TextFormField(
            controller: widget.item.quantityController,
            decoration: const InputDecoration(labelText: 'الكمية'),
            onChanged: (_) => widget.onChanged(),
          ),
          const SizedBox(height: 12),
          TextFormField(
            controller: widget.item.priceController,
            decoration: const InputDecoration(labelText: 'سعر الوحدة'),
            onChanged: (_) => widget.onChanged(),
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              SoftBadge(
                label: 'الإجمالي ${formatCurrency(widget.item.lineTotal)}',
                color: const Color(0xFFB55D4C),
              ),
              const Spacer(),
              if (widget.onRemove != null)
                TextButton.icon(
                  onPressed: widget.onRemove,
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
