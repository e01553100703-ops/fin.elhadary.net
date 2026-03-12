import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';

final logsRepositoryProvider = Provider<LogsRepository>((ref) {
  return LogsRepository(ref.watch(apiClientProvider));
});

class LogsRepository {
  const LogsRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<LogsListResult> fetchLogs({
    String search = '',
    int userId = 0,
    String action = '',
    String entity = '',
    String dateFrom = '',
    String dateTo = '',
  }) async {
    final queryParameters = <String, dynamic>{
      'search': search,
      'user_id': userId > 0 ? userId : null,
      'action': action,
      'entity': entity,
      'date_from': dateFrom,
      'date_to': dateTo,
      'page': 1,
      'per_page': 100,
    }..removeWhere((key, value) => value == null);

    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/logs', queryParameters: queryParameters)
          as Map,
    );
    final pagination = Map<String, dynamic>.from(
      data['pagination'] as Map? ?? const {},
    );
    final summary = LogsSummaryEntity.fromJson(
      Map<String, dynamic>.from(data['summary'] as Map? ?? const {}),
    );
    final filters = LogsFiltersEntity.fromJson(
      Map<String, dynamic>.from(data['filters'] as Map? ?? const {}),
    );
    final items = ((data['items'] as List?) ?? const [])
        .map(
          (item) =>
              AuditLogEntity.fromJson(Map<String, dynamic>.from(item as Map)),
        )
        .toList();

    return LogsListResult(
      items: items,
      page: (pagination['page'] as num?)?.toInt() ?? 1,
      lastPage: (pagination['last_page'] as num?)?.toInt() ?? 1,
      total: (pagination['total'] as num?)?.toInt() ?? items.length,
      summary: summary,
      filters: filters,
    );
  }
}
