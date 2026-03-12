import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../shared/models/entities.dart';
import '../../shared/network/api_client.dart';
import '../../shared/storage/auth_storage.dart';
import 'auth_repository.dart';

final authControllerProvider = NotifierProvider<AuthController, AuthState>(
  AuthController.new,
);

enum SessionStatus { initializing, authenticated, unauthenticated, submitting }

class AuthState {
  const AuthState({
    required this.status,
    this.user,
    this.token,
    this.error,
    this.offlineMode = false,
  });

  final SessionStatus status;
  final AppUser? user;
  final String? token;
  final String? error;
  final bool offlineMode;

  AuthState copyWith({
    SessionStatus? status,
    AppUser? user,
    String? token,
    String? error,
    bool clearUser = false,
    bool clearToken = false,
    bool? offlineMode,
  }) {
    return AuthState(
      status: status ?? this.status,
      user: clearUser ? null : (user ?? this.user),
      token: clearToken ? null : (token ?? this.token),
      error: error,
      offlineMode: offlineMode ?? this.offlineMode,
    );
  }
}

class AuthController extends Notifier<AuthState> {
  bool _restored = false;

  AuthRepository get _repository => ref.read(authRepositoryProvider);
  AuthStorage get _storage => ref.read(authStorageProvider);

  @override
  AuthState build() {
    if (!_restored) {
      Future.microtask(restoreSession);
    }
    return const AuthState(status: SessionStatus.initializing);
  }

  Future<void> restoreSession() async {
    if (_restored) {
      return;
    }
    _restored = true;
    state = state.copyWith(status: SessionStatus.initializing, error: null);

    final storedToken = await _storage.readToken();
    if (storedToken == null || storedToken.isEmpty) {
      state = const AuthState(status: SessionStatus.unauthenticated);
      return;
    }

    state = state.copyWith(token: storedToken);

    try {
      final user = await _repository.me();
      await _storage.saveUser(user);
      state = AuthState(
        status: SessionStatus.authenticated,
        user: user,
        token: storedToken,
      );
    } on ApiException catch (error) {
      if (error.isNetworkError) {
        final cachedUser = await _storage.readUser();
        if (cachedUser != null) {
          state = AuthState(
            status: SessionStatus.authenticated,
            user: cachedUser,
            token: storedToken,
            offlineMode: true,
          );
          return;
        }
      }
      await _storage.clear();
      state = const AuthState(status: SessionStatus.unauthenticated);
    }
  }

  Future<bool> login(String code, String username, String password) async {
    state = state.copyWith(status: SessionStatus.submitting, error: null);

    try {
      final result = await _repository.login(
        code: code,
        username: username,
        password: password,
      );
      await _storage.saveLoginHints(code: code, username: username);
      await _storage.saveToken(result.$1);
      await _storage.saveUser(result.$2);
      state = AuthState(
        status: SessionStatus.authenticated,
        user: result.$2,
        token: result.$1,
        offlineMode: false,
      );
      return true;
    } on ApiException catch (error) {
      state = AuthState(
        status: SessionStatus.unauthenticated,
        error: error.message,
      );
      return false;
    }
  }

  Future<void> logout() async {
    try {
      await _repository.logout();
    } catch (_) {}
    await _storage.clear();
    state = const AuthState(status: SessionStatus.unauthenticated);
  }
}
