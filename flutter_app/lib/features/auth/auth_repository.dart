import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/config/app_config.dart';
import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';

final authRepositoryProvider = Provider<AuthRepository>((ref) {
  return AuthRepository(ref.watch(apiClientProvider));
});

class AuthRepository {
  const AuthRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<(String, AppUser)> login({
    required String code,
    required String username,
    required String password,
  }) async {
    final data = Map<String, dynamic>.from(
      await _apiClient.postData('/auth/login', {
        'code': code,
        'username': username,
        'password': password,
        'device_name': AppConfig.deviceName,
      }) as Map,
    );

    return (
      data['token']?.toString() ?? '',
      AppUser.fromJson(Map<String, dynamic>.from(data['user'] as Map? ?? const {})),
    );
  }

  Future<AppUser> me() async {
    final data = Map<String, dynamic>.from(await _apiClient.getData('/auth/me') as Map);
    return AppUser.fromJson(data);
  }

  Future<void> logout() async {
    await _apiClient.postData('/auth/logout', const {});
  }
}
