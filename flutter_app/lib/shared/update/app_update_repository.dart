import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:package_info_plus/package_info_plus.dart';

import '../config/app_config.dart';
import '../network/api_client.dart';
import 'app_update_models.dart';

final appUpdateRepositoryProvider = Provider<AppUpdateRepository>((ref) {
  return AppUpdateRepository(ref.watch(apiClientProvider));
});

class AppUpdateRepository {
  const AppUpdateRepository(this._apiClient);

  final ApiClient _apiClient;

  Future<AppUpdateInfo?> fetch() async {
    final package = await PackageInfo.fromPlatform();
    final version = package.version.trim();
    final build = int.tryParse(package.buildNumber.trim());
    final platform = _platformKey();

    try {
      final raw = await _apiClient.getData(
        '/app-version',
        queryParameters: {
          'platform': platform,
          'version': version,
          // ignore: use_null_aware_elements
          if (build case final safeBuild?) 'build': safeBuild,
        },
      );
      if (raw is! Map) {
        return null;
      }
      final info = AppUpdateInfo.fromJson(
        Map<String, dynamic>.from(raw),
        currentVersion: version,
        currentBuild: build,
      );
      if (info.downloadUrl.trim().isEmpty) {
        return AppUpdateInfo(
          platform: info.platform,
          hasRelease: info.hasRelease,
          updateAvailable: info.updateAvailable,
          updateRequired: info.updateRequired,
          latestVersion: info.latestVersion,
          latestBuild: info.latestBuild,
          minSupportedVersion: info.minSupportedVersion,
          minSupportedBuild: info.minSupportedBuild,
          forceUpdate: info.forceUpdate,
          downloadUrl: AppConfig.updateFallbackUrl,
          releaseNotes: info.releaseNotes,
          publishedAt: info.publishedAt,
          fileSize: info.fileSize,
          fileSha256: info.fileSha256,
          downloadCount: info.downloadCount,
          currentVersion: info.currentVersion,
          currentBuild: info.currentBuild,
        );
      }
      return info;
    } on ApiException catch (error) {
      if (error.statusCode == 404 || error.isRouteMissing) {
        return null;
      }
      rethrow;
    }
  }

  String _platformKey() {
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
