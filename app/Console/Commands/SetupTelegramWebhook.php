<?php

namespace App\Console\Commands;

use App\Services\Notification\TelegramNotificationService;
use Illuminate\Console\Command;

class SetupTelegramWebhook extends Command
{
    protected $signature = 'telegram:setup-webhook
                            {--url= : Override the webhook URL (defaults to APP_URL/api/v1/telegram/webhook)}
                            {--remove : Remove the currently registered webhook}';

    protected $description = 'Register (or remove) the Kova Telegram Bot webhook and bot command menu';

    public function handle(TelegramNotificationService $telegram): int
    {
        if (! $telegram->isConfigured()) {
            $this->error('Telegram Bot Token is not configured in Admin Settings -> Notification Settings.');

            return self::FAILURE;
        }

        if ($this->option('remove')) {
            $res = $telegram->deleteWebhook();
            if ($res['ok'] ?? false) {
                $this->info('Telegram webhook removed successfully.');

                return self::SUCCESS;
            }
            $this->error('Failed to remove webhook: '.($res['description'] ?? 'Unknown error'));

            return self::FAILURE;
        }

        $customUrl = $this->option('url') ? (string) $this->option('url') : null;
        $result = $telegram->syncWebhook($customUrl);

        if (! $result['ok']) {
            $this->error('Failed to set webhook: '.($result['webhook']['description'] ?? 'Unknown error'));

            return self::FAILURE;
        }

        $botUsername = $result['bot']['username'] ?? $telegram->getBotUsername() ?? 'unknown';
        $this->info("Telegram webhook registered at: {$result['webhook_url']}");
        $this->info("Bot: @{$botUsername}");
        $this->info('Commands synced: /start, /status, /logout, /help');

        return self::SUCCESS;
    }
}
