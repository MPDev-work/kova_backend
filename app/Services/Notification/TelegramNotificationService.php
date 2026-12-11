<?php

namespace App\Services\Notification;

use App\Jobs\SendTelegramMessageJob;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\StoreApplication;
use App\Models\TelegramConnection;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramNotificationService
{
    public function getBotToken(?string $override = null): ?string
    {
        $trimmedOverride = trim((string) $override);
        if ($trimmedOverride !== '') {
            return $trimmedOverride;
        }

        $setting = trim((string) PlatformSetting::get('telegram_bot_token', ''));

        return $this->decryptSecretValue($setting);
    }

    public function getBotUsername(): ?string
    {
        $setting = ltrim(trim((string) PlatformSetting::get('telegram_bot_username', '')), '@');

        return $setting !== '' ? $setting : null;
    }

    public function getWebhookUrl(): ?string
    {
        $setting = trim((string) PlatformSetting::get('telegram_webhook_url', ''));

        return $setting !== '' ? $setting : null;
    }

    public function getWebhookSecret(): ?string
    {
        $setting = trim((string) PlatformSetting::get('telegram_webhook_secret', ''));

        return $this->decryptSecretValue($setting);
    }

    public function maskSecret(?string $secret): ?string
    {
        if (! is_string($secret) || $secret === '') {
            return null;
        }

        if (strlen($secret) >= 12) {
            return substr($secret, 0, 4).'••••••••'.substr($secret, -4);
        }

        return '••••••••';
    }

    protected function decryptSecretValue(string $raw): ?string
    {
        if ($raw === '') {
            return null;
        }

        try {
            $decrypted = trim(Crypt::decryptString($raw));

            return $decrypted !== '' ? $decrypted : null;
        } catch (DecryptException) {
            return $raw;
        }
    }

    public function isNotificationsEnabled(): bool
    {
        return filter_var(
            PlatformSetting::get('telegram_notifications_enabled', false),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    public function getFrontendUrl(): string
    {
        return rtrim((string) config('services.frontend.url', 'https://kovashops.store'), '/');
    }

    public function isConfigured(): bool
    {
        return $this->getBotToken() !== null;
    }

    public function sendMessage(
        string $chatId,
        string $message,
        ?string $botToken = null,
        ?array $replyMarkup = null
    ): bool {
        $token = $this->getBotToken($botToken);
        if (empty($token) || empty($chatId)) {
            return false;
        }

        $url = "https://api.telegram.org/bot{$token}/sendMessage";

        $payload = [
            'chat_id' => $chatId,
            'text' => $message,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];

        if (! empty($replyMarkup)) {
            $payload['reply_markup'] = $replyMarkup;
        }

        try {
            $response = Http::timeout(10)->post($url, $payload);

            if ($response->successful()) {
                TelegramConnection::where('chat_id', $chatId)
                    ->where('is_active', true)
                    ->update(['last_notified_at' => now()]);

                return true;
            }

            if ($response->status() === 403) {
                TelegramConnection::where('chat_id', $chatId)
                    ->where('is_active', true)
                    ->update([
                        'is_active' => false,
                        'disconnected_at' => now(),
                    ]);
                Log::info('Telegram connection auto-logged out after 403 Forbidden', [
                    'chat_id' => $chatId,
                ]);
            } else {
                Log::warning('Telegram sendMessage returned error', [
                    'chat_id' => $chatId,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
            }

            return false;
        } catch (\Throwable $e) {
            Log::warning('Telegram notification failed: '.$e->getMessage());

            return false;
        }
    }

    public function deleteMessage(string $chatId, int $messageId): void
    {
        $token = $this->getBotToken();
        if (empty($token) || $chatId === '' || $messageId <= 0) {
            return;
        }

        try {
            Http::timeout(5)->post("https://api.telegram.org/bot{$token}/deleteMessage", [
                'chat_id' => $chatId,
                'message_id' => $messageId,
            ]);
        } catch (\Throwable) {
        }
    }

    public function dispatchMessage(
        string $chatId,
        string $message,
        ?array $replyMarkup = null,
        ?string $botToken = null
    ): bool {
        if (config('services.telegram.use_queue', false) && config('queue.default') !== 'sync' && ! app()->runningUnitTests()) {
            if (empty($chatId) || empty($this->getBotToken($botToken))) {
                return false;
            }

            try {
                SendTelegramMessageJob::dispatch($chatId, $message, $replyMarkup, $botToken);

                return true;
            } catch (\Throwable $e) {
                Log::warning('Telegram job dispatch failed, falling back to sync send: '.$e->getMessage());
            }
        }

        return $this->sendMessage($chatId, $message, $botToken, $replyMarkup);
    }

    public function resolveRoleScope(User $user): string
    {
        $user->loadMissing('roles');

        return $user->isAdmin()
            ? TelegramConnection::ROLE_ADMIN
            : TelegramConnection::ROLE_SELLER;
    }

    public function connectChatToUser(
        User $user,
        string $chatId,
        ?string $telegramUserId = null,
        ?string $username = null,
        ?string $firstName = null
    ): TelegramConnection {
        $roleScope = $this->resolveRoleScope($user);

        return DB::transaction(function () use ($user, $chatId, $telegramUserId, $username, $firstName, $roleScope) {
            TelegramConnection::where('chat_id', $chatId)
                ->where('user_id', '!=', $user->id)
                ->delete();

            return TelegramConnection::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'chat_id' => $chatId,
                    'telegram_user_id' => $telegramUserId,
                    'telegram_username' => $username,
                    'telegram_first_name' => $firstName,
                    'role_scope' => $roleScope,
                    'is_active' => true,
                    'connected_at' => now(),
                    'disconnected_at' => null,
                ]
            );
        });
    }

    public function disconnectByChatId(string $chatId): ?TelegramConnection
    {
        $connection = TelegramConnection::where('chat_id', $chatId)
            ->where('is_active', true)
            ->with('user')
            ->first();

        if (! $connection) {
            return null;
        }

        $connection->disconnect();

        return $connection;
    }

    public function describeUserRole(User $user): string
    {
        $user->loadMissing(['roles', 'store']);

        if ($user->isAdmin()) {
            return 'Root Admin';
        }

        if ($user->store?->name) {
            return "Seller ({$user->store->name})";
        }

        if ($user->isStoreOwner()) {
            return 'Seller';
        }

        return 'Store Staff';
    }

    public function notifyAdminNewStoreApplication(StoreApplication $application): bool
    {
        if (! $this->isConfigured() || ! $this->isNotificationsEnabled()) {
            return false;
        }

        $application->loadMissing('user');
        $chatIds = $this->resolveAdminChatIds();

        if (empty($chatIds)) {
            return false;
        }

        $storeName = htmlspecialchars((string) $application->store_name, ENT_QUOTES, 'UTF-8');
        $applicantName = htmlspecialchars((string) ($application->user?->name ?? 'Applicant'), ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars((string) $application->email, ENT_QUOTES, 'UTF-8');
        $phone = htmlspecialchars((string) $application->phone, ENT_QUOTES, 'UTF-8');
        $address = htmlspecialchars((string) ($application->store_address ?: 'Cambodia'), ENT_QUOTES, 'UTF-8');
        $statusLabel = ucfirst((string) ($application->status ?: 'pending'));

        $message = "🏪 <b>New Store Request Received!</b>\n\n".
            "<b>Store Name:</b> {$storeName}\n".
            "<b>Applicant:</b> {$applicantName}\n".
            "<b>Email:</b> {$email}\n".
            "<b>Phone:</b> {$phone}\n".
            "<b>Location:</b> {$address}\n".
            "<b>Status:</b> {$statusLabel}\n\n".
            'Please review and approve or reject this request in the Kova Admin Console.';

        $replyMarkup = $this->buildUrlButton(
            'Review Store Requests',
            $this->getFrontendUrl().'/admin/store-applications'
        );

        $dispatched = false;
        foreach ($chatIds as $chatId) {
            if ($this->dispatchMessage($chatId, $message, $replyMarkup)) {
                $dispatched = true;
            }
        }

        return $dispatched;
    }

    public function notifyStoreNewOrder(Order $childOrder): bool
    {
        return $this->sendStoreOrderAlert(
            $childOrder,
            '📦',
            'New Order Received for %s!',
            'Open your Kova Seller Center to process this order.'
        );
    }

    public function notifyOrderPaid(Order $childOrder): bool
    {
        return $this->sendStoreOrderAlert(
            $childOrder,
            '✅',
            'Payment Confirmed for %s!',
            'Payment has been verified. Open your Kova Seller Center to fulfill this order.'
        );
    }

    protected function sendStoreOrderAlert(
        Order $childOrder,
        string $headerEmoji,
        string $headerTitleTemplate,
        string $footerLine
    ): bool {
        if (! $this->isConfigured()) {
            Log::info('Telegram store order notification skipped', [
                'reason' => 'bot_token_missing',
                'order_id' => $childOrder->id,
                'store_id' => $childOrder->store_id,
            ]);

            return false;
        }

        if (! $this->isNotificationsEnabled()) {
            Log::info('Telegram store order notification skipped', [
                'reason' => 'notifications_disabled',
                'order_id' => $childOrder->id,
                'store_id' => $childOrder->store_id,
            ]);

            return false;
        }

        $childOrder->loadMissing(['store.owner', 'parent', 'items']);
        $store = $childOrder->store;
        if (! $store) {
            Log::info('Telegram store order notification skipped', [
                'reason' => 'store_not_found',
                'order_id' => $childOrder->id,
                'store_id' => $childOrder->store_id,
            ]);

            return false;
        }

        $chatIds = $this->resolveStoreChatIds($store->id, (int) $store->user_id);
        if (empty($chatIds)) {
            Log::info('Telegram store order notification skipped', [
                'reason' => 'no_store_chat_id_linked',
                'order_id' => $childOrder->id,
                'store_id' => $store->id,
            ]);

            return false;
        }

        $storeName = htmlspecialchars((string) $store->name, ENT_QUOTES, 'UTF-8');
        $headerTitle = sprintf($headerTitleTemplate, $storeName);
        $orderNumber = htmlspecialchars((string) ($childOrder->order_number ?: $childOrder->parent?->order_number), ENT_QUOTES, 'UTF-8');
        $searchOrderNumber = $childOrder->parent?->order_number ?: $childOrder->order_number;
        $customerName = htmlspecialchars((string) ($childOrder->customer_name ?: 'Customer'), ENT_QUOTES, 'UTF-8');
        $customerPhone = htmlspecialchars((string) ($childOrder->customer_phone ?: 'N/A'), ENT_QUOTES, 'UTF-8');
        $amount = number_format((float) $childOrder->total_amount, 2);
        $currency = htmlspecialchars((string) ($childOrder->currency ?: 'USD'), ENT_QUOTES, 'UTF-8');
        $paymentMethod = $childOrder->payment_method === 'bakong_khqr' ? 'Bakong KHQR' : 'Cash on Delivery';
        $paymentStatus = ucfirst((string) ($childOrder->payment_status ?: 'pending'));
        $itemCount = $childOrder->items->sum('quantity') ?: $childOrder->items->count();
        $itemsLine = $itemCount > 0 ? "<b>Items:</b> {$itemCount}\n" : '';

        $message = "{$headerEmoji} <b>{$headerTitle}</b>\n\n".
            "<b>Order Number:</b> #{$orderNumber}\n".
            "<b>Amount:</b> {$amount} {$currency}\n".
            $itemsLine.
            "<b>Customer:</b> {$customerName} ({$customerPhone})\n".
            "<b>Payment Method:</b> {$paymentMethod}\n".
            "<b>Payment Status:</b> {$paymentStatus}\n\n".
            $footerLine;

        $replyMarkup = $this->buildUrlButton(
            'Open Order in Seller Center',
            $this->getFrontendUrl().'/seller/orders?search='.urlencode((string) $searchOrderNumber)
        );

        $dispatched = false;
        foreach ($chatIds as $chatId) {
            if ($this->dispatchMessage($chatId, $message, $replyMarkup)) {
                $dispatched = true;
            }
        }

        return $dispatched;
    }

    public function syncWebhook(?string $webhookUrl = null): array
    {
        $token = $this->getBotToken();
        if (! $token) {
            return [
                'ok' => false,
                'webhook_url' => '',
                'webhook' => ['ok' => false, 'description' => 'Telegram bot token is not configured.'],
                'commands' => ['ok' => false],
                'bot' => null,
            ];
        }

        $targetUrl = $webhookUrl
            ?: $this->getWebhookUrl()
            ?: rtrim((string) config('app.url'), '/').'/api/v1/telegram/webhook';
        $secret = $this->getWebhookSecret();

        $webhookPayload = [
            'url' => $targetUrl,
            'allowed_updates' => ['message', 'callback_query'],
        ];
        if (! empty($secret)) {
            $webhookPayload['secret_token'] = $secret;
        }

        $webhookResponse = Http::timeout(15)
            ->post("https://api.telegram.org/bot{$token}/setWebhook", $webhookPayload)
            ->json() ?? ['ok' => false];

        $commandsResponse = Http::timeout(15)
            ->post("https://api.telegram.org/bot{$token}/setMyCommands", [
                'commands' => [
                    ['command' => 'start', 'description' => 'Open Kova Bot menu (Login / Exit)'],
                    ['command' => 'status', 'description' => 'Check your logged-in account'],
                    ['command' => 'logout', 'description' => 'Log out and stop notifications'],
                    ['command' => 'help', 'description' => 'Show available commands'],
                ],
            ])
            ->json() ?? ['ok' => false];

        $botInfo = null;
        $meResponse = Http::timeout(10)->get("https://api.telegram.org/bot{$token}/getMe");
        if ($meResponse->successful() && ($meResponse->json('ok') === true)) {
            $botInfo = $meResponse->json('result');
            if (! empty($botInfo['username']) && empty($this->getBotUsername())) {
                PlatformSetting::set('telegram_bot_username', (string) $botInfo['username'], 'notification', 'string', false);
            }
        }

        return [
            'ok' => (bool) ($webhookResponse['ok'] ?? false),
            'webhook_url' => $targetUrl,
            'webhook' => $webhookResponse,
            'commands' => $commandsResponse,
            'bot' => $botInfo,
        ];
    }

    public function deleteWebhook(): array
    {
        $token = $this->getBotToken();
        if (! $token) {
            return ['ok' => false, 'description' => 'Telegram bot token is not configured.'];
        }

        return Http::timeout(15)
            ->post("https://api.telegram.org/bot{$token}/deleteWebhook")
            ->json() ?? ['ok' => false];
    }

    public function buildUrlButton(string $label, string $url): ?array
    {
        if (! str_starts_with($url, 'https://')) {
            return null;
        }

        return [
            'inline_keyboard' => [
                [
                    ['text' => $label, 'url' => $url],
                ],
            ],
        ];
    }

    protected function resolveAdminChatIds(): array
    {
        $chatIds = TelegramConnection::active()
            ->where('role_scope', TelegramConnection::ROLE_ADMIN)
            ->whereHas('user', function ($userQuery) {
                $userQuery->where('status', 'active')
                    ->whereHas('roles', fn ($roleQuery) => $roleQuery->whereIn('slug', ['admin', 'root_admin']));
            })
            ->pluck('chat_id')
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->all();

        $fallbackAdminChatId = trim((string) PlatformSetting::get('telegram_admin_chat_id', ''));
        if ($fallbackAdminChatId !== '' && ! TelegramConnection::where('chat_id', $fallbackAdminChatId)->exists()) {
            $chatIds[] = $fallbackAdminChatId;
        }

        return array_values(array_unique($chatIds));
    }

    protected function resolveStoreChatIds(int $storeId, int $ownerUserId): array
    {
        $memberUserIds = DB::table('store_members')
            ->where('store_id', $storeId)
            ->where('is_active', true)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $recipientUserIds = array_values(array_unique(array_filter(array_merge([$ownerUserId], $memberUserIds))));

        $chatIds = [];
        if (! empty($recipientUserIds)) {
            $chatIds = TelegramConnection::active()
                ->where('role_scope', TelegramConnection::ROLE_SELLER)
                ->whereIn('user_id', $recipientUserIds)
                ->whereHas('user', fn ($q) => $q->where('status', 'active'))
                ->pluck('chat_id')
                ->filter()
                ->map(fn ($id) => (string) $id)
                ->all();
        }

        $legacyStoreChatId = trim((string) DB::table('store_settings')
            ->where('store_id', $storeId)
            ->where('key', 'telegram_chat_id')
            ->value('value'));

        if ($legacyStoreChatId !== '' && ! TelegramConnection::where('chat_id', $legacyStoreChatId)->where('is_active', true)->exists()) {
            $chatIds[] = $legacyStoreChatId;
        }

        return array_values(array_unique($chatIds));
    }
}
