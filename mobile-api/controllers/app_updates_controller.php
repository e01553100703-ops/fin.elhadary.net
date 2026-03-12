<?php

function api_app_version_show_controller(): void
{
    api_require_method('GET');

    $platform = (string) api_input('platform', 'android');
    $version = trim((string) api_input('version', ''));
    $buildInput = api_input('build', null);
    $build = null;
    if (is_int($buildInput) || is_float($buildInput) || (is_string($buildInput) && is_numeric($buildInput))) {
        $parsedBuild = (int) $buildInput;
        if ($parsedBuild > 0) {
            $build = $parsedBuild;
        }
    }

    $payload = mobile_updates_check($platform, $version, $build);
    api_json($payload, 'تم تحميل بيانات إصدار التطبيق.');
}
