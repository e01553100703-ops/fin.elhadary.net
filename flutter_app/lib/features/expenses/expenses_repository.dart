import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';

final expensesRepositoryProvider = Provider<ExpensesRepository>((ref) {
  return ExpensesRepository(ref.watch(apiClientProvider));
});

class ExpensesRepository {
  const ExpensesRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<ExpensesListResult> fetchExpenses({
    String search = '',
    String priority = '',
  }) async {
    try {
      final data = Map<String, dynamic>.from(
        await _apiClient.getData(
              '/expenses',
              queryParameters: {
                'search': search,
                'priority': priority,
                'page': 1,
                'per_page': 100,
              },
            )
            as Map,
      );
      final pagination = Map<String, dynamic>.from(
        data['pagination'] as Map? ?? const {},
      );
      final summary = ExpenseSummary.fromJson(
        Map<String, dynamic>.from(data['summary'] as Map? ?? const {}),
      );
      final items = ((data['items'] as List?) ?? const [])
          .map(
            (item) =>
                ExpenseEntity.fromJson(Map<String, dynamic>.from(item as Map)),
          )
          .toList();

      return ExpensesListResult(
        items: items,
        page: (pagination['page'] as num?)?.toInt() ?? 1,
        lastPage: (pagination['last_page'] as num?)?.toInt() ?? 1,
        total: (pagination['total'] as num?)?.toInt() ?? items.length,
        summary: summary,
      );
    } on ApiException catch (error) {
      if (!error.isNetworkError) {
        rethrow;
      }

      return const ExpensesListResult(
        items: [],
        page: 1,
        lastPage: 1,
        total: 0,
        summary: ExpenseSummary(
          totalAmount: 0,
          criticalTotal: 0,
          importantTotal: 0,
          optionalTotal: 0,
        ),
      );
    }
  }

  Future<ExpenseEntity> fetchExpense(int id) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/expenses/$id') as Map,
    );
    return ExpenseEntity.fromJson(data);
  }

  Future<ExpenseEntity> createExpense(Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/expenses', body) as Map,
    );
    return ExpenseEntity.fromJson(data);
  }

  Future<ExpenseEntity> updateExpense(int id, Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.putData('/expenses/$id', body) as Map,
    );
    return ExpenseEntity.fromJson(data);
  }
}
