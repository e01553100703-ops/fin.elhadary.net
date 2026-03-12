import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/models/entities.dart';
import '../../../shared/widgets/states.dart';
import '../employees_repository.dart';

class EmployeeDetailsPage extends ConsumerStatefulWidget {
  const EmployeeDetailsPage({super.key, required this.employeeId});

  final int employeeId;

  @override
  ConsumerState<EmployeeDetailsPage> createState() =>
      _EmployeeDetailsPageState();
}

class _EmployeeDetailsPageState extends ConsumerState<EmployeeDetailsPage> {
  late Future<EmployeeEntity> _future;

  @override
  void initState() {
    super.initState();
    _future = ref
        .read(employeesRepositoryProvider)
        .fetchEmployee(widget.employeeId);
  }

  void _reload() {
    setState(() {
      _future = ref
          .read(employeesRepositoryProvider)
          .fetchEmployee(widget.employeeId);
    });
  }

  Future<void> _openAndReload(String path) async {
    await context.push(path);
    if (mounted) {
      _reload();
    }
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<EmployeeEntity>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل بيانات الموظف...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final employee = snapshot.data!;

        return ListView(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
          children: [
            PageIntroCard(
              title: employee.name,
              subtitle:
                  'ملف الموظف، الرصيد المستحق، وسجل الحركات المالية المرتبطة به.',
              icon: Icons.badge_rounded,
              startColor: const Color(0xFF315B63),
              endColor: const Color(0xFF4C8B92),
              action: IconButton(
                onPressed: () =>
                    _openAndReload('/employees/${employee.id}/edit'),
                icon: const Icon(Icons.edit_rounded, color: Colors.white),
              ),
              stats: [
                IntroStat('الراتب الحالي', formatCurrency(employee.salary)),
                IntroStat(
                  employee.balanceLabel,
                  formatCurrency(employee.balance.abs()),
                ),
                IntroStat(
                  'المدفوع هذا الشهر',
                  formatCurrency(employee.paidMonth),
                ),
              ],
            ),
            const SizedBox(height: 16),
            SectionCard(
              child: Wrap(
                spacing: 12,
                runSpacing: 12,
                children: [
                  SizedBox(
                    width: 210,
                    child: FilledButton.icon(
                      onPressed: () =>
                          _openAndReload('/employees/${employee.id}/payment'),
                      icon: const Icon(Icons.payments_rounded),
                      label: const Text('إضافة حركة'),
                    ),
                  ),
                  SizedBox(
                    width: 210,
                    child: OutlinedButton.icon(
                      onPressed: () =>
                          _openAndReload('/employees/${employee.id}/raise'),
                      icon: const Icon(Icons.trending_up_rounded),
                      label: const Text('زيادة راتب'),
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 16),
            SectionCard(
              child: Column(
                children: [
                  InfoRow(label: 'الوظيفة', value: employee.jobTitle),
                  InfoRow(label: 'الهاتف', value: employee.phone),
                  InfoRow(
                    label: 'الحالة',
                    value: employee.status == 'active' ? 'نشط' : 'غير نشط',
                  ),
                  InfoRow(
                    label: 'يوم الصرف',
                    value: '${employee.payDay} من كل شهر',
                  ),
                  InfoRow(label: 'تاريخ التعيين', value: employee.hireDate),
                  InfoRow(
                    label: 'بداية الراتب الحالي',
                    value: employee.salaryEffectiveDate,
                  ),
                  InfoRow(
                    label: 'آخر زيادة',
                    value: employee.lastRaiseAmount > 0
                        ? '${formatCurrency(employee.lastRaiseAmount)} في ${employee.lastRaiseDate}'
                        : 'لا توجد',
                  ),
                  InfoRow(
                    label: 'موعد الصرف القادم',
                    value:
                        '${employee.nextPayDate} • ${employee.daysUntilLabel}',
                  ),
                  InfoRow(
                    label: 'إجمالي المستحق',
                    value: formatCurrency(employee.accruedTotal),
                  ),
                  InfoRow(
                    label: 'إجمالي المدفوع',
                    value: formatCurrency(employee.totalPaid),
                  ),
                  InfoRow(
                    label: 'إجمالي الخصومات',
                    value: formatCurrency(employee.totalDeductions),
                  ),
                  InfoRow(label: 'الملاحظات', value: employee.notes),
                ],
              ),
            ),
            const SizedBox(height: 16),
            Text(
              'سجل الحركات',
              style: Theme.of(
                context,
              ).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 12),
            if (employee.payments.isEmpty)
              const SectionCard(
                child: EmptyView(
                  message: 'لا توجد حركات مالية مسجلة لهذا الموظف.',
                ),
              )
            else
              for (final payment in employee.payments) ...[
                _PaymentCard(payment: payment),
                const SizedBox(height: 12),
              ],
          ],
        );
      },
    );
  }
}

class _PaymentCard extends StatelessWidget {
  const _PaymentCard({required this.payment});

  final EmployeePaymentEntity payment;

  Color get _color {
    switch (payment.type) {
      case 'deduction':
        return const Color(0xFFB55D4C);
      case 'withdrawal':
        return const Color(0xFF6B4A7A);
      case 'bonus':
        return const Color(0xFF315B63);
      case 'commission':
        return const Color(0xFF5A6F8C);
      default:
        return const Color(0xFF0F5F52);
    }
  }

  String get _label {
    switch (payment.type) {
      case 'deduction':
        return 'خصم';
      case 'withdrawal':
        return 'سلفة';
      case 'bonus':
        return 'حافز';
      case 'commission':
        return 'عمولة';
      default:
        return 'راتب';
    }
  }

  @override
  Widget build(BuildContext context) {
    final subtitleParts = <String>[
      payment.paymentDate,
      if (payment.cashAccountName.isNotEmpty) payment.cashAccountName,
      if (payment.userName.isNotEmpty) payment.userName,
    ];

    return SectionCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  formatCurrency(payment.amount),
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
              SoftBadge(label: _label, color: _color),
            ],
          ),
          const SizedBox(height: 8),
          Text(
            subtitleParts.join(' • '),
            style: Theme.of(
              context,
            ).textTheme.bodySmall?.copyWith(color: const Color(0xFF61706F)),
          ),
          if (payment.reference.isNotEmpty || payment.notes.isNotEmpty) ...[
            const SizedBox(height: 10),
            Text(
              [
                if (payment.reference.isNotEmpty) payment.reference,
                if (payment.notes.isNotEmpty) payment.notes,
              ].join(' • '),
              style: Theme.of(context).textTheme.bodyMedium,
            ),
          ],
        ],
      ),
    );
  }
}
