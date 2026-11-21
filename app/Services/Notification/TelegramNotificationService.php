<?php

namespace App\Services\Notification;

use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Store;
use App\Models\StoreApplication;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramNotificationService
{
    /**
     * Send message via Telegram Bot.
     */
    public function sendMessage(string $chatId, string $message, ?string $botToken = null): bool
    {
        $token = $botToken ?: PlatformSetting::get('telegram_bot_token');
        if (empty($token) || empty($chatId)) {
            return false;
        }

        $url = "https://api.telegram.org/bot{$token}/sendMessage";

        try {
            $response = Http::timeout(10)->post($url, [
                'chat_id' => $chatId,
                'text' => $message,
                'parse_mode' => 'HTML',
            ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('Telegram notification failed: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Notify platform admin about a new store application.
     */
    public function notifyAdminNewStoreApplication(StoreApplication $application): bool
    {
        $enabled = PlatformSetting::get('telegram_notifications_enabled', false);
        $adminChatId = PlatformSetting::get('telegram_admin_chat_id');

        if (! $enabled || empty($adminChatId)) {
            return false;
        }

        $message = "🏪 <b>New Store Application Received!</b>\n\n".
            '<b>Store Name:</b> '.htmlspecialchars($application->store_name)."\n".
            '<b>Applicant:</b> '.htmlspecialchars($application->user->name)."\n".
            '<b>Email:</b> '.htmlspecialchars($application->email)."\n".
            '<b>Phone:</b> '.htmlspecialchars($application->phone)."\n".
            "<b>Status:</b> Pending Review\n\n".
            'Please log in to the admin dashboard to review and approve.';

        return $this->sendMessage($adminChatId, $message);
    }

    /**
     * Notify store owner about a new order.
     */
    public function notifyStoreNewOrder(Order $childOrder): bool
    {
        $store = $childOrder->store;
        if (! $store) {
            return false;
        }

        // Check if store has configured telegram notifications in store_settings
        $storeChatId = $store->settings()->where('key', 'telegram_chat_id')->value('value');
        if (empty($storeChatId)) {
            return false;
        }

        $storeName = htmlspecialchars($store->name, ENT_QUOTES, 'UTF-8');
        $message = "📦 <b>New Order Received for {$storeName}!</b>\n\n".
            "<b>Order Number:</b> #{$childOrder->order_number}\n".
            '<b>Amount:</b> '.number_format((float) $childOrder->total_amount, 2)." {$childOrder->currency}\n".
            '<b>Customer:</b> '.htmlspecialchars($childOrder->customer_name)."\n".
            '<b>Payment Status:</b> '.ucfirst($childOrder->payment_status)."\n\n".
            'Check your store dashboard for order processing.';

        return $this->sendMessage($storeChatId, $message);
    }

    /**
     * Notify customer or admin about order status update.
     */
    public function notifyOrderPaid(Order $childOrder): bool
    {
        $store = $childOrder->store;
        $adminChatId = PlatformSetting::get('telegram_admin_chat_id');
        $enabled = PlatformSetting::get('telegram_notifications_enabled', false);

        if ($enabled && ! empty($adminChatId)) {
            $msg = "✅ <b>Payment Verified!</b>\n\n".
                '<b>Store:</b> '.htmlspecialchars($store?->name ?? 'Unknown')."\n".
                "<b>Order:</b> #{$childOrder->order_number}\n".
                '<b>Amount:</b> '.number_format((float) $childOrder->total_amount, 2)." {$childOrder->currency}\n".
                "<b>Method:</b> Bakong KHQR\n".
                '<b>Timestamp:</b> '.now()->toDateTimeString();

            $this->sendMessage($adminChatId, $msg);
        }

        return $this->notifyStoreNewOrder($childOrder);
    }
}
