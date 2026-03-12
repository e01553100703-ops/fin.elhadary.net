import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';
import '../../shared/offline/offline_store.dart';

final dashboardRepositoryProvider = Provider<DashboardRepository>((ref) {
  return DashboardRepository(
    ref.watch(apiClientProvider),
    ref.watch(offlineStoreProvider),
  );
});

class DashboardRepository {
  const DashboardRepository(this._apiClient, this._offlineStore);

  final ApiClient _apiClient;
  final OfflineStore _offlineStore;

  Future<DashboardData> fetchDashboard() async {
    try {
      final data = Map<String, dynamic>.from(
        await _apiClient.getData('/dashboard') as Map,
      );
      final dashboard = DashboardData.fromJson(data);
      await _offlineStore.saveDashboard(dashboard);
      return dashboard;
    } on ApiException catch (error) {
      if (!error.isNetworkError) {
        rethrow;
      }

      final cached = await _offlineStore.readDashboard();
      if (cached != null) {
        return cached;
      }
      rethrow;
    }
  }
}
