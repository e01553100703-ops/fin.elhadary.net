import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/scanner/barcode_scanner_page.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../products_repository.dart';

class ProductsPage extends ConsumerStatefulWidget {
  const ProductsPage({super.key});

  @override
  ConsumerState<ProductsPage> createState() => _ProductsPageState();
}

class _ProductsPageState extends ConsumerState<ProductsPage> {
  final _searchController = TextEditingController();
  late Future<PaginatedList<ProductEntity>> _future;
  bool _lowStockOnly = false;
  bool _outOfStockOnly = false;
  _ProductsSort _sort = _ProductsSort.name;

  @override
  void initState() {
    super.initState();
    _future = canManageInventory(ref.read(authControllerProvider).user)
        ? ref.read(productsRepositoryProvider).fetchProducts()
        : Future.error(StateError('ليس لديك صلاحية لعرض المنتجات.'));
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  void _load([String search = '']) {
    setState(() {
      _future = ref
          .read(productsRepositoryProvider)
          .fetchProducts(search: search);
    });
  }

  Future<void> _scanAndOpenProduct() async {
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
      context.push('/products/${lookup.product.id}');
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
      return const ForbiddenView(message: 'صلاحياتك لا تسمح بعرض المنتجات.');
    }

    return FutureBuilder<PaginatedList<ProductEntity>>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل المنتجات...');
        }
        if (snapshot.hasError) {
          return ErrorView(message: snapshot.error.toString(), onRetry: _load);
        }

        final result = snapshot.data!;
        final stockUnits = result.items.fold<double>(
          0,
          (sum, product) => sum + product.quantity,
        );
        final stockValue = result.items.fold<double>(
          0,
          (sum, product) => sum + (product.quantity * product.unitPrice),
        );
        final lowStockCount = result.items.where((product) {
          final threshold = product.lowStockThreshold ?? 5;
          return product.quantity > 0 && product.quantity <= threshold;
        }).length;
        final outOfStockCount = result.items
            .where((product) => product.quantity <= 0)
            .length;

        final products = [...result.items];
        if (_outOfStockOnly) {
          products.removeWhere((product) => product.quantity > 0);
        } else if (_lowStockOnly) {
          products.removeWhere((product) {
            final threshold = product.lowStockThreshold ?? 5;
            return !(product.quantity > 0 && product.quantity <= threshold);
          });
        }
        products.sort((a, b) {
          switch (_sort) {
            case _ProductsSort.name:
              return a.name.toLowerCase().compareTo(b.name.toLowerCase());
            case _ProductsSort.quantity:
              return b.quantity.compareTo(a.quantity);
            case _ProductsSort.value:
              final bValue = b.quantity * b.unitPrice;
              final aValue = a.quantity * a.unitPrice;
              return bValue.compareTo(aValue);
          }
        });
        final maxQuantity = products.fold<double>(
          0,
          (carry, item) => carry > item.quantity ? carry : item.quantity,
        );

        return RefreshIndicator(
          onRefresh: () async => _load(_searchController.text.trim()),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'المنتجات',
                subtitle:
                    'رؤية أسرع للمخزون، الأسعار، والمكان الموجود فيه كل منتج.',
                icon: Icons.inventory_2_rounded,
                startColor: const Color(0xFF345B5C),
                endColor: const Color(0xFF5C8D89),
                stats: [
                  IntroStat('عدد المنتجات', formatCompactNumber(result.total)),
                  IntroStat('إجمالي الوحدات', formatCompactNumber(stockUnits)),
                  IntroStat('القيمة التقديرية', formatCurrency(stockValue)),
                ],
              ),
              const SizedBox(height: 16),
              SearchField(
                controller: _searchController,
                hint: 'ابحث باسم المنتج أو SKU',
                onSubmitted: _load,
              ),
              const SizedBox(height: 12),
              Align(
                alignment: Alignment.centerRight,
                child: FilledButton.tonalIcon(
                  onPressed: _scanAndOpenProduct,
                  icon: const Icon(Icons.qr_code_scanner_rounded),
                  label: const Text('مسح باركود المنتج'),
                ),
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 10,
                runSpacing: 10,
                children: [
                  FilterChip(
                    label: Text(
                      'مخزون منخفض (${formatCompactNumber(lowStockCount)})',
                    ),
                    selected: _lowStockOnly,
                    onSelected: (value) {
                      setState(() {
                        _lowStockOnly = value;
                        if (value) {
                          _outOfStockOnly = false;
                        }
                      });
                    },
                  ),
                  FilterChip(
                    label: Text(
                      'نفد المخزون (${formatCompactNumber(outOfStockCount)})',
                    ),
                    selected: _outOfStockOnly,
                    onSelected: (value) {
                      setState(() {
                        _outOfStockOnly = value;
                        if (value) {
                          _lowStockOnly = false;
                        }
                      });
                    },
                  ),
                  ChoiceChip(
                    label: const Text('الترتيب: الاسم'),
                    selected: _sort == _ProductsSort.name,
                    onSelected: (_) => setState(() => _sort = _ProductsSort.name),
                  ),
                  ChoiceChip(
                    label: const Text('الترتيب: الكمية'),
                    selected: _sort == _ProductsSort.quantity,
                    onSelected: (_) =>
                        setState(() => _sort = _ProductsSort.quantity),
                  ),
                  ChoiceChip(
                    label: const Text('الترتيب: القيمة'),
                    selected: _sort == _ProductsSort.value,
                    onSelected: (_) => setState(() => _sort = _ProductsSort.value),
                  ),
                ],
              ),
              const SizedBox(height: 16),
              if (products.isEmpty)
                const SectionCard(
                  child: EmptyView(
                    message: 'لا توجد منتجات مطابقة للفلاتر الحالية.',
                  ),
                )
              else
                for (final product in products) ...[
                  _ProductCard(product: product, maxQuantity: maxQuantity),
                  const SizedBox(height: 12),
                ],
            ],
          ),
        );
      },
    );
  }
}

class _ProductCard extends StatelessWidget {
  const _ProductCard({required this.product, required this.maxQuantity});

  final ProductEntity product;
  final double maxQuantity;

  @override
  Widget build(BuildContext context) {
    final threshold = product.lowStockThreshold ?? 5;
    final isOut = product.quantity <= 0;
    final isLow = !isOut && product.quantity <= threshold;
    final statusLabel = isOut
        ? 'نفد'
        : isLow
        ? 'منخفض'
        : 'متاح';
    final statusColor = isOut
        ? AppColors.danger
        : isLow
        ? AppColors.warning
        : AppColors.success;
    final ratio = maxQuantity <= 0
        ? 0.0
        : (product.quantity / maxQuantity).clamp(0.0, 1.0);

    return InkWell(
      borderRadius: BorderRadius.circular(28),
      onTap: () => context.push('/products/${product.id}'),
      child: Container(
        padding: const EdgeInsets.all(18),
        decoration: BoxDecoration(
          color: Colors.white,
          borderRadius: BorderRadius.circular(28),
          boxShadow: const [
            BoxShadow(
              color: Color(0x12000000),
              blurRadius: 18,
              offset: Offset(0, 10),
            ),
          ],
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    product.name,
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                const SizedBox(width: 8),
                SoftBadge(label: statusLabel, color: statusColor),
                const Icon(Icons.arrow_forward_ios_rounded, size: 16),
              ],
            ),
            const SizedBox(height: 8),
            Text(
              product.sku.isNotEmpty ? 'SKU: ${product.sku}' : 'بدون SKU',
              style: Theme.of(
                context,
              ).textTheme.bodySmall?.copyWith(color: const Color(0xFF61706F)),
            ),
            const SizedBox(height: 14),
            Wrap(
              spacing: 10,
              runSpacing: 10,
              children: [
                if (product.warehouseName.isNotEmpty)
                  SoftBadge(label: product.warehouseName),
                if (product.categoryName.isNotEmpty)
                  SoftBadge(
                    label: product.categoryName,
                    color: const Color(0xFF8E6742),
                  ),
                SoftBadge(
                  label: 'السعر ${formatCurrency(product.unitPrice)}',
                  color: const Color(0xFF1B6D60),
                ),
                SoftBadge(
                  label: 'الكمية ${formatCompactNumber(product.quantity)}',
                  color: const Color(0xFF5A6F8C),
                ),
              ],
            ),
            const SizedBox(height: 12),
            Row(
              children: [
                Text(
                  'مستوى المخزون',
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: AppColors.inkMuted,
                  ),
                ),
                const Spacer(),
                Text(
                  '${(ratio * 100).toStringAsFixed(0)}%',
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: AppColors.ink,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            ClipRRect(
              borderRadius: BorderRadius.circular(999),
              child: LinearProgressIndicator(
                minHeight: 8,
                value: ratio,
                backgroundColor: const Color(0xFFE8EFEA),
                valueColor: AlwaysStoppedAnimation<Color>(statusColor),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

enum _ProductsSort {
  name,
  quantity,
  value,
}
