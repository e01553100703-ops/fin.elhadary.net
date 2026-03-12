import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';
import '../../shared/offline/offline_store.dart';

final cashRepositoryProvider = Provider<CashRepository>((ref) {
  return CashRepository(
    ref.watch(apiClientProvider),
    ref.watch(offlineStoreProvider),
  );
});

class CashRepository {
  const CashRepository(this._apiClient, this._offlineStore);

  final ApiClient _apiClient;
  final OfflineStore _offlineStore;

  Future<List<CashAccountEntity>> fetchAccounts() async {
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

  Future<CashAccountDetailsEntity> fetchAccountDetails(
    int accountId, {
    String dateFrom = '',
    String dateTo = '',
    String search = '',
    String category = '',
    int limit = 60,
  }) async {
    try {
      final data = Map<String, dynamic>.from(
        await _apiClient.getData(
              '/cash-accounts/$accountId',
              queryParameters: {
                'date_from': dateFrom,
                'date_to': dateTo,
                'search': search,
                'category': category,
                'limit': limit,
              },
            )
            as Map,
      );

      return CashAccountDetailsEntity.fromJson(data);
    } on ApiException catch (error) {
      if (!error.isNetworkError) {
        rethrow;
      }

      final accounts = await _offlineStore.readCashAccounts();
      for (final account in accounts) {
        if (account.id == accountId) {
          return CashAccountDetailsEntity(
            account: account,
            summary: CashAccountSummaryEntity(
              transactionsCount: 0,
              totalIn: account.transactionsTotal > 0
                  ? account.transactionsTotal
                  : 0,
              totalOut: account.transactionsTotal < 0
                  ? account.transactionsTotal.abs()
                  : 0,
              netTransactions: account.transactionsTotal,
            ),
            filters: CashAccountFiltersEntity(
              dateFrom: dateFrom,
              dateTo: dateTo,
              search: search,
              category: category,
              limit: limit,
            ),
            transactions: const [],
          );
        }
      }
      rethrow;
    }
  }

  Future<CashAccountEntity> createAccount({
    required String name,
    required double openingBalance,
    int? managerId,
  }) async {
    final body = <String, dynamic>{
      'name': name,
      'opening_balance': openingBalance,
    };
    if (managerId != null) {
      body['manager_id'] = managerId;
    }

    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/cash-accounts', body) as Map,
    );

    return CashAccountEntity.fromJson(data);
  }

  Future<CashTransactionEntity> createTransaction({
    required int accountId,
    required String type,
    required double amount,
    String description = '',
  }) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/cash-transactions', {
            'account_id': accountId,
            'type': type,
            'amount': amount,
            'description': description,
          })
          as Map,
    );

    return CashTransactionEntity.fromJson(data);
  }

  Future<CashTransactionEntity> createTransactionFromPayload(
    Map<String, dynamic> body,
  ) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/cash-transactions', body) as Map,
    );

    return CashTransactionEntity.fromJson(data);
  }

  Future<void> transferFunds({
    required int fromAccountId,
    required int toAccountId,
    required double amount,
    String description = '',
  }) async {
    await _apiClient.postData('/cash-transfers', {
      'from_account_id': fromAccountId,
      'to_account_id': toAccountId,
      'amount': amount,
      'description': description,
    });
  }

  Future<void> transferFundsFromPayload(Map<String, dynamic> body) async {
    await _apiClient.postData('/cash-transfers', body);
  }

  Future<void> deleteAccount(int accountId) async {
    await _apiClient.deleteData('/cash-accounts/$accountId');
  }
}
