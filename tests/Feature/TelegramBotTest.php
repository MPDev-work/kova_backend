<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessageJob;
use App\Models\BakongAccount;
use App\Models\BakongTransaction;
use App\Models\Category;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\StorePaymentConfiguration;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TelegramBotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['slug' => 'root_admin'], ['name' => 'Root Admin']);
        Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        Role::firstOrCreate(['slug' => 'store_owner'], ['name' => 'Store Owner']);
        Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer']);

        PlatformSetting::set('telegram_bot_token', 'test-bot-token', 'notification', 'string', false);
        PlatformSetting::set('telegram_bot_username', 'KovaTestBot', 'notification', 'string', false);
        PlatformSetting::set('telegram_webhook_secret', 'super-secret-token', 'notification', 'string', false);
        PlatformSetting::set('telegram_notifications_enabled', 'true', 'notification', 'boolean', false);
    }

    protected function postWebhook(array $payload)
    {
        return $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'super-secret-token')
            ->postJson('/api/v1/telegram/webhook', $payload);
    }

    public function test_webhook_enforces_secret_token_and_start_shows_login_and_exit_buttons(): void
    {
        $this->postJson('/api/v1/telegram/webhook', [
            'message' => ['chat' => ['id' => 11111], 'text' => '/start'],
        ])->assertStatus(403);

        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

        $this->postWebhook([
            'message' => ['chat' => ['id' => 11111], 'text' => '/start'],
        ])->assertOk();

        Http::assertSent(function ($req) {
            if (($req['chat_id'] ?? '') !== '11111') {
                return false;
            }
            $buttons = $req['reply_markup']['inline_keyboard'][0] ?? [];

            return count($buttons) === 2
                && ($buttons[0]['callback_data'] ?? '') === 'kova_login'
                && ($buttons[1]['callback_data'] ?? '') === 'kova_exit';
        });

        $this->postWebhook([
            'callback_query' => [
                'id' => 'cb-exit-1',
                'data' => 'kova_exit',
                'message' => ['chat' => ['id' => 11111]],
            ],
        ])->assertOk();

        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '11111' && str_contains($req['text'] ?? '', 'Exited'));
    }

    public function test_customer_and_wrong_password_are_rejected_and_password_message_is_deleted(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

        $customer = User::factory()->create([
            'email' => 'buyer@example.com',
            'password' => Hash::make('Secret123!'),
        ]);
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $this->postWebhook([
            'callback_query' => [
                'id' => 'cb-login-1',
                'data' => 'kova_login',
                'message' => ['chat' => ['id' => 22222]],
            ],
        ])->assertOk();

        $this->postWebhook([
            'message' => ['chat' => ['id' => 22222], 'message_id' => 10, 'text' => 'buyer@example.com'],
        ])->assertOk();

        $this->postWebhook([
            'message' => ['chat' => ['id' => 22222], 'message_id' => 11, 'text' => 'WrongPassword'],
        ])->assertOk();

        Http::assertSent(fn ($req) => str_contains($req->url(), '/deleteMessage') && ($req['message_id'] ?? 0) === 11);
        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '22222' && str_contains($req['text'] ?? '', 'Incorrect email or password'));

        $this->postWebhook([
            'callback_query' => [
                'id' => 'cb-login-2',
                'data' => 'kova_login',
                'message' => ['chat' => ['id' => 22222]],
            ],
        ])->assertOk();

        $this->postWebhook([
            'message' => ['chat' => ['id' => 22222], 'message_id' => 12, 'text' => 'buyer@example.com'],
        ])->assertOk();

        $this->postWebhook([
            'message' => ['chat' => ['id' => 22222], 'message_id' => 13, 'text' => 'Secret123!'],
        ])->assertOk();

        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '22222' && str_contains($req['text'] ?? '', 'Seller or Admin account required'));
        $this->assertDatabaseCount('telegram_connections', 0);
    }

    public function test_seller_and_admin_login_in_bot_and_receive_strictly_separated_notifications(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

        $seller = User::factory()->create([
            'name' => 'Sokha Seller',
            'email' => 'seller@kova.store',
            'password' => Hash::make('SellerPass123!'),
        ]);
        $seller->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $seller->id,
            'name' => 'Sokha Tech',
            'slug' => 'sokha-tech',
            'status' => 'approved',
        ]);

        $admin = User::factory()->create([
            'name' => 'Kova Root Admin',
            'email' => 'admin@kova.store',
            'password' => Hash::make('AdminPass123!'),
        ]);
        $admin->roles()->attach(Role::where('slug', 'admin')->first()->id);

        $this->postWebhook(['callback_query' => ['id' => 's1', 'data' => 'kova_login', 'message' => ['chat' => ['id' => 555001]]]])->assertOk();
        $this->postWebhook(['message' => ['chat' => ['id' => 555001], 'message_id' => 20, 'text' => 'seller@kova.store']])->assertOk();
        $this->postWebhook([
            'message' => [
                'chat' => ['id' => 555001],
                'from' => ['id' => 555001, 'username' => 'sokha_tg', 'first_name' => 'Sokha'],
                'message_id' => 21,
                'text' => 'SellerPass123!',
            ],
        ])->assertOk();

        $this->assertDatabaseHas('telegram_connections', [
            'user_id' => $seller->id,
            'chat_id' => '555001',
            'role_scope' => 'seller',
            'is_active' => true,
        ]);
        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '555001' && str_contains($req['text'] ?? '', 'Welcome, Sokha Seller!'));

        $this->postWebhook(['callback_query' => ['id' => 'a1', 'data' => 'kova_login', 'message' => ['chat' => ['id' => 999001]]]])->assertOk();
        $this->postWebhook(['message' => ['chat' => ['id' => 999001], 'message_id' => 30, 'text' => 'admin@kova.store']])->assertOk();
        $this->postWebhook([
            'message' => [
                'chat' => ['id' => 999001],
                'from' => ['id' => 999001, 'username' => 'admin_kova', 'first_name' => 'Admin'],
                'message_id' => 31,
                'text' => 'AdminPass123!',
            ],
        ])->assertOk();

        $this->assertDatabaseHas('telegram_connections', [
            'user_id' => $admin->id,
            'chat_id' => '999001',
            'role_scope' => 'admin',
            'is_active' => true,
        ]);
        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '999001' && str_contains($req['text'] ?? '', 'Welcome, Kova Root Admin!'));

        $category = Category::create(['name' => 'Electronics', 'slug' => 'electronics', 'is_active' => true]);
        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Wireless Mouse',
            'slug' => 'wireless-mouse',
            'sku' => 'WM-001',
            'regular_price' => 25.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $buyer = User::factory()->create(['name' => 'Dara Buyer']);
        $buyer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v1/checkout', [
            'payment_method' => 'cod',
            'shipping_address' => [
                'full_name' => 'Dara Buyer',
                'phone' => '012999888',
                'address_line_1' => 'Street 271',
                'province' => 'Phnom Penh',
            ],
            'buy_now_item' => [
                'product_id' => $product->id,
                'quantity' => 2,
            ],
        ])->assertStatus(201);

        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '555001' && str_contains($req['text'] ?? '', 'New Order Received for Sokha Tech'));
        Http::assertNotSent(fn ($req) => ($req['chat_id'] ?? '') === '999001' && str_contains($req['text'] ?? '', 'New Order Received'));

        $applicant = User::factory()->create(['name' => 'Vanna Applicant']);
        $applicant->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($applicant);

        $this->postJson('/api/v1/store-applications/apply', [
            'store_name' => 'Phnom Penh Crafts',
            'store_description' => 'Handmade goods',
            'store_address' => 'Chamkar Mon, Phnom Penh',
            'phone' => '012333444',
            'email' => 'crafts@example.com',
        ])->assertStatus(201);

        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '999001' && str_contains($req['text'] ?? '', 'New Store Request Received') && str_contains($req['text'] ?? '', 'Phnom Penh Crafts'));
        Http::assertNotSent(fn ($req) => ($req['chat_id'] ?? '') === '555001' && str_contains($req['text'] ?? '', 'New Store Request Received'));

        $this->postWebhook([
            'callback_query' => [
                'id' => 's-logout',
                'data' => 'kova_logout',
                'message' => ['chat' => ['id' => 555001]],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('telegram_connections', [
            'user_id' => $seller->id,
            'chat_id' => '555001',
            'is_active' => false,
        ]);

        $childOrder = Order::where('store_id', $store->id)->firstOrFail();
        $this->assertFalse(app(TelegramNotificationService::class)->notifyStoreNewOrder($childOrder));
    }

    public function test_bot_blocked_403_auto_logs_out_connection(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::where('slug', 'admin')->first()->id);

        TelegramConnection::create([
            'user_id' => $admin->id,
            'chat_id' => '403403',
            'role_scope' => 'admin',
            'is_active' => true,
            'connected_at' => now(),
        ]);

        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 403], 403)]);

        $this->assertFalse(app(TelegramNotificationService::class)->sendMessage('403403', 'Hello'));
        $this->assertDatabaseHas('telegram_connections', [
            'user_id' => $admin->id,
            'chat_id' => '403403',
            'is_active' => false,
        ]);
    }

    public function test_seller_logged_in_on_same_chat_as_legacy_admin_chat_id_does_not_receive_store_requests(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

        PlatformSetting::set('telegram_admin_chat_id', '1830208926', 'notification', 'string', false);

        $seller = User::factory()->create([
            'name' => 'Apple',
            'email' => 'apple@seller.com',
            'password' => Hash::make('ApplePass123!'),
        ]);
        $seller->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        Store::create([
            'user_id' => $seller->id,
            'name' => 'Apple',
            'slug' => 'apple-store',
            'status' => 'approved',
        ]);

        $this->postWebhook(['callback_query' => ['id' => 'c1', 'data' => 'kova_login', 'message' => ['chat' => ['id' => 1830208926]]]])->assertOk();
        $this->postWebhook(['message' => ['chat' => ['id' => 1830208926], 'message_id' => 1, 'text' => 'apple@seller.com']])->assertOk();
        $this->postWebhook(['message' => ['chat' => ['id' => 1830208926], 'message_id' => 2, 'text' => 'ApplePass123!']])->assertOk();

        $applicant = User::factory()->create(['name' => 'Pisal Mony']);
        $applicant->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($applicant);

        $this->postJson('/api/v1/store-applications/apply', [
            'store_name' => 'Weyoung',
            'store_address' => 'Tonle Basak, Chamkar Mon, Phnom Penh',
            'phone' => '0987654321',
            'email' => 'weyoung@example.com',
        ])->assertStatus(201);

        Http::assertNotSent(fn ($req) => ($req['chat_id'] ?? '') === '1830208926' && str_contains($req['text'] ?? '', 'New Store Request Received'));
    }

    public function test_bakong_khqr_order_sends_new_order_and_paid_confirmation_without_queueing_by_default(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        Queue::fake();
        config(['queue.default' => 'database', 'services.telegram.use_queue' => false]);

        $seller = User::factory()->create(['name' => 'Khqr Seller']);
        $seller->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $seller->id,
            'name' => 'KHQR Shop',
            'slug' => 'khqr-shop',
            'status' => 'approved',
        ]);

        $bakongAccount = BakongAccount::create([
            'store_id' => $store->id,
            'bakong_account_id' => 'khqrshop@aclb',
            'registered_email' => 'khqr@merchant.test',
            'merchant_name' => 'KHQR Shop',
            'merchant_city' => 'Phnom Penh',
            'encrypted_token' => '',
            'connection_status' => 'connected',
            'token_expires_at' => now()->addDays(20),
        ]);
        $bakongAccount->setToken('valid-store-token-123456');
        $bakongAccount->save();

        StorePaymentConfiguration::create([
            'store_id' => $store->id,
            'payment_method' => 'bakong',
            'is_enabled' => true,
            'is_connected' => true,
            'connected_at' => now(),
        ]);

        TelegramConnection::create([
            'user_id' => $seller->id,
            'chat_id' => '444555',
            'role_scope' => 'seller',
            'is_active' => true,
            'connected_at' => now(),
        ]);

        $category = Category::create(['name' => 'Tech', 'slug' => 'tech-tg', 'is_active' => true]);
        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'USB-C Hub',
            'slug' => 'usbc-hub',
            'sku' => 'HUB-1',
            'regular_price' => 35.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        $buyer = User::factory()->create(['name' => 'Chenda Buyer']);
        $buyer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($buyer);

        $checkoutRes = $this->postJson('/api/v1/checkout', [
            'payment_method' => 'bakong_khqr',
            'shipping_address' => [
                'full_name' => 'Chenda Buyer',
                'phone' => '012777666',
                'address_line_1' => 'Street 63',
                'province' => 'Phnom Penh',
            ],
            'buy_now_item' => [
                'product_id' => $product->id,
                'quantity' => 1,
            ],
        ])->assertStatus(201);

        $sessionToken = $checkoutRes->json('data.checkout_session_token');
        $this->assertNotEmpty($sessionToken);
        Http::assertNothingSent();

        $tx = BakongTransaction::where('store_id', $store->id)->firstOrFail();
        $this->assertTrue(app(BakongTransactionService::class)->markAsSuccessful($tx, [
            'verified' => true,
            'hash' => 'TEST-HASH-1',
            'raw' => ['responseCode' => 0],
        ]));

        Queue::assertNothingPushed();
        Queue::assertNotPushed(SendTelegramMessageJob::class);

        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => ($req['chat_id'] ?? '') === '444555'
            && str_contains($req['text'] ?? '', 'Payment Confirmed for KHQR Shop')
            && str_contains($req['text'] ?? '', 'Bakong KHQR')
            && str_contains($req['text'] ?? '', 'Paid'));

        $childOrder = Order::where('store_id', $store->id)->firstOrFail();

        // Inactive connection with same chat_id must not block explicit store_settings fallback
        TelegramConnection::where('user_id', $seller->id)->update(['is_active' => false]);
        $store->settings()->create(['key' => 'telegram_chat_id', 'value' => '444555']);

        $this->assertTrue(app(TelegramNotificationService::class)->notifyStoreNewOrder($childOrder->fresh()));
    }
}
