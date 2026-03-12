import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../shared/theme/app_tokens.dart';
import '../../../shared/widgets/states.dart';
import '../reports_repository.dart';

class ReportDetailsPage extends ConsumerStatefulWidget {
  const ReportDetailsPage({super.key, required this.reportKey});

  final String reportKey;

  @override
  ConsumerState<ReportDetailsPage> createState() => _ReportDetailsPageState();
}

class _ReportDetailsPageState extends ConsumerState<ReportDetailsPage> {
  static const _reportLinks = [
    ('sales', 'المبيعات'),
    ('purchases', 'المشتريات'),
    ('expenses', 'المصروفات'),
    ('products', 'المنتجات'),
    ('clients', 'العملاء'),
    ('suppliers', 'الموردون'),
    ('profit', 'الأرباح'),
    ('invoice-profit', 'ربحية الفواتير'),
  ];

  late final TextEditingController _dateFromController;
  late final TextEditingController _dateToController;
  String _userId = '0';
  String _clientId = '0';
  String _supplierId = '0';
  String _accountId = '0';
  String _warehouseId = '0';
  String _productId = '0';
  String _priority = '';
  late Future<Map<String, dynamic>> _metaFuture;
  late Future<Map<String, dynamic>> _detailFuture;

  @override
  void initState() {
    super.initState();
    final now = DateTime.now();
    final firstDay = DateTime(now.year, now.month, 1);
    final lastDay = DateTime(now.year, now.month + 1, 0);
    _dateFromController = TextEditingController(text: _formatDate(firstDay));
    _dateToController = TextEditingController(text: _formatDate(lastDay));
    _metaFuture = ref.read(reportsRepositoryProvider).fetchMeta();
    _detailFuture = _loadDetail();
  }

  @override
  void didUpdateWidget(covariant ReportDetailsPage oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.reportKey != widget.reportKey) {
      _detailFuture = _loadDetail();
    }
  }

  @override
  void dispose() {
    _dateFromController.dispose();
    _dateToController.dispose();
    super.dispose();
  }

  String _formatDate(DateTime date) => date.toIso8601String().split('T').first;

  Future<Map<String, dynamic>> _loadDetail() {
    return ref
        .read(reportsRepositoryProvider)
        .fetchDetailedReport(widget.reportKey, filters: _buildFilters());
  }

  Map<String, dynamic> _buildFilters() {
    return {
      if (_dateFromController.text.trim().isNotEmpty)
        'date_from': _dateFromController.text.trim(),
      if (_dateToController.text.trim().isNotEmpty)
        'date_to': _dateToController.text.trim(),
      if (_userId != '0') 'user_id': _userId,
      if (_clientId != '0') 'client_id': _clientId,
      if (_supplierId != '0') 'supplier_id': _supplierId,
      if (_accountId != '0') 'account_id': _accountId,
      if (_warehouseId != '0') 'warehouse_id': _warehouseId,
      if (_productId != '0') 'product_id': _productId,
      if (_priority.isNotEmpty) 'priority': _priority,
    };
  }

  void _reload() {
    setState(() {
      _detailFuture = _loadDetail();
    });
  }

  bool _showFilter(String name) {
    return switch (widget.reportKey) {
      'sales' => {'user', 'client', 'warehouse', 'account'}.contains(name),
      'purchases' => {'user', 'supplier', 'warehouse'}.contains(name),
      'expenses' => {'user', 'priority'}.contains(name),
      'products' => {
        'user',
        'client',
        'supplier',
        'warehouse',
        'product',
      }.contains(name),
      'clients' => {'user', 'client'}.contains(name),
      'suppliers' => {'user', 'supplier', 'warehouse'}.contains(name),
      'profit' => {
        'user',
        'client',
        'supplier',
        'warehouse',
        'account',
      }.contains(name),
      'invoice-profit' => {'user', 'client', 'warehouse'}.contains(name),
      _ => false,
    };
  }

  List<Map<String, String>> _options(
    Map<String, dynamic> meta,
    String key, {
    bool includeAll = true,
    String allLabel = 'الكل',
  }) {
    final values = ((meta[key] as List?) ?? const [])
        .map((item) => Map<String, dynamic>.from(item as Map))
        .toList();

    final result = values
        .map(
          (item) => {
            'value': (item['id'] ?? item['key']).toString(),
            'label': item['label']?.toString() ?? '',
          },
        )
        .toList();

    if (includeAll) {
      return [
        {'value': '0', 'label': allLabel},
        ...result,
      ];
    }
    return result;
  }

  List<String> _activeFilterLabels() {
    final labels = <String>[
      'من ${_dateFromController.text.trim()}',
      'إلى ${_dateToController.text.trim()}',
    ];

    if (_userId != '0') labels.add('مستخدم محدد');
    if (_clientId != '0') labels.add('عميل محدد');
    if (_supplierId != '0') labels.add('مورد محدد');
    if (_accountId != '0') labels.add('حساب نقدي محدد');
    if (_warehouseId != '0') labels.add('مخزن محدد');
    if (_productId != '0') labels.add('منتج محدد');
    if (_priority.isNotEmpty) labels.add('أولوية محددة');

    return labels;
  }

  String _reportLabel(String key) {
    for (final item in _reportLinks) {
      if (item.$1 == key) {
        return item.$2;
      }
    }
    return key;
  }

  Color _reportColor(String key) {
    return switch (key) {
      'sales' => AppColors.brandSecondary,
      'purchases' => const Color(0xFF6B4A7A),
      'expenses' => AppColors.danger,
      'products' => AppColors.brandPrimary,
      'clients' => AppColors.info,
      'suppliers' => const Color(0xFF486581),
      'profit' => AppColors.success,
      'invoice-profit' => const Color(0xFF315B63),
      _ => AppColors.brandPrimary,
    };
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<Map<String, dynamic>>(
      future: _metaFuture,
      builder: (context, metaSnapshot) {
        if (metaSnapshot.connectionState != ConnectionState.done) {
          return const LoadingView(label: 'جاري تحميل فلاتر التقارير...');
        }
        if (metaSnapshot.hasError) {
          return ErrorView(
            message: metaSnapshot.error.toString(),
            onRetry: () {
              setState(() {
                _metaFuture = ref.read(reportsRepositoryProvider).fetchMeta();
              });
            },
          );
        }

        final meta = metaSnapshot.data!;

        return FutureBuilder<Map<String, dynamic>>(
          future: _detailFuture,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const LoadingView(label: 'جاري تحميل التقرير...');
            }
            if (snapshot.hasError) {
              return ErrorView(
                message: snapshot.error.toString(),
                onRetry: _reload,
              );
            }

            final detail = snapshot.data!;
            final cards = ((detail['cards'] as List?) ?? const [])
                .map((item) => Map<String, dynamic>.from(item as Map))
                .toList();
            final sections = ((detail['sections'] as List?) ?? const [])
                .map((item) => Map<String, dynamic>.from(item as Map))
                .toList();
            final note = detail['note']?.toString() ?? '';
            final activeFilters = _activeFilterLabels();
            final reportColor = _reportColor(widget.reportKey);

            return RefreshIndicator(
              onRefresh: () async => _reload(),
              child: ListView(
                padding: const EdgeInsets.fromLTRB(20, 20, 20, 28),
                children: [
                  PageIntroCard(
                    title: detail['title']?.toString() ?? 'التقرير',
                    subtitle:
                        detail['subtitle']?.toString() ??
                        'تفاصيل التقرير المحدد.',
                    icon: Icons.insights_rounded,
                    startColor: const Color(0xFF243B53),
                    endColor: const Color(0xFF486581),
                    stats: [
                      IntroStat('من', _dateFromController.text.trim()),
                      IntroStat('إلى', _dateToController.text.trim()),
                      IntroStat(
                        'الأقسام',
                        formatCompactNumber(sections.length),
                      ),
                    ],
                    action: IconButton(
                      onPressed: () => context.go('/reports'),
                      icon: const Icon(Icons.dashboard_customize_rounded),
                      color: Colors.white,
                      tooltip: 'ملخص التقارير',
                    ),
                  ),
                  const SizedBox(height: 16),
                  Wrap(
                    spacing: 10,
                    runSpacing: 10,
                    children: [
                      for (final report in _reportLinks)
                        ChoiceChip(
                          label: Text(report.$2),
                          selected: widget.reportKey == report.$1,
                          onSelected: (_) =>
                              context.go('/reports/${report.$1}'),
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
                              title: 'الفلاتر المطبقة',
                              value: formatCompactNumber(activeFilters.length),
                              subtitle:
                                  'تقرير ${_reportLabel(widget.reportKey)} يعتمد على ${formatCompactNumber(cards.length)} مؤشر رئيسي.',
                              progress: (activeFilters.length / 8)
                                  .clamp(0.0, 1.0)
                                  .toDouble(),
                              icon: Icons.filter_alt_rounded,
                              color: reportColor,
                            ),
                          ),
                          SizedBox(
                            width: cardWidth,
                            child: SectionCard(
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  const SectionHeader(
                                    title: 'ملخص القراءة',
                                    subtitle:
                                        'الفترة المختارة والفلاتر النشطة المؤثرة على الأرقام الحالية.',
                                  ),
                                  const SizedBox(height: 12),
                                  Wrap(
                                    spacing: 10,
                                    runSpacing: 10,
                                    children: [
                                      for (final filter in activeFilters.take(
                                        5,
                                      ))
                                        SoftBadge(
                                          label: filter,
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
                        const SectionHeader(
                          title: 'فلاتر التقرير',
                          subtitle:
                              'عدّل الفترة الزمنية أو نطاق البيانات ثم حدّث المؤشرات والجداول.',
                        ),
                        const SizedBox(height: 12),
                        _buildDateFields(),
                        if (_showFilter('user')) ...[
                          const SizedBox(height: 12),
                          _dropdownField(
                            label: 'المستخدم',
                            value: _userId,
                            items: _options(
                              meta,
                              'users',
                              allLabel: 'كل المستخدمين',
                            ),
                            onChanged: (value) =>
                                setState(() => _userId = value),
                          ),
                        ],
                        if (_showFilter('client')) ...[
                          const SizedBox(height: 12),
                          _dropdownField(
                            label: 'العميل',
                            value: _clientId,
                            items: _options(
                              meta,
                              'clients',
                              allLabel: 'كل العملاء',
                            ),
                            onChanged: (value) =>
                                setState(() => _clientId = value),
                          ),
                        ],
                        if (_showFilter('supplier')) ...[
                          const SizedBox(height: 12),
                          _dropdownField(
                            label: 'المورد',
                            value: _supplierId,
                            items: _options(
                              meta,
                              'suppliers',
                              allLabel: 'كل الموردين',
                            ),
                            onChanged: (value) =>
                                setState(() => _supplierId = value),
                          ),
                        ],
                        if (_showFilter('warehouse')) ...[
                          const SizedBox(height: 12),
                          _dropdownField(
                            label: 'المخزن',
                            value: _warehouseId,
                            items: _options(
                              meta,
                              'warehouses',
                              allLabel: 'كل المخازن',
                            ),
                            onChanged: (value) =>
                                setState(() => _warehouseId = value),
                          ),
                        ],
                        if (_showFilter('account')) ...[
                          const SizedBox(height: 12),
                          _dropdownField(
                            label: 'الحساب النقدي',
                            value: _accountId,
                            items: _options(
                              meta,
                              'accounts',
                              allLabel: 'كل الحسابات',
                            ),
                            onChanged: (value) =>
                                setState(() => _accountId = value),
                          ),
                        ],
                        if (_showFilter('product')) ...[
                          const SizedBox(height: 12),
                          _dropdownField(
                            label: 'المنتج',
                            value: _productId,
                            items: _options(
                              meta,
                              'products',
                              allLabel: 'كل المنتجات',
                            ),
                            onChanged: (value) =>
                                setState(() => _productId = value),
                          ),
                        ],
                        if (_showFilter('priority')) ...[
                          const SizedBox(height: 12),
                          _dropdownField(
                            label: 'الأولوية',
                            value: _priority,
                            items: [
                              {'value': '', 'label': 'كل الدرجات'},
                              ..._options(
                                meta,
                                'priorities',
                                includeAll: false,
                              ),
                            ],
                            onChanged: (value) =>
                                setState(() => _priority = value),
                          ),
                        ],
                        const SizedBox(height: 14),
                        Wrap(
                          spacing: 12,
                          runSpacing: 12,
                          children: [
                            FilledButton.icon(
                              onPressed: _reload,
                              icon: const Icon(Icons.filter_alt_rounded),
                              label: const Text('تحديث التقرير'),
                            ),
                            OutlinedButton.icon(
                              onPressed: () {
                                final now = DateTime.now();
                                final firstDay = DateTime(
                                  now.year,
                                  now.month,
                                  1,
                                );
                                final lastDay = DateTime(
                                  now.year,
                                  now.month + 1,
                                  0,
                                );
                                _dateFromController.text = _formatDate(
                                  firstDay,
                                );
                                _dateToController.text = _formatDate(lastDay);
                                setState(() {
                                  _userId = '0';
                                  _clientId = '0';
                                  _supplierId = '0';
                                  _accountId = '0';
                                  _warehouseId = '0';
                                  _productId = '0';
                                  _priority = '';
                                });
                                _reload();
                              },
                              icon: const Icon(Icons.restart_alt_rounded),
                              label: const Text('إعادة الضبط'),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(height: 18),
                  LayoutBuilder(
                    builder: (context, constraints) {
                      final columns = constraints.maxWidth >= 980
                          ? 4
                          : constraints.maxWidth >= 640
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
                          for (final card in cards)
                            SizedBox(
                              width: itemWidth,
                              child: _ReportMetricCard(
                                card: card,
                                color: reportColor,
                              ),
                            ),
                        ],
                      );
                    },
                  ),
                  if (note.isNotEmpty) ...[
                    const SizedBox(height: 16),
                    SectionCard(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const SectionHeader(
                            title: 'ملاحظة تفسيرية',
                            subtitle:
                                'توضيح إضافي من الخادم يشرح كيفية قراءة هذا التقرير.',
                          ),
                          const SizedBox(height: 12),
                          Text(
                            note,
                            style: Theme.of(context).textTheme.bodyMedium
                                ?.copyWith(
                                  color: AppColors.inkMuted,
                                  height: 1.5,
                                ),
                          ),
                        ],
                      ),
                    ),
                  ],
                  const SizedBox(height: 18),
                  for (final section in sections) ...[
                    _ReportSection(section: section, color: reportColor),
                    const SizedBox(height: 14),
                  ],
                ],
              ),
            );
          },
        );
      },
    );
  }

  Widget _buildDateFields() {
    return LayoutBuilder(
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
            children: [fromField, const SizedBox(height: 12), toField],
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
    );
  }

  Widget _dropdownField({
    required String label,
    required String value,
    required List<Map<String, String>> items,
    required ValueChanged<String> onChanged,
  }) {
    return DropdownButtonFormField<String>(
      initialValue: value,
      decoration: InputDecoration(labelText: label),
      items: items
          .map(
            (item) => DropdownMenuItem<String>(
              value: item['value'],
              child: Text(item['label'] ?? ''),
            ),
          )
          .toList(),
      onChanged: (value) => onChanged(value ?? '0'),
    );
  }
}

class _ReportMetricCard extends StatelessWidget {
  const _ReportMetricCard({required this.card, required this.color});

  final Map<String, dynamic> card;
  final Color color;

  @override
  Widget build(BuildContext context) {
    final trend = card['trend']?.toString() ?? '';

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
          Text(
            card['title']?.toString() ?? '',
            style: Theme.of(
              context,
            ).textTheme.bodyMedium?.copyWith(color: AppColors.inkMuted),
          ),
          const SizedBox(height: 12),
          Text(
            card['value']?.toString() ?? '',
            style: Theme.of(context).textTheme.titleLarge?.copyWith(
              fontWeight: FontWeight.w800,
              color: AppColors.ink,
            ),
          ),
          if (trend.trim().isNotEmpty) ...[
            const SizedBox(height: 10),
            SoftBadge(label: trend, color: color),
          ],
        ],
      ),
    );
  }
}

class _ReportSection extends StatelessWidget {
  const _ReportSection({required this.section, required this.color});

  final Map<String, dynamic> section;
  final Color color;

  @override
  Widget build(BuildContext context) {
    final columns = ((section['columns'] as List?) ?? const [])
        .map((item) => Map<String, dynamic>.from(item as Map))
        .toList();
    final rows = ((section['rows'] as List?) ?? const [])
        .map((item) => Map<String, dynamic>.from(item as Map))
        .toList();

    return SectionCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: SectionHeader(
                  title: section['title']?.toString() ?? '',
                  subtitle: rows.isEmpty
                      ? section['empty_message']?.toString() ??
                            'لا توجد بيانات.'
                      : 'عدد الصفوف ${formatCompactNumber(rows.length)}',
                ),
              ),
              const SizedBox(width: 12),
              SoftBadge(
                label: '${formatCompactNumber(columns.length)} عمود',
                color: color,
              ),
            ],
          ),
          const SizedBox(height: 12),
          if (rows.isEmpty)
            EmptyView(
              message:
                  section['empty_message']?.toString() ?? 'لا توجد بيانات.',
            )
          else
            SingleChildScrollView(
              scrollDirection: Axis.horizontal,
              child: Theme(
                data: Theme.of(
                  context,
                ).copyWith(dividerColor: AppColors.borderSoft),
                child: DataTable(
                  headingRowColor: WidgetStatePropertyAll(
                    color.withValues(alpha: 0.08),
                  ),
                  columns: [
                    for (final column in columns)
                      DataColumn(
                        label: Text(
                          column['label']?.toString() ?? '',
                          style: Theme.of(context).textTheme.titleSmall
                              ?.copyWith(
                                fontWeight: FontWeight.w800,
                                color: AppColors.ink,
                              ),
                        ),
                      ),
                  ],
                  rows: [
                    for (final row in rows)
                      DataRow(
                        cells: [
                          for (final column in columns)
                            DataCell(
                              Text(
                                row[column['key']?.toString() ?? '']
                                        ?.toString() ??
                                    '',
                                style: Theme.of(context).textTheme.bodyMedium,
                              ),
                            ),
                        ],
                      ),
                  ],
                ),
              ),
            ),
        ],
      ),
    );
  }
}
