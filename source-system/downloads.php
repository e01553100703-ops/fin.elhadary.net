<?php
require_once __DIR__ . '/includes/auth.php';

$config = $GLOBALS['config'];
$baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
$downloadsDir = __DIR__ . '/downloads';

function download_hub_format_size(int $bytes): string
{
    if ($bytes <= 0) {
        return '-';
    }

    $units = ['B', 'KB', 'MB', 'GB'];
    $size = (float) $bytes;
    $unit = 0;
    while ($size >= 1024 && $unit < count($units) - 1) {
        $size /= 1024;
        $unit++;
    }

    return number_format($size, $unit === 0 ? 0 : 2) . ' ' . $units[$unit];
}

function download_hub_find_latest_file(string $directory, array $patterns): ?string
{
    if (!is_dir($directory)) {
        return null;
    }

    foreach ($patterns as $pattern) {
        $matches = glob($directory . '/' . $pattern);
        if (!$matches) {
            continue;
        }

        $candidates = array_values(array_filter($matches, static function ($path): bool {
            return is_file($path) && is_readable($path);
        }));
        if (!$candidates) {
            continue;
        }

        usort($candidates, static function ($a, $b): int {
            return filemtime($b) <=> filemtime($a);
        });

        return $candidates[0];
    }

    return null;
}

function download_hub_extract_version(string $filename): string
{
    $name = pathinfo($filename, PATHINFO_FILENAME);

    if (preg_match('/(?:^|[^0-9])v?(\d+(?:[._-]\d+){1,4})(?:[^0-9]|$)/i', $name, $matches)) {
        $version = str_replace(['_', '-'], '.', (string) $matches[1]);
        $version = preg_replace('/\.+/', '.', $version) ?: $version;
        return 'v' . $version;
    }

    if (preg_match('/\b(\d{6,8})\b/', $name, $matches)) {
        return (string) $matches[1];
    }

    return '';
}

function download_hub_platform_tip(string $platformKey): string
{
    return match ($platformKey) {
        'android' => 'قد تحتاج تفعيل "التثبيت من هذا المصدر".',
        'windows' => 'يفضل تشغيل الملف كمسؤول.',
        'linux' => 'قد تحتاج إعطاء الملف صلاحية تنفيذ.',
        default => '',
    };
}

$platforms = [
    [
        'key' => 'android',
        'emoji' => '🤖',
        'title' => 'تطبيق Android',
        'description' => 'للأجهزة المحمولة بنظام أندرويد (ملف APK).',
        'patterns' => ['*android*.apk', '*.apk'],
    ],
    [
        'key' => 'windows',
        'emoji' => '🪟',
        'title' => 'تطبيق Windows',
        'description' => 'نسخة سطح المكتب لأجهزة ويندوز (EXE / MSI).',
        'patterns' => ['*windows*.exe', '*win*.exe', '*.exe', '*.msi', '*windows*.zip'],
    ],
    [
        'key' => 'linux',
        'emoji' => '🐧',
        'title' => 'تطبيق Linux',
        'description' => 'نسخة لينكس (AppImage / DEB / TAR).',
        'patterns' => ['*linux*.AppImage', '*.AppImage', '*.appimage', '*linux*.deb', '*.deb', '*.rpm', '*linux*.tar.gz', '*.tar.gz'],
    ],
];

$hasReadyDownload = false;
foreach ($platforms as &$platform) {
    $path = download_hub_find_latest_file($downloadsDir, $platform['patterns']);
    if ($path) {
        $filename = basename($path);
        $platform['ready'] = true;
        $platform['filename'] = $filename;
        $platform['version'] = download_hub_extract_version($filename);
        $platform['size'] = download_hub_format_size((int) filesize($path));
        $platform['updated_at'] = date('Y-m-d H:i', (int) filemtime($path));
        $platform['download_url'] = $baseUrl . '/downloads/' . rawurlencode($filename);
        $hasReadyDownload = true;
    } else {
        $platform['ready'] = false;
        $platform['filename'] = '';
        $platform['version'] = '';
        $platform['size'] = '-';
        $platform['updated_at'] = '-';
        $platform['download_url'] = '';
    }
}
unset($platform);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= sanitize($config['app_name']); ?> - تحميل التطبيقات</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Changa:wght@600;700&family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/app.css">
    <style>
        .download-page-head {
            margin-bottom: 18px;
        }

        .download-page-head h1 {
            margin-bottom: 6px;
            font-size: clamp(26px, 3.6vw, 42px);
        }

        .download-page-head p {
            margin: 0;
            color: #4b5563;
            font-size: 15px;
        }

        .download-platform-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 14px;
        }

        .download-platform-card {
            background: rgba(255, 255, 255, 0.9);
            border: 1px solid rgba(15, 23, 42, 0.08);
            border-radius: 18px;
            padding: 16px;
            box-shadow: 0 12px 28px rgba(15, 23, 42, 0.08);
            display: grid;
            gap: 12px;
        }

        .download-platform-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .download-platform-title {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin: 0;
            font-size: 23px;
            font-family: 'Changa', sans-serif;
        }

        .download-platform-status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border-radius: 999px;
            padding: 4px 10px;
            font-size: 12px;
            font-weight: 700;
        }

        .download-platform-status.is-ready {
            background: #dcfce7;
            color: #166534;
        }

        .download-platform-status.is-pending {
            background: #f3f4f6;
            color: #6b7280;
        }

        .download-platform-desc {
            margin: 0;
            color: #64748b;
            font-size: 13px;
        }

        .download-quick-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .download-quick-chip {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 999px;
            padding: 5px 10px;
            font-size: 12px;
            color: #334155;
            font-weight: 600;
        }

        .download-file-mini {
            font-size: 11px;
            color: #64748b;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            direction: ltr;
            text-align: left;
        }

        .download-btn {
            width: 100%;
            border-radius: 12px;
            justify-content: center;
        }

        .download-btn--disabled {
            opacity: 0.8;
            pointer-events: none;
        }

        .download-tips-inline {
            margin-top: 14px;
            display: grid;
            gap: 8px;
            color: #64748b;
            font-size: 12px;
        }
    </style>
</head>
<body class="auth-body">
    <div class="auth-shell">
        <header class="auth-topbar">
            <div class="auth-container">
                <div class="auth-brand">
                    <div class="auth-mark">
                        <img src="<?= $baseUrl ?>/assets/images/brand-mark.svg" alt="<?= sanitize($config['app_name']); ?> logo">
                    </div>
                    <div class="auth-brand-text">
                        <p class="auth-brand-name"><?= sanitize($config['app_name']); ?></p>
                        <p class="auth-brand-sub">مركز تحميل برامج النظام</p>
                    </div>
                </div>
                <div class="auth-topbar-actions">
                    <a class="secondary-btn" href="<?= $baseUrl ?>/index.php">الموقع الرئيسي</a>
                    <a class="auth-cta-btn" href="<?= $baseUrl ?>/index.php#login">تسجيل دخول العملاء</a>
                </div>
            </div>
        </header>

        <main class="auth-main auth-main--compact download-main">
            <section class="auth-section">
                <div class="auth-container">
                    <div class="download-page-head auth-reveal">
                        <h1>📥 تحميل البرامج</h1>
                        <p>اختَر نظام جهازك ثم ابدأ التحميل مباشرة.</p>
                    </div>

                    <?php if (!$hasReadyDownload): ?>
                        <div class="flash flash-info">لا توجد نسخ جاهزة الآن.</div>
                    <?php endif; ?>

                    <div class="download-platform-grid">
                        <?php foreach ($platforms as $platform): ?>
                            <article class="download-platform-card auth-reveal">
                                <div class="download-platform-top">
                                    <h3 class="download-platform-title"><?= sanitize($platform['emoji']); ?> <?= sanitize($platform['title']); ?></h3>
                                    <span class="download-platform-status <?= $platform['ready'] ? 'is-ready' : 'is-pending'; ?>">
                                        <?= $platform['ready'] ? 'متاح' : 'غير متاح'; ?>
                                    </span>
                                </div>
                                <p class="download-platform-desc"><?= sanitize($platform['description']); ?></p>

                                <div class="download-quick-meta">
                                    <?php if ($platform['version'] !== ''): ?>
                                        <span class="download-quick-chip">الإصدار <?= sanitize($platform['version']); ?></span>
                                    <?php endif; ?>
                                    <span class="download-quick-chip">الحجم <?= sanitize($platform['size']); ?></span>
                                    <span class="download-quick-chip"><?= sanitize($platform['updated_at']); ?></span>
                                </div>

                                <?php if ($platform['ready']): ?>
                                    <a class="primary-btn download-btn" href="<?= sanitize($platform['download_url']); ?>" download>⬇️ تحميل الإصدار</a>
                                    <div class="download-file-mini" title="<?= sanitize($platform['filename']); ?>"><?= sanitize($platform['filename']); ?></div>
                                <?php else: ?>
                                    <span class="ghost-btn download-btn download-btn--disabled">🚧 قريبًا</span>
                                <?php endif; ?>

                                <?php $tip = download_hub_platform_tip((string) $platform['key']); ?>
                                <?php if ($tip !== ''): ?>
                                    <div class="download-file-mini"><?= sanitize($tip); ?></div>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </div>
            </section>
        </main>
    </div>
</body>
</html>
