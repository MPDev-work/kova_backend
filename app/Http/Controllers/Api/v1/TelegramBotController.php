<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class TelegramBotController extends Controller
{
    public function __construct(
        protected TelegramNotificationService $telegram
    ) {}

    public function generateLinkToken(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->errorResponse('Unauthenticated.', null, 401);
        }

        $user->loadMissing(['roles', 'store']);
        if ($user->status !== 'active' || ! $user->canUseTelegramBot()) {
            return $this->errorResponse('Only sellers and admins can link a Telegram account.', null, 403);
        }

        $token = Str::random(32);
        Cache::put("telegram_link_token:{$token}", ['user_id' => $user->id], now()->addMinutes(5));

        $rawUsername = trim((string) PlatformSetting::get('telegram_bot_username', ''));
        if ($rawUsername === '') {
            $rawUsername = trim((string) config('services.telegram.bot_username', ''));
        }
        $botUsername = ltrim($rawUsername, '@');
        $deepLink = $botUsername !== '' ? "https://t.me/{$botUsername}?start={$token}" : null;

        return $this->successResponse([
            'token' => $token,
            'deep_link' => $deepLink,
            'expires_in_seconds' => 300,
        ], 'Telegram link token generated.');
    }

    public function syncWebhook(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'webhook_url' => ['nullable', 'url', 'max:500'],
        ]);

        if (! $this->telegram->isConfigured()) {
            return $this->errorResponse('Save your Telegram Bot Token first before syncing the webhook.', null, 422);
        }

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
