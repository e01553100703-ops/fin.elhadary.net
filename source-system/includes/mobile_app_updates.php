<?php

function mobile_updates_allowed_platforms(): array
{
    return ['android', 'ios', 'windows', 'linux', 'macos'];
}

function mobile_updates_normalize_platform(string $platform): string
{
    $normalized = strtolower(trim($platform));
    if (in_array($normalized, mobile_updates_allowed_platforms(), true)) {
        return $normalized;
    }

    return 'android';
}

function mobile_updates_positive_int(mixed $value, int $default = 1): int
{
    if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
        $parsed = (int) $value;
        return $parsed > 0 ? $parsed : $default;
    }

    return $default;
}

function mobile_updates_bool(mixed $value, bool $default = false): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return ((int) $value) === 1;
    }
    if (is_string($value)) {
        $normalized = strtolower(trim($value));
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
    }

    return $default;
}

function mobile_updates_is_valid_version(string $version): bool
{
    $version = trim($version);
    if ($version === '') {
        return false;
    }

    return preg_match('/^\d+(?:\.\d+){0,3}$/', $version) === 1;
}

function mobile_updates_compare_versions(string $left, string $right): int
{
    $left = trim($left);
    $right = trim($right);

    if ($left === '' && $right === '') {
        return 0;
    }
    if ($left === '') {
        return -1;
    }
    if ($right === '') {
        return 1;
    }

    return version_compare($left, $right);
}

function mobile_updates_request_base_url(): string
{
    $baseUrl = trim((string) ($GLOBALS['config']['base_url'] ?? ''));
    if ($baseUrl !== '') {
        return rtrim($baseUrl, '/');
    }

    $host = request_host_without_port();
    if ($host === '') {
        return '';
    }
    $scheme = request_is_secure_connection() ? 'https' : 'http';

    return $scheme . '://' . $host;
}

function mobile_updates_default_download_url(string $platform): string
{
    $base = mobile_updates_request_base_url();
    $path = '/admin/app_download.php?platform=' . rawurlencode($platform);
    if ($base === '') {
        return $path;
    }

    return $base . $path;
}

function mobile_updates_ensure_tables(PDO $db): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;

    $db->exec("
        CREATE TABLE IF NOT EXISTS mobile_app_releases (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            platform VARCHAR(20) NOT NULL,
            version VARCHAR(40) NOT NULL,
            build_number INT UNSIGNED NOT NULL DEFAULT 1,
            min_supported_version VARCHAR(40) NOT NULL,
            min_supported_build INT UNSIGNED NOT NULL DEFAULT 1,
            force_update TINYINT(1) NOT NULL DEFAULT 1,
            download_url VARCHAR(1024) DEFAULT NULL,
            file_path VARCHAR(1024) DEFAULT NULL,
            file_size BIGINT UNSIGNED DEFAULT NULL,
            file_sha256 CHAR(64) DEFAULT NULL,
            release_notes TEXT DEFAULT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_by INT UNSIGNED DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_mobile_releases_platform_active (platform, is_active),
            INDEX idx_mobile_releases_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS mobile_app_downloads (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            release_id BIGINT UNSIGNED NOT NULL,
            platform VARCHAR(20) NOT NULL,
            ip_address VARCHAR(45) DEFAULT NULL,
            user_agent VARCHAR(512) DEFAULT NULL,
            downloaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_mobile_downloads_release (release_id),
            INDEX idx_mobile_downloads_platform_time (platform, downloaded_at),
            CONSTRAINT fk_mobile_download_release FOREIGN KEY (release_id) REFERENCES mobile_app_releases(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
}

function mobile_updates_row_payload(array $row): array
{
    $platform = mobile_updates_normalize_platform((string) ($row['platform'] ?? 'android'));
    $downloadUrl = trim((string) ($row['download_url'] ?? ''));
    if ($downloadUrl === '') {
        $downloadUrl = mobile_updates_default_download_url($platform);
    }

    return [
        'id' => (int) ($row['id'] ?? 0),
        'platform' => $platform,
        'version' => (string) ($row['version'] ?? ''),
        'build_number' => (int) ($row['build_number'] ?? 0),
        'min_supported_version' => (string) ($row['min_supported_version'] ?? ''),
        'min_supported_build' => (int) ($row['min_supported_build'] ?? 0),
        'force_update' => mobile_updates_bool($row['force_update'] ?? false, false),
        'download_url' => $downloadUrl,
        'file_path' => (string) ($row['file_path'] ?? ''),
        'file_size' => isset($row['file_size']) ? (int) $row['file_size'] : null,
        'file_sha256' => (string) ($row['file_sha256'] ?? ''),
        'release_notes' => (string) ($row['release_notes'] ?? ''),
        'is_active' => mobile_updates_bool($row['is_active'] ?? true, true),
        'created_by' => isset($row['created_by']) ? (int) $row['created_by'] : null,
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        'download_count' => (int) ($row['download_count'] ?? 0),
        'last_download_at' => (string) ($row['last_download_at'] ?? ''),
    ];
}

function mobile_updates_find_active_release(string $platform): ?array
{
    $platform = mobile_updates_normalize_platform($platform);
    $db = master_db();
    mobile_updates_ensure_tables($db);

    $stmt = $db->prepare("
        SELECT
            r.*,
            COALESCE(ds.download_count, 0) AS download_count,
            ds.last_download_at
        FROM mobile_app_releases r
        LEFT JOIN (
            SELECT
                release_id,
                COUNT(*) AS download_count,
                MAX(downloaded_at) AS last_download_at
            FROM mobile_app_downloads
            GROUP BY release_id
        ) ds ON ds.release_id = r.id
        WHERE r.platform = :platform
          AND r.is_active = 1
        ORDER BY r.id DESC
        LIMIT 1
    ");
    $stmt->execute([':platform' => $platform]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    return mobile_updates_row_payload($row);
}

function mobile_updates_find_release_by_id(int $releaseId): ?array
{
    if ($releaseId <= 0) {
        return null;
    }

    $db = master_db();
    mobile_updates_ensure_tables($db);

    $stmt = $db->prepare("
        SELECT
            r.*,
            COALESCE(ds.download_count, 0) AS download_count,
            ds.last_download_at
        FROM mobile_app_releases r
        LEFT JOIN (
            SELECT
                release_id,
                COUNT(*) AS download_count,
                MAX(downloaded_at) AS last_download_at
            FROM mobile_app_downloads
            GROUP BY release_id
        ) ds ON ds.release_id = r.id
        WHERE r.id = :id
        LIMIT 1
    ");
    $stmt->execute([':id' => $releaseId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    return mobile_updates_row_payload($row);
}

function mobile_updates_list_releases(?string $platform = null, int $limit = 50): array
{
    $db = master_db();
    mobile_updates_ensure_tables($db);

    $limit = max(1, min(500, $limit));
    $params = [];
    $where = '';
    if (is_string($platform) && trim($platform) !== '') {
        $where = 'WHERE r.platform = :platform';
        $params[':platform'] = mobile_updates_normalize_platform($platform);
    }

    $sql = "
        SELECT
            r.*,
            COALESCE(ds.download_count, 0) AS download_count,
            ds.last_download_at
        FROM mobile_app_releases r
        LEFT JOIN (
            SELECT
                release_id,
                COUNT(*) AS download_count,
                MAX(downloaded_at) AS last_download_at
            FROM mobile_app_downloads
            GROUP BY release_id
        ) ds ON ds.release_id = r.id
        {$where}
        ORDER BY r.id DESC
        LIMIT {$limit}
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $rows = [];
    while ($row = $stmt->fetch()) {
        $rows[] = mobile_updates_row_payload($row);
    }

    return $rows;
}

function mobile_updates_recent_downloads(int $limit = 100): array
{
    $db = master_db();
    mobile_updates_ensure_tables($db);

    $limit = max(1, min(500, $limit));
    $sql = "
        SELECT
            d.id,
            d.release_id,
            d.platform,
            d.ip_address,
            d.user_agent,
            d.downloaded_at,
            r.version,
            r.build_number
        FROM mobile_app_downloads d
        LEFT JOIN mobile_app_releases r ON r.id = d.release_id
        ORDER BY d.id DESC
        LIMIT {$limit}
    ";
    $rows = $db->query($sql)->fetchAll();

    return array_map(static function (array $row): array {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'release_id' => (int) ($row['release_id'] ?? 0),
            'platform' => (string) ($row['platform'] ?? ''),
            'ip_address' => (string) ($row['ip_address'] ?? ''),
            'user_agent' => (string) ($row['user_agent'] ?? ''),
            'downloaded_at' => (string) ($row['downloaded_at'] ?? ''),
            'version' => (string) ($row['version'] ?? ''),
            'build_number' => (int) ($row['build_number'] ?? 0),
        ];
    }, $rows);
}

function mobile_updates_record_download(array $release): void
{
    $releaseId = (int) ($release['id'] ?? 0);
    $platform = mobile_updates_normalize_platform((string) ($release['platform'] ?? 'android'));
    if ($releaseId <= 0) {
        return;
    }

    try {
        $db = master_db();
        mobile_updates_ensure_tables($db);
        $stmt = $db->prepare("
            INSERT INTO mobile_app_downloads (
                release_id,
                platform,
                ip_address,
                user_agent,
                downloaded_at
            ) VALUES (
                :release_id,
                :platform,
                :ip_address,
                :user_agent,
                NOW()
            )
        ");
        $stmt->execute([
            ':release_id' => $releaseId,
            ':platform' => $platform,
            ':ip_address' => request_ip_address() ?: null,
            ':user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512) ?: null,
        ]);
    } catch (Throwable $e) {
        // Ignore analytics errors to avoid blocking file download.
    }
}

function mobile_updates_create_release(array $payload, int $adminUserId): array
{
    $platform = mobile_updates_normalize_platform((string) ($payload['platform'] ?? 'android'));
    $version = trim((string) ($payload['version'] ?? ''));
    if (!mobile_updates_is_valid_version($version)) {
        throw new InvalidArgumentException('صيغة الإصدار غير صحيحة. مثال: 1.2.0');
    }

    $buildNumber = mobile_updates_positive_int($payload['build_number'] ?? 1, 1);
    $minVersion = trim((string) ($payload['min_supported_version'] ?? ''));
    if ($minVersion === '') {
        $minVersion = $version;
    }
    if (!mobile_updates_is_valid_version($minVersion)) {
        throw new InvalidArgumentException('صيغة أقل إصدار مدعوم غير صحيحة.');
    }

    $minBuild = mobile_updates_positive_int($payload['min_supported_build'] ?? $buildNumber, $buildNumber);
    if ($minBuild > $buildNumber) {
        $minBuild = $buildNumber;
    }

    $downloadUrl = trim((string) ($payload['download_url'] ?? ''));
    if ($downloadUrl === '') {
        $downloadUrl = mobile_updates_default_download_url($platform);
    }

    $releaseNotes = trim((string) ($payload['release_notes'] ?? ''));
    $forceUpdate = mobile_updates_bool($payload['force_update'] ?? true, true) ? 1 : 0;
    $filePath = trim((string) ($payload['file_path'] ?? ''));
    $fileSha256 = trim((string) ($payload['file_sha256'] ?? ''));
    $fileSize = $payload['file_size'] ?? null;
    if ($fileSize !== null) {
        $fileSize = max(0, (int) $fileSize);
    }

    $db = master_db();
    mobile_updates_ensure_tables($db);
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE mobile_app_releases SET is_active = 0 WHERE platform = :platform AND is_active = 1')->execute([
            ':platform' => $platform,
        ]);

        $stmt = $db->prepare("
            INSERT INTO mobile_app_releases (
                platform,
                version,
                build_number,
                min_supported_version,
                min_supported_build,
                force_update,
                download_url,
                file_path,
                file_size,
                file_sha256,
                release_notes,
                is_active,
                created_by
            ) VALUES (
                :platform,
                :version,
                :build_number,
                :min_supported_version,
                :min_supported_build,
                :force_update,
                :download_url,
                :file_path,
                :file_size,
                :file_sha256,
                :release_notes,
                1,
                :created_by
            )
        ");
        $stmt->execute([
            ':platform' => $platform,
            ':version' => $version,
            ':build_number' => $buildNumber,
            ':min_supported_version' => $minVersion,
            ':min_supported_build' => $minBuild,
            ':force_update' => $forceUpdate,
            ':download_url' => $downloadUrl,
            ':file_path' => $filePath !== '' ? $filePath : null,
            ':file_size' => $fileSize,
            ':file_sha256' => $fileSha256 !== '' ? $fileSha256 : null,
            ':release_notes' => $releaseNotes !== '' ? $releaseNotes : null,
            ':created_by' => $adminUserId > 0 ? $adminUserId : null,
        ]);
        $releaseId = (int) $db->lastInsertId();
        $db->commit();

        $release = mobile_updates_find_release_by_id($releaseId);
        if (!$release) {
            throw new RuntimeException('تعذر تحميل الإصدار بعد حفظه.');
        }
        return $release;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function mobile_updates_check(string $platform, ?string $currentVersion = null, ?int $currentBuild = null): array
{
    $platform = mobile_updates_normalize_platform($platform);
    $release = mobile_updates_find_active_release($platform);
    if (!$release) {
        return [
            'platform' => $platform,
            'has_release' => false,
            'update_available' => false,
            'update_required' => false,
            'latest_version' => '',
            'latest_build' => 0,
            'min_supported_version' => '',
            'min_supported_build' => 0,
            'force_update' => false,
            'download_url' => mobile_updates_default_download_url($platform),
            'release_notes' => '',
            'published_at' => '',
            'file_size' => null,
            'file_sha256' => '',
            'download_count' => 0,
            'current_version' => trim((string) $currentVersion),
            'current_build' => $currentBuild,
        ];
    }

    $latestVersion = (string) ($release['version'] ?? '');
    $latestBuild = (int) ($release['build_number'] ?? 0);
    $minVersion = (string) ($release['min_supported_version'] ?? '');
    $minBuild = (int) ($release['min_supported_build'] ?? 0);
    $forceUpdate = mobile_updates_bool($release['force_update'] ?? false, false);
    $currentVersion = trim((string) $currentVersion);
    $currentBuild = ($currentBuild !== null && $currentBuild > 0) ? $currentBuild : null;

    $updateAvailable = false;
    $updateRequired = false;
    if ($currentBuild !== null && $latestBuild > 0) {
        $updateAvailable = $currentBuild < $latestBuild;
        if ($forceUpdate && $minBuild > 0) {
            $updateRequired = $currentBuild < $minBuild;
        }
    } elseif ($currentVersion !== '' && $latestVersion !== '') {
        $updateAvailable = mobile_updates_compare_versions($currentVersion, $latestVersion) < 0;
        if ($forceUpdate && $minVersion !== '') {
            $updateRequired = mobile_updates_compare_versions($currentVersion, $minVersion) < 0;
        }
    }

    return [
        'platform' => $platform,
        'has_release' => true,
        'update_available' => $updateAvailable,
        'update_required' => $updateRequired,
        'latest_version' => $latestVersion,
        'latest_build' => $latestBuild,
        'min_supported_version' => $minVersion,
        'min_supported_build' => $minBuild,
        'force_update' => $forceUpdate,
        'download_url' => (string) ($release['download_url'] ?? ''),
        'release_notes' => (string) ($release['release_notes'] ?? ''),
        'published_at' => (string) ($release['created_at'] ?? ''),
        'file_size' => $release['file_size'] ?? null,
        'file_sha256' => (string) ($release['file_sha256'] ?? ''),
        'download_count' => (int) ($release['download_count'] ?? 0),
        'current_version' => $currentVersion,
        'current_build' => $currentBuild,
    ];
}
