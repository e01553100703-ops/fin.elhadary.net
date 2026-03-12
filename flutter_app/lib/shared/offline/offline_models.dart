class QueuedSyncOperation {
  const QueuedSyncOperation({
    required this.localId,
    required this.kind,
    required this.payload,
    required this.title,
    required this.operationDate,
    required this.totalAmount,
    required this.itemCount,
    required this.createdAt,
    required this.updatedAt,
    required this.status,
    required this.attempts,
    this.lastError,
  });

  final String localId;
  final String kind;
  final Map<String, dynamic> payload;
  final String title;
  final String operationDate;
  final double totalAmount;
  final int itemCount;
  final String createdAt;
  final String updatedAt;
  final String status;
  final int attempts;
  final String? lastError;

  bool get isConflict => status == 'conflict';
  bool get isQueued => status == 'queued';
  bool get isSyncing => status == 'syncing';
  String get kindLabel => switch (kind) {
    'sale' => 'بيع',
    'purchase' => 'شراء',
    'expense' => 'مصروف',
    'cash_transaction' => 'حركة نقدية',
    'cash_transfer' => 'تحويل نقدي',
    _ => 'عملية',
  };
  String get routePath => switch (kind) {
    'sale' => '/sales',
    'purchase' => '/purchases',
    'expense' => '/expenses',
    'cash_transaction' || 'cash_transfer' => '/cash',
    _ => '/dashboard',
  };
  String get statusLabel => switch (status) {
    'conflict' => 'تحتاج مراجعة',
    'syncing' => 'جاري الرفع',
    _ => 'بانتظار المزامنة',
  };

  factory QueuedSyncOperation.sale({
    required String localId,
    required Map<String, dynamic> payload,
    required String createdAt,
  }) {
    final items = ((payload['items'] as List?) ?? const []);
    final totalAmount = _itemsTotal(items);

    return QueuedSyncOperation(
      localId: localId,
      kind: 'sale',
      payload: payload,
      title: payload['client_name']?.toString().trim().isNotEmpty == true
          ? payload['client_name']!.toString()
          : 'عميل محلي',
      operationDate: payload['sale_date']?.toString() ?? '',
      totalAmount: totalAmount,
      itemCount: items.length,
      createdAt: createdAt,
      updatedAt: createdAt,
      status: 'queued',
      attempts: 0,
    );
  }

  factory QueuedSyncOperation.purchase({
    required String localId,
    required Map<String, dynamic> payload,
    required String createdAt,
  }) {
    final items = ((payload['items'] as List?) ?? const []);
    final totalAmount = _itemsTotal(items);

    return QueuedSyncOperation(
      localId: localId,
      kind: 'purchase',
      payload: payload,
      title: payload['supplier_name']?.toString().trim().isNotEmpty == true
          ? payload['supplier_name']!.toString()
          : 'مورد محلي',
      operationDate: payload['order_date']?.toString() ?? '',
      totalAmount: totalAmount,
      itemCount: items.length,
      createdAt: createdAt,
      updatedAt: createdAt,
      status: 'queued',
      attempts: 0,
    );
  }

  factory QueuedSyncOperation.expense({
    required String localId,
    required Map<String, dynamic> payload,
    required String createdAt,
  }) {
    return QueuedSyncOperation(
      localId: localId,
      kind: 'expense',
      payload: payload,
      title: payload['title']?.toString() ?? 'مصروف محلي',
      operationDate: payload['expense_date']?.toString() ?? '',
      totalAmount: (payload['amount'] as num?)?.toDouble() ?? 0,
      itemCount: 1,
      createdAt: createdAt,
      updatedAt: createdAt,
      status: 'queued',
      attempts: 0,
    );
  }

  factory QueuedSyncOperation.cashTransaction({
    required String localId,
    required Map<String, dynamic> payload,
    required String createdAt,
  }) {
    final type = payload['type']?.toString() ?? 'deposit';
    return QueuedSyncOperation(
      localId: localId,
      kind: 'cash_transaction',
      payload: payload,
      title: type == 'withdraw' ? 'سحب نقدي' : 'إيداع نقدي',
      operationDate: createdAt.split('T').first,
      totalAmount: (payload['amount'] as num?)?.toDouble() ?? 0,
      itemCount: 1,
      createdAt: createdAt,
      updatedAt: createdAt,
      status: 'queued',
      attempts: 0,
    );
  }

  factory QueuedSyncOperation.cashTransfer({
    required String localId,
    required Map<String, dynamic> payload,
    required String createdAt,
  }) {
    return QueuedSyncOperation(
      localId: localId,
      kind: 'cash_transfer',
      payload: payload,
      title: 'تحويل بين الصناديق',
      operationDate: createdAt.split('T').first,
      totalAmount: (payload['amount'] as num?)?.toDouble() ?? 0,
      itemCount: 1,
      createdAt: createdAt,
      updatedAt: createdAt,
      status: 'queued',
      attempts: 0,
    );
  }

  factory QueuedSyncOperation.fromJson(Map<String, dynamic> json) {
    return QueuedSyncOperation(
      localId: json['local_id']?.toString() ?? '',
      kind: json['kind']?.toString() ?? 'sale',
      payload: Map<String, dynamic>.from(json['payload'] as Map? ?? const {}),
      title: json['title']?.toString() ?? '',
      operationDate: json['operation_date']?.toString() ?? '',
      totalAmount: (json['total_amount'] as num?)?.toDouble() ?? 0,
      itemCount: (json['item_count'] as num?)?.toInt() ?? 0,
      createdAt: json['created_at']?.toString() ?? '',
      updatedAt: json['updated_at']?.toString() ?? '',
      status: json['status']?.toString() ?? 'queued',
      attempts: (json['attempts'] as num?)?.toInt() ?? 0,
      lastError: json['last_error']?.toString(),
    );
  }

  Map<String, dynamic> toJson() {
    return {
      'local_id': localId,
      'kind': kind,
      'payload': payload,
      'title': title,
      'operation_date': operationDate,
      'total_amount': totalAmount,
      'item_count': itemCount,
      'created_at': createdAt,
      'updated_at': updatedAt,
      'status': status,
      'attempts': attempts,
      'last_error': lastError,
    };
  }

  QueuedSyncOperation copyWith({
    Map<String, dynamic>? payload,
    String? title,
    String? operationDate,
    double? totalAmount,
    int? itemCount,
    String? updatedAt,
    String? status,
    int? attempts,
    String? lastError,
    bool clearLastError = false,
  }) {
    return QueuedSyncOperation(
      localId: localId,
      kind: kind,
      payload: payload ?? this.payload,
      title: title ?? this.title,
      operationDate: operationDate ?? this.operationDate,
      totalAmount: totalAmount ?? this.totalAmount,
      itemCount: itemCount ?? this.itemCount,
      createdAt: createdAt,
      updatedAt: updatedAt ?? this.updatedAt,
      status: status ?? this.status,
      attempts: attempts ?? this.attempts,
      lastError: clearLastError ? null : (lastError ?? this.lastError),
    );
  }

  static double _itemsTotal(List items) {
    return items.fold<double>(0, (sum, item) {
      if (item is Map<String, dynamic>) {
        return sum + ((item['line_total'] as num?)?.toDouble() ?? 0);
      }
      if (item is Map) {
        final map = Map<String, dynamic>.from(item);
        return sum + ((map['line_total'] as num?)?.toDouble() ?? 0);
      }
      return sum;
    });
  }
}

class OfflineSyncState {
  const OfflineSyncState({
    required this.syncing,
    required this.operations,
    this.lastSyncAt,
    this.lastMessage,
  });

  final bool syncing;
  final List<QueuedSyncOperation> operations;
  final String? lastSyncAt;
  final String? lastMessage;

  List<QueuedSyncOperation> get queuedSales =>
      operations.where((item) => item.kind == 'sale').toList();

  List<QueuedSyncOperation> get queuedPurchases =>
      operations.where((item) => item.kind == 'purchase').toList();

  List<QueuedSyncOperation> get queuedExpenses =>
      operations.where((item) => item.kind == 'expense').toList();

  List<QueuedSyncOperation> get queuedCashTransactions =>
      operations.where((item) => item.kind == 'cash_transaction').toList();

  List<QueuedSyncOperation> get queuedCashTransfers =>
      operations.where((item) => item.kind == 'cash_transfer').toList();

  List<QueuedSyncOperation> get pendingOperations =>
      operations.where((item) => item.status == 'queued').toList();

  List<QueuedSyncOperation> get conflictOperations =>
      operations.where((item) => item.status == 'conflict').toList();

  int get pendingCount => pendingOperations.length;
  int get conflictCount => conflictOperations.length;
  bool get hasOperations => operations.isNotEmpty;

  int _count(String kind, String status) => operations
      .where((item) => item.kind == kind && item.status == status)
      .length;

  int get pendingSalesCount => _count('sale', 'queued');
  int get conflictSalesCount => _count('sale', 'conflict');
  int get pendingPurchasesCount => _count('purchase', 'queued');
  int get conflictPurchasesCount => _count('purchase', 'conflict');
  int get pendingExpensesCount => _count('expense', 'queued');
  int get conflictExpensesCount => _count('expense', 'conflict');
  int get pendingCashTransactionsCount => _count('cash_transaction', 'queued');
  int get conflictCashTransactionsCount =>
      _count('cash_transaction', 'conflict');
  int get pendingCashTransfersCount => _count('cash_transfer', 'queued');
  int get conflictCashTransfersCount => _count('cash_transfer', 'conflict');

  OfflineSyncState copyWith({
    bool? syncing,
    List<QueuedSyncOperation>? operations,
    String? lastSyncAt,
    String? lastMessage,
    bool clearLastMessage = false,
  }) {
    return OfflineSyncState(
      syncing: syncing ?? this.syncing,
      operations: operations ?? this.operations,
      lastSyncAt: lastSyncAt ?? this.lastSyncAt,
      lastMessage: clearLastMessage ? null : (lastMessage ?? this.lastMessage),
    );
  }
}
