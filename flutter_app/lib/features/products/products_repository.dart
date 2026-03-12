import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';
import '../../shared/offline/offline_store.dart';

final productsRepositoryProvider = Provider<ProductsRepository>((ref) {
  return ProductsRepository(
    ref.watch(apiClientProvider),
    ref.watch(offlineStoreProvider),
  );
});

class ProductsRepository {
  const ProductsRepository(this._apiClient, this._offlineStore);

  final ApiClient _apiClient;
  final OfflineStore _offlineStore;

  Future<PaginatedList<ProductEntity>> fetchProducts({
    String search = '',
  }) async {
    try {
      final data = Map<String, dynamic>.from(
        await _apiClient.getData(
              '/products',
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
                ProductEntity.fromJson(Map<String, dynamic>.from(item as Map)),
          )
          .toList();

      if (search.trim().isEmpty) {
        await _offlineStore.saveProducts(items);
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

      final items = await _offlineStore.readProducts(search: search);
      return PaginatedList(
        items: items,
        page: 1,
        lastPage: 1,
        total: items.length,
      );
    }
  }

  Future<ProductEntity> fetchProduct(int id) async {
    try {
      final data = Map<String, dynamic>.from(
        await _apiClient.getData('/products/$id') as Map,
      );
      return ProductEntity.fromJson(data);
    } on ApiException catch (error) {
      if (!error.isNetworkError) {
        rethrow;
      }

      final items = await _offlineStore.readProducts();
      for (final item in items) {
        if (item.id == id) {
          return item;
        }
      }
      rethrow;
    }
  }

  Future<ProductCodePreviewEntity> fetchBarcodePreview(int id) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/products/$id/barcode') as Map,
    );
    return ProductCodePreviewEntity.fromJson(data);
  }

  Future<ProductCodePreviewEntity> fetchQrPreview(int id) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/products/$id/qr') as Map,
    );
    return ProductCodePreviewEntity.fromJson(data);
  }

  Future<BarcodeLookupEntity> lookupByBarcode(String code) async {
    try {
      final data = Map<String, dynamic>.from(
        await _apiClient.getData(
              '/barcode-lookup',
              queryParameters: {'code': code},
            )
            as Map,
      );
      return BarcodeLookupEntity.fromJson(data);
    } on ApiException catch (error) {
      if (!error.isNetworkError) {
        rethrow;
      }

      final items = await _offlineStore.readProducts();
      for (final item in items) {
        if (item.sku.trim() == code.trim() ||
            item.id.toString() == code.trim()) {
          return BarcodeLookupEntity(barcodeCode: code.trim(), product: item);
        }
      }
      rethrow;
    }
  }

  Future<ProductSerialsResult> fetchSerials({
    required int productId,
    String search = '',
    String status = '',
    int page = 1,
    int perPage = 100,
  }) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData(
            '/products/$productId/serials',
            queryParameters: {
              'search': search,
              'status': status,
              'page': page,
              'per_page': perPage,
            },
          )
          as Map,
    );
    final pagination = Map<String, dynamic>.from(
      data['pagination'] as Map? ?? const {},
    );
    final product = ProductEntity.fromJson(
      Map<String, dynamic>.from(data['product'] as Map? ?? const {}),
    );
    final summary = ProductSerialSummaryEntity.fromJson(
      Map<String, dynamic>.from(data['summary'] as Map? ?? const {}),
    );
    final items = ((data['items'] as List?) ?? const [])
        .map(
          (item) => ProductSerialEntity.fromJson(
            Map<String, dynamic>.from(item as Map),
          ),
        )
        .toList();

    return ProductSerialsResult(
      product: product,
      items: items,
      page: (pagination['page'] as num?)?.toInt() ?? 1,
      lastPage: (pagination['last_page'] as num?)?.toInt() ?? 1,
      total: (pagination['total'] as num?)?.toInt() ?? items.length,
      summary: summary,
    );
  }

  Future<ProductSerialEntity> createSerial({
    required int productId,
    required String code,
  }) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/products/$productId/serials', {'code': code})
          as Map,
    );
    return ProductSerialEntity.fromJson(data);
  }

  Future<ProductSerialEntity> updateSerial({
    required int productId,
    required int serialId,
    required String code,
  }) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.putData('/products/$productId/serials/$serialId', {
            'code': code,
          })
          as Map,
    );
    return ProductSerialEntity.fromJson(data);
  }

  Future<void> deleteSerial({
    required int productId,
    required int serialId,
  }) async {
    await _apiClient.deleteData('/products/$productId/serials/$serialId');
  }
}
