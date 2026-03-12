import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/widgets/states.dart';
import '../suppliers_repository.dart';

class SupplierDetailsPage extends ConsumerStatefulWidget {
  const SupplierDetailsPage({super.key, required this.supplierId});

  final int supplierId;

  @override
  ConsumerState<SupplierDetailsPage> createState() => _SupplierDetailsPageState();
}

class _SupplierDetailsPageState extends ConsumerState<SupplierDetailsPage> {
  late Future<SupplierEntity> _future;

  @override
  void initState() {
    super.initState();
    _future = ref.read(suppliersRepositoryProvider).fetchSupplier(widget.supplierId);
  }

  void _reload() {
    setState(() {
      _future = ref.read(suppliersRepositoryProvider).fetchSupplier(widget.supplierId);
    });
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<SupplierEntity>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل بيانات المورد...');
        }
        if (snapshot.hasError) {
          return ErrorView(message: snapshot.error.toString(), onRetry: _reload);
        }

        final supplier = snapshot.data!;

        return ListView(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
          children: [
            PageIntroCard(
              title: supplier.name,
              subtitle: 'ملف المورد، بيانات التواصل، وفواتير الشراء المرتبطة به.',
              icon: Icons.local_shipping_rounded,
              startColor: const Color(0xFF6B4A7A),
              endColor: const Color(0xFF8C6BB1),
              action: IconButton(
                onPressed: () => context.push('/suppliers/${supplier.id}/edit'),
                icon: const Icon(Icons.edit_rounded, color: Colors.white),
              ),
              stats: [
                IntroStat('إجمالي المشتريات', formatCurrency(supplier.totalPurchases)),
                IntroStat('المدفوع', formatCurrency(supplier.totalPaid)),
                IntroStat('المتبقي', formatCurrency(supplier.outstanding)),
              ],
            ),
            const SizedBox(height: 16),
            SectionCard(
              child: Column(
                children: [
                  InfoRow(label: 'المسؤول', value: supplier.contactName),
                  InfoRow(label: 'الهاتف', value: supplier.phone),
                  InfoRow(label: 'البريد', value: supplier.email),
                  InfoRow(label: 'العنوان', value: supplier.address),
                  InfoRow(label: 'ملاحظات', value: supplier.notes),
                ],
              ),
            ),
            const SizedBox(height: 16),
            Text(
              'فواتير الشراء',
              style: Theme.of(context).textTheme.titleLarge?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
            ),
            const SizedBox(height: 12),
            if (supplier.orders.isEmpty)
              const SectionCard(
                child: EmptyView(message: 'لا توجد فواتير شراء مرتبطة بهذا المورد.'),
              )
            else
              for (final order in supplier.orders) ...[
                SectionCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Expanded(
                            child: Text(
                              order.orderNumber,
                              style: Theme.of(context).textTheme.titleMedium?.copyWith(
                                    fontWeight: FontWeight.w700,
                                  ),
                            ),
                          ),
                          SoftBadge(label: order.paymentStatus, color: const Color(0xFF6B4A7A)),
                        ],
                      ),
                      const SizedBox(height: 10),
                      Text(
                        '${order.orderDate} • ${order.warehouseName.isEmpty ? 'بدون مخزن' : order.warehouseName}',
                        style: Theme.of(context).textTheme.bodySmall?.copyWith(
                              color: const Color(0xFF61706F),
                            ),
                      ),
                      const SizedBox(height: 10),
                      Wrap(
                        spacing: 10,
                        runSpacing: 10,
                        children: [
                          SoftBadge(label: 'الإجمالي ${formatCurrency(order.totalAmount)}', color: const Color(0xFF6B4A7A)),
                          SoftBadge(label: 'المدفوع ${formatCurrency(order.amountPaid)}', color: const Color(0xFF5A6F8C)),
                          SoftBadge(
                            label: 'المتبقي ${formatCurrency(order.totalAmount - order.amountPaid)}',
                            color: const Color(0xFFB55D4C),
                          ),
                        ],
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 12),
              ],
          ],
        );
      },
    );
  }
}
