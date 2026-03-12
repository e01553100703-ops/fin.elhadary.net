import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/widgets/states.dart';
import '../employees_repository.dart';

class EmployeesPage extends ConsumerStatefulWidget {
  const EmployeesPage({super.key});

  @override
  ConsumerState<EmployeesPage> createState() => _EmployeesPageState();
}

class _EmployeesPageState extends ConsumerState<EmployeesPage> {
  final _searchController = TextEditingController();
  String _status = 'all';
  bool _dueSoon = false;
  late Future<EmployeesListResult> _future;

  @override
  void initState() {
    super.initState();
    _future = ref.read(employeesRepositoryProvider).fetchEmployees();
  }

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  void _load([String search = '']) {
    setState(() {
      _future = ref
          .read(employeesRepositoryProvider)
          .fetchEmployees(search: search, status: _status, dueSoon: _dueSoon);
    });
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<EmployeesListResult>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل الموظفين...');
        }
        if (snapshot.hasError) {
          return ErrorView(message: snapshot.error.toString(), onRetry: _load);
        }

        final result = snapshot.data!;

        return RefreshIndicator(
          onRefresh: () async => _load(_searchController.text.trim()),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'الموظفون',
                subtitle:
                    'إدارة الرواتب والسلف والخصومات ومتابعة الاستحقاقات القادمة.',
                icon: Icons.badge_rounded,
                startColor: const Color(0xFF315B63),
                endColor: const Color(0xFF4C8B92),
                stats: [
                  IntroStat(
                    'عدد الموظفين',
                    formatCompactNumber(result.summary.employeesCount),
                  ),
                  IntroStat(
                    'إجمالي الرواتب',
                    formatCurrency(result.summary.totalSalaries),
                  ),
                  IntroStat(
                    'المتبقي',
                    formatCurrency(result.summary.totalOutstanding),
                  ),
                ],
              ),
              const SizedBox(height: 16),
              SearchField(
                controller: _searchController,
                hint: 'ابحث باسم الموظف أو الهاتف أو الوظيفة',
                onSubmitted: _load,
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 12,
                runSpacing: 12,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  SizedBox(
                    width: 220,
                    child: DropdownButtonFormField<String>(
                      initialValue: _status,
                      decoration: const InputDecoration(labelText: 'الحالة'),
                      items: const [
                        DropdownMenuItem(
                          value: 'all',
                          child: Text('كل الموظفين'),
                        ),
                        DropdownMenuItem(value: 'active', child: Text('نشط')),
                        DropdownMenuItem(
                          value: 'inactive',
                          child: Text('غير نشط'),
                        ),
                      ],
                      onChanged: (value) {
                        _status = value ?? 'all';
                        _load(_searchController.text.trim());
                      },
                    ),
                  ),
                  FilterChip(
                    label: const Text('استحقاق خلال 7 أيام'),
                    selected: _dueSoon,
                    onSelected: (value) {
                      setState(() {
                        _dueSoon = value;
                      });
                      _load(_searchController.text.trim());
                    },
                  ),
                ],
              ),
              const SizedBox(height: 12),
              FilledButton.icon(
                onPressed: () async {
                  await context.push('/employees/new');
                  if (mounted) {
                    _load(_searchController.text.trim());
                  }
                },
                icon: const Icon(Icons.person_add_alt_1_rounded),
                label: const Text('إضافة موظف جديد'),
              ),
              const SizedBox(height: 16),
              if (result.items.isEmpty)
                const SectionCard(
                  child: EmptyView(message: 'لا يوجد موظفون لعرضهم حاليًا.'),
                )
              else
                for (final employee in result.items) ...[
                  _EmployeeCard(employee: employee),
                  const SizedBox(height: 12),
                ],
            ],
          ),
        );
      },
    );
  }
}

class _EmployeeCard extends StatelessWidget {
  const _EmployeeCard({required this.employee});

  final EmployeeEntity employee;

  Color get _balanceColor {
    switch (employee.balanceState) {
      case 'due':
        return const Color(0xFFB55D4C);
      case 'advance':
        return const Color(0xFF6B4A7A);
      default:
        return const Color(0xFF315B63);
    }
  }

  String get _statusLabel => employee.status == 'active' ? 'نشط' : 'غير نشط';

  @override
  Widget build(BuildContext context) {
    return InkWell(
      borderRadius: BorderRadius.circular(28),
      onTap: () => context.push('/employees/${employee.id}'),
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
                    employee.name,
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                SoftBadge(
                  label: _statusLabel,
                  color: employee.status == 'active'
                      ? const Color(0xFF315B63)
                      : const Color(0xFF8A9199),
                ),
              ],
            ),
            const SizedBox(height: 8),
            Text(
              [
                if (employee.jobTitle.isNotEmpty) employee.jobTitle,
                if (employee.phone.isNotEmpty) employee.phone,
              ].join(' • ').ifEmpty('بدون بيانات إضافية'),
              style: Theme.of(
                context,
              ).textTheme.bodyMedium?.copyWith(color: const Color(0xFF61706F)),
            ),
            const SizedBox(height: 14),
            Wrap(
              spacing: 10,
              runSpacing: 10,
              children: [
                SoftBadge(
                  label: 'الراتب ${formatCurrency(employee.salary)}',
                  color: const Color(0xFF315B63),
                ),
                SoftBadge(
                  label: 'المدفوع ${formatCurrency(employee.paidMonth)}',
                  color: const Color(0xFF5A6F8C),
                ),
                SoftBadge(
                  label:
                      '${employee.balanceLabel} ${formatCurrency(employee.balance.abs())}',
                  color: _balanceColor,
                ),
                SoftBadge(
                  label: 'الصرف ${employee.nextPayDate}',
                  color: const Color(0xFF8E5C42),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

extension on String {
  String ifEmpty(String fallback) => trim().isEmpty ? fallback : this;
}
