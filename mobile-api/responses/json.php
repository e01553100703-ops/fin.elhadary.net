<?php

function api_json(mixed $data = null, string $message = 'OK', int $status = 200, array $errors = []): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => $status >= 200 && $status < 400,
        'message' => $message,
        'data' => $data,
        'errors' => (object) $errors === (object) [] ? new stdClass() : $errors,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_error(string $message, int $status = 422, array $errors = []): void
{
    api_json(null, $message, $status, $errors);
}
