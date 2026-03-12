import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:package_info_plus/package_info_plus.dart';

import '../config/app_config.dart';
import '../storage/auth_storage.dart';

final dioProvider = Provider<Dio>((ref) {
  final storage = ref.watch(authStorageProvider);
  final dio = Dio(
    BaseOptions(
      baseUrl: AppConfig.apiBaseUrl,
      connectTimeout: const Duration(seconds: 20),
      receiveTimeout: const Duration(seconds: 20),
      sendTimeout: const Duration(seconds: 20),
      headers: const {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
      },
    ),
  );

  dio.interceptors.add(
    InterceptorsWrapper(
      onRequest: (options, handler) async {
        final token = await storage.readToken();
        if (token != null && token.isNotEmpty) {
          options.headers['Authorization'] = 'Bearer $token';
        }

        final appHeaders = await _AppRequestMeta.headers();
        options.headers.addAll(appHeaders);

        handler.next(options);
      },
    ),
  );

  return dio;
});

final apiClientProvider = Provider<ApiClient>((ref) {
  return ApiClient(ref.watch(dioProvider));
});

class ApiClient {
  ApiClient(this._dio);

  final Dio _dio;

  Future<dynamic> getData(
    String path, {
    Map<String, dynamic>? queryParameters,
  }) async {
    try {
      final response = await _dio.get<Map<String, dynamic>>(
        path,
        queryParameters: queryParameters,
      );
      return _extractData(response.data);
    } on DioException catch (error) {
      throw ApiException.fromDio(error);
    }
  }

  Future<dynamic> postData(String path, Map<String, dynamic> body) async {
    try {
      final response = await _dio.post<Map<String, dynamic>>(path, data: body);
      return _extractData(response.data);
    } on DioException catch (error) {
      throw ApiException.fromDio(error);
    }
  }

  Future<dynamic> putData(String path, Map<String, dynamic> body) async {
    try {
      final response = await _dio.put<Map<String, dynamic>>(path, data: body);
      return _extractData(response.data);
    } on DioException catch (error) {
      throw ApiException.fromDio(error);
    }
  }

  Future<dynamic> deleteData(String path) async {
    try {
      final response = await _dio.delete<Map<String, dynamic>>(path);
      return _extractData(response.data);
    } on DioException catch (error) {
      throw ApiException.fromDio(error);
    }
  }

  dynamic _extractData(Map<String, dynamic>? payload) {
    final map = payload ?? const <String, dynamic>{};
    final success = map['success'] == true;
    if (!success) {
      throw ApiException(
        message: map['message']?.toString() ?? 'حدث خطأ غير متوقع.',
        statusCode: 422,
      );
    }
    return map['data'];
  }
}

class _AppRequestMeta {
  static Future<Map<String, String>>? _cached;

  static Future<Map<String, String>> headers() {
    _cached ??= _load();
    return _cached!;
  }

  static Future<Map<String, String>> _load() async {
    final info = await PackageInfo.fromPlatform();
    return {
      'X-App-Version': info.version.trim(),
      'X-App-Build': info.buildNumber.trim(),
      'X-App-Platform': _platformKey(),
    };
  }

  static String _platformKey() {
    switch (defaultTargetPlatform) {
      case TargetPlatform.android:
        return 'android';
      case TargetPlatform.iOS:
        return 'ios';
      case TargetPlatform.windows:
        return 'windows';
      case TargetPlatform.linux:
        return 'linux';
      case TargetPlatform.macOS:
        return 'macos';
      case TargetPlatform.fuchsia:
        return 'android';
    }
  }
}

class ApiException implements Exception {
  const ApiException({
    required this.message,
    this.statusCode,
    this.isNetworkError = false,
    this.isRouteMissing = false,
  });

  final String message;
  final int? statusCode;
  final bool isNetworkError;
  final bool isRouteMissing;

  factory ApiException.fromDio(DioException error) {
    final payload = error.response?.data;
    if (payload is Map<String, dynamic>) {
      final routeMissing =
          error.response?.statusCode == 404 &&
          payload['message']?.toString() == 'المسار المطلوب غير موجود.';
      return ApiException(
        message: routeMissing
            ? 'هذه الميزة غير مفعلة على الخادم الحالي. حدّث مجلد mobile-api على السيرفر ليطابق نسخة التطبيق.'
            : payload['message']?.toString() ?? 'فشل الاتصال بالخادم.',
        statusCode: error.response?.statusCode,
        isNetworkError: false,
        isRouteMissing: routeMissing,
      );
    }

    final isNetworkError =
        error.type == DioExceptionType.connectionError ||
        error.type == DioExceptionType.connectionTimeout ||
        error.type == DioExceptionType.receiveTimeout ||
        error.type == DioExceptionType.sendTimeout ||
        (error.response?.statusCode == null &&
            (error.type == DioExceptionType.unknown ||
                error.type == DioExceptionType.badCertificate));

    return ApiException(
      message: error.message ?? 'فشل الاتصال بالخادم.',
      statusCode: error.response?.statusCode,
      isNetworkError: isNetworkError,
      isRouteMissing: false,
    );
  }

  @override
  String toString() => message;
}
