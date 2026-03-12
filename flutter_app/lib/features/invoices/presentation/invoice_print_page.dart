import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../features/auth/auth_controller.dart';
import '../../../features/purchases/purchases_repository.dart';
import '../../../features/sales/sales_repository.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/widgets/states.dart';

class InvoicePrintPage extends ConsumerStatefulWidget {
  const InvoicePrintPage({
    super.key,
    required this.invoiceType,
    required this.invoiceId,
  });

  final String invoiceType;
  final int invoiceId;

  @override
  ConsumerState<InvoicePrintPage> createState() => _InvoicePrintPageState();
}

class _InvoicePrintPageState extends ConsumerState<InvoicePrintPage> {
  late Future<InvoicePrintEntity> _future;

  @override
  void initState() {
    super.initState();
    _future = _canOpenPrint
        ? _loadInvoice()
        : Future.error(StateError('ليس لديك صلاحية لعرض نسخة الطباعة.'));
  }

  bool get _canOpenPrint {
    final user = ref.read(authControllerProvider).user;
    if (widget.invoiceType == 'purchase') {
      return canViewPurchases(user);
    }
    return canViewSales(user);
  }

  Future<InvoicePrintEntity> _loadInvoice() {
    if (widget.invoiceType == 'purchase') {
      return ref
          .read(purchasesRepositoryProvider)
          .fetchPurchasePrint(widget.invoiceId);
    }
    return ref.read(salesRepositoryProvider).fetchSalePrint(widget.invoiceId);
  }

  void _reload() {
    setState(() {
      _future = _loadInvoice();
    });
  }

  @override
  Widget build(BuildContext context) {
    if (!_canOpenPrint) {
      return const ForbiddenView(
        message: 'صلاحياتك لا تسمح بعرض نسخة الطباعة.',
      );
    }

    return FutureBuilder<InvoicePrintEntity>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تجهيز نسخة الطباعة...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final invoice = snapshot.data!;

        return ListView(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
          children: [
            PageIntroCard(
              title: invoice.title,
              subtitle:
                  'نسخة مرتبة للطباعة أو المراجعة النهائية قبل التسليم للعميل أو المورد.',
              icon: Icons.print_rounded,
              startColor: const Color(0xFF243B53),
              endColor: const Color(0xFF486581),
              stats: [
                IntroStat(invoice.invoiceNumberLabel, invoice.invoiceNumber),
                IntroStat('الإجمالي', formatCurrency(invoice.totalAmount)),
                IntroStat('المتبقي', formatCurrency(invoice.dueAmount)),
              ],
            ),
            const SizedBox(height: 16),
            SectionCard(
              child: Column(
                children: [
                  InfoRow(
                    label: invoice.invoiceDateLabel,
                    value: invoice.invoiceDate,
                  ),
                  InfoRow(label: invoice.partyLabel, value: invoice.party.name),
                  InfoRow(label: 'الهاتف', value: invoice.party.phone),
                  InfoRow(label: 'العنوان', value: invoice.party.address),
                  InfoRow(label: 'ملاحظات', value: invoice.notes),
                ],
              ),
            ),
            const SizedBox(height: 16),
            SectionCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    'بيانات الطباعة',
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                  const SizedBox(height: 12),
                  Wrap(
                    spacing: 10,
                    runSpacing: 10,
                    children: [
                      SoftBadge(
                        label: invoice.printSettings.defaultMode == 'thermal'
                            ? 'الوضع الافتراضي: حراري'
                            : 'الوضع الافتراضي: A4',
                        color: const Color(0xFF315B63),
                      ),
                      SoftBadge(
                        label: 'عدد النسخ ${invoice.printSettings.copies}',
                        color: const Color(0xFF8E6742),
                      ),
                      SoftBadge(
                        label:
                            'عرض الحراري ${invoice.printSettings.thermalWidthMm} مم',
                        color: const Color(0xFF5A6F8C),
                      ),
                      SoftBadge(
                        label:
                            'هامش الصفحة ${invoice.printSettings.pageMarginMm} مم',
                        color: const Color(0xFF0F5F52),
                      ),
                    ],
                  ),
                  if (invoice.company.showName ||
                      invoice.company.showPhone ||
                      invoice.company.showAddress) ...[
                    const SizedBox(height: 14),
                    InfoRow(
                      label: 'اسم الشركة',
                      value: invoice.company.showName
                          ? invoice.company.name
                          : '',
                    ),
                    InfoRow(
                      label: 'هاتف الشركة',
                      value: invoice.company.showPhone
                          ? invoice.company.phone
                          : '',
                    ),
                    InfoRow(
                      label: 'عنوان الشركة',
                      value: invoice.company.showAddress
                          ? invoice.company.address
                          : '',
                    ),
                  ],
                ],
              ),
            ),
            const SizedBox(height: 16),
            Text(
              'بنود الفاتورة',
              style: Theme.of(
                context,
              ).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 12),
            for (final item in invoice.items) ...[
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      item.productName,
                      style: Theme.of(context).textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                    if (item.description.isNotEmpty) ...[
                      const SizedBox(height: 6),
                      Text(
                        item.description,
                        style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                          color: const Color(0xFF61706F),
                        ),
                      ),
                    ],
                    const SizedBox(height: 10),
                    Wrap(
                      spacing: 10,
                      runSpacing: 10,
                      children: [
                        if (item.sku.isNotEmpty)
                          SoftBadge(
                            label: 'SKU ${item.sku}',
                            color: const Color(0xFF486581),
                          ),
                        SoftBadge(
                          label: 'الكمية ${formatCompactNumber(item.quantity)}',
                          color: const Color(0xFF315B63),
                        ),
                        SoftBadge(
                          label: 'السعر ${formatCurrency(item.unitPrice)}',
                          color: const Color(0xFF0F5F52),
                        ),
                        SoftBadge(
                          label: 'الإجمالي ${formatCurrency(item.lineTotal)}',
                          color: const Color(0xFFB55D4C),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 12),
            ],
            SectionCard(
              child: Column(
                children: [
                  InfoRow(
                    label: 'الإجمالي',
                    value: formatCurrency(invoice.totalAmount),
                  ),
                  InfoRow(
                    label: 'المدفوع',
                    value: formatCurrency(invoice.amountPaid),
                  ),
                  InfoRow(
                    label: 'المتبقي',
                    value: formatCurrency(invoice.dueAmount),
                  ),
                  if (invoice.company.showThanks)
                    const InfoRow(
                      label: 'تنويه',
                      value: 'شكرًا لتعاملكم معنا.',
                    ),
                ],
              ),
            ),
          ],
        );
      },
    );
  }
}
