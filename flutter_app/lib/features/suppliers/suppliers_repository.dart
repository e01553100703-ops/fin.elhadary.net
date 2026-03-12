import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';

final suppliersRepositoryProvider = Provider<SuppliersRepository>((ref) {
  return SuppliersRepository(ref.watch(apiClientProvider));
});

class SuppliersRepository {
  const SuppliersRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<PaginatedList<SupplierEntity>> fetchSuppliers({String search = ''}) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/suppliers', queryParameters: {
        'search': search,
        'page': 1,
        'per_page': 100,
      }) as Map,
    );
    final pagination = Map<String, dynamic>.from(data['pagination'] as Map? ?? const {});
    final items = ((data['items'] as List?) ?? const [])
        .map((item) => SupplierEntity.fromJson(Map<String, dynamic>.from(item as Map)))
        .toList();

    return PaginatedList(
      items: items,
      page: (pagination['page'] as num?)?.toInt() ?? 1,
      lastPage: (pagination['last_page'] as num?)?.toInt() ?? 1,
      total: (pagination['total'] as num?)?.toInt() ?? items.length,
    );
  }

  Future<SupplierEntity> fetchSupplier(int id) async {
    final data = Map<String, dynamic>.from(await _apiClient.getData('/suppliers/$id') as Map);
    return SupplierEntity.fromJson(data);
  }

  Future<SupplierEntity> createSupplier(Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(await _apiClient.postData('/suppliers', body) as Map);
    return SupplierEntity.fromJson(data);
  }

  Future<SupplierEntity> updateSupplier(int id, Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(await _apiClient.putData('/suppliers/$id', body) as Map);
    return SupplierEntity.fromJson(data);
  }
}
