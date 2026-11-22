<?php

return [
    'environment' => env('BAKONG_ENVIRONMENT', 'production'),
    'api_url' => env('BAKONG_API_URL', 'https://api-bakong.nbc.gov.kh'),
    'api_token' => env('BAKONG_API_TOKEN'),
    'timeout' => env('BAKONG_HTTP_TIMEOUT', 30),
    'qr_expiration_minutes' => env('BAKONG_QR_EXPIRATION_MINUTES', 15),
];
