import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';

final purchasesRepositoryProvider = Provider<PurchasesRepository>((ref) {
  return PurchasesRepository(ref.watch(apiClientProvider));
});

class PurchasesRepository {
  const PurchasesRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<PaginatedList<PurchaseEntity>> fetchPurchases({
    String search = '',
  }) async {
    try {
      final data = Map<String, dynamic>.from(
        await _apiClient.getData(
              '/purchases',
              queryParameters: {'search': search, 'page': 1, 'per_page': 100},
            )
            as Map,
      );
      final pagination = Map<String, dynamic>.from(
        data['pagination'] as Map? ?? const {},
      );
      final items = ((data['items'] as List?) ?? const [])
          .map(
            (item) =>
                PurchaseEntity.fromJson(Map<String, dynamic>.from(item as Map)),
          )
          .toList();

      return PaginatedList(
        items: items,
        page: (pagination['page'] as num?)?.toInt() ?? 1,
        lastPage: (pagination['last_page'] as num?)?.toInt() ?? 1,
        total: (pagination['total'] as num?)?.toInt() ?? items.length,
      );
    } on ApiException catch (error) {
      if (!error.isNetworkError) {
        rethrow;
      }
      return const PaginatedList(items: [], page: 1, lastPage: 1, total: 0);
    }
  }

  Future<PurchaseEntity> fetchPurchase(int id) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/purchases/$id') as Map,
    );
    return PurchaseEntity.fromJson(data);
  }

  Future<InvoicePrintEntity> fetchPurchasePrint(int id) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/purchases/$id/print') as Map,
    );
    return InvoicePrintEntity.fromJson(data);
  }

  Future<PurchaseEntity> createPurchase(Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/purchases', body) as Map,
    );
    return PurchaseEntity.fromJson(data);
  }

  Future<PurchaseEntity> updatePurchase(int id, Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.putData('/purchases/$id', body) as Map,
    );
    return PurchaseEntity.fromJson(data);
  }
}
