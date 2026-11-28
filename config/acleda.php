<?php

return [
    /*
    |--------------------------------------------------------------------------
    | ACLEDA XPay / Payment Gateway Configuration
    |--------------------------------------------------------------------------
    | All merchant keys, endpoints, webhook secrets, and custom URL schemes
    | are driven from environment variables so sandbox and production can be
    | switched without code changes.
    */

    'enabled' => filter_var(env('ACLEDA_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    // Deeplink mode:
    // - 'acleda' (default): Uses official ACLEDA XPay / Toanchet Pay API when credentials are set,
    //   otherwise uses the configured ACLEDA custom URL scheme (never redirects to Bakong app).
    // - 'bakong': Uses NBC Bakong Open API (/v1/generate_deeplink_by_qr) which opens the Bakong app.
    'deeplink_mode' => strtolower(trim((string) env('ACLEDA_DEEPLINK_MODE', 'acleda'))),

    'environment' => env('ACLEDA_ENVIRONMENT', 'sandbox'), // sandbox | production

    // Official ACLEDA XPay / Payment Gateway API base URL & endpoints
    'api_base_url' => rtrim((string) env('ACLEDA_API_BASE_URL', ''), '/'),
    'create_endpoint' => '/'.ltrim((string) env('ACLEDA_CREATE_ENDPOINT', 'XPAY/v1/payments/create'), '/'),
    'status_endpoint' => '/'.ltrim((string) env('ACLEDA_STATUS_ENDPOINT', 'XPAY/v1/payments/status'), '/'),

    // Server-side merchant credentials (never exposed to the frontend)
    'merchant_id' => env('ACLEDA_MERCHANT_ID', ''),
    'login_id' => env('ACLEDA_LOGIN_ID', ''),
    'password' => env('ACLEDA_PASSWORD', ''),
    'signature_secret' => env('ACLEDA_SIGNATURE_SECRET', ''),
    'webhook_signature_header' => env('ACLEDA_WEBHOOK_SIGNATURE_HEADER', 'X-Acleda-Signature'),

    // Custom URL scheme & fallback app store URLs for ACLEDA Mobile
    'deeplink_scheme' => env('ACLEDA_DEEPLINK_SCHEME', 'acledamobile://'),
    'deeplink_template' => env('ACLEDA_DEEPLINK_TEMPLATE', ''),
    'ios_store_url' => env('ACLEDA_IOS_STORE_URL', 'https://apps.apple.com/kh/app/acleda-mobile/id1196285236'),
    'android_store_url' => env('ACLEDA_ANDROID_STORE_URL', 'https://play.google.com/store/apps/details?id=com.domain.acledabankqr'),

    // Return & callback URLs
    'return_url' => env('ACLEDA_RETURN_URL', rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/').'/checkout/acleda-return'),
    'return_deeplink' => env('ACLEDA_RETURN_DEEPLINK', ''),
    'callback_url' => env('ACLEDA_CALLBACK_URL', rtrim((string) env('APP_URL', 'http://localhost:8000'), '/').'/api/payments/acleda/webhook'),

    // App branding metadata (also used for Bakong Universal Link fallback if enabled)
    'app_name' => env('ACLEDA_APP_NAME', env('APP_NAME', 'Kova')),
    'app_icon_url' => env('ACLEDA_APP_ICON_URL', rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/').'/images/kova-logo.png'),

    // Timeouts & payment expiration
    'timeout' => (int) env('ACLEDA_HTTP_TIMEOUT', 30),
    'expiration_minutes' => max(5, (int) env('ACLEDA_EXPIRATION_MINUTES', 15)),
];
