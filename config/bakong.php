<?php

return [
    'environment' => env('BAKONG_ENVIRONMENT', 'production'),
    'api_url' => env('BAKONG_API_URL', 'https://api-bakong.nbc.gov.kh'),
    'api_token' => env('BAKONG_API_TOKEN'),
    'timeout' => env('BAKONG_HTTP_TIMEOUT', 30),
    // Fixed-amount KHQR codes always expire exactly 5 minutes (300s) server-side.
    'qr_expiration_minutes' => 5,
    // Bounded window after expiry during which a genuinely paid transaction can still be recovered.
    'late_payment_recovery_window_minutes' => env('BAKONG_LATE_PAYMENT_RECOVERY_WINDOW_MINUTES', 60),
];
