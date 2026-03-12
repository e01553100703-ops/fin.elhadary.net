class AppConfig {
  static const apiBaseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'https://fin.elhadary.net/mobile-api/index.php',
  );

  static const registerUrl = String.fromEnvironment(
    'REGISTER_URL',
    defaultValue: 'https://fin.elhadary.net/add/register.php',
  );

  static const updateFallbackUrl = String.fromEnvironment(
    'UPDATE_FALLBACK_URL',
    defaultValue:
        'https://fin.elhadary.net/admin/app_download.php?platform=android',
  );

  static const deviceName = String.fromEnvironment(
    'DEVICE_NAME',
    defaultValue: 'ElHadary FIN',
  );
}
