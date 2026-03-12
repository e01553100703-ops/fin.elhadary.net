import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';
import '../../shared/offline/offline_store.dart';

final salesRepositoryProvider = Provider<SalesRepository>((ref) {
  return SalesRepository(
    ref.watch(apiClientProvider),
    ref.watch(offlineStoreProvider),
  );
});

class SalesRepository {
  const SalesRepository(this._apiClient, this._offlineStore);

  final ApiClient _apiClient;
  final OfflineStore _offlineStore;

  Future<PaginatedList<SaleEntity>> fetchSales({String search = ''}) async {
    try {
      final data = Map<String, dynamic>.from(
        await _apiClient.getData(
              '/sales',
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
                SaleEntity.fromJson(Map<String, dynamic>.from(item as Map)),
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

  Future<SaleEntity> fetchSale(int id) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/sales/$id') as Map,
    );
    return SaleEntity.fromJson(data);
  }

  Future<InvoicePrintEntity> fetchSalePrint(int id) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/sales/$id/print') as Map,
    );
    return InvoicePrintEntity.fromJson(data);
  }

  Future<SaleEntity> createSale(Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/sales', body) as Map,
    );
    return SaleEntity.fromJson(data);
  }

  Future<SaleEntity> updateSale(int id, Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.putData('/sales/$id', body) as Map,
    );
    return SaleEntity.fromJson(data);
  }

  Future<List<CashAccountEntity>> fetchCashAccounts() async {
    try {
      final data =
          (await _apiClient.getData('/cash-accounts') as List?) ?? const [];
      final items = data
          .map(
            (item) => CashAccountEntity.fromJson(
              Map<String, dynamic>.from(item as Map),
            ),
          )
          .toList();
      await _offlineStore.saveCashAccounts(items);
      return items;
    } on ApiException catch (error) {
      if (!error.isNetworkError) {
        rethrow;
      }
      return _offlineStore.readCashAccounts();
    }
  }
}
