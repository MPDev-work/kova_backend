<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TelegramBotController extends Controller
{
    public function __construct(
        protected TelegramNotificationService $telegram
    ) {}

    /**
     * Root Admin: register/refresh the Telegram webhook URL and bot command menu
     * using the dynamic settings saved in Admin Console -> Notification Settings.
     */
    public function syncWebhook(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'webhook_url' => ['nullable', 'url', 'max:500'],
        ]);

        if (! $this->telegram->isConfigured()) {
            return $this->errorResponse('Save your Telegram Bot Token first before syncing the webhook.', null, 422);
        }

        // Priority: explicit request override -> dynamic PlatformSetting telegram_webhook_url -> current HTTPS host -> HTTPS APP_URL
        $targetUrl = $validated['webhook_url'] ?? $this->telegram->getWebhookUrl();

        if (! $targetUrl) {
            $configuredBase = rtrim((string) config('app.url'), '/');
            $isForwardedHttps = strtolower((string) $request->header('X-Forwarded-Proto', '')) === 'https';

            if ($request->isSecure() || $isForwardedHttps) {
                $targetUrl = 'https://'.$request->getHttpHost().'/api/v1/telegram/webhook';
            } elseif (str_starts_with($configuredBase, 'https://')) {
                $targetUrl = $configuredBase.'/api/v1/telegram/webhook';
            }
        }

        if (! $targetUrl || ! str_starts_with(strtolower($targetUrl), 'https://')) {
            return $this->errorResponse(
                'Enter a public HTTPS URL in "Telegram Webhook Url" (e.g. https://api.kovashops.store/api/v1/telegram/webhook) and Save, or run "php artisan telegram:poll" for local testing.',
                null,
                422
            );
        }

        $result = $this->telegram->syncWebhook($targetUrl);

        if (! $result['ok']) {
            $desc = (string) ($result['webhook']['description'] ?? 'Telegram rejected the webhook URL (HTTPS is required).');

            return $this->errorResponse($desc, $result, 422);
        }

        return $this->successResponse($result, 'Telegram webhook and bot commands synced successfully.');
    }
}
