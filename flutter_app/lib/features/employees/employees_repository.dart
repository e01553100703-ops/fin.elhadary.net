import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';

final employeesRepositoryProvider = Provider<EmployeesRepository>((ref) {
  return EmployeesRepository(ref.watch(apiClientProvider));
});

class EmployeesRepository {
  const EmployeesRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<EmployeesListResult> fetchEmployees({
    String search = '',
    String status = 'all',
    bool dueSoon = false,
  }) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData(
            '/employees',
            queryParameters: {
              'search': search,
              'status': status,
              'due_soon': dueSoon ? 1 : 0,
              'page': 1,
              'per_page': 100,
            },
          )
          as Map,
    );
    final pagination = Map<String, dynamic>.from(
      data['pagination'] as Map? ?? const {},
    );
    final summary = EmployeesSummary.fromJson(
      Map<String, dynamic>.from(data['summary'] as Map? ?? const {}),
    );
    final items = ((data['items'] as List?) ?? const [])
        .map(
          (item) =>
              EmployeeEntity.fromJson(Map<String, dynamic>.from(item as Map)),
        )
        .toList();

    return EmployeesListResult(
      items: items,
      page: (pagination['page'] as num?)?.toInt() ?? 1,
      lastPage: (pagination['last_page'] as num?)?.toInt() ?? 1,
      total: (pagination['total'] as num?)?.toInt() ?? items.length,
      summary: summary,
    );
  }

  Future<EmployeeEntity> fetchEmployee(int id) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/employees/$id') as Map,
    );
    return EmployeeEntity.fromJson(data);
  }

  Future<EmployeeEntity> createEmployee(Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/employees', body) as Map,
    );
    return EmployeeEntity.fromJson(data);
  }

  Future<EmployeeEntity> updateEmployee(
    int id,
    Map<String, dynamic> body,
  ) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.putData('/employees/$id', body) as Map,
    );
    return EmployeeEntity.fromJson(data);
  }

  Future<EmployeeEntity> raiseSalary(int id, double increaseAmount) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/employees/$id/raise', {
            'increase_amount': increaseAmount,
          })
          as Map,
    );
    return EmployeeEntity.fromJson(data);
  }

  Future<EmployeeEntity> addPayment(int id, Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/employees/$id/payments', body) as Map,
    );
    return EmployeeEntity.fromJson(data);
  }
}
