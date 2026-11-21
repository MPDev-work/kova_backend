<?php

return [
    'environment' => env('BAKONG_ENVIRONMENT', 'sit'),
    'api_url' => env('BAKONG_API_URL', 'https://sit-api-bakong.nbc.gov.kh'),
    'timeout' => env('BAKONG_HTTP_TIMEOUT', 30),
    'qr_expiration_minutes' => env('BAKONG_QR_EXPIRATION_MINUTES', 15),
];
