<?php

namespace App\Services\Notification;

use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\StoreApplication;
use App\Models\TelegramConnection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramNotificationService
{
    /**
     * Resolve the Telegram bot token dynamically from Platform Settings (Admin Console).
     */
    public function getBotToken(?string $override = null): ?string
    {
        if (! empty($override)) {
            return trim($override);
        }

        $setting = trim((string) PlatformSetting::get('telegram_bot_token', ''));

        return $setting !== '' ? $setting : null;
    }

    /**
     * Resolve the Telegram bot username dynamically from Platform Settings (without leading "@").
     */
    public function getBotUsername(): ?string
    {
        $setting = ltrim(trim((string) PlatformSetting::get('telegram_bot_username', '')), '@');

        return $setting !== '' ? $setting : null;
    }

    /**
     * Resolve the Telegram webhook URL dynamically from Platform Settings.
     */
    public function getWebhookUrl(): ?string
    {
        $setting = trim((string) PlatformSetting::get('telegram_webhook_url', ''));

        return $setting !== '' ? $setting : null;
    }

    /**
     * Resolve the webhook secret token dynamically from Platform Settings.
     */
    public function getWebhookSecret(): ?string
    {
        $setting = trim((string) PlatformSetting::get('telegram_webhook_secret', ''));

        return $setting !== '' ? $setting : null;
    }

    /**
     * Master switch controlled dynamically by Root Admin in Notification Settings.
     */
    public function isNotificationsEnabled(): bool
    {
        return filter_var(
            PlatformSetting::get('telegram_notifications_enabled', false),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    /**
     * Resolve the frontend base URL (no trailing slash).
     */
    public function getFrontendUrl(): string
    {
        return rtrim((string) config('services.frontend.url', 'https://kovashops.store'), '/');
    }

    public function isConfigured(): bool
    {
        return $this->getBotToken() !== null;
    }

    /**
     * Send a message synchronously via the Telegram Bot API.
     *
     * @param  array<string, mixed>|null  $replyMarkup
     */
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

            // If the user blocked the bot or deleted the chat, automatically log them out.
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

    /**
     * Delete a sensitive message (such as a user's password message) from a Telegram chat.
     */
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
            // Non-fatal if Telegram doesn't permit deleting the message
        }
    }

    /**
     * Deliver a Telegram notification immediately (no background queue worker required).
     *
     * @param  array<string, mixed>|null  $replyMarkup
     */
    public function dispatchMessage(
        string $chatId,
        string $message,
        ?array $replyMarkup = null,
        ?string $botToken = null
    ): bool {
        return $this->sendMessage($chatId, $message, $botToken, $replyMarkup);
    }

    /**
     * Determine whether this user connects as an Admin or Seller.
     */
    public function resolveRoleScope(User $user): string
    {
        $user->loadMissing('roles');

        return $user->isAdmin()
            ? TelegramConnection::ROLE_ADMIN
            : TelegramConnection::ROLE_SELLER;
    }

    /**
     * Link a Telegram chat to a Kova User (Seller or Admin) after in-bot login.
     */
    public function connectChatToUser(
        User $user,
        string $chatId,
        ?string $telegramUserId = null,
        ?string $username = null,
        ?string $firstName = null
    ): TelegramConnection {
        $roleScope = $this->resolveRoleScope($user);

        return DB::transaction(function () use ($user, $chatId, $telegramUserId, $username, $firstName, $roleScope) {
            // Ensure this chat is not still attached to a different account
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

    /**
     * Log out a chat from the Telegram bot.
     */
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

    /**
     * Human-readable role label for Telegram greetings and /status.
     */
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

    /**
     * ADMIN-ONLY NOTIFICATION:
     * Notify logged-in Admins (plus optional legacy fallback admin chat_id) about a new store request.
     * Sellers NEVER receive store request notifications.
     */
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

    /**
     * SELLER-ONLY NOTIFICATION:
     * Notify ONLY the logged-in Seller(s) of the specific store about a new order.
     * Admins and other stores NEVER receive this notification.
     */
    public function notifyStoreNewOrder(Order $childOrder): bool
    {
        if (! $this->isConfigured() || ! $this->isNotificationsEnabled()) {
            return false;
        }

        $childOrder->loadMissing(['store.owner', 'parent', 'items']);
        $store = $childOrder->store;
        if (! $store) {
            return false;
        }

        $chatIds = $this->resolveStoreChatIds($store->id, (int) $store->user_id);
        if (empty($chatIds)) {
            return false;
        }

        $storeName = htmlspecialchars((string) $store->name, ENT_QUOTES, 'UTF-8');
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

        $message = "📦 <b>New Order Received for {$storeName}!</b>\n\n".
            "<b>Order Number:</b> #{$orderNumber}\n".
            "<b>Amount:</b> {$amount} {$currency}\n".
            $itemsLine.
            "<b>Customer:</b> {$customerName} ({$customerPhone})\n".
            "<b>Payment Method:</b> {$paymentMethod}\n".
            "<b>Payment Status:</b> {$paymentStatus}\n\n".
            'Open your Kova Seller Center to process this order.';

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

    /**
     * When a Bakong KHQR order is paid, notify ONLY the Seller's store (keeping Seller and Admin notifications strictly separate).
     */
    public function notifyOrderPaid(Order $childOrder): bool
    {
        return $this->notifyStoreNewOrder($childOrder);
    }

    /**
     * Register the webhook URL and bot command menu with Telegram.
     *
     * @return array{ok: bool, webhook_url: string, webhook: array<string, mixed>, commands: array<string, mixed>, bot: array<string, mixed>|null}
     */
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

    /**
     * Remove the Telegram webhook.
     *
     * @return array<string, mixed>
     */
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

    /**
     * Build a Telegram inline keyboard with a single URL button.
     *
     * @return array<string, mixed>|null
     */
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

    /**
     * Resolve deduplicated active Telegram chat IDs for logged-in Admins ONLY.
     *
     * @return array<int, string>
     */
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

        // Backward-compatible fallback to static platform_settings admin chat ID,
        // ONLY when that chat_id is not already managed by an in-bot TelegramConnection
        // (so logging in as a Seller or logging out on that same Telegram account strictly blocks Admin alerts).
        $fallbackAdminChatId = trim((string) PlatformSetting::get('telegram_admin_chat_id', ''));
        if ($fallbackAdminChatId !== '' && ! TelegramConnection::where('chat_id', $fallbackAdminChatId)->exists()) {
            $chatIds[] = $fallbackAdminChatId;
        }

        return array_values(array_unique($chatIds));
    }

    /**
     * Resolve deduplicated active Telegram chat IDs for logged-in Seller(s) of a specific Store ONLY.
     *
     * @return array<int, string>
     */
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

        // Backward-compatible fallback to legacy store_settings telegram_chat_id,
        // ONLY when that chat_id is not already managed by an in-bot TelegramConnection.
        $legacyStoreChatId = trim((string) DB::table('store_settings')
            ->where('store_id', $storeId)
            ->where('key', 'telegram_chat_id')
            ->value('value'));

        if ($legacyStoreChatId !== '' && ! TelegramConnection::where('chat_id', $legacyStoreChatId)->exists()) {
            $chatIds[] = $legacyStoreChatId;
        }

        return array_values(array_unique($chatIds));
    }
}
