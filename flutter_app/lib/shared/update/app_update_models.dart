class AppUpdateInfo {
  const AppUpdateInfo({
    required this.platform,
    required this.hasRelease,
    required this.updateAvailable,
    required this.updateRequired,
    required this.latestVersion,
    required this.latestBuild,
    required this.minSupportedVersion,
    required this.minSupportedBuild,
    required this.forceUpdate,
    required this.downloadUrl,
    required this.releaseNotes,
    required this.publishedAt,
    required this.fileSize,
    required this.fileSha256,
    required this.downloadCount,
    required this.currentVersion,
    required this.currentBuild,
  });

  final String platform;
  final bool hasRelease;
  final bool updateAvailable;
  final bool updateRequired;
  final String latestVersion;
  final int latestBuild;
  final String minSupportedVersion;
  final int minSupportedBuild;
  final bool forceUpdate;
  final String downloadUrl;
  final String releaseNotes;
  final String publishedAt;
  final int? fileSize;
  final String fileSha256;
  final int downloadCount;
  final String currentVersion;
  final int? currentBuild;

  factory AppUpdateInfo.fromJson(
    Map<String, dynamic> json, {
    required String currentVersion,
    required int? currentBuild,
  }) {
    return AppUpdateInfo(
      platform: json['platform']?.toString() ?? '',
      hasRelease: _toBool(json['has_release']),
      updateAvailable: _toBool(json['update_available']),
      updateRequired: _toBool(json['update_required']),
      latestVersion: json['latest_version']?.toString() ?? '',
      latestBuild: _toInt(json['latest_build']) ?? 0,
      minSupportedVersion: json['min_supported_version']?.toString() ?? '',
      minSupportedBuild: _toInt(json['min_supported_build']) ?? 0,
      forceUpdate: _toBool(json['force_update']),
      downloadUrl: json['download_url']?.toString() ?? '',
      releaseNotes: json['release_notes']?.toString() ?? '',
      publishedAt: json['published_at']?.toString() ?? '',
      fileSize: _toInt(json['file_size']),
      fileSha256: json['file_sha256']?.toString() ?? '',
      downloadCount: _toInt(json['download_count']) ?? 0,
      currentVersion: currentVersion,
      currentBuild: currentBuild,
    );
  }

  static bool _toBool(dynamic value) {
    if (value is bool) {
      return value;
    }
    if (value is num) {
      return value.toInt() == 1;
    }
    if (value is String) {
      final normalized = value.trim().toLowerCase();
      return normalized == '1' ||
          normalized == 'true' ||
          normalized == 'yes' ||
          normalized == 'on';
    }
    return false;
  }

  static int? _toInt(dynamic value) {
    if (value is int) {
      return value;
    }
    if (value is num) {
      return value.toInt();
    }
    if (value is String && value.trim().isNotEmpty) {
      return int.tryParse(value.trim());
    }
    return null;
  }
}

enum AppUpdateStatus { idle, checking, ready, required, failed }

class AppUpdateState {
  const AppUpdateState({required this.status, this.info, this.errorMessage});

  final AppUpdateStatus status;
  final AppUpdateInfo? info;
  final String? errorMessage;

  bool get isBlocking => status == AppUpdateStatus.required;

  AppUpdateState copyWith({
    AppUpdateStatus? status,
    AppUpdateInfo? info,
    String? errorMessage,
    bool clearInfo = false,
    bool clearError = false,
  }) {
    return AppUpdateState(
      status: status ?? this.status,
      info: clearInfo ? null : (info ?? this.info),
      errorMessage: clearError ? null : (errorMessage ?? this.errorMessage),
    );
  }
}
