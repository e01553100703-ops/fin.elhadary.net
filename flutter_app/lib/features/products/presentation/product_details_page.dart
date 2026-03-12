import 'package:barcode_widget/barcode_widget.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:qr_flutter/qr_flutter.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../features/auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/network/api_client.dart';
import '../../../shared/server/server_capabilities.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../products_repository.dart';

class ProductDetailsPage extends ConsumerStatefulWidget {
  const ProductDetailsPage({super.key, required this.productId});

  final int productId;

  @override
  ConsumerState<ProductDetailsPage> createState() => _ProductDetailsPageState();
}

class _ProductDetailsPageState extends ConsumerState<ProductDetailsPage> {
  late Future<_ProductDetailsData> _future;

  bool get _canManageSerials {
    final user = ref.read(authControllerProvider).user;
    if (user == null) {
      return false;
    }
    return user.role == 'admin' ||
        user.permissions.contains('inventory.manage');
  }

  @override
  void initState() {
    super.initState();
    _future = canManageInventory(ref.read(authControllerProvider).user)
        ? _loadDetails()
        : Future.error(StateError('ليس لديك صلاحية لعرض المنتج.'));
  }

  Future<_ProductDetailsData> _loadDetails() async {
    final repository = ref.read(productsRepositoryProvider);
    final capabilities = await ref.read(serverCapabilitiesProvider.future);
    final product = await repository.fetchProduct(widget.productId);
    var supportsProductCodes = capabilities.supports(
      ServerFeature.productCodes,
    );

    ProductCodePreviewEntity? barcodePreview;
    ProductCodePreviewEntity? qrPreview;

    ProductSerialSummaryEntity? serialSummary;
    if (supportsProductCodes && _canManageSerials) {
      try {
        serialSummary = (await repository.fetchSerials(
          productId: widget.productId,
          perPage: 1,
        )).summary;
      } on ApiException catch (error) {
        if (error.isRouteMissing) {
          supportsProductCodes = false;
        }
        serialSummary = null;
      }
    }

    if (supportsProductCodes) {
      try {
        barcodePreview = await repository.fetchBarcodePreview(widget.productId);
        qrPreview = await repository.fetchQrPreview(widget.productId);
      } on ApiException catch (error) {
        if (error.isRouteMissing) {
          supportsProductCodes = false;
          barcodePreview = null;
          qrPreview = null;
        } else {
          rethrow;
        }
      }
    }

    return _ProductDetailsData(
      product: product,
      barcodePreview: barcodePreview,
      qrPreview: qrPreview,
      serialSummary: serialSummary,
      supportsProductCodes: supportsProductCodes,
    );
  }

  void _reload() {
    setState(() {
      _future = _loadDetails();
    });
  }

  Future<void> _copyValue(String value, String label) async {
    await Clipboard.setData(ClipboardData(text: value));
    if (!mounted) {
      return;
    }
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text('تم نسخ $label')));
  }

  Future<void> _openUrl(String url) async {
    if (url.isEmpty) {
      return;
    }

    final uri = Uri.tryParse(url);
    if (uri == null) {
      if (!mounted) {
        return;
      }
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(const SnackBar(content: Text('رابط الطباعة غير صالح.')));
      return;
    }

    final launched = await launchUrl(uri, mode: LaunchMode.externalApplication);
    if (!launched && mounted) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(const SnackBar(content: Text('تعذر فتح رابط الطباعة.')));
    }
  }

  Future<void> _openSerials(int productId) async {
    await context.push('/products/$productId/serials');
    if (mounted) {
      _reload();
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    if (!canManageInventory(user)) {
      return const ForbiddenView(message: 'صلاحياتك لا تسمح بعرض المنتج.');
    }

    return FutureBuilder<_ProductDetailsData>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل بيانات المنتج...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final data = snapshot.data!;
        final product = data.product;
        final inventoryValue = product.quantity * product.unitPrice;
        final lowStockThreshold = product.lowStockThreshold ?? 0;
        final isOutOfStock = product.quantity <= 0;
        final isLowStock =
            !isOutOfStock &&
            lowStockThreshold > 0 &&
            product.quantity <= lowStockThreshold;
        final stockColor = isOutOfStock
            ? AppColors.danger
            : isLowStock
            ? AppColors.warning
            : AppColors.success;

        return ListView(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
          children: [
            PageIntroCard(
              title: product.name,
              subtitle:
                  'تفاصيل المنتج، معاينة الملصقات، وعدد السيريالات المتاحة للحركة.',
              icon: Icons.inventory_rounded,
              startColor: const Color(0xFF345B5C),
              endColor: const Color(0xFF5C8D89),
              action: _canManageSerials && data.supportsProductCodes
                  ? IconButton(
                      onPressed: () => _openSerials(product.id),
                      icon: const Icon(
                        Icons.qr_code_scanner_rounded,
                        color: Colors.white,
                      ),
                    )
                  : null,
              stats: [
                IntroStat('السعر', formatCurrency(product.unitPrice)),
                IntroStat('الكمية', formatCompactNumber(product.quantity)),
                IntroStat('القيمة', formatCurrency(inventoryValue)),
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
                        title: 'صحة المخزون',
                        value: isOutOfStock
                            ? 'نفد المخزون'
                            : isLowStock
                            ? 'مخزون منخفض'
                            : 'مخزون مريح',
                        subtitle: lowStockThreshold > 0
                            ? 'الحد الأدنى ${formatCompactNumber(lowStockThreshold)} قطعة'
                            : 'لا يوجد حد أدنى مضبوط لهذا المنتج',
                        progress: lowStockThreshold <= 0
                            ? 1
                            : (product.quantity / (lowStockThreshold * 2))
                                  .clamp(0.0, 1.0)
                                  .toDouble(),
                        icon: Icons.monitor_heart_rounded,
                        color: stockColor,
                      ),
                    ),
                    SizedBox(
                      width: cardWidth,
                      child: SectionCard(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            const SectionHeader(
                              title: 'ملخص المنتج',
                              subtitle:
                                  'تقييم سريع للسعر والمخزون والقيمة الحالية داخل المستودع.',
                            ),
                            const SizedBox(height: 12),
                            Wrap(
                              spacing: 10,
                              runSpacing: 10,
                              children: [
                                SoftBadge(
                                  label:
                                      'القيمة ${formatCurrency(inventoryValue)}',
                                  color: AppColors.brandSecondary,
                                ),
                                SoftBadge(
                                  label:
                                      'الكمية ${formatCompactNumber(product.quantity)}',
                                  color: stockColor,
                                ),
                                SoftBadge(
                                  label: product.categoryName.trim().isEmpty
                                      ? 'بدون تصنيف'
                                      : product.categoryName,
                                  color: AppColors.info,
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
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  SectionHeader(
                    title: 'هوية المنتج',
                    subtitle:
                        'البيانات المرجعية الأساسية لهذا الصنف داخل المخزون.',
                    trailing: SoftBadge(
                      label: isOutOfStock
                          ? 'نفد'
                          : isLowStock
                          ? 'منخفض'
                          : 'متوفر',
                      color: stockColor,
                    ),
                  ),
                  const SizedBox(height: 10),
                  InfoRow(label: 'SKU', value: product.sku),
                  InfoRow(label: 'المخزن', value: product.warehouseName),
                  InfoRow(label: 'التصنيف', value: product.categoryName),
                  InfoRow(
                    label: 'الحد الأدنى',
                    value: lowStockThreshold > 0
                        ? formatCompactNumber(lowStockThreshold)
                        : 'غير محدد',
                  ),
                ],
              ),
            ),
            const SizedBox(height: 16),
            if (data.supportsProductCodes &&
                data.barcodePreview != null &&
                data.qrPreview != null)
              Wrap(
                spacing: 16,
                runSpacing: 16,
                children: [
                  _CodePreviewCard(
                    title: 'معاينة الباركود',
                    subtitle:
                        'ملصق جاهز للطباعة أو النسخ السريع داخل الفواتير.',
                    value: data.barcodePreview!.value,
                    settings: data.barcodePreview!.labelSettings,
                    onCopy: () =>
                        _copyValue(data.barcodePreview!.value, 'قيمة الباركود'),
                    onOpenPrint: data.barcodePreview!.printUrl.isEmpty
                        ? null
                        : () => _openUrl(data.barcodePreview!.printUrl),
                    preview: SizedBox(
                      height: 88,
                      child: BarcodeWidget(
                        barcode: Barcode.code128(),
                        data: data.barcodePreview!.value,
                        drawText: false,
                        color: const Color(0xFF183C37),
                      ),
                    ),
                  ),
                  _CodePreviewCard(
                    title: 'معاينة QR',
                    subtitle: 'كود سريع للمشاركة أو العرض على شاشة البيع.',
                    value: data.qrPreview!.value,
                    settings: data.qrPreview!.labelSettings,
                    onCopy: () => _copyValue(data.qrPreview!.value, 'قيمة QR'),
                    onOpenPrint: data.qrPreview!.printUrl.isEmpty
                        ? null
                        : () => _openUrl(data.qrPreview!.printUrl),
                    preview: Center(
                      child: QrImageView(
                        data: data.qrPreview!.value,
                        size: 156,
                        backgroundColor: Colors.white,
                        eyeStyle: const QrEyeStyle(
                          eyeShape: QrEyeShape.square,
                          color: Color(0xFF183C37),
                        ),
                        dataModuleStyle: const QrDataModuleStyle(
                          dataModuleShape: QrDataModuleShape.square,
                          color: Color(0xFF183C37),
                        ),
                      ),
                    ),
                  ),
                ],
              )
            else
              const SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    SectionHeader(
                      title: 'أدوات الأكواد غير متاحة',
                      subtitle:
                          'نسخة الخادم الحالية لا تدعم معاينة الباركود وQR أو إدارة السيريالات بعد.',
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
                    children: [
                      const Expanded(
                        child: SectionHeader(
                          title: 'سيريالات القطع',
                          subtitle:
                              'متابعة الأكواد الفردية وحالتها داخل المخزون أو بعد البيع.',
                        ),
                      ),
                      if (_canManageSerials && data.supportsProductCodes)
                        FilledButton.icon(
                          onPressed: () => _openSerials(product.id),
                          icon: const Icon(Icons.add_rounded),
                          label: const Text('إدارة السيريالات'),
                        ),
                    ],
                  ),
                  const SizedBox(height: 10),
                  Text(
                    !data.supportsProductCodes
                        ? 'إدارة السيريالات غير متاحة لأن الخادم الحالي لا يدعم وحدات الباركود والسيريالات بعد.'
                        : _canManageSerials
                        ? 'يمكنك إضافة الأكواد الفردية، تعديلها، ومتابعة حالة كل قطعة.'
                        : 'عرض وإدارة السيريالات متاح فقط للمستخدمين بصلاحية إدارة المخزون.',
                    style: Theme.of(
                      context,
                    ).textTheme.bodyMedium?.copyWith(color: AppColors.inkMuted),
                  ),
                  if (data.serialSummary != null) ...[
                    const SizedBox(height: 14),
                    Wrap(
                      spacing: 10,
                      runSpacing: 10,
                      children: [
                        SoftBadge(
                          label: 'الإجمالي ${data.serialSummary!.total}',
                          color: AppColors.info,
                        ),
                        SoftBadge(
                          label: 'المتاح ${data.serialSummary!.inStock}',
                          color: AppColors.success,
                        ),
                        SoftBadge(
                          label: 'المباع ${data.serialSummary!.sold}',
                          color: AppColors.danger,
                        ),
                      ],
                    ),
                  ],
                ],
              ),
            ),
          ],
        );
      },
    );
  }
}

class _CodePreviewCard extends StatelessWidget {
  const _CodePreviewCard({
    required this.title,
    required this.subtitle,
    required this.value,
    required this.settings,
    required this.preview,
    required this.onCopy,
    this.onOpenPrint,
  });

  final String title;
  final String subtitle;
  final String value;
  final ProductLabelSettingsEntity settings;
  final Widget preview;
  final VoidCallback onCopy;
  final VoidCallback? onOpenPrint;

  @override
  Widget build(BuildContext context) {
    return ConstrainedBox(
      constraints: const BoxConstraints(minWidth: 300, maxWidth: 420),
      child: SectionCard(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: SectionHeader(title: title, subtitle: subtitle),
                ),
                const SizedBox(width: 12),
                if (onOpenPrint != null)
                  IconButton(
                    onPressed: onOpenPrint,
                    icon: const Icon(Icons.print_rounded),
                    tooltip: 'فتح نسخة الطباعة',
                  ),
              ],
            ),
            const SizedBox(height: 14),
            Container(
              width: double.infinity,
              padding: const EdgeInsets.all(16),
              decoration: BoxDecoration(
                color: AppColors.bgTop.withValues(alpha: 0.72),
                borderRadius: BorderRadius.circular(24),
              ),
              child: preview,
            ),
            const SizedBox(height: 14),
            SelectableText(
              value,
              style: Theme.of(
                context,
              ).textTheme.titleSmall?.copyWith(fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 12),
            Wrap(
              spacing: 10,
              runSpacing: 10,
              children: [
                FilledButton.icon(
                  onPressed: onCopy,
                  icon: const Icon(Icons.copy_rounded),
                  label: const Text('نسخ القيمة'),
                ),
                if (onOpenPrint != null)
                  OutlinedButton.icon(
                    onPressed: onOpenPrint,
                    icon: const Icon(Icons.open_in_new_rounded),
                    label: const Text('فتح الطباعة'),
                  ),
              ],
            ),
            const SizedBox(height: 14),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                SoftBadge(
                  label: '${settings.defaultWMm}×${settings.defaultHMm} مم',
                  color: AppColors.info,
                ),
                SoftBadge(
                  label: 'ارتفاع الباركود ${settings.defaultBarcodeHMm} مم',
                  color: AppColors.brandSecondary,
                ),
                SoftBadge(
                  label: 'نسخ افتراضية ${settings.defaultCopies}',
                  color: AppColors.brandPrimary,
                ),
                if (settings.showPrice)
                  SoftBadge(
                    label: '${settings.pricePrefix} ${settings.currency}',
                    color: AppColors.success,
                  ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

class _ProductDetailsData {
  const _ProductDetailsData({
    required this.product,
    required this.barcodePreview,
    required this.qrPreview,
    required this.serialSummary,
    required this.supportsProductCodes,
  });

  final ProductEntity product;
  final ProductCodePreviewEntity? barcodePreview;
  final ProductCodePreviewEntity? qrPreview;
  final ProductSerialSummaryEntity? serialSummary;
  final bool supportsProductCodes;
}
