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

    public function handle(Request $request): JsonResponse
    {
        $expectedSecret = $this->telegram->getWebhookSecret();
        if (empty($expectedSecret) && app()->environment('production')) {
            return response()->json(['ok' => false, 'message' => 'Webhook secret is not configured.'], 403);
        }

        if (! empty($expectedSecret)) {
            $providedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
            if (! hash_equals($expectedSecret, $providedSecret)) {
                return response()->json(['ok' => false, 'message' => 'Unauthorized webhook request.'], 403);
            }
        }

        $this->processUpdate($request->all());

        return response()->json(['ok' => true]);
    }

    public function processUpdate(array $payload): void
    {
        if (! empty($payload['callback_query'])) {
            $this->handleCallbackQuery($payload['callback_query']);

            return;
        }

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

        if (str_starts_with($text, '/')) {
            $parts = preg_split('/\s+/', $text, 2) ?: [];
            $command = explode('@', strtolower((string) ($parts[0] ?? '')))[0];

            if ($command === '/start') {
                $payloadToken = trim((string) ($parts[1] ?? ''));
                if ($payloadToken !== '') {
                    $this->handleStartWithToken($chatId, $payloadToken, $telegramUserId, $username, $firstName);

                    return;
                }

                $this->handleStart($chatId);

                return;
            }

            match ($command) {
                '/login' => $this->startLoginFlow($chatId),
                '/exit', '/cancel' => $this->handleExit($chatId),
                '/logout' => $this->handleLogout($chatId),
                '/status' => $this->handleStatus($chatId),
                '/help' => $this->handleHelp($chatId),
                default => $this->handleStart($chatId),
            };

            return;
        }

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

        $lower = strtolower($text);
        match ($lower) {
            'login' => $this->startLoginFlow($chatId),
            'exit' => $this->handleExit($chatId),
            'logout' => $this->handleLogout($chatId),
            'status' => $this->handleStatus($chatId),
            default => $this->handleStart($chatId),
        };
    }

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

        if (! $this->isPasswordLoginAllowed()) {
            $this->telegram->sendMessage(
                $chatId,
                "👋 <b>Welcome to the Kova Notification Bot!</b>\n\n".
                'To connect your Kova <b>Seller</b> or <b>Admin</b> account, open your Kova dashboard and use the <b>Connect Telegram</b> deep-link (<code>/start &lt;token&gt;</code>).',
                null,
                $this->exitOnlyKeyboard()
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

    protected function handleStartWithToken(
        string $chatId,
        string $payloadToken,
        ?string $telegramUserId,
        ?string $username,
        ?string $firstName
    ): void {
        $this->clearState($chatId);

        $tokenData = preg_match('/^[A-Za-z0-9_-]+$/', $payloadToken)
            ? Cache::pull("telegram_link_token:{$payloadToken}")
            : null;

        if (! is_array($tokenData) || empty($tokenData['user_id'])) {
            $this->telegram->sendMessage(
                $chatId,
                "⚠️ <b>Invalid or expired link</b>\n\n".
                'This Telegram link is invalid or has expired. Please generate a new link from your Kova dashboard.',
                null,
                $this->isPasswordLoginAllowed() ? $this->loginOrExitKeyboard() : $this->exitOnlyKeyboard()
            );

            return;
        }

        $user = User::with(['roles', 'store'])->find((int) $tokenData['user_id']);
        if (! $user || $user->status !== 'active') {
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
                'Only approved Kova <b>Sellers</b> and <b>Administrators</b> can link to this bot.',
                null,
                $this->exitOnlyKeyboard()
            );

            return;
        }

        $connection = $this->telegram->connectChatToUser(
            $user,
            $chatId,
            $telegramUserId,
            $username,
            $firstName
        );

        AuditLog::log('telegram_linked', TelegramConnection::class, $connection->id, $user->store?->id, null, [
            'chat_id' => $chatId,
            'role_scope' => $connection->role_scope,
            'source' => 'telegram_deep_link',
        ], $user->id);

        $this->telegram->sendMessage(
            $chatId,
            $this->buildWelcomeGreeting($user, $connection->role_scope),
            null,
            $this->loggedInKeyboard()
        );
    }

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

        if (! $this->isPasswordLoginAllowed()) {
            $this->sendPasswordLoginDisabledMessage($chatId);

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

    protected function handleEmailInput(string $chatId, string $rawEmail): void
    {
        if (! $this->isPasswordLoginAllowed()) {
            $this->sendPasswordLoginDisabledMessage($chatId);

            return;
        }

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

    protected function handlePasswordInput(
        string $chatId,
        int $messageId,
        string $email,
        string $password,
        ?string $telegramUserId,
        ?string $username,
        ?string $firstName
    ): void {
        if ($messageId > 0) {
            $this->telegram->deleteMessage($chatId, $messageId);
        }

        $this->clearState($chatId);

        if (! $this->isPasswordLoginAllowed()) {
            $this->sendPasswordLoginDisabledMessage($chatId);

            return;
        }

        $normalizedEmail = strtolower(trim($email));
        $attemptKey = $this->attemptKey($chatId);
        $emailAttemptKey = $this->emailAttemptKey($normalizedEmail);
        $attempts = (int) Cache::get($attemptKey, 0);
        $emailAttempts = $normalizedEmail !== '' ? (int) Cache::get($emailAttemptKey, 0) : 0;
        if ($attempts >= self::MAX_LOGIN_ATTEMPTS || $emailAttempts >= self::MAX_LOGIN_ATTEMPTS) {
            $waitMinutes = $emailAttempts >= self::MAX_LOGIN_ATTEMPTS ? 15 : 5;
            $this->telegram->sendMessage(
                $chatId,
                "⏳ <b>Too many failed login attempts</b>\n\n".
                "Please wait {$waitMinutes} minutes before trying again.",
                null,
                $this->exitOnlyKeyboard()
            );

            return;
        }

        $user = User::where('email', $normalizedEmail)
            ->with(['roles', 'store'])
            ->first();

        if (! $user || ! Hash::check($password, (string) $user->password)) {
            Cache::put($attemptKey, $attempts + 1, now()->addMinutes(5));
            if ($normalizedEmail !== '') {
                Cache::put($emailAttemptKey, $emailAttempts + 1, now()->addMinutes(15));
            }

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

        Cache::forget($attemptKey);
        if ($normalizedEmail !== '') {
            Cache::forget($emailAttemptKey);
        }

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

        $this->telegram->sendMessage(
            $chatId,
            $this->buildWelcomeGreeting($user, $connection->role_scope),
            null,
            $this->loggedInKeyboard()
        );
    }

    protected function buildWelcomeGreeting(User $user, string $roleScope): string
    {
        $name = htmlspecialchars($user->name, ENT_QUOTES, 'UTF-8');
        $roleLabel = htmlspecialchars($this->telegram->describeUserRole($user), ENT_QUOTES, 'UTF-8');

        if ($roleScope === TelegramConnection::ROLE_ADMIN) {
            return "🎉 <b>Welcome, {$name}!</b>\n\n".
                "You are successfully logged in as <b>{$roleLabel}</b>.\n\n".
                "🏪 You will now receive instant notifications here whenever a <b>new store request</b> is submitted.\n\n".
                'Send /logout or tap <b>Logout</b> anytime to stop notifications.';
        }

        return "🎉 <b>Welcome, {$name}!</b>\n\n".
            "You are successfully logged in as <b>{$roleLabel}</b>.\n\n".
            "📦 You will now receive instant notifications here whenever your store receives a <b>new order</b>.\n\n".
            'Send /logout or tap <b>Logout</b> anytime to stop notifications.';
    }

    protected function isPasswordLoginAllowed(): bool
    {
        return filter_var(
            config('services.telegram.allow_password_login', env('TELEGRAM_ALLOW_PASSWORD_LOGIN', true)),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    protected function sendPasswordLoginDisabledMessage(string $chatId): void
    {
        $this->clearState($chatId);
        $this->telegram->sendMessage(
            $chatId,
            "🔗 <b>Dashboard Link Required</b>\n\n".
            'Chat password login is disabled. Please use the <b>Connect Telegram</b> deep-link (<code>/start &lt;token&gt;</code>) from your Kova dashboard instead of entering passwords in chat.',
            null,
            $this->exitOnlyKeyboard()
        );
    }

    protected function handleExit(string $chatId): void
    {
        $this->clearState($chatId);

        $this->telegram->sendMessage(
            $chatId,
            "👋 <b>Exited.</b>\n\nSend /start anytime when you want to log in."
        );
    }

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
        $email = htmlspecialchars((string) ($user->email ?: 'N/A'), ENT_QUOTES, 'UTF-8');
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
            }
        }
    }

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

    protected function emailAttemptKey(string $email): string
    {
        return 'telegram_bot_email_attempts:'.md5(strtolower(trim($email)));
    }

    protected function getState(string $chatId): ?array
    {
        $val = Cache::get($this->stateKey($chatId));

        return is_array($val) ? $val : null;
    }

    protected function setState(string $chatId, array $state): void
    {
        Cache::put($this->stateKey($chatId), $state, now()->addMinutes(self::STATE_TTL_MINUTES));
    }

    protected function clearState(string $chatId): void
    {
        Cache::forget($this->stateKey($chatId));
    }
}
