<?php

namespace App\Jobs;

use App\Services\Notification\TelegramNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendTelegramMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 30, 120];

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     */
    public function __construct(
        public string $chatId,
        public string $message,
        public ?array $replyMarkup = null,
        public ?string $botToken = null,
    ) {}

    public function handle(TelegramNotificationService $telegram): void
    {
        $telegram->sendMessage($this->chatId, $this->message, $this->botToken, $this->replyMarkup);
    }
}
