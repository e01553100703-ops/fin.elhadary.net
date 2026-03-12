<?php

function api_logs_index_controller(): void
{
    api_require_method('GET');
    api_require_permission('system.view_logs');

    $pagination = api_pagination_from_request();
    $result = api_logs_list(db(), [
        'pagination' => $pagination,
        'user_id' => (int) ($_GET['user_id'] ?? 0),
        'action' => trim((string) ($_GET['action'] ?? $_GET['action_filter'] ?? '')),
        'entity' => trim((string) ($_GET['entity'] ?? '')),
        'date_from' => trim((string) ($_GET['date_from'] ?? '')),
        'date_to' => trim((string) ($_GET['date_to'] ?? '')),
        'search' => trim((string) ($_GET['search'] ?? $_GET['q'] ?? '')),
    ]);

    $payload = api_paginated_payload($result['items'], (int) $result['total'], $result['pagination']);
    $payload['summary'] = $result['summary'];
    $payload['filters'] = $result['filters'];

    api_json($payload, 'تم تحميل سجل النشاط.');
}
