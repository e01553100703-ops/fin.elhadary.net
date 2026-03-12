import 'dart:async';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../features/auth/auth_controller.dart';
import '../../features/clients/clients_repository.dart';
import '../../features/dashboard/dashboard_repository.dart';
import '../../features/expenses/expenses_repository.dart';
import '../../features/products/products_repository.dart';
import '../../features/purchases/purchases_repository.dart';
import '../../features/cash/cash_repository.dart';
import '../../features/sales/sales_repository.dart';
import '../network/api_client.dart';
import '../offline/offline_models.dart';
import '../offline/offline_store.dart';

final syncControllerProvider =
    NotifierProvider<SyncController, OfflineSyncState>(SyncController.new);

class SyncController extends Notifier<OfflineSyncState> {
  StreamSubscription<List<ConnectivityResult>>? _connectivitySubscription;
  bool _initialized = false;

  OfflineStore get _store => ref.read(offlineStoreProvider);

  @override
  OfflineSyncState build() {
    ref.onDispose(() => _connectivitySubscription?.cancel());

    if (!_initialized) {
      _initialized = true;
      Future.microtask(_initialize);
      ref.listen<AuthState>(authControllerProvider, (_, next) {
        if (next.status == SessionStatus.authenticated) {
          Future.microtask(() async {
            await cacheReferenceData();
            await syncNow();
          });
        }
      });
    }

    return const OfflineSyncState(syncing: false, operations: []);
  }

  Future<void> _initialize() async {
    await refreshQueue();
    _connectivitySubscription = Connectivity().onConnectivityChanged.listen((
      _,
    ) {
      Future.microtask(syncNow);
    });

    final auth = ref.read(authControllerProvider);
    if (auth.status == SessionStatus.authenticated) {
      await cacheReferenceData();
      await syncNow();
    }
  }

  Future<void> refreshQueue() async {
    final drafts = await _store.readQueuedOperations();
    state = state.copyWith(operations: drafts);
  }

  Future<void> queueSale(Map<String, dynamic> payload) async {
    final now = DateTime.now().toIso8601String();
    final draft = QueuedSyncOperation.sale(
      localId: _store.generateLocalId(),
      payload: {...payload, 'client_generated_id': _store.generateLocalId()},
      createdAt: now,
    );
    await _store.saveQueuedOperation(draft);
    await refreshQueue();
    state = state.copyWith(
      lastMessage: 'تم حفظ فاتورة البيع محليًا وسيتم رفعها عند عودة الاتصال.',
    );
  }

  Future<void> queuePurchase(Map<String, dynamic> payload) async {
    final now = DateTime.now().toIso8601String();
    final draft = QueuedSyncOperation.purchase(
      localId: _store.generateLocalId(),
      payload: {...payload, 'client_generated_id': _store.generateLocalId()},
      createdAt: now,
    );
    await _store.saveQueuedOperation(draft);
    await refreshQueue();
    state = state.copyWith(
      lastMessage: 'تم حفظ فاتورة الشراء محليًا وسيتم رفعها عند عودة الاتصال.',
    );
  }

  Future<void> queueExpense(Map<String, dynamic> payload) async {
    final now = DateTime.now().toIso8601String();
    final draft = QueuedSyncOperation.expense(
      localId: _store.generateLocalId(),
      payload: {...payload, 'client_generated_id': _store.generateLocalId()},
      createdAt: now,
    );
    await _store.saveQueuedOperation(draft);
    await refreshQueue();
    state = state.copyWith(
      lastMessage: 'تم حفظ المصروف محليًا وسيتم رفعه عند عودة الاتصال.',
    );
  }

  Future<void> queueCashTransaction(Map<String, dynamic> payload) async {
    final now = DateTime.now().toIso8601String();
    final draft = QueuedSyncOperation.cashTransaction(
      localId: _store.generateLocalId(),
      payload: {...payload, 'client_generated_id': _store.generateLocalId()},
      createdAt: now,
    );
    await _store.saveQueuedOperation(draft);
    await refreshQueue();
    state = state.copyWith(
      lastMessage: 'تم حفظ الحركة النقدية محليًا وسيتم رفعها عند عودة الاتصال.',
    );
  }

  Future<void> queueCashTransfer(Map<String, dynamic> payload) async {
    final now = DateTime.now().toIso8601String();
    final draft = QueuedSyncOperation.cashTransfer(
      localId: _store.generateLocalId(),
      payload: {...payload, 'client_generated_id': _store.generateLocalId()},
      createdAt: now,
    );
    await _store.saveQueuedOperation(draft);
    await refreshQueue();
    state = state.copyWith(
      lastMessage: 'تم حفظ التحويل محليًا وسيتم رفعه عند عودة الاتصال.',
    );
  }

  Future<void> retryOperation(String localId) async {
    final queue = await _store.readQueuedOperations();
    final index = queue.indexWhere((item) => item.localId == localId);
    if (index == -1) {
      return;
    }

    final operation = queue[index];
    await _store.saveQueuedOperation(
      operation.copyWith(
        status: 'queued',
        updatedAt: DateTime.now().toIso8601String(),
        clearLastError: true,
      ),
    );
    await refreshQueue();
    state = state.copyWith(lastMessage: 'تمت إعادة جدولة العملية للمزامنة.');
    await syncNow();
  }

  Future<void> retryConflicts() async {
    final queue = await _store.readQueuedOperations();
    for (final operation in queue.where((item) => item.isConflict)) {
      await _store.saveQueuedOperation(
        operation.copyWith(
          status: 'queued',
          updatedAt: DateTime.now().toIso8601String(),
          clearLastError: true,
        ),
      );
    }
    await refreshQueue();
    state = state.copyWith(
      lastMessage: 'تم تجهيز العمليات المتعارضة لمحاولة جديدة.',
    );
    await syncNow();
  }

  Future<void> discardOperation(String localId) async {
    await _store.removeQueuedOperation(localId);
    await refreshQueue();
    state = state.copyWith(
      lastMessage: 'تم حذف العملية المحلية من قائمة المزامنة.',
    );
  }

  Future<void> cacheReferenceData() async {
    final auth = ref.read(authControllerProvider);
    if (auth.status != SessionStatus.authenticated) {
      return;
    }

    try {
      await Future.wait([
        ref.read(clientsRepositoryProvider).fetchClients(),
        ref.read(productsRepositoryProvider).fetchProducts(),
        ref.read(salesRepositoryProvider).fetchCashAccounts(),
        ref.read(cashRepositoryProvider).fetchAccounts(),
        ref.read(dashboardRepositoryProvider).fetchDashboard(),
      ]);
    } catch (_) {}
  }

  Future<void> syncNow() async {
    if (state.syncing) {
      return;
    }

    final auth = ref.read(authControllerProvider);
    if (auth.status != SessionStatus.authenticated) {
      return;
    }

    final queue = await _store.readQueuedOperations();
    if (queue.isEmpty) {
      state = state.copyWith(lastSyncAt: DateTime.now().toIso8601String());
      return;
    }

    state = state.copyWith(
      syncing: true,
      operations: queue,
      clearLastMessage: true,
    );

    final salesRepository = ref.read(salesRepositoryProvider);
    final purchasesRepository = ref.read(purchasesRepositoryProvider);
    final expensesRepository = ref.read(expensesRepositoryProvider);
    final cashRepository = ref.read(cashRepositoryProvider);
    var networkBroken = false;

    for (final draft in queue) {
      if (draft.isConflict || networkBroken) {
        continue;
      }

      final syncingDraft = draft.copyWith(
        status: 'syncing',
        attempts: draft.attempts + 1,
        updatedAt: DateTime.now().toIso8601String(),
      );
      await _store.saveQueuedOperation(syncingDraft);

      try {
        switch (syncingDraft.kind) {
          case 'sale':
            await salesRepository.createSale(syncingDraft.payload);
            break;
          case 'purchase':
            await purchasesRepository.createPurchase(syncingDraft.payload);
            break;
          case 'expense':
            await expensesRepository.createExpense(syncingDraft.payload);
            break;
          case 'cash_transaction':
            await cashRepository.createTransactionFromPayload(
              syncingDraft.payload,
            );
            break;
          case 'cash_transfer':
            await cashRepository.transferFundsFromPayload(syncingDraft.payload);
            break;
        }
        await _store.removeQueuedOperation(syncingDraft.localId);
      } on ApiException catch (error) {
        if (error.isNetworkError) {
          networkBroken = true;
          await _store.saveQueuedOperation(
            draft.copyWith(
              status: 'queued',
              attempts: syncingDraft.attempts,
              updatedAt: DateTime.now().toIso8601String(),
              lastError: 'تعذر رفع الفاتورة الآن. سيعاد المحاولة تلقائيًا.',
            ),
          );
          continue;
        }

        final isConflict = error.statusCode == 409 || error.statusCode == 422;
        await _store.saveQueuedOperation(
          draft.copyWith(
            status: isConflict ? 'conflict' : 'queued',
            attempts: syncingDraft.attempts,
            updatedAt: DateTime.now().toIso8601String(),
            lastError: error.message,
          ),
        );
      } catch (_) {
        networkBroken = true;
        await _store.saveQueuedOperation(
          draft.copyWith(
            status: 'queued',
            attempts: syncingDraft.attempts,
            updatedAt: DateTime.now().toIso8601String(),
            lastError: 'حدث خطأ غير متوقع أثناء المزامنة.',
          ),
        );
      }
    }

    await refreshQueue();
    await cacheReferenceData();

    state = state.copyWith(
      syncing: false,
      lastSyncAt: DateTime.now().toIso8601String(),
      lastMessage: state.operations.any((item) => item.isConflict)
          ? 'هناك عمليات تحتاج مراجعة بسبب تعارض أثناء المزامنة.'
          : (networkBroken
                ? 'سيعاد استكمال المزامنة عند استقرار الاتصال.'
                : 'تمت المزامنة بنجاح.'),
    );
  }
}
