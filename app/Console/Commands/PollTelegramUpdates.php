<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\v1\TelegramWebhookController;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class PollTelegramUpdates extends Command
{
    protected $signature = 'telegram:poll {--timeout=25 : Long-poll timeout in seconds}';

    protected $description = 'Run the Kova Telegram Bot locally using long-polling (no HTTPS/webhook required)';

    public function handle(
        TelegramNotificationService $telegram,
        TelegramWebhookController $webhookController
    ): int {
        $token = $telegram->getBotToken();
        if (! $token) {
            $this->error('Telegram Bot Token is not configured. Save it in Admin Console -> Security & Settings -> Notification Settings.');

            return self::FAILURE;
        }

        // Telegram disallows getUpdates while a webhook is set, so remove any active webhook first.
        $telegram->deleteWebhook();

        // Also sync the bot command menu (/start, /status, /logout, /help)
        Http::timeout(10)->post("https://api.telegram.org/bot{$token}/setMyCommands", [
            'commands' => [
                ['command' => 'start', 'description' => 'Open Kova Bot menu (Login / Exit)'],
                ['command' => 'status', 'description' => 'Check your logged-in account'],
                ['command' => 'logout', 'description' => 'Log out and stop notifications'],
                ['command' => 'help', 'description' => 'Show available commands'],
            ],
        ]);

        $me = Http::timeout(10)->get("https://api.telegram.org/bot{$token}/getMe")->json('result');
        $botUsername = $me['username'] ?? $telegram->getBotUsername() ?? 'KovaBot';

        $this->info("🤖 Kova Telegram Bot (@{$botUsername}) is now listening locally via long-polling.");
        $this->line('Open Telegram, message @'.$botUsername.' with /start, and press Ctrl+C here to stop.');

        $offset = 0;
        $timeout = max(5, min(50, (int) $this->option('timeout')));

        while (true) {
            try {
                $response = Http::timeout($timeout + 10)->get("https://api.telegram.org/bot{$token}/getUpdates", [
                    'offset' => $offset,
                    'timeout' => $timeout,
                    'allowed_updates' => ['message', 'callback_query'],
                ]);

                if (! $response->successful() || ! ($response->json('ok') === true)) {
                    $this->warn('Telegram getUpdates error: '.$response->body());
                    sleep(3);
                    continue;
                }

                $updates = $response->json('result', []);
                foreach ($updates as $update) {
                    $updateId = (int) ($update['update_id'] ?? 0);
                    if ($updateId >= $offset) {
                        $offset = $updateId + 1;
                    }

                    $chatId = $update['message']['chat']['id']
                        ?? $update['callback_query']['message']['chat']['id']
                        ?? 'unknown';
                    $summary = isset($update['callback_query']['data'])
                        ? 'button: '.$update['callback_query']['data']
                        : (isset($update['message']['text']) ? 'message received' : 'update');

                    $this->line("[".now()->format('H:i:s')."] chat={$chatId} ({$summary})");

                    try {
                        $webhookController->processUpdate($update);
                    } catch (\Throwable $e) {
                        $this->error('Error handling update: '.$e->getMessage());
                    }
                }
            } catch (\Throwable $e) {
                $this->warn('Polling exception: '.$e->getMessage());
                sleep(3);
            }
        }
    }
}
