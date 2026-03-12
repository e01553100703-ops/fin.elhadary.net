import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';

final settingsRepositoryProvider = Provider<SettingsRepository>((ref) {
  return SettingsRepository(ref.watch(apiClientProvider));
});

class SettingsRepository {
  const SettingsRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<SettingsOverviewEntity> fetchOverview() async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/settings') as Map,
    );
    return SettingsOverviewEntity.fromJson(data);
  }

  Future<List<ManagedUserEntity>> fetchUsers() async {
    final data =
        (await _apiClient.getData('/settings/users') as List?) ?? const [];
    return data
        .map(
          (item) => ManagedUserEntity.fromJson(
            Map<String, dynamic>.from(item as Map),
          ),
        )
        .toList();
  }

  Future<ManagedUserEntity> fetchUser(int id) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/settings/users/$id') as Map,
    );
    return ManagedUserEntity.fromJson(data);
  }

  Future<void> changePassword({
    required String newPassword,
    required String confirmPassword,
  }) async {
    await _apiClient.postData('/settings/password', {
      'new_password': newPassword,
      'confirm_password': confirmPassword,
    });
  }

  Future<PrintingSettingsEntity> updatePrinting(
    Map<String, dynamic> body,
  ) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/settings/printing', body) as Map,
    );
    return PrintingSettingsEntity.fromJson(data);
  }

  Future<ManagedUserEntity> createUser(Map<String, dynamic> body) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/settings/users', body) as Map,
    );
    return ManagedUserEntity.fromJson(data);
  }

  Future<ManagedUserEntity> updateUser(
    int id,
    Map<String, dynamic> body,
  ) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.putData('/settings/users/$id', body) as Map,
    );
    return ManagedUserEntity.fromJson(data);
  }

  Future<ManagedUserEntity> updatePermissions(
    int id,
    List<String> permissions,
  ) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/settings/users/$id/permissions', {
            'permissions': permissions,
          })
          as Map,
    );
    return ManagedUserEntity.fromJson(data);
  }

  Future<ManagedUserEntity> resetUserPassword({
    required int id,
    required String newPassword,
    required String confirmPassword,
  }) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/settings/users/$id/password', {
            'new_password': newPassword,
            'confirm_password': confirmPassword,
          })
          as Map,
    );
    return ManagedUserEntity.fromJson(data);
  }

  Future<void> deleteUser(int id) async {
    await _apiClient.deleteData('/settings/users/$id');
  }

  Future<MaintenanceOverviewEntity> fetchMaintenance() async {
    final data = Map<String, dynamic>.from(
      await _apiClient.getData('/settings/maintenance') as Map,
    );
    return MaintenanceOverviewEntity.fromJson(data);
  }

  Future<BackupExportEntity> exportBackup() async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/settings/backup/export', const {}) as Map,
    );
    return BackupExportEntity.fromJson(data);
  }

  Future<MaintenanceOverviewEntity> restoreBackup(String sql) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/settings/backup/restore', {'sql': sql})
          as Map,
    );
    return MaintenanceOverviewEntity.fromJson(data);
  }

  Future<MaintenanceOverviewEntity> resetData(String adminPassword) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/settings/reset-data', {
            'admin_password': adminPassword,
          })
          as Map,
    );
    return MaintenanceOverviewEntity.fromJson(data);
  }
}
