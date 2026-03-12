<?php

function api_pagination_from_request(): array
{
    $defaultPerPage = (int) api_config('default_per_page', 20);
    $maxPerPage = (int) api_config('max_per_page', 100);

    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = max(1, (int) ($_GET['per_page'] ?? $defaultPerPage));
    $perPage = min($perPage, $maxPerPage);

    return [
        'page' => $page,
        'per_page' => $perPage,
        'offset' => ($page - 1) * $perPage,
    ];
}

function api_paginated_payload(array $items, int $total, array $pagination): array
{
    $perPage = max(1, (int) ($pagination['per_page'] ?? 20));
    $page = max(1, (int) ($pagination['page'] ?? 1));
    $lastPage = max(1, (int) ceil($total / $perPage));

    return [
        'items' => $items,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
        ],
    ];
}
