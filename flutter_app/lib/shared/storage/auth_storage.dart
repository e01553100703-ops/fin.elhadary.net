import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../models/entities.dart';

final authStorageProvider = Provider<AuthStorage>((ref) {
  return AuthStorage(const FlutterSecureStorage());
});

class AuthStorage {
  AuthStorage(this._storage);

  final FlutterSecureStorage _storage;
  String? _cachedToken;
  String? _cachedLoginCode;
  String? _cachedLoginUsername;
  AppUser? _cachedUser;

  static const _tokenKey = 'auth_token';
  static const _loginCodeKey = 'login_code';
  static const _loginUsernameKey = 'login_username';
  static const _userSnapshotKey = 'auth_user_snapshot';

  Future<String?> readToken() async {
    if (_cachedToken != null && _cachedToken!.isNotEmpty) {
      return _cachedToken;
    }

    final token = await _storage.read(key: _tokenKey);
    _cachedToken = token;
    return token;
  }

  Future<void> saveToken(String token) async {
    _cachedToken = token;
    await _storage.write(key: _tokenKey, value: token);
  }

  Future<void> saveLoginHints({
    required String code,
    required String username,
  }) async {
    _cachedLoginCode = code;
    _cachedLoginUsername = username;
    await _storage.write(key: _loginCodeKey, value: code);
    await _storage.write(key: _loginUsernameKey, value: username);
  }

  Future<void> saveUser(AppUser user) async {
    _cachedUser = user;
    await _storage.write(
      key: _userSnapshotKey,
      value: jsonEncode({
        'id': user.id,
        'username': user.username,
        'full_name': user.fullName,
        'role': user.role,
        'permissions': user.permissions,
      }),
    );
  }

  Future<AppUser?> readUser() async {
    if (_cachedUser != null) {
      return _cachedUser;
    }

    final raw = await _storage.read(key: _userSnapshotKey);
    if (raw == null || raw.isEmpty) {
      return null;
    }

    try {
      final json = jsonDecode(raw);
      if (json is Map<String, dynamic>) {
        _cachedUser = AppUser.fromJson(json);
        return _cachedUser;
      }
      if (json is Map) {
        _cachedUser = AppUser.fromJson(Map<String, dynamic>.from(json));
        return _cachedUser;
      }
    } catch (_) {}

    return null;
  }

  Future<(String?, String?)> readLoginHints() async {
    final code = _cachedLoginCode ?? await _storage.read(key: _loginCodeKey);
    final username =
        _cachedLoginUsername ?? await _storage.read(key: _loginUsernameKey);
    _cachedLoginCode = code;
    _cachedLoginUsername = username;
    return (code, username);
  }

  Future<void> clear() async {
    _cachedToken = null;
    _cachedUser = null;
    await _storage.delete(key: _tokenKey);
    await _storage.delete(key: _userSnapshotKey);
  }
}
