import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/network/api_client.dart';
import '../../../shared/sync/sync_controller.dart';
import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../../auth/auth_controller.dart';
import '../cash_repository.dart';

class CashAccountDetailsPage extends ConsumerStatefulWidget {
  const CashAccountDetailsPage({
    super.key,
    required this.accountId,
    this.initialAccount,
  });

  final int accountId;
  final CashAccountEntity? initialAccount;

  @override
  ConsumerState<CashAccountDetailsPage> createState() =>
      _CashAccountDetailsPageState();
}

class _CashAccountDetailsPageState
    extends ConsumerState<CashAccountDetailsPage> {
  late final TextEditingController _searchController;
  late final TextEditingController _dateFromController;
  late final TextEditingController _dateToController;
  String _category = '';
  bool _usingFallback = false;
  late Future<CashAccountDetailsEntity> _future;

  @override
  void initState() {
    super.initState();
    _searchController = TextEditingController();
    _dateFromController = TextEditingController();
    _dateToController = TextEditingController();
    _future = canViewCash(ref.read(authControllerProvider).user)
        ? _loadDetails()
        : Future.error(StateError('ليس لديك صلاحية لعرض تفاصيل الصندوق.'));
  }

  @override
  void dispose() {
    _searchController.dispose();
    _dateFromController.dispose();
    _dateToController.dispose();
    super.dispose();
  }

  Future<CashAccountDetailsEntity> _loadDetails() async {
    try {
      final details = await ref
          .read(cashRepositoryProvider)
          .fetchAccountDetails(
            widget.accountId,
            dateFrom: _dateFromController.text.trim(),
            dateTo: _dateToController.text.trim(),
            search: _searchController.text.trim(),
            category: _category,
            limit: 100,
          );
      _usingFallback = false;
      return details;
    } on ApiException catch (error) {
      if (error.isRouteMissing && widget.initialAccount != null) {
        _usingFallback = true;
        return CashAccountDetailsEntity(
          account: widget.initialAccount!,
          summary: CashAccountSummaryEntity(
            transactionsCount: 0,
            totalIn: widget.initialAccount!.transactionsTotal > 0
                ? widget.initialAccount!.transactionsTotal
                : 0,
            totalOut: widget.initialAccount!.transactionsTotal < 0
                ? widget.initialAccount!.transactionsTotal.abs()
                : 0,
            netTransactions: widget.initialAccount!.transactionsTotal,
          ),
          filters: CashAccountFiltersEntity(
            dateFrom: _dateFromController.text.trim(),
            dateTo: _dateToController.text.trim(),
            search: _searchController.text.trim(),
            category: _category,
            limit: 100,
          ),
          transactions: const [],
        );
      }
      rethrow;
    }
  }

  void _reload() {
    setState(() {
      _future = _loadDetails();
    });
  }

  Future<void> _showTransactionDialog(String type) async {
    final changed = await showDialog<bool>(
      context: context,
      builder: (context) =>
          _CashTransactionDialog(accountId: widget.accountId, type: type),
    );

    if (changed == true && mounted) {
      _reload();
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            type == 'withdraw'
                ? 'تم حفظ عملية السحب.'
                : 'تم حفظ عملية الإيداع.',
          ),
        ),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    if (!canViewCash(auth.user)) {
      return const ForbiddenView(
        message: 'صلاحياتك لا تسمح بعرض تفاصيل الصندوق.',
      );
    }
    final canAddTransaction = canViewCash(auth.user);

    return FutureBuilder<CashAccountDetailsEntity>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل تفاصيل الصندوق...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final result = snapshot.data!;
        final account = result.account;
        final summary = result.summary;
        final incomingRatio =
            summary.netTransactions >= 0 &&
                (summary.totalIn + summary.totalOut) > 0
            ? (summary.totalIn / (summary.totalIn + summary.totalOut))
                  .clamp(0.0, 1.0)
                  .toDouble()
            : 0.0;

        return RefreshIndicator(
          onRefresh: () async => _reload(),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: account.name,
                subtitle: account.managerName.isEmpty
                    ? 'تفاصيل الرصيد والحركات النقدية لهذا الصندوق.'
                    : 'المسؤول: ${account.managerName}',
                icon: Icons.account_balance_wallet_rounded,
                startColor: const Color(0xFF1D4D72),
                endColor: const Color(0xFF2F7D8C),
                stats: [
                  IntroStat('الرصيد الحالي', formatCurrency(account.balance)),
                  IntroStat('افتتاحي', formatCurrency(account.openingBalance)),
                  IntroStat(
                    'عدد الحركات',
                    formatCompactNumber(summary.transactionsCount),
                  ),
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
                          title: 'اتجاه الحركة',
                          value: summary.netTransactions >= 0
                              ? 'الغالب دخول'
                              : 'الغالب خروج',
                          subtitle:
                              'داخل ${formatCurrency(summary.totalIn)} مقابل خارج ${formatCurrency(summary.totalOut)}',
                          progress: incomingRatio,
                          icon: Icons.balance_rounded,
                          color: summary.netTransactions >= 0
                              ? AppColors.success
                              : AppColors.danger,
                        ),
                      ),
                      SizedBox(
                        width: cardWidth,
                        child: SectionCard(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              const SectionHeader(
                                title: 'ملخص تشغيلي',
                                subtitle:
                                    'صورة سريعة لوضع الرصيد والصندوق والمسؤول الحالي.',
                              ),
                              const SizedBox(height: 12),
                              Wrap(
                                spacing: 10,
                                runSpacing: 10,
                                children: [
                                  SoftBadge(
                                    label:
                                        'الرصيد ${formatCurrency(account.balance)}',
                                    color: account.balance >= 0
                                        ? AppColors.success
                                        : AppColors.danger,
                                  ),
                                  SoftBadge(
                                    label: account.managerName.isEmpty
                                        ? 'بدون مسؤول'
                                        : account.managerName,
                                    color: AppColors.info,
                                  ),
                                  SoftBadge(
                                    label:
                                        'عدد الحركات ${formatCompactNumber(summary.transactionsCount)}',
                                    color: AppColors.brandPrimary,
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
              if (_usingFallback) ...[
                SectionCard(
                  child: Row(
                    children: [
                      Icon(
                        Icons.info_outline_rounded,
                        color: Colors.orange.shade800,
                      ),
                      const SizedBox(width: 12),
                      const Expanded(
                        child: Text(
                          'يعرض التطبيق ملخص الصندوق فقط لأن الخادم الحالي لا يدعم تفاصيل الحركات لهذا الصندوق بعد. يلزم تحديث mobile-api على السيرفر لعرض الحركات الكاملة.',
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 16),
              ],
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const SectionHeader(
                      title: 'ملخص الصندوق',
                      subtitle:
                          'إجمالي الداخل والخارج وصافي الحركات وآخر تحديث للحساب.',
                    ),
                    const SizedBox(height: 12),
                    LayoutBuilder(
                      builder: (context, constraints) {
                        final columns = constraints.maxWidth >= 840
                            ? 4
                            : constraints.maxWidth >= 540
                            ? 2
                            : 1;
                        const spacing = 12.0;
                        final itemWidth =
                            (constraints.maxWidth - ((columns - 1) * spacing)) /
                            columns;

                        return Wrap(
                          spacing: spacing,
                          runSpacing: spacing,
                          children: [
                            SizedBox(
                              width: itemWidth,
                              child: MetricTile(
                                title: 'إجمالي الداخل',
                                value: formatCurrency(summary.totalIn),
                                color: const Color(0xFF0F5F52),
                              ),
                            ),
                            SizedBox(
                              width: itemWidth,
                              child: MetricTile(
                                title: 'إجمالي الخارج',
                                value: formatCurrency(summary.totalOut),
                                color: const Color(0xFFB55D4C),
                              ),
                            ),
                            SizedBox(
                              width: itemWidth,
                              child: MetricTile(
                                title: 'صافي الحركات',
                                value: formatCurrency(summary.netTransactions),
                                color: const Color(0xFF1D4D72),
                              ),
                            ),
                            SizedBox(
                              width: itemWidth,
                              child: MetricTile(
                                title: 'آخر تحديث',
                                value: account.updatedAt.isEmpty
                                    ? '—'
                                    : account.updatedAt,
                                color: const Color(0xFF6B4A7A),
                              ),
                            ),
                          ],
                        );
                      },
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 16),
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const SectionHeader(
                      title: 'فلاتر الحركات',
                      subtitle:
                          'فلترة الحركات بالوصف أو النوع أو التاريخ للوصول الأسرع للمطلوب.',
                    ),
                    const SizedBox(height: 12),
                    SearchField(
                      controller: _searchController,
                      hint: 'ابحث في وصف الحركة',
                      onSubmitted: (_) => _reload(),
                    ),
                    const SizedBox(height: 12),
                    DropdownButtonFormField<String>(
                      initialValue: _category,
                      decoration: const InputDecoration(
                        labelText: 'نوع الحركة',
                      ),
                      items: const [
                        DropdownMenuItem(value: '', child: Text('كل الحركات')),
                        DropdownMenuItem(value: 'sales', child: Text('مبيعات')),
                        DropdownMenuItem(
                          value: 'purchases',
                          child: Text('مشتريات'),
                        ),
                        DropdownMenuItem(
                          value: 'expenses',
                          child: Text('مصروفات'),
                        ),
                        DropdownMenuItem(
                          value: 'transfer',
                          child: Text('تحويل'),
                        ),
                        DropdownMenuItem(
                          value: 'deposit',
                          child: Text('إيداع'),
                        ),
                        DropdownMenuItem(value: 'withdraw', child: Text('سحب')),
                      ],
                      onChanged: (value) =>
                          setState(() => _category = value ?? ''),
                    ),
                    const SizedBox(height: 12),
                    LayoutBuilder(
                      builder: (context, constraints) {
                        final vertical = constraints.maxWidth < 620;
                        final fromField = TextFormField(
                          controller: _dateFromController,
                          decoration: const InputDecoration(
                            labelText: 'من تاريخ',
                            hintText: 'YYYY-MM-DD',
                          ),
                        );
                        final toField = TextFormField(
                          controller: _dateToController,
                          decoration: const InputDecoration(
                            labelText: 'إلى تاريخ',
                            hintText: 'YYYY-MM-DD',
                          ),
                        );

                        if (vertical) {
                          return Column(
                            children: [
                              fromField,
                              const SizedBox(height: 12),
                              toField,
                            ],
                          );
                        }

                        return Row(
                          children: [
                            Expanded(child: fromField),
                            const SizedBox(width: 12),
                            Expanded(child: toField),
                          ],
                        );
                      },
                    ),
                    const SizedBox(height: 14),
                    Wrap(
                      spacing: 12,
                      runSpacing: 12,
                      children: [
                        FilledButton.icon(
                          onPressed: _usingFallback ? null : _reload,
                          icon: const Icon(Icons.filter_alt_rounded),
                          label: const Text('تطبيق الفلاتر'),
                        ),
                        OutlinedButton.icon(
                          onPressed: _usingFallback
                              ? null
                              : () {
                                  _searchController.clear();
                                  _dateFromController.clear();
                                  _dateToController.clear();
                                  setState(() {
                                    _category = '';
                                  });
                                  _reload();
                                },
                          icon: const Icon(Icons.refresh_rounded),
                          label: const Text('مسح الفلاتر'),
                        ),
                        if (canAddTransaction)
                          FilledButton.tonalIcon(
                            onPressed: () => _showTransactionDialog('deposit'),
                            icon: const Icon(Icons.add_rounded),
                            label: const Text('إيداع'),
                          ),
                        if (canAddTransaction)
                          FilledButton.tonalIcon(
                            onPressed: () => _showTransactionDialog('withdraw'),
                            icon: const Icon(Icons.remove_rounded),
                            label: const Text('سحب'),
                          ),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 18),
              const SectionHeader(
                title: 'الحركات النقدية',
                subtitle:
                    'كل حركة تظهر بقيمتها واتجاهها والمستخدم الذي قام بها.',
              ),
              const SizedBox(height: 16),
              if (result.transactions.isEmpty)
                const SectionCard(
                  child: EmptyView(
                    message: 'لا توجد حركات مطابقة للفلاتر الحالية.',
                  ),
                )
              else
                for (final transaction in result.transactions) ...[
                  _CashTransactionCard(transaction: transaction),
                  const SizedBox(height: 12),
                ],
            ],
          ),
        );
      },
    );
  }
}

class _CashTransactionCard extends StatelessWidget {
  const _CashTransactionCard({required this.transaction});

  final CashTransactionEntity transaction;

  @override
  Widget build(BuildContext context) {
    final incoming = transaction.direction == 'in';
    final color = incoming ? const Color(0xFF0F5F52) : const Color(0xFFB55D4C);
    final icon = incoming ? Icons.south_west_rounded : Icons.north_east_rounded;

    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: AppRadius.card,
        boxShadow: AppShadows.card,
        border: Border.all(color: color.withValues(alpha: 0.12)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                padding: const EdgeInsets.all(10),
                decoration: BoxDecoration(
                  color: color.withValues(alpha: 0.1),
                  borderRadius: BorderRadius.circular(16),
                ),
                child: Icon(icon, color: color),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      transaction.categoryLabel,
                      style: Theme.of(context).textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      transaction.createdAt,
                      style: Theme.of(context).textTheme.bodySmall?.copyWith(
                        color: AppColors.inkMuted,
                      ),
                    ),
                  ],
                ),
              ),
              SoftBadge(
                label:
                    '${incoming ? '+' : '-'} ${formatCurrency(transaction.amount)}',
                color: color,
              ),
            ],
          ),
          const SizedBox(height: 12),
          Text(
            transaction.description.isEmpty
                ? 'بدون وصف إضافي'
                : transaction.description,
            style: Theme.of(context).textTheme.bodyMedium,
          ),
          const SizedBox(height: 12),
          Wrap(
            spacing: 10,
            runSpacing: 10,
            children: [
              SoftBadge(
                label: transaction.userName,
                color: const Color(0xFF486581),
              ),
              SoftBadge(
                label: 'نوع ${transaction.categoryLabel}',
                color: color,
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _CashTransactionDialog extends ConsumerStatefulWidget {
  const _CashTransactionDialog({required this.accountId, required this.type});

  final int accountId;
  final String type;

  @override
  ConsumerState<_CashTransactionDialog> createState() =>
      _CashTransactionDialogState();
}

class _CashTransactionDialogState
    extends ConsumerState<_CashTransactionDialog> {
  final _formKey = GlobalKey<FormState>();
  final _amountController = TextEditingController();
  final _descriptionController = TextEditingController();
  bool _saving = false;
  String? _error;

  @override
  void dispose() {
    _amountController.dispose();
    _descriptionController.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) {
      return;
    }

    setState(() {
      _saving = true;
      _error = null;
    });

    final payload = {
      'account_id': widget.accountId,
      'type': widget.type,
      'amount': double.parse(_amountController.text.trim()),
      'description': _descriptionController.text.trim(),
    };

    try {
      await ref
          .read(cashRepositoryProvider)
          .createTransactionFromPayload(payload);
      if (!mounted) {
        return;
      }
      Navigator.of(context).pop(true);
    } on ApiException catch (error) {
      if (error.isNetworkError) {
        await ref
            .read(syncControllerProvider.notifier)
            .queueCashTransaction(payload);
        if (!mounted) {
          return;
        }
        Navigator.of(context).pop(true);
        return;
      }
      setState(() {
        _error = error.toString();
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
    final isWithdraw = widget.type == 'withdraw';

    return AlertDialog(
      title: Text(isWithdraw ? 'تسجيل سحب' : 'تسجيل إيداع'),
      content: SizedBox(
        width: 420,
        child: Form(
          key: _formKey,
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextFormField(
                controller: _amountController,
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: const InputDecoration(labelText: 'المبلغ'),
                validator: (value) {
                  final amount = double.tryParse(value?.trim() ?? '');
                  if (amount == null || amount <= 0) {
                    return 'أدخل مبلغًا صحيحًا';
                  }
                  return null;
                },
              ),
              const SizedBox(height: 12),
              TextFormField(
                controller: _descriptionController,
                maxLines: 3,
                decoration: InputDecoration(
                  labelText: isWithdraw ? 'سبب السحب' : 'وصف الإيداع',
                ),
              ),
              if ((_error ?? '').isNotEmpty) ...[
                const SizedBox(height: 12),
                Text(_error!, style: TextStyle(color: Colors.red.shade700)),
              ],
            ],
          ),
        ),
      ),
      actions: [
        TextButton(
          onPressed: _saving ? null : () => Navigator.of(context).pop(false),
          child: const Text('إلغاء'),
        ),
        FilledButton(
          onPressed: _saving ? null : _submit,
          child: _saving
              ? const SizedBox(
                  width: 18,
                  height: 18,
                  child: CircularProgressIndicator(strokeWidth: 2),
                )
              : Text(isWithdraw ? 'حفظ السحب' : 'حفظ الإيداع'),
        ),
      ],
    );
  }
}
