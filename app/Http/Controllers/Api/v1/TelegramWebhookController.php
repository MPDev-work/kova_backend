<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

class TelegramWebhookController extends Controller
{
    protected const STATE_TTL_MINUTES = 5;

    protected const MAX_LOGIN_ATTEMPTS = 5;

    public function __construct(
        protected TelegramNotificationService $telegram
    ) {}

    /**
     * Handle incoming Telegram Bot webhook updates.
     * Flow: /start -> [Login] [Exit] -> Email -> Password -> Role-based Greeting & Notifications.
     */
    public function handle(Request $request): JsonResponse
    {
        $expectedSecret = $this->telegram->getWebhookSecret();
        if (! empty($expectedSecret)) {
            $providedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
            if (! hash_equals($expectedSecret, $providedSecret)) {
                return response()->json(['ok' => false, 'message' => 'Unauthorized webhook request.'], 403);
            }
        }

        $this->processUpdate($request->all());

        return response()->json(['ok' => true]);
    }

    /**
     * Process a single Telegram update payload (used by both production webhook and local `php artisan telegram:poll`).
     *
     * @param  array<string, mixed>  $payload
     */
    public function processUpdate(array $payload): void
    {
        // 1. Inline button callbacks (Login, Exit, Logout, Status)
        if (! empty($payload['callback_query'])) {
            $this->handleCallbackQuery($payload['callback_query']);

            return;
        }

        // 2. Incoming text messages
        $message = $payload['message'] ?? null;
        if (! is_array($message)) {
            return;
        }

        $chatId = isset($message['chat']['id']) ? (string) $message['chat']['id'] : '';
        $messageId = isset($message['message_id']) ? (int) $message['message_id'] : 0;
        $text = trim((string) ($message['text'] ?? ''));

        if ($chatId === '' || $text === '') {
            return;
        }

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $telegramUserId = isset($from['id']) ? (string) $from['id'] : null;
        $username = isset($from['username']) ? (string) $from['username'] : null;
        $firstName = isset($from['first_name']) ? (string) $from['first_name'] : null;

        // Check for slash commands first (always interrupt any in-progress prompt)
        if (str_starts_with($text, '/')) {
            $parts = preg_split('/\s+/', $text, 2) ?: [];
            $command = explode('@', strtolower((string) ($parts[0] ?? '')))[0];

            match ($command) {
                '/start' => $this->handleStart($chatId),
                '/login' => $this->startLoginFlow($chatId),
                '/exit', '/cancel' => $this->handleExit($chatId),
                '/logout' => $this->handleLogout($chatId),
                '/status' => $this->handleStatus($chatId),
                '/help' => $this->handleHelp($chatId),
                default => $this->handleStart($chatId),
            };

            return;
        }

        // Check if this chat is mid-way through email -> password login
        $state = $this->getState($chatId);
        if (is_array($state)) {
            $step = (string) ($state['step'] ?? '');

            if ($step === 'awaiting_email') {
                $this->handleEmailInput($chatId, $text);

                return;
            }

            if ($step === 'awaiting_password') {
                $this->handlePasswordInput(
                    $chatId,
                    $messageId,
                    (string) ($state['email'] ?? ''),
                    $text,
                    $telegramUserId,
                    $username,
                    $firstName
                );

                return;
            }
        }

        // Plain-text fallback for Login / Exit / Logout
        $lower = strtolower($text);
        match ($lower) {
            'login' => $this->startLoginFlow($chatId),
            'exit' => $this->handleExit($chatId),
            'logout' => $this->handleLogout($chatId),
            'status' => $this->handleStatus($chatId),
            default => $this->handleStart($chatId),
        };
    }

    /**
     * /start:
     * - If logged out: show welcome message with two buttons: [Login] and [Exit].
     * - If already logged in: show current session with [Status] and [Logout].
     */
    protected function handleStart(string $chatId): void
    {
        $this->clearState($chatId);

        $existing = TelegramConnection::active()
            ->where('chat_id', $chatId)
            ->with('user.roles', 'user.store')
            ->first();

        if ($existing && $existing->user) {
            $user = $existing->user;
            $name = htmlspecialchars($user->name, ENT_QUOTES, 'UTF-8');
            $roleLabel = htmlspecialchars($this->telegram->describeUserRole($user), ENT_QUOTES, 'UTF-8');
            $alertText = $existing->role_scope === TelegramConnection::ROLE_ADMIN
                ? '🏪 New store requests'
                : '📦 New orders for your store';

            $this->telegram->sendMessage(
                $chatId,
                "👋 <b>Welcome back, {$name}!</b>\n\n".
                "You are logged in as <b>{$roleLabel}</b>.\n".
                "<b>Active notifications:</b> {$alertText}",
                null,
                $this->loggedInKeyboard()
            );

            return;
        }

        $this->telegram->sendMessage(
            $chatId,
            "👋 <b>Welcome to the Kova Notification Bot!</b>\n\n".
            "Log in with your Kova <b>Seller</b> or <b>Admin</b> account to receive instant notifications:\n".
            "• <b>Sellers:</b> New orders for your store\n".
            "• <b>Admins:</b> New store requests\n\n".
            'Choose an option below to continue:',
            null,
            $this->loginOrExitKeyboard()
        );
    }

    /**
     * User clicked Login (or typed /login): prompt for email.
     */
    protected function startLoginFlow(string $chatId): void
    {
        $existing = TelegramConnection::active()
            ->where('chat_id', $chatId)
            ->with('user')
            ->first();

        if ($existing && $existing->user) {
            $name = htmlspecialchars($existing->user->name, ENT_QUOTES, 'UTF-8');
            $this->telegram->sendMessage(
                $chatId,
                "ℹ️ You are already logged in as <b>{$name}</b>.\n\n".
                'Tap <b>Logout</b> first if you want to switch to a different account.',
                null,
                $this->loggedInKeyboard()
            );

            return;
        }

        $this->setState($chatId, ['step' => 'awaiting_email']);

        $this->telegram->sendMessage(
            $chatId,
            "📧 <b>Step 1 of 2 — Email</b>\n\n".
            'Please enter your Kova account <b>email address</b>:',
            null,
            $this->exitOnlyKeyboard()
        );
    }

    /**
     * Step 1: Receive and validate email, then prompt for password.
     */
    protected function handleEmailInput(string $chatId, string $rawEmail): void
    {
        $email = strtolower(trim($rawEmail));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->telegram->sendMessage(
                $chatId,
                "⚠️ That doesn't look like a valid email address.\n\n".
                'Please enter a valid <b>email address</b> (e.g. seller@example.com), or tap <b>Exit</b>:',
                null,
                $this->exitOnlyKeyboard()
            );

            return;
        }

        $this->setState($chatId, [
            'step' => 'awaiting_password',
            'email' => $email,
        ]);

        $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
        $this->telegram->sendMessage(
            $chatId,
            "🔑 <b>Step 2 of 2 — Password</b>\n\n".
            "Email: <code>{$safeEmail}</code>\n".
            'Please enter your <b>password</b> (your message will be deleted right after verification):',
            null,
            $this->exitOnlyKeyboard()
        );
    }

    /**
     * Step 2: Verify email + password, delete password message, connect user, and send role-specific greeting.
     */
    protected function handlePasswordInput(
        string $chatId,
        int $messageId,
        string $email,
        string $password,
        ?string $telegramUserId,
        ?string $username,
        ?string $firstName
    ): void {
        // Immediately delete the user's password message from Telegram chat for privacy
        if ($messageId > 0) {
            $this->telegram->deleteMessage($chatId, $messageId);
        }

        $this->clearState($chatId);

        // Simple brute-force guard per chat
        $attemptKey = $this->attemptKey($chatId);
        $attempts = (int) Cache::get($attemptKey, 0);
        if ($attempts >= self::MAX_LOGIN_ATTEMPTS) {
            $this->telegram->sendMessage(
                $chatId,
                "⏳ <b>Too many failed login attempts</b>\n\n".
                'Please wait 5 minutes before trying again.',
                null,
                $this->exitOnlyKeyboard()
            );

            return;
        }

        $user = User::where('email', strtolower(trim($email)))
            ->with(['roles', 'store'])
            ->first();

        if (! $user || ! Hash::check($password, (string) $user->password)) {
            Cache::put($attemptKey, $attempts + 1, now()->addMinutes(5));

            $this->telegram->sendMessage(
                $chatId,
                "❌ <b>Incorrect email or password.</b>\n\n".
                'Tap <b>Login</b> to try again or <b>Exit</b> to cancel.',
                null,
                $this->loginOrExitKeyboard()
            );

            return;
        }

        if ($user->status !== 'active') {
            $this->telegram->sendMessage(
                $chatId,
                "🚫 <b>Account inactive</b>\n\n".
                'Your Kova account is currently suspended or inactive. Please contact Kova support.',
                null,
                $this->exitOnlyKeyboard()
            );

            return;
        }

        if (! $user->canUseTelegramBot()) {
            $this->telegram->sendMessage(
                $chatId,
                "🚫 <b>Seller or Admin account required</b>\n\n".
                'Only approved Kova <b>Sellers</b> and <b>Administrators</b> can log in to this bot.',
                null,
                $this->loginOrExitKeyboard()
            );

            return;
        }

        // Valid Seller or Admin credentials!
        Cache::forget($attemptKey);

        $connection = $this->telegram->connectChatToUser(
            $user,
            $chatId,
            $telegramUserId,
            $username,
            $firstName
        );

        AuditLog::log('telegram_connected', TelegramConnection::class, $connection->id, $user->store?->id, null, [
            'chat_id' => $chatId,
            'role_scope' => $connection->role_scope,
            'source' => 'telegram_bot_login',
        ], $user->id);

        $name = htmlspecialchars($user->name, ENT_QUOTES, 'UTF-8');
        $roleLabel = htmlspecialchars($this->telegram->describeUserRole($user), ENT_QUOTES, 'UTF-8');

        if ($connection->role_scope === TelegramConnection::ROLE_ADMIN) {
            $greeting = "🎉 <b>Welcome, {$name}!</b>\n\n".
                "You are successfully logged in as <b>{$roleLabel}</b>.\n\n".
                "🏪 You will now receive instant notifications here whenever a <b>new store request</b> is submitted.\n\n".
                'Send /logout or tap <b>Logout</b> anytime to stop notifications.';
        } else {
            $greeting = "🎉 <b>Welcome, {$name}!</b>\n\n".
                "You are successfully logged in as <b>{$roleLabel}</b>.\n\n".
                "📦 You will now receive instant notifications here whenever your store receives a <b>new order</b>.\n\n".
                'Send /logout or tap <b>Logout</b> anytime to stop notifications.';
        }

        $this->telegram->sendMessage(
            $chatId,
            $greeting,
            null,
            $this->loggedInKeyboard()
        );
    }

    /**
     * User clicked Exit (or typed /exit): cancel login flow and say goodbye.
     */
    protected function handleExit(string $chatId): void
    {
        $this->clearState($chatId);

        $this->telegram->sendMessage(
            $chatId,
            "👋 <b>Exited.</b>\n\nSend /start anytime when you want to log in."
        );
    }

    /**
     * User clicked Logout (or typed /logout): deactivate connection & stop notifications.
     */
    protected function handleLogout(string $chatId): void
    {
        $this->clearState($chatId);
        $disconnected = $this->telegram->disconnectByChatId($chatId);

        if (! $disconnected) {
            $this->telegram->sendMessage(
                $chatId,
                'ℹ️ You are not currently logged in. Choose an option below:',
                null,
                $this->loginOrExitKeyboard()
            );

            return;
        }

        AuditLog::log('telegram_disconnected', TelegramConnection::class, $disconnected->id, null, null, [
            'chat_id' => $chatId,
            'source' => 'telegram_bot_logout',
        ], $disconnected->user_id);

        $name = htmlspecialchars((string) ($disconnected->user?->name ?? 'your account'), ENT_QUOTES, 'UTF-8');
        $this->telegram->sendMessage(
            $chatId,
            "🔒 <b>Logged out successfully</b>\n\n".
            "Signed out of <b>{$name}</b>. You will no longer receive notifications in this chat.\n\n".
            'Choose an option below to log in again or exit:',
            null,
            $this->loginOrExitKeyboard()
        );
    }

    /**
     * /status: show active session details.
     */
    protected function handleStatus(string $chatId): void
    {
        $connection = TelegramConnection::active()
            ->where('chat_id', $chatId)
            ->with('user.roles', 'user.store')
            ->first();

        if (! $connection || ! $connection->user) {
            $this->telegram->sendMessage(
                $chatId,
                "⚪ <b>Not logged in</b>\n\nChoose <b>Login</b> to connect your Kova Seller or Admin account:",
                null,
                $this->loginOrExitKeyboard()
            );

            return;
        }

        $user = $connection->user;
        $name = htmlspecialchars($user->name, ENT_QUOTES, 'UTF-8');
        $email = htmlspecialchars($user->email, ENT_QUOTES, 'UTF-8');
        $roleLabel = htmlspecialchars($this->telegram->describeUserRole($user), ENT_QUOTES, 'UTF-8');
        $notificationScope = $connection->role_scope === TelegramConnection::ROLE_ADMIN
            ? '🏪 New Store Requests (Admin only)'
            : '📦 New Store Orders (Your store only)';

        $this->telegram->sendMessage(
            $chatId,
            "🟢 <b>Logged in to Kova</b>\n\n".
            "<b>Name:</b> {$name}\n".
            "<b>Email:</b> {$email}\n".
            "<b>Role:</b> {$roleLabel}\n".
            "<b>Notifications:</b> {$notificationScope}",
            null,
            $this->loggedInKeyboard()
        );
    }

    protected function handleHelp(string $chatId): void
    {
        $this->telegram->sendMessage(
            $chatId,
            "🤖 <b>Kova Bot Commands</b>\n\n".
            "/start — Open menu (Login / Exit)\n".
            "/status — Check your logged-in account\n".
            "/logout — Log out and stop notifications\n".
            '/help — Show this help message'
        );
    }

    /**
     * @param  array<string, mixed>  $callbackQuery
     */
    protected function handleCallbackQuery(array $callbackQuery): void
    {
        $callbackId = (string) ($callbackQuery['id'] ?? '');
        $data = (string) ($callbackQuery['data'] ?? '');
        $chatId = isset($callbackQuery['message']['chat']['id'])
            ? (string) $callbackQuery['message']['chat']['id']
            : '';

        if ($chatId !== '') {
            match ($data) {
                'kova_login' => $this->startLoginFlow($chatId),
                'kova_exit' => $this->handleExit($chatId),
                'kova_logout' => $this->handleLogout($chatId),
                'kova_status' => $this->handleStatus($chatId),
                default => null,
            };
        }

        $token = $this->telegram->getBotToken();
        if ($token && $callbackId !== '') {
            try {
                Http::timeout(5)->post("https://api.telegram.org/bot{$token}/answerCallbackQuery", [
                    'callback_query_id' => $callbackId,
                ]);
            } catch (\Throwable) {
                // Ignore non-critical ack failures
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function loginOrExitKeyboard(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => '🔐 Login', 'callback_data' => 'kova_login'],
                    ['text' => '❌ Exit', 'callback_data' => 'kova_exit'],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function exitOnlyKeyboard(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => '❌ Exit', 'callback_data' => 'kova_exit'],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function loggedInKeyboard(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => '📊 Status', 'callback_data' => 'kova_status'],
                    ['text' => '🚪 Logout', 'callback_data' => 'kova_logout'],
                ],
            ],
        ];
    }

    protected function stateKey(string $chatId): string
    {
        return "telegram_bot_auth:{$chatId}";
    }

    protected function attemptKey(string $chatId): string
    {
        return "telegram_bot_attempts:{$chatId}";
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function getState(string $chatId): ?array
    {
        $val = Cache::get($this->stateKey($chatId));

        return is_array($val) ? $val : null;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected function setState(string $chatId, array $state): void
    {
        Cache::put($this->stateKey($chatId), $state, now()->addMinutes(self::STATE_TTL_MINUTES));
    }

    protected function clearState(string $chatId): void
    {
        Cache::forget($this->stateKey($chatId));
    }
}
