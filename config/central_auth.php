<?php

return [
    'selection_ttl_seconds' => (int) env('CENTRAL_AUTH_SELECTION_TTL', 120),
    'exchange_ttl_seconds' => (int) env('CENTRAL_AUTH_EXCHANGE_TTL', 60),
    'internal_key_id' => env('CENTRAL_AUTH_INTERNAL_KEY_ID', 'current'),
    'internal_secrets' => [
        'current' => env('CENTRAL_AUTH_INTERNAL_SECRET_CURRENT', ''),
        'previous' => env('CENTRAL_AUTH_INTERNAL_SECRET_PREVIOUS', ''),
    ],
    'timestamp_skew_seconds' => (int) env('CENTRAL_AUTH_TIMESTAMP_SKEW', 60),
    'dockrent_base_url' => env('DOCKRENT_API_URL', ''),
    'allow_local_http' => (bool) env('CENTRAL_AUTH_ALLOW_LOCAL_HTTP', false),
    'timeout_seconds' => (int) env('CENTRAL_AUTH_TIMEOUT_SECONDS', 10),
    'sync_max_attempts' => (int) env('CENTRAL_AUTH_SYNC_MAX_ATTEMPTS', 5),
];
