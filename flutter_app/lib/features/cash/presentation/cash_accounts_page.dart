import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/auth/permission_utils.dart';
import '../../../shared/models/entities.dart';
import '../../../shared/network/api_client.dart';
import '../../../shared/sync/sync_controller.dart';
import '../../../shared/widgets/states.dart';
import '../../auth/auth_controller.dart';
import '../cash_repository.dart';

class CashAccountsPage extends ConsumerStatefulWidget {
  const CashAccountsPage({super.key});

  @override
  ConsumerState<CashAccountsPage> createState() => _CashAccountsPageState();
}

class _CashAccountsPageState extends ConsumerState<CashAccountsPage> {
  late Future<List<CashAccountEntity>> _future;

  @override
  void initState() {
    super.initState();
    _future = canViewCash(ref.read(authControllerProvider).user)
        ? ref.read(cashRepositoryProvider).fetchAccounts()
        : Future.error(StateError('ليس لديك صلاحية لعرض الصناديق.'));
  }

  void _reload() {
    setState(() {
      _future = ref.read(cashRepositoryProvider).fetchAccounts();
    });
  }

  Future<void> _showCreateDialog() async {
    final created = await showDialog<bool>(
      context: context,
      builder: (context) => const _CreateAccountDialog(),
    );

    if (created == true && mounted) {
      _reload();
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(const SnackBar(content: Text('تم تحديث قائمة الصناديق.')));
    }
  }

  Future<void> _showTransferDialog(List<CashAccountEntity> accounts) async {
    final transferred = await showDialog<bool>(
      context: context,
      builder: (context) => _TransferFundsDialog(accounts: accounts),
    );

    if (transferred == true && mounted) {
      _reload();
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(const SnackBar(content: Text('تم حفظ التحويل.')));
    }
  }

  Future<void> _deleteAccount(CashAccountEntity account) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('حذف الصندوق'),
        content: Text(
          'سيتم حذف الصندوق "${account.name}" مع جميع حركاته. هل تريد المتابعة؟',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('إلغاء'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            style: FilledButton.styleFrom(
              backgroundColor: const Color(0xFFB55D4C),
            ),
            child: const Text('حذف'),
          ),
        ],
      ),
    );

    if (confirmed != true || !mounted) {
      return;
    }

    try {
      await ref.read(cashRepositoryProvider).deleteAccount(account.id);
      if (!mounted) {
        return;
      }
      _reload();
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('تم حذف الصندوق ${account.name}.')),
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

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(authControllerProvider);
    final syncState = ref.watch(syncControllerProvider);
    final user = auth.user;
    if (!canViewCash(user)) {
      return const ForbiddenView(
        message: 'صلاحياتك لا تسمح بعرض الصناديق النقدية.',
      );
    }
    final canCreateAccount = isAdminUser(user);
    final canTransfer = canTransferCash(user);

    return FutureBuilder<List<CashAccountEntity>>(
      future: _future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل الصناديق...');
        }
        if (snapshot.hasError) {
          return ErrorView(
            message: snapshot.error.toString(),
            onRetry: _reload,
          );
        }

        final accounts = snapshot.data!;
        final totalBalance = accounts.fold<double>(
          0,
          (sum, account) => sum + account.balance,
        );
        final openingTotal = accounts.fold<double>(
          0,
          (sum, account) => sum + account.openingBalance,
        );
        final totalMovement = accounts.fold<double>(
          0,
          (sum, account) => sum + account.transactionsTotal,
        );
        final topAccount = accounts.isEmpty
            ? null
            : accounts.reduce(
                (current, next) =>
                    next.balance > current.balance ? next : current,
              );

        return RefreshIndicator(
          onRefresh: () async {
            await ref.read(syncControllerProvider.notifier).syncNow();
            _reload();
          },
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
            children: [
              PageIntroCard(
                title: 'الصناديق النقدية',
                subtitle:
                    'إدارة أرصدة الصناديق، الحركات اليومية، والتحويلات بين أمناء النقد.',
                icon: Icons.account_balance_wallet_rounded,
                startColor: const Color(0xFF1D4D72),
                endColor: const Color(0xFF2F7D8C),
                stats: [
                  IntroStat(
                    'عدد الصناديق',
                    formatCompactNumber(accounts.length),
                  ),
                  IntroStat('إجمالي الرصيد', formatCurrency(totalBalance)),
                  IntroStat(
                    'أعلى صندوق',
                    topAccount == null
                        ? '—'
                        : '${topAccount.name} • ${formatCurrency(topAccount.balance)}',
                  ),
                ],
              ),
              const SizedBox(height: 16),
              if (syncState.pendingCashTransactionsCount > 0 ||
                  syncState.conflictCashTransactionsCount > 0 ||
                  syncState.pendingCashTransfersCount > 0 ||
                  syncState.conflictCashTransfersCount > 0) ...[
                SectionCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        syncState.syncing
                            ? 'جاري المزامنة...'
                            : 'حالة مزامنة العمليات النقدية',
                        style: Theme.of(context).textTheme.titleMedium
                            ?.copyWith(fontWeight: FontWeight.w700),
                      ),
                      const SizedBox(height: 12),
                      Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: [
                          FilledButton.tonal(
                            onPressed: syncState.syncing
                                ? null
                                : () => ref
                                      .read(syncControllerProvider.notifier)
                                      .syncNow(),
                            child: const Text('مزامنة الآن'),
                          ),
                          OutlinedButton(
                            onPressed: () => context.push('/sync'),
                            child: const Text('إدارة المزامنة'),
                          ),
                        ],
                      ),
                      const SizedBox(height: 12),
                      Wrap(
                        spacing: 10,
                        runSpacing: 10,
                        children: [
                          if (syncState.pendingCashTransactionsCount > 0)
                            SoftBadge(
                              label:
                                  'حركات بانتظار الرفع ${formatCompactNumber(syncState.pendingCashTransactionsCount)}',
                              color: const Color(0xFF5A6F8C),
                            ),
                          if (syncState.pendingCashTransfersCount > 0)
                            SoftBadge(
                              label:
                                  'تحويلات بانتظار الرفع ${formatCompactNumber(syncState.pendingCashTransfersCount)}',
                              color: const Color(0xFF486581),
                            ),
                          if (syncState.conflictCashTransactionsCount > 0 ||
                              syncState.conflictCashTransfersCount > 0)
                            SoftBadge(
                              label:
                                  'تعارضات ${formatCompactNumber(syncState.conflictCashTransactionsCount + syncState.conflictCashTransfersCount)}',
                              color: const Color(0xFFB55D4C),
                            ),
                        ],
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 16),
              ],
              LayoutBuilder(
                builder: (context, constraints) {
                  final vertical = constraints.maxWidth < 720;
                  final metricsWrap = Wrap(
                    spacing: 12,
                    runSpacing: 12,
                    children: [
                      SizedBox(
                        width: vertical ? double.infinity : 220,
                        child: MetricTile(
                          title: 'إجمالي الرصيد الحالي',
                          value: formatCurrency(totalBalance),
                          color: const Color(0xFF1D4D72),
                        ),
                      ),
                      SizedBox(
                        width: vertical ? double.infinity : 220,
                        child: MetricTile(
                          title: 'إجمالي الرصيد الافتتاحي',
                          value: formatCurrency(openingTotal),
                          color: const Color(0xFF6B4A7A),
                        ),
                      ),
                      SizedBox(
                        width: vertical ? double.infinity : 220,
                        child: MetricTile(
                          title: 'صافي الحركات',
                          value: formatCurrency(totalMovement),
                          color: const Color(0xFF0F5F52),
                        ),
                      ),
                    ],
                  );
                  final actionsCard = (canCreateAccount || canTransfer)
                      ? SizedBox(
                          width: vertical ? double.infinity : 240,
                          child: SectionCard(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.stretch,
                              children: [
                                Text(
                                  'إجراءات سريعة',
                                  style: Theme.of(context).textTheme.titleMedium
                                      ?.copyWith(fontWeight: FontWeight.w700),
                                ),
                                const SizedBox(height: 8),
                                Text(
                                  'أنشئ صندوقًا جديدًا أو انقل مبلغًا بين الصناديق مباشرة.',
                                  style: Theme.of(context).textTheme.bodySmall
                                      ?.copyWith(
                                        color: const Color(0xFF61706F),
                                      ),
                                ),
                                if (canCreateAccount) ...[
                                  const SizedBox(height: 14),
                                  FilledButton.icon(
                                    onPressed: _showCreateDialog,
                                    icon: const Icon(Icons.add_card_rounded),
                                    label: const Text('إنشاء صندوق'),
                                  ),
                                ],
                                if (canTransfer) ...[
                                  const SizedBox(height: 12),
                                  FilledButton.tonalIcon(
                                    onPressed: accounts.length < 2
                                        ? null
                                        : () => _showTransferDialog(accounts),
                                    icon: const Icon(Icons.swap_horiz_rounded),
                                    label: const Text('تحويل بين الصناديق'),
                                  ),
                                ],
                              ],
                            ),
                          ),
                        )
                      : null;

                  if (vertical) {
                    return Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        metricsWrap,
                        if (actionsCard != null) ...[
                          const SizedBox(height: 12),
                          actionsCard,
                        ],
                      ],
                    );
                  }

                  return Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Expanded(child: metricsWrap),
                      if (actionsCard != null) ...[
                        const SizedBox(width: 16),
                        actionsCard,
                      ],
                    ],
                  );
                },
              ),
              const SizedBox(height: 18),
              Text(
                'قائمة الصناديق',
                style: Theme.of(
                  context,
                ).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 6),
              Text(
                'اضغط على أي صندوق لعرض الحركات والإيداع والسحب.',
                style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                  color: const Color(0xFF61706F),
                ),
              ),
              const SizedBox(height: 16),
              if (accounts.isEmpty)
                const SectionCard(
                  child: EmptyView(
                    message: 'لا توجد صناديق نقدية متاحة حاليًا.',
                  ),
                )
              else
                for (final account in accounts) ...[
                  _CashAccountCard(
                    account: account,
                    canDelete: canCreateAccount,
                    onOpen: () => context.push(
                      '/cash/${account.id}',
                      extra: account,
                    ),
                    onDelete: () => _deleteAccount(account),
                  ),
                  const SizedBox(height: 12),
                ],
            ],
          ),
        );
      },
    );
  }
}

class _CashAccountCard extends StatelessWidget {
  const _CashAccountCard({
    required this.account,
    required this.canDelete,
    required this.onOpen,
    required this.onDelete,
  });

  final CashAccountEntity account;
  final bool canDelete;
  final VoidCallback onOpen;
  final VoidCallback onDelete;

  @override
  Widget build(BuildContext context) {
    final balanceColor = account.balance >= 0
        ? const Color(0xFF0F5F52)
        : const Color(0xFFB55D4C);

    return InkWell(
      onTap: onOpen,
      borderRadius: BorderRadius.circular(28),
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
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        account.name,
                        style: Theme.of(context).textTheme.titleMedium
                            ?.copyWith(fontWeight: FontWeight.w700),
                      ),
                      const SizedBox(height: 6),
                      Text(
                        account.managerName.isEmpty
                            ? 'بدون مسؤول محدد'
                            : 'المسؤول: ${account.managerName}',
                        style: Theme.of(context).textTheme.bodySmall?.copyWith(
                          color: const Color(0xFF61706F),
                        ),
                      ),
                    ],
                  ),
                ),
                if (canDelete)
                  IconButton(
                    onPressed: onDelete,
                    icon: const Icon(Icons.delete_outline_rounded),
                    color: const Color(0xFFB55D4C),
                    tooltip: 'حذف الصندوق',
                  ),
                const Icon(Icons.arrow_forward_ios_rounded, size: 16),
              ],
            ),
            const SizedBox(height: 14),
            Wrap(
              spacing: 10,
              runSpacing: 10,
              children: [
                SoftBadge(
                  label: 'الرصيد ${formatCurrency(account.balance)}',
                  color: balanceColor,
                ),
                SoftBadge(
                  label: 'افتتاحي ${formatCurrency(account.openingBalance)}',
                  color: const Color(0xFF6B4A7A),
                ),
                SoftBadge(
                  label: 'حركات ${formatCurrency(account.transactionsTotal)}',
                  color: const Color(0xFF1D4D72),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

class _CreateAccountDialog extends ConsumerStatefulWidget {
  const _CreateAccountDialog();

  @override
  ConsumerState<_CreateAccountDialog> createState() =>
      _CreateAccountDialogState();
}

class _CreateAccountDialogState extends ConsumerState<_CreateAccountDialog> {
  final _formKey = GlobalKey<FormState>();
  final _nameController = TextEditingController();
  final _openingBalanceController = TextEditingController(text: '0');
  bool _saving = false;
  String? _error;

  @override
  void dispose() {
    _nameController.dispose();
    _openingBalanceController.dispose();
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

    try {
      await ref
          .read(cashRepositoryProvider)
          .createAccount(
            name: _nameController.text.trim(),
            openingBalance:
                double.tryParse(_openingBalanceController.text.trim()) ?? 0,
          );
      if (!mounted) {
        return;
      }
      Navigator.of(context).pop(true);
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
    return AlertDialog(
      title: const Text('إنشاء صندوق جديد'),
      content: SizedBox(
        width: 420,
        child: Form(
          key: _formKey,
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextFormField(
                controller: _nameController,
                decoration: const InputDecoration(labelText: 'اسم الصندوق'),
                validator: (value) => (value == null || value.trim().isEmpty)
                    ? 'اسم الصندوق مطلوب'
                    : null,
              ),
              const SizedBox(height: 12),
              TextFormField(
                controller: _openingBalanceController,
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: const InputDecoration(
                  labelText: 'الرصيد الافتتاحي',
                ),
                validator: (value) {
                  final parsed = double.tryParse(value?.trim() ?? '');
                  if (parsed == null) {
                    return 'أدخل قيمة رقمية صحيحة';
                  }
                  return null;
                },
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
              : const Text('حفظ الصندوق'),
        ),
      ],
    );
  }
}

class _TransferFundsDialog extends ConsumerStatefulWidget {
  const _TransferFundsDialog({required this.accounts});

  final List<CashAccountEntity> accounts;

  @override
  ConsumerState<_TransferFundsDialog> createState() =>
      _TransferFundsDialogState();
}

class _TransferFundsDialogState extends ConsumerState<_TransferFundsDialog> {
  final _formKey = GlobalKey<FormState>();
  final _amountController = TextEditingController();
  final _descriptionController = TextEditingController();
  bool _saving = false;
  String? _error;
  int? _fromAccountId;
  int? _toAccountId;

  @override
  void initState() {
    super.initState();
    if (widget.accounts.isNotEmpty) {
      _fromAccountId = widget.accounts.first.id;
    }
    if (widget.accounts.length > 1) {
      _toAccountId = widget.accounts[1].id;
    }
  }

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
      'from_account_id': _fromAccountId ?? 0,
      'to_account_id': _toAccountId ?? 0,
      'amount': double.parse(_amountController.text.trim()),
      'description': _descriptionController.text.trim(),
    };

    try {
      await ref.read(cashRepositoryProvider).transferFundsFromPayload(payload);
      if (!mounted) {
        return;
      }
      Navigator.of(context).pop(true);
    } on ApiException catch (error) {
      if (error.isNetworkError) {
        await ref
            .read(syncControllerProvider.notifier)
            .queueCashTransfer(payload);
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
    return AlertDialog(
      title: const Text('تحويل بين الصناديق'),
      content: SizedBox(
        width: 440,
        child: Form(
          key: _formKey,
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              DropdownButtonFormField<int>(
                initialValue: _fromAccountId,
                decoration: const InputDecoration(labelText: 'من صندوق'),
                items: widget.accounts
                    .map(
                      (account) => DropdownMenuItem(
                        value: account.id,
                        child: Text(account.name),
                      ),
                    )
                    .toList(),
                onChanged: (value) => setState(() => _fromAccountId = value),
              ),
              const SizedBox(height: 12),
              DropdownButtonFormField<int>(
                initialValue: _toAccountId,
                decoration: const InputDecoration(labelText: 'إلى صندوق'),
                items: widget.accounts
                    .map(
                      (account) => DropdownMenuItem(
                        value: account.id,
                        child: Text(account.name),
                      ),
                    )
                    .toList(),
                onChanged: (value) => setState(() => _toAccountId = value),
              ),
              const SizedBox(height: 12),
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
                decoration: const InputDecoration(labelText: 'وصف التحويل'),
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
              : const Text('تنفيذ التحويل'),
        ),
      ],
    );
  }
}
