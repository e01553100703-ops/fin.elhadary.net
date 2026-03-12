import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../auth/auth_controller.dart';
import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../clients_repository.dart';

class ClientsPage extends ConsumerStatefulWidget {
  const ClientsPage({super.key});

  @override
  ConsumerState<ClientsPage> createState() => _ClientsPageState();
}

class _ClientsPageState extends ConsumerState<ClientsPage> {
  final _searchController = TextEditingController();
  late Future<PaginatedList<ClientEntity>> _future;
  bool _debtorsOnly = false;
  _ClientsSort _sort = _ClientsSort.name;

  @override
  void initState() {
    super.initState();
    _future = canManageClients(ref.read(authControllerProvider).user)
        ? ref.read(clientsRepositoryProvider).fetchClients()
        : Future.error(StateError('ليس لديك صلاحية لعرض العملاء.'));
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  void _load([String search = '']) {
    setState(() {
      _future = ref.read(clientsRepositoryProvider).fetchClients(search: search);
    });
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authControllerProvider).user;
    if (!canManageClients(user)) {
      return const ForbiddenView(message: 'صلاحياتك لا تسمح بعرض العملاء.');
    }

    return FutureBuilder<PaginatedList<ClientEntity>>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل العملاء...');
        }
        if (snapshot.hasError) {
          return ErrorView(message: snapshot.error.toString(), onRetry: _load);
        }

        final result = snapshot.data!;
        final totalSales = result.items.fold<double>(
          0,
          (sum, client) => sum + client.totalSales,
        );
        final totalOutstanding = result.items.fold<double>(
          0,
          (sum, client) => sum + client.outstanding,
        );
        final debtorsCount = result.items
            .where((client) => client.outstanding > 0.01)
            .length;
        final clients = [...result.items];
        if (_debtorsOnly) {
          clients.removeWhere((client) => client.outstanding <= 0.01);
        }
        clients.sort((a, b) {
          switch (_sort) {
            case _ClientsSort.name:
              return a.name.toLowerCase().compareTo(b.name.toLowerCase());
            case _ClientsSort.sales:
              return b.totalSales.compareTo(a.totalSales);
            case _ClientsSort.outstanding:
              return b.outstanding.compareTo(a.outstanding);
          }
        });

        return RefreshIndicator(
          onRefresh: () async => _load(_searchController.text.trim()),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'العملاء',
                subtitle: 'متابعة العملاء، المبيعات الإجمالية، والمبالغ المتبقية بسهولة.',
                icon: Icons.groups_rounded,
                startColor: const Color(0xFF0F5F52),
                endColor: const Color(0xFF2C8B78),
                stats: [
                  IntroStat('عدد العملاء', formatCompactNumber(result.total)),
                  IntroStat('إجمالي المبيعات', formatCurrency(totalSales)),
                  IntroStat('المتبقي', formatCurrency(totalOutstanding)),
                ],
              ),
              const SizedBox(height: 16),
              SearchField(
                controller: _searchController,
                hint: 'ابحث باسم العميل أو الهاتف',
                onSubmitted: _load,
              ),
              const SizedBox(height: 12),
              FilledButton.icon(
                onPressed: () => context.push('/clients/new'),
                icon: const Icon(Icons.add_rounded),
                label: const Text('إضافة عميل جديد'),
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 10,
                runSpacing: 10,
                children: [
                  FilterChip(
                    label: Text(
                      'عليهم متأخرات (${formatCompactNumber(debtorsCount)})',
                    ),
                    selected: _debtorsOnly,
                    onSelected: (value) {
                      setState(() {
                        _debtorsOnly = value;
                      });
                    },
                  ),
                  ChoiceChip(
                    label: const Text('الترتيب: الاسم'),
                    selected: _sort == _ClientsSort.name,
                    onSelected: (_) {
                      setState(() {
                        _sort = _ClientsSort.name;
                      });
                    },
                  ),
                  ChoiceChip(
                    label: const Text('الترتيب: أعلى مبيعات'),
                    selected: _sort == _ClientsSort.sales,
                    onSelected: (_) {
                      setState(() {
                        _sort = _ClientsSort.sales;
                      });
                    },
                  ),
                  ChoiceChip(
                    label: const Text('الترتيب: أعلى متبقي'),
                    selected: _sort == _ClientsSort.outstanding,
                    onSelected: (_) {
                      setState(() {
                        _sort = _ClientsSort.outstanding;
                      });
                    },
                  ),
                ],
              ),
              const SizedBox(height: 16),
              if (clients.isEmpty)
                const SectionCard(
                  child: EmptyView(
                    message: 'لا يوجد عملاء مطابقون للفلاتر الحالية.',
                  ),
                )
              else
                for (final client in clients) ...[
                  _ClientCard(client: client),
                  const SizedBox(height: 12),
                ],
            ],
          ),
        );
      },
    );
  }
}

class _ClientCard extends StatelessWidget {
  const _ClientCard({required this.client});

  final ClientEntity client;

  @override
  Widget build(BuildContext context) {
    final paidRatio = client.totalSales <= 0
        ? 0.0
        : (client.totalPaidSales / client.totalSales).clamp(0.0, 1.0);
    final hasDue = client.outstanding > 0.01;

    return InkWell(
      borderRadius: BorderRadius.circular(28),
      onTap: () => context.push('/clients/${client.id}'),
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
                    client.name,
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
              client.phone.isNotEmpty ? client.phone : (client.email.isNotEmpty ? client.email : 'بدون بيانات تواصل'),
              style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                    color: const Color(0xFF61706F),
                  ),
            ),
            const SizedBox(height: 14),
            Wrap(
              spacing: 10,
              runSpacing: 10,
              children: [
                SoftBadge(label: 'إجمالي المبيعات ${formatCurrency(client.totalSales)}'),
                SoftBadge(
                  label: 'المتبقي ${formatCurrency(client.outstanding)}',
                  color: hasDue ? AppColors.danger : AppColors.success,
                ),
              ],
            ),
            const SizedBox(height: 12),
            Row(
              children: [
                Text(
                  'نسبة السداد',
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: AppColors.inkMuted,
                  ),
                ),
                const Spacer(),
                Text(
                  '${(paidRatio * 100).toStringAsFixed(0)}%',
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    fontWeight: FontWeight.w700,
                    color: AppColors.ink,
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            ClipRRect(
              borderRadius: BorderRadius.circular(999),
              child: LinearProgressIndicator(
                minHeight: 8,
                value: paidRatio,
                backgroundColor: const Color(0xFFE8EFEA),
                valueColor: AlwaysStoppedAnimation<Color>(
                  hasDue ? AppColors.warning : AppColors.success,
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

enum _ClientsSort {
  name,
  sales,
  outstanding,
}
