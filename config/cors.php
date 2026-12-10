<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ALLOWED_ORIGINS', env('APP_ENV') === 'local' ? 'http://localhost:8082,http://127.0.0.1:8082' : '')),
    ))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'Authorization', 'X-Observability-Cache-Secret', 'X-XSRF-TOKEN', 'X-Expected-User-Id', 'X-Requested-With', 'Range'],
    'exposed_headers' => ['Accept-Ranges', 'Content-Length', 'Content-Range', 'Retry-After'],
    'max_age' => 86400,
    'supports_credentials' => true,
];
