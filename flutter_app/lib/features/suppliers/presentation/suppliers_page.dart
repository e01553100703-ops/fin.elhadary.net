import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/widgets/states.dart';
import '../suppliers_repository.dart';

class SuppliersPage extends ConsumerStatefulWidget {
  const SuppliersPage({super.key});

  @override
  ConsumerState<SuppliersPage> createState() => _SuppliersPageState();
}

class _SuppliersPageState extends ConsumerState<SuppliersPage> {
  final _searchController = TextEditingController();
  late Future<PaginatedList<SupplierEntity>> _future;

  @override
  void initState() {
    super.initState();
    _future = ref.read(suppliersRepositoryProvider).fetchSuppliers();
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  void _load([String search = '']) {
    setState(() {
      _future = ref.read(suppliersRepositoryProvider).fetchSuppliers(search: search);
    });
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<PaginatedList<SupplierEntity>>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل الموردين...');
        }
        if (snapshot.hasError) {
          return ErrorView(message: snapshot.error.toString(), onRetry: _load);
        }

        final result = snapshot.data!;
        final totalPurchases = result.items.fold<double>(0, (sum, supplier) => sum + supplier.totalPurchases);
        final totalOutstanding = result.items.fold<double>(0, (sum, supplier) => sum + supplier.outstanding);

        return RefreshIndicator(
          onRefresh: () async => _load(_searchController.text.trim()),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'الموردون',
                subtitle: 'متابعة الموردين، إجمالي المشتريات، والمبالغ المستحقة لكل مورد.',
                icon: Icons.local_shipping_rounded,
                startColor: const Color(0xFF6B4A7A),
                endColor: const Color(0xFF8C6BB1),
                stats: [
                  IntroStat('عدد الموردين', formatCompactNumber(result.total)),
                  IntroStat('إجمالي المشتريات', formatCurrency(totalPurchases)),
                  IntroStat('المستحقات', formatCurrency(totalOutstanding)),
                ],
              ),
              const SizedBox(height: 16),
              SearchField(
                controller: _searchController,
                hint: 'ابحث باسم المورد أو الهاتف',
                onSubmitted: _load,
              ),
              const SizedBox(height: 12),
              FilledButton.icon(
                onPressed: () => context.push('/suppliers/new'),
                icon: const Icon(Icons.add_rounded),
                label: const Text('إضافة مورد جديد'),
              ),
              const SizedBox(height: 16),
              if (result.items.isEmpty)
                const SectionCard(
                  child: EmptyView(message: 'لا يوجد موردون لعرضهم حاليًا.'),
                )
              else
                for (final supplier in result.items) ...[
                  _SupplierCard(supplier: supplier),
                  const SizedBox(height: 12),
                ],
            ],
          ),
        );
      },
    );
  }
}

class _SupplierCard extends StatelessWidget {
  const _SupplierCard({required this.supplier});

  final SupplierEntity supplier;

  @override
  Widget build(BuildContext context) {
    return InkWell(
      borderRadius: BorderRadius.circular(28),
      onTap: () => context.push('/suppliers/${supplier.id}'),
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
                    supplier.name,
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                          fontWeight: FontWeight.w700,
                        ),
                  ),
                ),
                const Icon(Icons.arrow_forward_ios_rounded, size: 16),
              ],
            ),
            const SizedBox(height: 8),
            Text(
              supplier.phone.isNotEmpty
                  ? supplier.phone
                  : (supplier.contactName.isNotEmpty ? supplier.contactName : 'بدون بيانات تواصل'),
              style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                    color: const Color(0xFF61706F),
                  ),
            ),
            const SizedBox(height: 14),
            Wrap(
              spacing: 10,
              runSpacing: 10,
              children: [
                SoftBadge(label: 'إجمالي ${formatCurrency(supplier.totalPurchases)}', color: const Color(0xFF6B4A7A)),
                SoftBadge(label: 'المدفوع ${formatCurrency(supplier.totalPaid)}', color: const Color(0xFF5A6F8C)),
                SoftBadge(label: 'المتبقي ${formatCurrency(supplier.outstanding)}', color: const Color(0xFFB55D4C)),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
