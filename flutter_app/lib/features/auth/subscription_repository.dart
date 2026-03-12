import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';

final subscriptionRepositoryProvider = Provider<SubscriptionRepository>((ref) {
  return SubscriptionRepository(ref.watch(apiClientProvider));
});

class SubscriptionRepository {
  const SubscriptionRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<SubscriptionOverviewEntity?> fetchSubscription() async {
    final data = await _apiClient.getData('/subscription');
    if (data is Map) {
      return SubscriptionOverviewEntity.fromJson(
        Map<String, dynamic>.from(data),
      );
    }
    return null;
  }
}
