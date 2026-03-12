<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mobile_app_updates.php';

$platform = mobile_updates_normalize_platform((string) ($_GET['platform'] ?? 'android'));
$releaseIdInput = $_GET['release_id'] ?? $_GET['id'] ?? null;
$releaseId = null;
if (is_string($releaseIdInput) && ctype_digit($releaseIdInput)) {
    $releaseId = (int) $releaseIdInput;
} elseif (is_int($releaseIdInput) && $releaseIdInput > 0) {
    $releaseId = $releaseIdInput;
}

$release = $releaseId !== null
    ? mobile_updates_find_release_by_id($releaseId)
    : mobile_updates_find_active_release($platform);

if (!$release) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'لا يوجد إصدار متاح للتحميل.';
    exit;
}

$filePath = trim((string) ($release['file_path'] ?? ''));
if ($filePath === '') {
    $externalUrl = trim((string) ($release['download_url'] ?? ''));
    $selfPath = '/admin/app_download.php';
    if ($externalUrl !== '' && stripos($externalUrl, $selfPath) === false) {
        header('Location: ' . $externalUrl, true, 302);
        exit;
    }

    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ملف النسخة غير متوفر.';
    exit;
}

$projectRoot = realpath(dirname(__DIR__));
if ($projectRoot === false) {
    $projectRoot = dirname(__DIR__);
}

$absolutePath = $projectRoot . '/' . ltrim($filePath, '/');
$resolvedPath = realpath($absolutePath);
if ($resolvedPath === false || !is_file($resolvedPath)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ملف النسخة غير موجود على الخادم.';
    exit;
}

$allowedBase = realpath($projectRoot . '/uploads/app-releases');
if ($allowedBase !== false && strpos($resolvedPath, $allowedBase) !== 0) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'الوصول إلى الملف غير مصرح.';
    exit;
}

mobile_updates_record_download($release);

$fileName = basename($resolvedPath);
$safeFileName = str_replace(['"', "\r", "\n"], '', $fileName);
$extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
$contentTypes = [
    'apk' => 'application/vnd.android.package-archive',
    'aab' => 'application/octet-stream',
    'ipa' => 'application/octet-stream',
    'exe' => 'application/vnd.microsoft.portable-executable',
    'msi' => 'application/x-msdownload',
    'zip' => 'application/zip',
    'appimage' => 'application/octet-stream',
    'deb' => 'application/vnd.debian.binary-package',
    'rpm' => 'application/x-rpm',
    'dmg' => 'application/x-apple-diskimage',
    'tar' => 'application/x-tar',
    'gz' => 'application/gzip',
];
$contentType = $contentTypes[$extension] ?? 'application/octet-stream';

header('Content-Description: File Transfer');
header('Content-Type: ' . $contentType);
header('Content-Disposition: attachment; filename="' . $safeFileName . '"');
header('Content-Length: ' . (string) filesize($resolvedPath));
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');
flush();
readfile($resolvedPath);
exit;
