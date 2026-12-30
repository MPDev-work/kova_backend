<?php

$appUrl = rtrim((string) env('APP_URL', 'http://localhost:8000'), '/');
$resolveOAuthRedirect = static function (mixed $raw, string $fallbackPath) use ($appUrl): string {
    $value = trim((string) $raw, " \t\n\r\0\x0B\"'");
    if ($value === '') {
        return $appUrl.$fallbackPath;
    }

    return str_replace('${APP_URL}', $appUrl, $value);
};
$trimEnv = static function (string $key): ?string {
    $value = trim((string) env($key, ''), " \t\n\r\0\x0B\"'");

    return $value !== '' ? $value : null;
};

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY', env('RESEND_KEY')),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => $trimEnv('GOOGLE_CLIENT_ID'),
        'client_secret' => $trimEnv('GOOGLE_CLIENT_SECRET'),
        'redirect' => $resolveOAuthRedirect(env('GOOGLE_REDIRECT_URI'), '/api/v1/auth/google/callback'),
    ],

    'facebook' => [
        'client_id' => $trimEnv('FACEBOOK_CLIENT_ID'),
        'client_secret' => $trimEnv('FACEBOOK_CLIENT_SECRET'),
        'redirect' => $resolveOAuthRedirect(env('FACEBOOK_REDIRECT_URI'), '/api/v1/auth/facebook/callback'),
    ],

    'frontend' => [
        'url' => env('FRONTEND_URL', 'http://localhost:5173'),
    ],

    'telegram' => [
        'bot_username' => $trimEnv('TELEGRAM_BOT_USERNAME'),
        'use_queue' => filter_var(env('TELEGRAM_USE_QUEUE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'sms' => [
        'driver' => env('SMS_DRIVER', ''),
        'plasgate' => [
            'url' => env('PLASGATE_API_URL', 'https://cloudapi.plasgate.com/rest/send'),
            'private_key' => env('PLASGATE_PRIVATE_KEY'),
            'secret' => env('PLASGATE_SECRET'),
            'sender' => env('PLASGATE_SENDER', 'Kova'),
        ],
        'twilio' => [
            'sid' => env('TWILIO_ACCOUNT_SID'),
            'token' => env('TWILIO_AUTH_TOKEN'),
            'from' => env('TWILIO_FROM'),
        ],
        'vonage' => [
            'api_key' => env('VONAGE_API_KEY'),
            'api_secret' => env('VONAGE_API_SECRET'),
            'from' => env('VONAGE_FROM', 'Kova'),
        ],
    ],

];
