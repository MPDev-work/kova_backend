<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PlatformSetting;
use App\Services\Bakong\BakongService;
use App\Services\Cloudinary\MediaService;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

class AdminPlatformSettingController extends Controller
{
    public function __construct(
        protected BakongService $bakongService,
        protected MediaService $mediaService,
        protected TelegramNotificationService $telegramService
    ) {}

    private const ENV_MANAGED_KEYS = [
        'bakong_environment',
        'bakong_api_url',
    ];

    private const TELEGRAM_SECRET_KEYS = [
        'telegram_bot_token',
        'telegram_webhook_secret',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->ensureBakongSettingsExist();
        $this->ensureTelegramSettingsExist();

        $settings = PlatformSetting::whereNotIn('key', self::ENV_MANAGED_KEYS)
            ->orderBy('group')
            ->orderBy('key')
            ->get();

        $formatted = $settings->map(function (PlatformSetting $setting) {
            $arr = $setting->toArray();

            if ($setting->key === BakongService::PLATFORM_TOKEN_KEY) {
                $arr['value'] = '';
                $arr['is_secret'] = true;
                $arr['has_value'] = $this->bakongService->isPlatformTokenConfigured();
                $arr['masked_value'] = $this->bakongService->getPlatformTokenMasked();
                $arr['expires_at'] = $this->bakongService->getPlatformTokenExpiry()?->toIso8601String();
            } elseif (in_array($setting->key, self::TELEGRAM_SECRET_KEYS, true)) {
                $plain = $setting->key === 'telegram_bot_token'
                    ? $this->telegramService->getBotToken()
                    : $this->telegramService->getWebhookSecret();
                $arr['value'] = '';
                $arr['is_secret'] = true;
                $arr['has_value'] = ! empty($plain);
                $arr['masked_value'] = $this->telegramService->maskSecret($plain);
            }

            return $arr;
        });

        return $this->successResponse($formatted->groupBy('group'));
    }

    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'settings' => ['required', 'array'],
            'settings.*.key' => ['required', 'string'],
            'settings.*.value' => ['nullable'],
        ]);

        $this->ensureBakongSettingsExist();
        $this->ensureTelegramSettingsExist();

        $updated = [];
        foreach ($request->input('settings') as $item) {
            $key = (string) $item['key'];
            $value = $item['value'];

            if (in_array($key, self::ENV_MANAGED_KEYS, true)) {
                continue;
            }

            if ($key === BakongService::PLATFORM_TOKEN_KEY) {
                $trimmed = is_string($value) ? trim($value) : '';
                if ($trimmed === '') {
                    continue;
                }

                $setting = $this->bakongService->setPlatformToken($trimmed);
                $updated[] = [
                    'id' => $setting->id,
                    'key' => $setting->key,
                    'group' => $setting->group,
                    'is_secret' => true,
                    'has_value' => true,
                    'masked_value' => $this->bakongService->getPlatformTokenMasked(),
                    'expires_at' => $this->bakongService->getPlatformTokenExpiry()?->toIso8601String(),
                ];

                AuditLog::log(
                    'platform_bakong_token_updated',
                    PlatformSetting::class,
                    $setting->id,
                    null,
                    null,
                    ['masked_value' => $this->bakongService->getPlatformTokenMasked()],
                    $request->user()->id
                );

                continue;
            }

            if (in_array($key, self::TELEGRAM_SECRET_KEYS, true)) {
                $trimmed = is_string($value) ? trim($value) : '';
                if ($trimmed === '') {
                    continue;
                }

                $setting = PlatformSetting::where('key', $key)->first();
                if ($setting) {
                    $setting->value = Crypt::encryptString($trimmed);
                    $setting->save();
                    Cache::forget("platform_setting_{$key}");

                    $masked = $this->telegramService->maskSecret($trimmed);
                    $updated[] = [
                        'id' => $setting->id,
                        'key' => $setting->key,
                        'group' => $setting->group,
                        'value' => '',
                        'is_secret' => true,
                        'has_value' => true,
                        'masked_value' => $masked,
                    ];

                    AuditLog::log(
                        'platform_setting_updated',
                        PlatformSetting::class,
                        $setting->id,
                        null,
                        ['key' => $key, 'val' => '[redacted]'],
                        ['key' => $key, 'masked_value' => $masked],
                        $request->user()->id
                    );
                }

                continue;
            }

            $setting = PlatformSetting::where('key', $key)->first();
            if ($setting) {
                $old = $setting->value;
                $setting->value = is_array($value) ? json_encode($value) : (string) $value;
                $setting->save();
                Cache::forget("platform_setting_{$key}");

                if (
                    is_string($old)
                    && $old !== ''
                    && $old !== $setting->value
                    && str_contains($old, 'res.cloudinary.com')
                ) {
                    $this->mediaService->scheduleDeleteByUrlOrMedia($old);
                }

                $updated[] = $setting;
                AuditLog::log('platform_setting_updated', PlatformSetting::class, $setting->id, null, ['val' => $old], ['val' => $setting->value], $request->user()->id);
            }
        }

        return $this->successResponse($updated, 'Platform settings updated successfully.');
    }

    protected function ensureBakongSettingsExist(): void
    {
        PlatformSetting::firstOrCreate(
            ['key' => BakongService::PLATFORM_TOKEN_KEY],
            [
                'value' => '',
                'group' => 'bakong',
                'type' => 'string',
                'is_public' => false,
                'description' => 'Centralized NBC Bakong Open API JWT token (encrypted at rest) used to generate and verify KHQR payments for all stores.',
            ]
        );
    }

    protected function ensureTelegramSettingsExist(): void
    {
        $defaults = [
            [
                'key' => 'telegram_bot_token',
                'value' => '',
                'type' => 'string',
                'description' => 'Telegram Bot API Token from @BotFather',
            ],
            [
                'key' => 'telegram_bot_username',
                'value' => '',
                'type' => 'string',
                'description' => 'Telegram Bot Username (without @)',
            ],
            [
                'key' => 'telegram_webhook_url',
                'value' => '',
                'type' => 'string',
                'description' => 'Public HTTPS Webhook URL (e.g. https://api.kovashops.store/api/v1/telegram/webhook)',
            ],
            [
                'key' => 'telegram_webhook_secret',
                'value' => '',
                'type' => 'string',
                'description' => 'Optional Webhook Secret Token (X-Telegram-Bot-Api-Secret-Token)',
            ],
            [
                'key' => 'telegram_admin_chat_id',
                'value' => '',
                'type' => 'string',
                'description' => 'Fallback Telegram Admin Chat ID for platform notifications',
            ],
            [
                'key' => 'telegram_notifications_enabled',
                'value' => 'false',
                'type' => 'boolean',
                'description' => 'Master switch to enable or disable all Telegram notifications',
            ],
        ];

        foreach ($defaults as $item) {
            PlatformSetting::firstOrCreate(
                ['key' => $item['key']],
                [
                    'value' => $item['value'],
                    'group' => 'notification',
                    'type' => $item['type'],
                    'is_public' => false,
                    'description' => $item['description'],
                ]
            );
        }
    }
}
