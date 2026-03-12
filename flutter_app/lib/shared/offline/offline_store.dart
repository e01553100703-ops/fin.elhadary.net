import 'dart:convert';
import 'dart:io';
import 'dart:math';
import 'dart:typed_data';

import 'package:cryptography/cryptography.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:path_provider/path_provider.dart';

import '../models/entities.dart';
import '../storage/auth_storage.dart';
import 'offline_models.dart';
import 'offline_serializers.dart';

final offlineStoreProvider = Provider<OfflineStore>((ref) {
  return OfflineStore(
    const FlutterSecureStorage(),
    ref.watch(authStorageProvider),
  );
});

class OfflineStore {
  OfflineStore(this._secureStorage, this._authStorage);

  final FlutterSecureStorage _secureStorage;
  final AuthStorage _authStorage;
  final Cipher _cipher = AesGcm.with256bits();

  Future<void> saveClients(List<ClientEntity> items) async {
    final envelope = await _readEnvelope();
    envelope['clients'] = items.map(clientEntityToJson).toList();
    envelope['clients_synced_at'] = _nowIso();
    await _writeEnvelope(envelope);
  }

  Future<List<ClientEntity>> readClients({String search = ''}) async {
    final envelope = await _readEnvelope();
    final items = ((envelope['clients'] as List?) ?? const [])
        .map(
          (item) =>
              ClientEntity.fromJson(Map<String, dynamic>.from(item as Map)),
        )
        .where(
          (item) => _matchesSearch([item.name, item.phone, item.email], search),
        )
        .toList();
    return items;
  }

  Future<void> saveProducts(List<ProductEntity> items) async {
    final envelope = await _readEnvelope();
    envelope['products'] = items.map(productEntityToJson).toList();
    envelope['products_synced_at'] = _nowIso();
    await _writeEnvelope(envelope);
  }

  Future<List<ProductEntity>> readProducts({String search = ''}) async {
    final envelope = await _readEnvelope();
    final items = ((envelope['products'] as List?) ?? const [])
        .map(
          (item) =>
              ProductEntity.fromJson(Map<String, dynamic>.from(item as Map)),
        )
        .where(
          (item) =>
              _matchesSearch([item.name, item.sku, item.warehouseName], search),
        )
        .toList();
    return items;
  }

  Future<void> saveCashAccounts(List<CashAccountEntity> items) async {
    final envelope = await _readEnvelope();
    envelope['cash_accounts'] = items.map(cashAccountEntityToJson).toList();
    envelope['cash_accounts_synced_at'] = _nowIso();
    await _writeEnvelope(envelope);
  }

  Future<List<CashAccountEntity>> readCashAccounts() async {
    final envelope = await _readEnvelope();
    return ((envelope['cash_accounts'] as List?) ?? const [])
        .map(
          (item) => CashAccountEntity.fromJson(
            Map<String, dynamic>.from(item as Map),
          ),
        )
        .toList();
  }

  Future<void> saveDashboard(DashboardData item) async {
    final envelope = await _readEnvelope();
    envelope['dashboard'] = dashboardDataToJson(item);
    envelope['dashboard_synced_at'] = _nowIso();
    await _writeEnvelope(envelope);
  }

  Future<DashboardData?> readDashboard() async {
    final envelope = await _readEnvelope();
    final map = envelope['dashboard'];
    if (map is Map<String, dynamic>) {
      return DashboardData.fromJson(map);
    }
    if (map is Map) {
      return DashboardData.fromJson(Map<String, dynamic>.from(map));
    }
    return null;
  }

  Future<void> saveQueuedOperation(QueuedSyncOperation item) async {
    final envelope = await _readEnvelope();
    final drafts = _readQueuedOperationsFromEnvelope(envelope);
    drafts.removeWhere((draft) => draft.localId == item.localId);
    drafts.add(item);
    envelope['queued_operations'] = drafts
        .map((draft) => draft.toJson())
        .toList();
    await _writeEnvelope(envelope);
  }

  Future<void> removeQueuedOperation(String localId) async {
    final envelope = await _readEnvelope();
    final drafts = _readQueuedOperationsFromEnvelope(envelope)
      ..removeWhere((draft) => draft.localId == localId);
    envelope['queued_operations'] = drafts
        .map((draft) => draft.toJson())
        .toList();
    await _writeEnvelope(envelope);
  }

  Future<List<QueuedSyncOperation>> readQueuedOperations() async {
    final envelope = await _readEnvelope();
    final drafts = _readQueuedOperationsFromEnvelope(envelope);
    drafts.sort((a, b) => a.createdAt.compareTo(b.createdAt));
    return drafts;
  }

  String generateLocalId() {
    final random = Random.secure();
    final buffer = StringBuffer(DateTime.now().microsecondsSinceEpoch);
    for (var i = 0; i < 8; i++) {
      buffer.write(random.nextInt(10));
    }
    return buffer.toString();
  }

  List<QueuedSyncOperation> _readQueuedOperationsFromEnvelope(
    Map<String, dynamic> envelope,
  ) {
    return ((envelope['queued_operations'] as List?) ?? const [])
        .map(
          (item) => QueuedSyncOperation.fromJson(
            Map<String, dynamic>.from(item as Map),
          ),
        )
        .toList();
  }

  Future<Map<String, dynamic>> _readEnvelope() async {
    final file = await _resolveFile();
    if (!await file.exists()) {
      return <String, dynamic>{};
    }

    try {
      final raw = await file.readAsString();
      if (raw.trim().isEmpty) {
        return <String, dynamic>{};
      }

      final encoded = jsonDecode(raw);
      if (encoded is! Map) {
        return <String, dynamic>{};
      }

      final cipherText = base64Decode(encoded['cipher_text']?.toString() ?? '');
      final nonce = base64Decode(encoded['nonce']?.toString() ?? '');
      final macBytes = base64Decode(encoded['mac']?.toString() ?? '');
      final key = await _readOrCreateKey();
      final clear = await _cipher.decrypt(
        SecretBox(cipherText, nonce: nonce, mac: Mac(macBytes)),
        secretKey: SecretKey(key),
      );
      final decoded = jsonDecode(utf8.decode(clear));
      if (decoded is Map<String, dynamic>) {
        return decoded;
      }
      if (decoded is Map) {
        return Map<String, dynamic>.from(decoded);
      }
    } catch (_) {}

    return <String, dynamic>{};
  }

  Future<void> _writeEnvelope(Map<String, dynamic> envelope) async {
    final file = await _resolveFile();
    final key = await _readOrCreateKey();
    final nonce = _randomBytes(12);
    final clearText = utf8.encode(jsonEncode(envelope));
    final box = await _cipher.encrypt(
      clearText,
      secretKey: SecretKey(key),
      nonce: nonce,
    );
    await file.writeAsString(
      jsonEncode({
        'nonce': base64Encode(box.nonce),
        'cipher_text': base64Encode(box.cipherText),
        'mac': base64Encode(box.mac.bytes),
      }),
      flush: true,
    );
  }

  Future<File> _resolveFile() async {
    final directory = await getApplicationDocumentsDirectory();
    final namespace = await _resolveNamespace();
    return File('${directory.path}/fin_offline_$namespace.enc');
  }

  Future<String> _resolveNamespace() async {
    final (code, _) = await _authStorage.readLoginHints();
    final normalized = (code ?? 'default').trim();
    return normalized.isEmpty ? 'default' : normalized;
  }

  Future<Uint8List> _readOrCreateKey() async {
    final namespace = await _resolveNamespace();
    final keyName = 'offline_store_key_$namespace';
    final existing = await _secureStorage.read(key: keyName);
    if (existing != null && existing.isNotEmpty) {
      return Uint8List.fromList(base64Decode(existing));
    }

    final key = _randomBytes(32);
    await _secureStorage.write(key: keyName, value: base64Encode(key));
    return Uint8List.fromList(key);
  }

  List<int> _randomBytes(int length) {
    final random = Random.secure();
    return List<int>.generate(length, (_) => random.nextInt(256));
  }

  bool _matchesSearch(List<String> fields, String search) {
    final query = search.trim().toLowerCase();
    if (query.isEmpty) {
      return true;
    }
    return fields.any((field) => field.toLowerCase().contains(query));
  }

  String _nowIso() => DateTime.now().toIso8601String();
}
