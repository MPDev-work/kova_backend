<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\Store;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionTelegramAndTicketsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['slug' => 'root_admin'], ['name' => 'Root Admin']);
        Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        Role::firstOrCreate(['slug' => 'store_owner'], ['name' => 'Store Owner']);
        Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer']);
    }

    public function test_telegram_webhook_rejects_missing_secret_in_production_env(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

        PlatformSetting::set('telegram_bot_token', 'test-bot-token', 'notification', 'string', false);
        PlatformSetting::set('telegram_webhook_secret', '', 'notification', 'string', false);

        // In testing environment, missing secret is allowed for local/testing convenience
        $this->postJson('/api/v1/telegram/webhook', [
            'message' => ['chat' => ['id' => 10001], 'text' => '/start'],
        ])->assertOk();

        // In production environment, missing secret must be rejected with 403
        $originalEnv = $this->app->environment();
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->postJson('/api/v1/telegram/webhook', [
                'message' => ['chat' => ['id' => 10001], 'text' => '/start'],
            ])->assertStatus(403)
                ->assertJson([
                    'ok' => false,
                    'message' => 'Webhook secret is not configured.',
                ]);
        } finally {
            $this->app->detectEnvironment(fn () => $originalEnv);
        }
    }

    public function test_telegram_bot_enforces_per_email_lockout_across_chat_ids_and_clears_on_success(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

        PlatformSetting::set('telegram_bot_token', 'test-bot-token', 'notification', 'string', false);
        PlatformSetting::set('telegram_webhook_secret', 'webhook-secret-xyz', 'notification', 'string', false);

        $seller = User::factory()->create([
            'name' => 'Rate Limited Seller',
            'email' => 'locked.seller@kova.store',
            'password' => Hash::make('CorrectPass123!'),
        ]);
        $seller->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        Store::create([
            'user_id' => $seller->id,
            'name' => 'Locked Store',
            'slug' => 'locked-store',
            'status' => 'approved',
        ]);

        $postWebhook = fn (array $payload) => $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-xyz')
            ->postJson('/api/v1/telegram/webhook', $payload);

        // 5 failed attempts from 5 DIFFERENT chat IDs targeting the same email
        for ($i = 1; $i <= 5; $i++) {
            $chatId = 70000 + $i;
            $postWebhook(['callback_query' => ['id' => "cb-{$i}", 'data' => 'kova_login', 'message' => ['chat' => ['id' => $chatId]]]])->assertOk();
            $postWebhook(['message' => ['chat' => ['id' => $chatId], 'message_id' => $i * 10, 'text' => 'LOCKED.SELLER@kova.store']])->assertOk();
            $postWebhook(['message' => ['chat' => ['id' => $chatId], 'message_id' => $i * 10 + 1, 'text' => 'WrongPass!']])->assertOk();
        }

        // 6th attempt from a brand-new chat_id with the CORRECT password must still be locked out
        $newChatId = 79999;
        $postWebhook(['callback_query' => ['id' => 'cb-6', 'data' => 'kova_login', 'message' => ['chat' => ['id' => $newChatId]]]])->assertOk();
        $postWebhook(['message' => ['chat' => ['id' => $newChatId], 'message_id' => 600, 'text' => 'locked.seller@kova.store']])->assertOk();
        $postWebhook(['message' => ['chat' => ['id' => $newChatId], 'message_id' => 601, 'text' => 'CorrectPass123!']])->assertOk();

        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === (string) $newChatId && str_contains($req['text'] ?? '', 'Too many failed login attempts'));
        $this->assertDatabaseCount('telegram_connections', 0);

        // Now test clearing email attempt counter on successful login after fewer than 5 failures
        $emailKey = 'telegram_bot_email_attempts:'.md5('locked.seller@kova.store');
        Cache::put($emailKey, 3, now()->addMinutes(15));

        $okChatId = 80001;
        $postWebhook(['callback_query' => ['id' => 'cb-ok', 'data' => 'kova_login', 'message' => ['chat' => ['id' => $okChatId]]]])->assertOk();
        $postWebhook(['message' => ['chat' => ['id' => $okChatId], 'message_id' => 700, 'text' => 'locked.seller@kova.store']])->assertOk();
        $postWebhook(['message' => ['chat' => ['id' => $okChatId], 'message_id' => 701, 'text' => 'CorrectPass123!']])->assertOk();

        $this->assertDatabaseHas('telegram_connections', [
            'user_id' => $seller->id,
            'chat_id' => (string) $okChatId,
            'is_active' => true,
        ]);
        $this->assertNull(Cache::get($emailKey));
    }

    public function test_telegram_secrets_are_encrypted_masked_not_overwritten_when_empty_and_not_leaked_in_audit_logs(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('slug', 'admin')->first()->id);
        Sanctum::actingAs($admin);

        $rawBotToken = '123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw';
        $rawWebhookSecret = 'whsec_super_secret_token_987654321';

        $updateResponse = $this->putJson('/api/v1/admin/settings', [
            'settings' => [
                ['key' => 'telegram_bot_token', 'value' => $rawBotToken],
                ['key' => 'telegram_webhook_secret', 'value' => $rawWebhookSecret],
            ],
        ])->assertOk();

        // Response must not expose raw secret values
        $this->assertStringNotContainsString($rawBotToken, $updateResponse->getContent());
        $this->assertStringNotContainsString($rawWebhookSecret, $updateResponse->getContent());

        // DB values must be encrypted (not plaintext) and decrypt cleanly
        $tokenRow = PlatformSetting::where('key', 'telegram_bot_token')->firstOrFail();
        $secretRow = PlatformSetting::where('key', 'telegram_webhook_secret')->firstOrFail();

        $this->assertNotSame($rawBotToken, $tokenRow->value);
        $this->assertNotSame($rawWebhookSecret, $secretRow->value);
        $this->assertSame($rawBotToken, Crypt::decryptString($tokenRow->value));
        $this->assertSame($rawWebhookSecret, Crypt::decryptString($secretRow->value));

        // TelegramNotificationService transparently decrypts encrypted values
        $telegramService = app(TelegramNotificationService::class);
        $this->assertSame($rawBotToken, $telegramService->getBotToken());
        $this->assertSame($rawWebhookSecret, $telegramService->getWebhookSecret());

        // GET /admin/settings returns masked metadata and empty value
        $indexResponse = $this->getJson('/api/v1/admin/settings')->assertOk();
        $this->assertStringNotContainsString($rawBotToken, $indexResponse->getContent());
        $this->assertStringNotContainsString($rawWebhookSecret, $indexResponse->getContent());

        $notificationSettings = collect($indexResponse->json('data.notification'));
        $tokenSetting = $notificationSettings->firstWhere('key', 'telegram_bot_token');
        $secretSetting = $notificationSettings->firstWhere('key', 'telegram_webhook_secret');

        $this->assertTrue($tokenSetting['is_secret'] ?? false);
        $this->assertTrue($tokenSetting['has_value'] ?? false);
        $this->assertSame('', $tokenSetting['value']);
        $this->assertNotEmpty($tokenSetting['masked_value']);

        $this->assertTrue($secretSetting['is_secret'] ?? false);
        $this->assertTrue($secretSetting['has_value'] ?? false);
        $this->assertSame('', $secretSetting['value']);
        $this->assertNotEmpty($secretSetting['masked_value']);

        // Audit logs must NEVER contain raw secrets
        $auditLogs = AuditLog::where('entity_type', PlatformSetting::class)->get();
        $this->assertNotEmpty($auditLogs);
        foreach ($auditLogs as $log) {
            $serialized = json_encode([$log->old_values, $log->new_values]);
            $this->assertStringNotContainsString($rawBotToken, $serialized);
            $this->assertStringNotContainsString($rawWebhookSecret, $serialized);
        }

        // Submitting empty strings must NOT overwrite existing encrypted values
        $this->putJson('/api/v1/admin/settings', [
            'settings' => [
                ['key' => 'telegram_bot_token', 'value' => ''],
                ['key' => 'telegram_webhook_secret', 'value' => '   '],
            ],
        ])->assertOk();

        $this->assertSame($rawBotToken, $telegramService->getBotToken());
        $this->assertSame($rawWebhookSecret, $telegramService->getWebhookSecret());

        // Legacy plaintext fallback still works
        PlatformSetting::set('telegram_bot_token', 'legacy-plain-bot-token', 'notification', 'string', false);
        $this->assertSame('legacy-plain-bot-token', $telegramService->getBotToken());
    }

    public function test_blocked_ticket_reply_returns_http_403_for_customer_store_and_admin(): void
    {
        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $seller = User::factory()->create();
        $seller->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $seller->id,
            'name' => 'Blocked Chat Store',
            'slug' => 'blocked-chat-store',
            'status' => 'approved',
        ]);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('slug', 'admin')->first()->id);

        $storeTicket = SupportTicket::create([
            'user_id' => $customer->id,
            'store_id' => $store->id,
            'ticket_number' => 'TCK-BLK-STORE',
            'subject' => 'Store chat',
            'message' => 'Hello store',
            'status' => 'open',
            'blocked_by_user_id' => $seller->id,
            'blocked_at' => now(),
        ]);

        $platformTicket = SupportTicket::create([
            'user_id' => $customer->id,
            'store_id' => null,
            'ticket_number' => 'TCK-BLK-ADMIN',
            'subject' => 'Admin chat',
            'message' => 'Hello admin',
            'status' => 'open',
            'blocked_by_user_id' => $admin->id,
            'blocked_at' => now(),
        ]);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/customer/tickets/{$storeTicket->id}/reply", [
            'message' => 'Can I reply?',
        ])->assertStatus(403)
            ->assertJsonPath('message', 'This conversation is blocked.');

        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/store-owner/tickets/{$storeTicket->id}/reply", [
            'message' => 'Seller reply on blocked',
        ])->assertStatus(403)
            ->assertJsonPath('message', 'This conversation is blocked.');

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/tickets/{$platformTicket->id}/reply", [
            'message' => 'Admin reply on blocked',
        ])->assertStatus(403)
            ->assertJsonPath('message', 'This conversation is blocked.');
    }

    public function test_admins_and_root_admins_receive_notifications_on_customer_support_ticket_and_reply(): void
    {
        $customer = User::factory()->create(['name' => 'Nary Customer']);
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $admin = User::factory()->create(['name' => 'Platform Admin']);
        $admin->roles()->attach(Role::where('slug', 'admin')->first()->id);

        $rootAdmin = User::factory()->create(['name' => 'Root Admin']);
        $rootAdmin->roles()->attach(Role::where('slug', 'root_admin')->first()->id);

        Sanctum::actingAs($customer);

        $createRes = $this->postJson('/api/v1/customer/tickets', [
            'subject' => 'Account Help',
            'message' => 'Need help with my order',
        ])->assertStatus(201);

        $ticketId = $createRes->json('data.id');

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $admin->id,
            'type' => 'message',
            'title' => 'New support message from Nary Customer',
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $rootAdmin->id,
            'type' => 'message',
            'title' => 'New support message from Nary Customer',
        ]);

        UserNotification::query()->delete();

        $this->postJson("/api/v1/customer/tickets/{$ticketId}/reply", [
            'message' => 'Following up on my support ticket',
        ])->assertStatus(201);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $admin->id,
            'type' => 'message',
            'title' => 'New reply from Nary Customer',
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $rootAdmin->id,
            'type' => 'message',
            'title' => 'New reply from Nary Customer',
        ]);
    }

    public function test_ticket_controllers_reject_non_http_attachments_oversized_metadata_and_excessive_bulk_ids_and_clamp_pagination(): void
    {
        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $seller = User::factory()->create();
        $seller->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $seller->id,
            'name' => 'Hardened Store',
            'slug' => 'hardened-store',
            'status' => 'approved',
        ]);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('slug', 'admin')->first()->id);

        $storeTicket = SupportTicket::create([
            'user_id' => $customer->id,
            'store_id' => $store->id,
            'ticket_number' => 'TCK-SEC-STORE',
            'subject' => 'Store inquiry',
            'message' => 'Initial',
            'status' => 'open',
        ]);

        $platformTicket = SupportTicket::create([
            'user_id' => $customer->id,
            'store_id' => null,
            'ticket_number' => 'TCK-SEC-ADMIN',
            'subject' => 'Admin inquiry',
            'message' => 'Initial',
            'status' => 'open',
        ]);

        $oversizedMetadata = ['blob' => str_repeat('A', 17000)];
        $tooManyIds = range(1, 101);

        // Customer endpoints
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/customer/tickets', [
            'message' => 'Bad attachment',
            'attachments' => ['javascript:alert(1)'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['attachments.0']);

        $this->postJson("/api/v1/customer/tickets/{$storeTicket->id}/reply", [
            'message' => 'Bad attachment',
            'attachments' => ['javascript:alert(1)'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['attachments.0']);

        $this->postJson("/api/v1/customer/tickets/{$storeTicket->id}/reply", [
            'message' => 'Too much metadata',
            'metadata' => $oversizedMetadata,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['metadata']);

        $this->postJson('/api/v1/customer/tickets/bulk-action', [
            'action' => 'mark_read',
            'ticket_ids' => $tooManyIds,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['ticket_ids']);

        // Valid https attachment still works
        $this->postJson("/api/v1/customer/tickets/{$storeTicket->id}/reply", [
            'message' => 'Valid attachment',
            'attachments' => ['https://res.cloudinary.com/demo/image/upload/valid.jpg'],
        ])->assertStatus(201);

        // Pagination clamped to 1..100
        $this->getJson('/api/v1/customer/tickets?per_page=5000')
            ->assertOk()
            ->assertJsonPath('data.per_page', 100);
        $this->getJson('/api/v1/customer/tickets?per_page=0')
            ->assertOk()
            ->assertJsonPath('data.per_page', 1);
        $this->getJson('/api/v1/customer/reviews?per_page=5000')
            ->assertOk()
            ->assertJsonPath('data.per_page', 100);
        $this->getJson('/api/v1/customer/reviews?per_page=-5')
            ->assertOk()
            ->assertJsonPath('data.per_page', 1);

        // Store owner endpoints
        Sanctum::actingAs($seller);
        $this->postJson("/api/v1/store-owner/tickets/{$storeTicket->id}/reply", [
            'message' => 'Bad attachment',
            'attachments' => ['javascript:alert(1)'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['attachments.0']);

        $this->postJson("/api/v1/store-owner/tickets/{$storeTicket->id}/reply", [
            'message' => 'Too much metadata',
            'metadata' => $oversizedMetadata,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['metadata']);

        $this->postJson('/api/v1/store-owner/tickets/bulk-action', [
            'action' => 'mark_read',
            'ticket_ids' => $tooManyIds,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['ticket_ids']);

        // Admin endpoints
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/tickets/{$platformTicket->id}/reply", [
            'message' => 'Bad attachment',
            'attachments' => ['javascript:alert(1)'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['attachments.0']);

        $this->postJson("/api/v1/admin/tickets/{$platformTicket->id}/reply", [
            'message' => 'Too much metadata',
            'metadata' => $oversizedMetadata,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['metadata']);

        $this->postJson('/api/v1/admin/tickets/bulk-action', [
            'action' => 'mark_read',
            'ticket_ids' => $tooManyIds,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['ticket_ids']);
    }

    public function test_telegram_one_time_link_token_and_start_command_linking(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

        PlatformSetting::set('telegram_bot_token', 'test-bot-token', 'notification', 'string', false);
        PlatformSetting::set('telegram_webhook_secret', 'webhook-secret-xyz', 'notification', 'string', false);
        PlatformSetting::set('telegram_bot_username', '@KovaBot', 'notification', 'string', false);

        $customer = User::factory()->create(['status' => 'active']);
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $seller = User::factory()->create(['name' => 'DeepLink Seller', 'status' => 'active']);
        $seller->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        Store::create([
            'user_id' => $seller->id,
            'name' => 'DeepLink Store',
            'slug' => 'deeplink-store',
            'status' => 'approved',
        ]);

        $admin = User::factory()->create(['name' => 'DeepLink Admin', 'status' => 'active']);
        $admin->roles()->attach(Role::where('slug', 'admin')->first()->id);

        // Customer cannot generate a Telegram link token
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/telegram/link-token')
            ->assertStatus(403);

        // Seller generates one-time link token
        Sanctum::actingAs($seller);
        $sellerTokenResp = $this->postJson('/api/v1/telegram/link-token')
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'deep_link', 'expires_in_seconds']]);

        $sellerToken = $sellerTokenResp->json('data.token');
        $this->assertSame(32, strlen($sellerToken));
        $this->assertSame("https://t.me/KovaBot?start={$sellerToken}", $sellerTokenResp->json('data.deep_link'));
        $this->assertSame(300, $sellerTokenResp->json('data.expires_in_seconds'));

        $postWebhook = fn (array $payload) => $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-xyz')
            ->postJson('/api/v1/telegram/webhook', $payload);

        // First /start <token> links seller
        $postWebhook([
            'message' => [
                'chat' => ['id' => 91001],
                'from' => ['id' => 91001, 'username' => 'seller_tg', 'first_name' => 'Seller'],
                'text' => "/start {$sellerToken}",
            ],
        ])->assertOk();

        $this->assertDatabaseHas('telegram_connections', [
            'user_id' => $seller->id,
            'chat_id' => '91001',
            'is_active' => true,
        ]);

        // Reusing the same one-time token from another chat must fail
        $postWebhook([
            'message' => [
                'chat' => ['id' => 91002],
                'from' => ['id' => 91002, 'username' => 'attacker_tg', 'first_name' => 'Attacker'],
                'text' => "/start {$sellerToken}",
            ],
        ])->assertOk();

        $this->assertDatabaseMissing('telegram_connections', ['chat_id' => '91002']);
        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '91002' && str_contains($req['text'] ?? '', 'Invalid or expired link'));

        // Invalid token is rejected safely
        $postWebhook([
            'message' => [
                'chat' => ['id' => 91003],
                'text' => '/start invalid-token-123',
            ],
        ])->assertOk();
        $this->assertDatabaseMissing('telegram_connections', ['chat_id' => '91003']);

        // Admin can also generate and redeem one-time link token
        Sanctum::actingAs($admin);
        $adminToken = $this->postJson('/api/v1/telegram/link-token')
            ->assertOk()
            ->json('data.token');

        $postWebhook([
            'message' => [
                'chat' => ['id' => 92001],
                'from' => ['id' => 92001, 'username' => 'admin_tg', 'first_name' => 'Admin'],
                'text' => "/start {$adminToken}",
            ],
        ])->assertOk();

        $this->assertDatabaseHas('telegram_connections', [
            'user_id' => $admin->id,
            'chat_id' => '92001',
            'is_active' => true,
        ]);
    }

    public function test_telegram_chat_password_login_can_be_disabled_via_config(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

        PlatformSetting::set('telegram_bot_token', 'test-bot-token', 'notification', 'string', false);
        PlatformSetting::set('telegram_webhook_secret', 'webhook-secret-xyz', 'notification', 'string', false);

        config(['services.telegram.allow_password_login' => false]);

        $postWebhook = fn (array $payload) => $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'webhook-secret-xyz')
            ->postJson('/api/v1/telegram/webhook', $payload);

        $postWebhook([
            'message' => ['chat' => ['id' => 93001], 'text' => '/login'],
        ])->assertOk();

        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '93001'
            && str_contains($req['text'] ?? '', 'Chat password login is disabled'));

        $postWebhook([
            'callback_query' => [
                'id' => 'cb-disabled',
                'data' => 'kova_login',
                'message' => ['chat' => ['id' => 93002]],
            ],
        ])->assertOk();

        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '93002'
            && str_contains($req['text'] ?? '', 'Chat password login is disabled'));
    }
}
