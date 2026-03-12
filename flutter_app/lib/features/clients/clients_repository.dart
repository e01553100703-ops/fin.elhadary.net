import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';
import '../../shared/offline/offline_store.dart';

final clientsRepositoryProvider = Provider<ClientsRepository>((ref) {
  return ClientsRepository(
    ref.watch(apiClientProvider),
    ref.watch(offlineStoreProvider),
  );
});

class ClientsRepository {
  const ClientsRepository(this._apiClient, this._offlineStore);

  final ApiClient _apiClient;
  final OfflineStore _offlineStore;

  Future<PaginatedList<ClientEntity>> fetchClients({String search = ''}) async {
    try {
      final data = Map<String, dynamic>.from(
        await _apiClient.getData(
              '/clients',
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
                ClientEntity.fromJson(Map<String, dynamic>.from(item as Map)),
          )
          .toList();

      if (search.trim().isEmpty) {
        await _offlineStore.saveClients(items);
      }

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

      final items = await _offlineStore.readClients(search: search);
      return PaginatedList(
        items: items,
        page: 1,
        lastPage: 1,
        total: items.length,
      );
    }
  }

  Future<ClientEntity> fetchClient(int id) async {
    try {
      final data = Map<String, dynamic>.from(
        await _apiClient.getData('/clients/$id') as Map,
      );
      return ClientEntity.fromJson(data);
    } on ApiException catch (error) {
      if (!error.isNetworkError) {
        rethrow;
      }

      final items = await _offlineStore.readClients();
      for (final item in items) {
        if (item.id == id) {
          return item;
        }
      }
      rethrow;
    }
  }

  Future<ClientEntity> createClient(Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/clients', body) as Map,
    );
    return ClientEntity.fromJson(data);
  }

  Future<ClientEntity> updateClient(int id, Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.putData('/clients/$id', body) as Map,
    );
    return ClientEntity.fromJson(data);
  }
}
