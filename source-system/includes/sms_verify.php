<?php

require_once __DIR__ . '/helpers.php';

/**
 * Verify Vodafone Cash payment via an external verifier endpoint.
 * The endpoint and mapping are configured in app settings under key `external_verifier`.
 *
 * Example settings (data/app_settings.json):
 *  {
 *    "external_verifier": {
 *      "url": "https://example.com/sms/verify",
 *      "method": "GET",
 *      "timeout": 8,
 *      "headers": { "X-API-KEY": "secret" },
 *      "params": { "amount": "amount", "phone": "msisdn", "code": "code" },
 *      "success_key": "ok",
 *      "success_value": true
 *    }
 *  }
 */
function verify_external_payment(float $amount, string $payerPhone, ?string $clientCode = null): array
{
    $cfg = get_app_setting('external_verifier', []);
    if (!$cfg || empty($cfg['url'])) {
        return ['ok' => false, 'reason' => 'no_config'];
    }

    $url = (string) $cfg['url'];
    $method = strtoupper($cfg['method'] ?? 'GET');
    $timeout = (int) ($cfg['timeout'] ?? 8);
    $headers = [];
    if (!empty($cfg['headers']) && is_array($cfg['headers'])) {
        foreach ($cfg['headers'] as $k => $v) {
            $headers[] = $k . ': ' . $v;
        }
    }

    $map = $cfg['params'] ?? ['amount' => 'amount', 'phone' => 'phone', 'code' => 'code'];
    $payload = [
        $map['amount'] ?? 'amount' => $amount,
        $map['phone'] ?? 'phone' => $payerPhone,
    ];
    if ($clientCode !== null && $clientCode !== '') {
        $payload[$map['code'] ?? 'code'] = $clientCode;
    }

    // Build request
    $reqUrl = $url;
    $postFields = null;
    if ($method === 'GET') {
        $query = http_build_query($payload);
        $reqUrl .= (strpos($url, '?') === false ? '?' : '&') . $query;
    } else {
        $postFields = http_build_query($payload);
    }

    // Prefer cURL
    if (function_exists('curl_init')) {
        $ch = curl_init($reqUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        }
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false) {
            return ['ok' => false, 'reason' => 'curl_failed', 'error' => $err];
        }
    } else {
        // Fallback
        $context = null;
        if ($method !== 'GET') {
            $context = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => array_merge(['Content-Type: application/x-www-form-urlencoded'], $headers),
                    'content' => $postFields,
                    'timeout' => $timeout,
                ],
            ]);
        }
        $resp = @file_get_contents($reqUrl, false, $context);
        $status = 200; // best effort
        if ($resp === false) {
            return ['ok' => false, 'reason' => 'http_failed'];
        }
    }

    // Try JSON
    $json = json_decode($resp, true);
    if (is_array($json)) {
        $successKey = $cfg['success_key'] ?? 'ok';
        $successVal = $cfg['success_value'] ?? true;
        $ok = isset($json[$successKey]) && $json[$successKey] == $successVal;
        return ['ok' => (bool)$ok, 'raw' => $json, 'status' => $status];
    }

    // Plain response: consider any non-empty truthy string as ok
    $clean = trim((string)$resp);
    $ok = in_array(strtolower($clean), ['1', 'true', 'ok', 'success'], true);
    return ['ok' => $ok, 'raw' => $clean, 'status' => $status];
}

/**
 * Optional: confirm/mark the matched SMS and/or trigger remote activation.
 * Uses `external_verifier_confirm` settings in app settings.
 */
function verify_external_confirm(float $amount, string $payerPhone, string $clientCode, ?int $smsId = null): array
{
    if (!function_exists('get_app_setting')) {
        return ['ok' => false, 'reason' => 'no_config'];
    }
    $cfg = get_app_setting('external_verifier_confirm', []);
    if (!$cfg || empty($cfg['url'])) {
        return ['ok' => false, 'reason' => 'no_config'];
    }

    $url = (string) $cfg['url'];
    $method = strtoupper($cfg['method'] ?? 'POST');
    $timeout = (int) ($cfg['timeout'] ?? 10);
    $headers = [];
    if (!empty($cfg['headers']) && is_array($cfg['headers'])) {
        foreach ($cfg['headers'] as $k => $v) {
            $headers[] = $k . ': ' . $v;
        }
    }

    $map = $cfg['params'] ?? ['amount' => 'amount', 'phone' => 'sender_msisdn', 'code' => 'client_id', 'sms_id' => 'sms_id'];
    $payload = [
        $map['amount'] ?? 'amount' => $amount,
        $map['phone'] ?? 'sender_msisdn' => $payerPhone,
        $map['code'] ?? 'client_id' => $clientCode,
    ];
    if ($smsId !== null) {
        $payload[$map['sms_id'] ?? 'sms_id'] = $smsId;
    }

    $reqUrl = $url;
    $postFields = null;
    if ($method === 'GET') {
        $query = http_build_query($payload);
        $reqUrl .= (strpos($url, '?') === false ? '?' : '&') . $query;
    } else {
        $postFields = http_build_query($payload);
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($reqUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        }
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false) {
            return ['ok' => false, 'reason' => 'curl_failed', 'error' => $err];
        }
    } else {
        $context = null;
        if ($method !== 'GET') {
            $context = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => array_merge(['Content-Type: application/x-www-form-urlencoded'], $headers),
                    'content' => $postFields,
                    'timeout' => $timeout,
                ],
            ]);
        }
        $resp = @file_get_contents($reqUrl, false, $context);
        $status = 200;
        if ($resp === false) {
            return ['ok' => false, 'reason' => 'http_failed'];
        }
    }

    $json = json_decode($resp, true);
    if (is_array($json)) {
        $successKey = $cfg['success_key'] ?? 'success';
        $successVal = $cfg['success_value'] ?? true;
        $ok = isset($json[$successKey]) && $json[$successKey] == $successVal;
        return ['ok' => (bool)$ok, 'raw' => $json, 'status' => $status];
    }
    $clean = trim((string)$resp);
    $ok = in_array(strtolower($clean), ['1', 'true', 'ok', 'success'], true);
    return ['ok' => $ok, 'raw' => $clean, 'status' => $status];
}
