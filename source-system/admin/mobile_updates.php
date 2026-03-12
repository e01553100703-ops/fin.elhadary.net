<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mobile_app_updates.php';

if (!is_authenticated()) {
    set_flash('error', 'يرجى تسجيل الدخول أولاً.');
    redirect('admin_login.php');
}

if (!has_role('admin')) {
    set_flash('error', 'ليست لديك صلاحية للوصول إلى لوحة الإدارة.');
    redirect('dashboard.php');
}

if (!is_system_admin_session()) {
    set_flash('error', 'هذه الصفحة متاحة من جلسة مدير النظام فقط.');
    redirect('admin_login.php');
}

/**
 * @return array{file_path:string,file_size:int,file_sha256:string,public_download_url:string}
 */
function mobile_updates_handle_uploaded_file(array $file, string $platform): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('تعذر رفع الملف. تأكد من حجم الملف وأعد المحاولة.');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('ملف الرفع غير صالح.');
    }

    $maxSizeBytes = 700 * 1024 * 1024; // 700MB
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxSizeBytes) {
        throw new RuntimeException('حجم الملف غير مدعوم.');
    }

    $originalName = (string) ($file['name'] ?? '');
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedExtensions = ['apk', 'aab', 'ipa', 'exe', 'msi', 'zip', 'appimage', 'deb', 'rpm', 'dmg', 'tar', 'gz'];
    if ($ext === '' || !in_array($ext, $allowedExtensions, true)) {
        throw new RuntimeException('امتداد الملف غير مدعوم.');
    }

    $projectRoot = dirname(__DIR__);
    $uploadBaseRelative = 'uploads/app-releases/' . $platform;
    $uploadBaseDir = $projectRoot . '/' . $uploadBaseRelative;
    if (!is_dir($uploadBaseDir) && !mkdir($uploadBaseDir, 0775, true) && !is_dir($uploadBaseDir)) {
        throw new RuntimeException('تعذر إنشاء مجلد الرفع على الخادم.');
    }

    $randomSuffix = bin2hex(random_bytes(6));
    $safeName = 'release_' . date('Ymd_His') . '_' . $randomSuffix . '.' . $ext;
    $targetPath = $uploadBaseDir . '/' . $safeName;
    if (!move_uploaded_file($tmpName, $targetPath)) {
        throw new RuntimeException('تعذر حفظ الملف المرفوع.');
    }

    $hash = hash_file('sha256', $targetPath);
    if (!is_string($hash) || $hash === '') {
        $hash = '';
    }

    // Mirror a public copy to /downloads so client downloads page can keep reading from that folder.
    $downloadsDir = $projectRoot . '/downloads';
    if (!is_dir($downloadsDir) && !mkdir($downloadsDir, 0775, true) && !is_dir($downloadsDir)) {
        throw new RuntimeException('تعذر إنشاء مجلد downloads.');
    }

    $publicName = $platform . '_' . date('Ymd_His') . '_' . $randomSuffix . '.' . $ext;
    $publicPath = $downloadsDir . '/' . $publicName;
    if (!copy($targetPath, $publicPath)) {
        throw new RuntimeException('تم رفع الملف لكن تعذر نسخ نسخة العميل إلى مجلد downloads.');
    }

    return [
        'file_path' => $uploadBaseRelative . '/' . $safeName,
        'file_size' => (int) filesize($targetPath),
        'file_sha256' => $hash,
        'public_download_url' => '/downloads/' . rawurlencode($publicName),
    ];
}

$baseUrl = rtrim((string) ($GLOBALS['config']['base_url'] ?? ''), '/');
$platforms = mobile_updates_allowed_platforms();
$selectedPlatform = mobile_updates_normalize_platform((string) ($_GET['platform'] ?? $_POST['platform'] ?? 'android'));
$selectedPlatformLabel = strtoupper($selectedPlatform);
$currentUser = current_user();

if (is_post()) {
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');
    if (!validate_csrf($csrfToken)) {
        set_flash('error', 'انتهت صلاحية الجلسة. أعد المحاولة.');
        redirect('admin/mobile_updates.php?platform=' . urlencode($selectedPlatform));
    }

    try {
        $payload = [
            'platform' => $selectedPlatform,
            'version' => trim((string) ($_POST['version'] ?? '')),
            'build_number' => trim((string) ($_POST['build_number'] ?? '1')),
            'min_supported_version' => trim((string) ($_POST['min_supported_version'] ?? '')),
            'min_supported_build' => trim((string) ($_POST['min_supported_build'] ?? '')),
            'force_update' => isset($_POST['force_update']) ? 1 : 0,
            'download_url' => trim((string) ($_POST['download_url'] ?? '')),
            'release_notes' => trim((string) ($_POST['release_notes'] ?? '')),
        ];

        $fileError = (int) ($_FILES['release_file']['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($fileError !== UPLOAD_ERR_NO_FILE) {
            $filePayload = mobile_updates_handle_uploaded_file($_FILES['release_file'], $selectedPlatform);
            $payload = array_merge($payload, $filePayload);
            if ($payload['download_url'] === '') {
                $payload['download_url'] = $baseUrl . ($filePayload['public_download_url'] ?? '');
            }
            unset($payload['public_download_url']);
        }

        $savedRelease = mobile_updates_create_release($payload, (int) ($currentUser['id'] ?? 0));
        log_action(
            (int) ($currentUser['id'] ?? 0),
            'admin_publish_app_release',
            'mobile_app_release',
            (int) ($savedRelease['id'] ?? 0),
            [
                'platform' => $savedRelease['platform'] ?? '',
                'version' => $savedRelease['version'] ?? '',
                'build_number' => (int) ($savedRelease['build_number'] ?? 0),
                'force_update' => !empty($savedRelease['force_update']),
            ]
        );

        set_flash('success', 'تم نشر نسخة التطبيق بنجاح.');
        redirect('admin/mobile_updates.php?platform=' . urlencode($selectedPlatform));
    } catch (Throwable $e) {
        set_flash('error', 'تعذر حفظ الإصدار: ' . $e->getMessage());
        redirect('admin/mobile_updates.php?platform=' . urlencode($selectedPlatform));
    }
}

$activeRelease = mobile_updates_find_active_release($selectedPlatform);
$releases = mobile_updates_list_releases($selectedPlatform, 120);
$downloads = mobile_updates_recent_downloads(80);

?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>إدارة تحديثات التطبيق</title>
    <link rel="stylesheet" href="<?= $baseUrl; ?>/assets/css/app.css">
    <style>
        body { margin: 0; font-family: Tahoma, Arial, sans-serif; background: #f2f5f8; color: #0f172a; }
        .wrap { max-width: 1200px; margin: 22px auto; padding: 0 14px 24px; }
        .head { display: flex; flex-wrap: wrap; gap: 10px; justify-content: space-between; align-items: center; margin-bottom: 14px; }
        .head h1 { margin: 0; font-size: 26px; }
        .muted { color: #475569; margin: 4px 0 0; }
        .actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .flash { margin-bottom: 10px; border-radius: 10px; padding: 10px 12px; }
        .flash-error { background: #fee2e2; color: #991b1b; }
        .flash-success { background: #dcfce7; color: #166534; }
        .flash-info { background: #dbeafe; color: #1e40af; }
        .grid { display: grid; grid-template-columns: 1.1fr 1fr; gap: 14px; align-items: start; }
        .card { background: #fff; border-radius: 14px; border: 1px solid #e2e8f0; padding: 16px; box-shadow: 0 8px 20px rgba(2, 6, 23, 0.04); }
        .card h2 { margin-top: 0; margin-bottom: 10px; font-size: 20px; }
        .line { margin: 4px 0; color: #334155; }
        .line strong { color: #0f172a; }
        .field { display: grid; gap: 6px; margin-bottom: 10px; }
        .field input, .field select, .field textarea { border: 1px solid #cbd5e1; border-radius: 10px; padding: 9px 10px; font-size: 14px; width: 100%; box-sizing: border-box; }
        .field textarea { min-height: 88px; resize: vertical; }
        .inline { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .check { display: flex; align-items: center; gap: 8px; margin: 8px 0; }
        .section-title { margin-top: 18px; margin-bottom: 10px; font-size: 18px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; background: #fff; border-radius: 12px; overflow: hidden; }
        th, td { border-bottom: 1px solid #e2e8f0; padding: 10px 8px; text-align: right; vertical-align: top; }
        th { background: #f8fafc; color: #334155; white-space: nowrap; }
        tr:last-child td { border-bottom: none; }
        .platform-tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
        .tab { border: 1px solid #cbd5e1; border-radius: 999px; padding: 6px 12px; text-decoration: none; color: #334155; background: #fff; font-size: 13px; }
        .tab.active { background: #0f766e; border-color: #0f766e; color: #fff; }
        @media (max-width: 980px) {
            .grid { grid-template-columns: 1fr; }
            .inline { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="wrap">
    <?php foreach (get_flash('error') as $message): ?>
        <div class="flash flash-error"><?= sanitize($message); ?></div>
    <?php endforeach; ?>
    <?php foreach (get_flash('success') as $message): ?>
        <div class="flash flash-success"><?= sanitize($message); ?></div>
    <?php endforeach; ?>
    <?php foreach (get_flash('info') as $message): ?>
        <div class="flash flash-info"><?= sanitize($message); ?></div>
    <?php endforeach; ?>

    <header class="head">
        <div>
            <h1>إدارة تحديثات التطبيق</h1>
            <p class="muted">رفع نسخة جديدة وتحديد أقل إصدار مدعوم للتحديث الإجباري.</p>
            <div class="platform-tabs">
                <?php foreach ($platforms as $platform): ?>
                    <a
                        class="tab <?= $platform === $selectedPlatform ? 'active' : ''; ?>"
                        href="<?= $baseUrl; ?>/admin/mobile_updates.php?platform=<?= urlencode($platform); ?>"
                    ><?= sanitize(strtoupper($platform)); ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="actions">
            <a class="secondary-btn" href="<?= $baseUrl; ?>/admin/index.php">لوحة المدير</a>
            <a class="secondary-btn" href="<?= $baseUrl; ?>/dashboard.php">العودة للنظام</a>
        </div>
    </header>

    <section class="grid">
        <article class="card">
            <h2>نشر إصدار جديد (<?= sanitize($selectedPlatformLabel); ?>)</h2>
            <form method="post" enctype="multipart/form-data" novalidate>
                <input type="hidden" name="csrf_token" value="<?= csrf_token(); ?>">
                <input type="hidden" name="platform" value="<?= sanitize($selectedPlatform); ?>">

                <div class="inline">
                    <div class="field">
                        <label for="version">الإصدار</label>
                        <input id="version" type="text" name="version" placeholder="1.2.0" required>
                    </div>
                    <div class="field">
                        <label for="build_number">رقم البناء Build</label>
                        <input id="build_number" type="number" min="1" step="1" name="build_number" value="1" required>
                    </div>
                </div>

                <div class="inline">
                    <div class="field">
                        <label for="min_supported_version">أقل إصدار مدعوم</label>
                        <input id="min_supported_version" type="text" name="min_supported_version" placeholder="1.2.0 (اتركه فارغًا = نفس الإصدار)">
                    </div>
                    <div class="field">
                        <label for="min_supported_build">أقل Build مدعوم</label>
                        <input id="min_supported_build" type="number" min="1" step="1" name="min_supported_build" placeholder="اتركه فارغًا = نفس Build">
                    </div>
                </div>

                <div class="field">
                    <label for="release_file">ملف النسخة (اختياري)</label>
                    <input id="release_file" type="file" name="release_file">
                    <small style="color:#64748b;">سيتم حفظ نسخة للعميل تلقائيًا داخل مجلد <strong>/downloads</strong>.</small>
                </div>

                <div class="field">
                    <label for="download_url">رابط التحميل المباشر (اختياري)</label>
                    <input id="download_url" type="url" name="download_url" placeholder="https://...">
                </div>

                <label class="check">
                    <input type="checkbox" name="force_update" value="1" checked>
                    <span>تفعيل التحديث الإجباري لمن هم أقل من الحد الأدنى</span>
                </label>

                <div class="field">
                    <label for="release_notes">ملاحظات الإصدار</label>
                    <textarea id="release_notes" name="release_notes" placeholder="تحسين الأداء + إصلاحات تسجيل الدخول..."></textarea>
                </div>

                <button type="submit" class="primary-btn">نشر الإصدار</button>
            </form>
        </article>

        <article class="card">
            <h2>الإصدار النشط</h2>
            <?php if (!$activeRelease): ?>
                <p class="line">لا يوجد إصدار نشط لهذه المنصة.</p>
            <?php else: ?>
                <p class="line"><strong>الإصدار:</strong> <?= sanitize($activeRelease['version']); ?></p>
                <p class="line"><strong>Build:</strong> <?= (int) $activeRelease['build_number']; ?></p>
                <p class="line"><strong>أقل إصدار مدعوم:</strong> <?= sanitize($activeRelease['min_supported_version']); ?> / <?= (int) $activeRelease['min_supported_build']; ?></p>
                <p class="line"><strong>تحديث إجباري:</strong> <?= !empty($activeRelease['force_update']) ? 'نعم' : 'لا'; ?></p>
                <p class="line"><strong>عدد التحميلات:</strong> <?= (int) ($activeRelease['download_count'] ?? 0); ?></p>
                <p class="line"><strong>آخر تحميل:</strong> <?= $activeRelease['last_download_at'] !== '' ? sanitize($activeRelease['last_download_at']) : '—'; ?></p>
                <p class="line"><strong>رابط التحميل:</strong><br><a href="<?= sanitize($activeRelease['download_url']); ?>" target="_blank" rel="noopener"><?= sanitize($activeRelease['download_url']); ?></a></p>
                <?php if ($activeRelease['release_notes'] !== ''): ?>
                    <p class="line"><strong>ملاحظات:</strong><br><?= nl2br(sanitize($activeRelease['release_notes'])); ?></p>
                <?php endif; ?>
            <?php endif; ?>
        </article>
    </section>

    <h2 class="section-title">سجل الإصدارات (<?= sanitize($selectedPlatformLabel); ?>)</h2>
    <table>
        <thead>
        <tr>
            <th>#</th>
            <th>الإصدار</th>
            <th>Build</th>
            <th>أقل إصدار</th>
            <th>إجباري</th>
            <th>نشط</th>
            <th>التحميلات</th>
            <th>تاريخ النشر</th>
        </tr>
        </thead>
        <tbody>
        <?php if (!$releases): ?>
            <tr><td colspan="8">لا توجد بيانات.</td></tr>
        <?php else: ?>
            <?php foreach ($releases as $item): ?>
                <tr>
                    <td><?= (int) $item['id']; ?></td>
                    <td><?= sanitize($item['version']); ?></td>
                    <td><?= (int) $item['build_number']; ?></td>
                    <td><?= sanitize($item['min_supported_version']); ?> / <?= (int) $item['min_supported_build']; ?></td>
                    <td><?= !empty($item['force_update']) ? 'نعم' : 'لا'; ?></td>
                    <td><?= !empty($item['is_active']) ? 'نعم' : 'لا'; ?></td>
                    <td><?= (int) ($item['download_count'] ?? 0); ?></td>
                    <td><?= sanitize($item['created_at']); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>

    <h2 class="section-title">آخر التحميلات</h2>
    <table>
        <thead>
        <tr>
            <th>#</th>
            <th>المنصة</th>
            <th>الإصدار</th>
            <th>Build</th>
            <th>IP</th>
            <th>User-Agent</th>
            <th>الوقت</th>
        </tr>
        </thead>
        <tbody>
        <?php if (!$downloads): ?>
            <tr><td colspan="7">لا توجد تحميلات بعد.</td></tr>
        <?php else: ?>
            <?php foreach ($downloads as $download): ?>
                <?php
                    $userAgent = (string) $download['user_agent'];
                    if (function_exists('mb_strimwidth')) {
                        $userAgent = mb_strimwidth($userAgent, 0, 90, '...');
                    } elseif (strlen($userAgent) > 90) {
                        $userAgent = substr($userAgent, 0, 87) . '...';
                    }
                ?>
                <tr>
                    <td><?= (int) $download['id']; ?></td>
                    <td><?= sanitize(strtoupper((string) $download['platform'])); ?></td>
                    <td><?= sanitize((string) $download['version']); ?></td>
                    <td><?= (int) $download['build_number']; ?></td>
                    <td><?= sanitize((string) $download['ip_address']); ?></td>
                    <td><?= sanitize($userAgent); ?></td>
                    <td><?= sanitize((string) $download['downloaded_at']); ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
</div>
</body>
</html>
