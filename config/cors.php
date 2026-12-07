<?php

$isProduction = env('APP_ENV', 'production') === 'production';

$frontendUrl = rtrim((string) env('FRONTEND_URL', $isProduction ? '' : 'http://localhost:5173'), '/');
$introUrl = rtrim((string) env('INTRO_URL', $isProduction ? '' : 'http://localhost:5174'), '/');

$extraOrigins = [
    $frontendUrl,
    $introUrl,
    'https://kovashops.store',
    'https://www.kovashops.store',
];

if (! $isProduction) {
    $extraOrigins = array_merge($extraOrigins, [
        'http://localhost:5173',
        'http://127.0.0.1:5173',
        'http://localhost:5174',
        'http://127.0.0.1:5174',
    ]);
}

if ($frontendUrl !== '') {
    if (preg_match('#^(https?://)www\.(.+)$#i', $frontendUrl, $m)) {
        $extraOrigins[] = $m[1].$m[2];
    } elseif (preg_match('#^(https?://)([^/]+)$#i', $frontendUrl, $m) && ! str_contains($m[2], 'localhost') && ! str_contains($m[2], '127.0.0.1')) {
        $extraOrigins[] = $m[1].'www.'.$m[2];
    }
}

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_unique(array_filter($extraOrigins))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
