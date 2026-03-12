import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';

final reportsRepositoryProvider = Provider<ReportsRepository>((ref) {
  return ReportsRepository(ref.watch(apiClientProvider));
});

class ReportsRepository {
  const ReportsRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<ReportsOverviewEntity> fetchOverview({
    String? dateFrom,
    String? dateTo,
  }) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData(
            '/reports/overview',
            queryParameters: {
              if ((dateFrom ?? '').isNotEmpty) 'date_from': dateFrom,
              if ((dateTo ?? '').isNotEmpty) 'date_to': dateTo,
            },
          )
          as Map,
    );
    return ReportsOverviewEntity.fromJson(data);
  }

  Future<Map<String, dynamic>> fetchMeta() async {
    return Map<String, dynamic>.from(
      await _apiClient.getData('/reports/meta') as Map,
    );
  }

  Future<Map<String, dynamic>> fetchDetailedReport(
    String reportKey, {
    Map<String, dynamic>? filters,
  }) async {
    return Map<String, dynamic>.from(
      await _apiClient.getData(
            '/reports/$reportKey',
            queryParameters: filters ?? const {},
          )
          as Map,
    );
  }
}
