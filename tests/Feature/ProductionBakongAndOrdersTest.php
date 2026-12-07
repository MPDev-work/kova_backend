<?php

namespace Tests\Feature;

use App\Models\BakongAccount;
use App\Models\BakongTransaction;
use App\Models\Category;
use App\Models\CheckoutSession;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Role;
use App\Models\Store;
use App\Models\StorePaymentConfiguration;
use App\Models\User;
use App\Services\Bakong\BakongKhqrService;
use App\Services\Bakong\BakongService;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Bakong\BakongVerificationService;
use App\Services\Notification\TelegramNotificationService;
use App\Services\Order\OrderService;
use Database\Seeders\CambodiaProvincesSeeder;
use Database\Seeders\PlatformSettingsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionBakongAndOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(PlatformSettingsSeeder::class);
        $this->seed(CambodiaProvincesSeeder::class);
    }

    private function createStoreWithBakong(
        string $name,
        string $slug,
        string $accountId,
        string $connectionStatus = 'connected',
        ?string $storeToken = 'valid-store-token-123456',
        string $storeStatus = 'approved'
    ): array {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $owner->refresh();

        $store = Store::create([
            'user_id' => $owner->id,
            'name' => $name,
            'slug' => $slug,
            'status' => $storeStatus,
        ]);

        $account = BakongAccount::create([
            'store_id' => $store->id,
            'bakong_account_id' => $accountId,
            'registered_email' => $slug.'@merchant.test',
            'merchant_name' => $name,
            'merchant_city' => 'Phnom Penh',
            'encrypted_token' => '',
            'connection_status' => $connectionStatus,
            'token_expires_at' => now()->addDays(20),
        ]);

        if ($storeToken !== null) {
            $account->setToken($storeToken);
            $account->save();
        }

        StorePaymentConfiguration::create([
            'store_id' => $store->id,
            'payment_method' => 'bakong',
            'is_enabled' => true,
            'is_connected' => true,
            'connected_at' => now(),
        ]);

        return [$owner, $store, $account];
    }

    public function test_bakong_never_falls_back_between_production_and_sit_environments(): void
    {
        config([
            'bakong.environment' => 'production',
            'bakong.api_url' => BakongService::PRODUCTION_API_URL,
            'bakong.api_token' => null,
        ]);

        $bakongService = app(BakongService::class);
        $this->assertSame([BakongService::PRODUCTION_API_URL], $bakongService->getCandidateApiUrls());

        [, $store] = $this->createStoreWithBakong('Prod Shop', 'prod-shop', 'prodshop@aclb');
        $customer = User::factory()->create();

        $tx = BakongTransaction::create([
            'store_id' => $store->id,
            'bill_number' => 'BILL-NO-FALLBACK-1',
            'transaction_reference' => 'TXN-NO-FALLBACK-1',
            'amount' => 25.00,
            'currency' => 'USD',
            'khqr_payload' => 'dummy-qr',
            'qr_md5' => md5('no-fallback-1'),
            'payment_status' => 'pending',
            'expires_at' => now()->addMinutes(15),
        ]);

        Http::fake([
            BakongService::PRODUCTION_API_URL.'/v1/check_transaction_by_md5' => Http::response([
                'responseCode' => 1,
                'errorCode' => 6,
                'responseMessage' => 'Unauthorized',
            ], 401),
            BakongService::SIT_API_URL.'/*' => Http::response([
                'responseCode' => 0,
                'data' => [
                    'hash' => 'SHOULD-NEVER-VERIFY',
                    'toAccountId' => 'prodshop@aclb',
                    'amount' => 25.00,
                    'currency' => 'USD',
                ],
            ], 200),
        ]);

        $result = app(BakongVerificationService::class)->verifyTransaction($tx, true);
        $this->assertNull($result);

        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req->url() === BakongService::PRODUCTION_API_URL.'/v1/check_transaction_by_md5');
        Http::assertNotSent(fn ($req) => str_starts_with($req->url(), BakongService::SIT_API_URL));

        config([
            'bakong.environment' => 'sit',
            'bakong.api_url' => '',
        ]);

        $this->assertSame([BakongService::SIT_API_URL], $bakongService->getCandidateApiUrls());
    }

    public function test_stale_and_cancelled_checkout_sessions_preserve_bakong_transactions_audit_trail(): void
    {
        $category = Category::create(['name' => 'Electronics', 'slug' => 'electronics']);
        [, $store] = $this->createStoreWithBakong('Audit Shop', 'audit-shop', 'auditshop@aclb');

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Headphones',
            'slug' => 'headphones',
            'sku' => 'HP-001',
            'regular_price' => 35.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($customer);

        $checkoutPayload = [
            'shipping_address' => [
                'full_name' => 'Sophea Sok',
                'phone' => '012345678',
                'address_line_1' => 'Street 271',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'bakong_khqr',
            'buy_now_item' => [
                'product_id' => $product->id,
                'quantity' => 1,
            ],
        ];

        $firstResp = $this->postJson('/api/v1/checkout', $checkoutPayload)->assertStatus(201);
        $firstToken = $firstResp->json('data.checkout_session_token');
        $firstBill = $firstResp->json('data.order.store_orders.0.khqr.bill_number');

        $firstSession = CheckoutSession::where('session_token', $firstToken)->firstOrFail();
        $firstTx = BakongTransaction::where('bill_number', $firstBill)->firstOrFail();
        $this->assertSame('pending', $firstTx->payment_status);

        $secondResp = $this->postJson('/api/v1/checkout', $checkoutPayload)->assertStatus(201);
        $secondToken = $secondResp->json('data.checkout_session_token');
        $secondBill = $secondResp->json('data.order.store_orders.0.khqr.bill_number');

        $this->assertDatabaseHas('bakong_transactions', [
            'id' => $firstTx->id,
            'bill_number' => $firstBill,
            'payment_status' => 'expired',
        ]);
        $this->assertSame('cancelled', $firstSession->fresh()->status);

        $secondTx = BakongTransaction::where('bill_number', $secondBill)->firstOrFail();
        $this->assertSame('pending', $secondTx->payment_status);

        $this->postJson("/api/v1/checkout/sessions/{$secondToken}/cancel")->assertStatus(200);

        $this->assertDatabaseHas('bakong_transactions', [
            'id' => $secondTx->id,
            'bill_number' => $secondBill,
            'payment_status' => 'failed',
        ]);
        $this->assertSame(
            'cancelled',
            CheckoutSession::where('session_token', $secondToken)->value('status')
        );
    }

    public function test_khqr_service_rejects_invalid_and_expired_accounts_without_silently_resetting_status(): void
    {
        config(['bakong.api_token' => null]);

        [, $invalidStore, $invalidAccount] = $this->createStoreWithBakong(
            'Invalid Bakong Store',
            'invalid-bakong-store',
            'invalid@aclb',
            'invalid',
            'store-token-invalid-123'
        );

        [, $expiredStore, $expiredAccount] = $this->createStoreWithBakong(
            'Expired Bakong Store',
            'expired-bakong-store',
            'expired@aclb',
            'expired',
            'store-token-expired-123'
        );

        $customer = User::factory()->create();
        $session = CheckoutSession::create([
            'user_id' => $customer->id,
            'session_token' => 'CHK-ASSERT-READY-1',
            'payment_method' => 'bakong_khqr',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'billing_address' => ['province' => 'Phnom Penh'],
            'checkout_snapshot' => [],
            'status' => 'pending',
            'expires_at' => now()->addMinutes(15),
        ]);

        $khqrService = app(BakongKhqrService::class);

        try {
            $khqrService->generateForCheckoutSession($session, $invalidStore, 15.00, 'USD');
            $this->fail('Expected ValidationException for invalid Bakong account without platform token.');
        } catch (ValidationException) {
            $this->assertSame('invalid', $invalidAccount->fresh()->connection_status);
        }

        try {
            $khqrService->generateForCheckoutSession($session, $expiredStore, 15.00, 'USD');
            $this->fail('Expected ValidationException for expired Bakong account without platform token.');
        } catch (ValidationException) {
            $this->assertSame('expired', $expiredAccount->fresh()->connection_status);
        }

        app(BakongService::class)->setPlatformToken('platform.valid.token');

        try {
            $khqrService->generateForCheckoutSession($session, $invalidStore->fresh(['bakongAccount', 'paymentConfiguration']), 15.00, 'USD');
            $this->fail('Expected ValidationException for invalid Bakong account even when platform token is configured.');
        } catch (ValidationException) {
            $this->assertSame('invalid', $invalidAccount->fresh()->connection_status);
        }

        $tx = $khqrService->generateForCheckoutSession($session, $expiredStore->fresh(['bakongAccount', 'paymentConfiguration']), 15.00, 'USD');
        $this->assertSame('pending', $tx->payment_status);
        $this->assertSame('expired', $expiredAccount->fresh()->connection_status);
    }

    public function test_mark_as_successful_runs_telegram_notification_after_db_commit(): void
    {
        [, $store] = $this->createStoreWithBakong('Notify Shop', 'notify-shop', 'notify@aclb');
        $customer = User::factory()->create();

        $parent = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-AFTER-COMMIT-1',
            'customer_name' => 'Dara Sok',
            'customer_email' => 'dara@example.com',
            'customer_phone' => '012999888',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 20.00,
            'total_amount' => 20.00,
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        $child = Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-AFTER-COMMIT-1-S1',
            'customer_name' => 'Dara Sok',
            'customer_email' => 'dara@example.com',
            'customer_phone' => '012999888',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 20.00,
            'total_amount' => 20.00,
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        $tx = BakongTransaction::create([
            'store_id' => $store->id,
            'parent_order_id' => $parent->id,
            'child_order_id' => $child->id,
            'bill_number' => 'BILL-COMMIT-1',
            'transaction_reference' => 'TXN-COMMIT-1',
            'amount' => 20.00,
            'currency' => 'USD',
            'khqr_payload' => 'dummy-qr',
            'qr_md5' => md5('after-commit-1'),
            'payment_status' => 'pending',
            'expires_at' => now()->addMinutes(15),
        ]);

        $outerTxLevel = DB::transactionLevel();
        $capturedLevel = null;
        $notifiedOrderId = null;

        $mockNotification = $this->createMock(TelegramNotificationService::class);
        $mockNotification->expects($this->once())
            ->method('notifyOrderPaid')
            ->willReturnCallback(function (Order $order) use (&$capturedLevel, &$notifiedOrderId): bool {
                $capturedLevel = DB::transactionLevel();
                $notifiedOrderId = $order->id;

                return true;
            });

        $this->app->instance(TelegramNotificationService::class, $mockNotification);

        app(BakongTransactionService::class)->markAsSuccessful($tx, [
            'verified' => true,
            'hash' => 'HASH-COMMIT-1',
            'raw' => ['responseCode' => 0],
        ]);

        $this->assertSame($child->id, $notifiedOrderId);
        $this->assertSame($outerTxLevel, $capturedLevel);
    }

    public function test_public_check_status_masks_payer_pii_while_authorized_viewers_see_full_values(): void
    {
        [$storeOwner, $store] = $this->createStoreWithBakong('Privacy Store', 'privacy-store', 'privacy@wing');

        $customer = User::factory()->create(['name' => 'Sophea Sok']);
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $otherUser = User::factory()->create(['name' => 'Curious Stranger']);
        $otherUser->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $admin = User::where('email', 'admin@kovaglobal.com')->firstOrFail();

        $parent = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-PII-001',
            'customer_name' => 'Sophea Sok',
            'customer_email' => 'sophea@example.com',
            'customer_phone' => '012111222',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 45.00,
            'total_amount' => 45.00,
            'payment_status' => 'paid',
            'status' => 'processing',
        ]);

        $child = Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-PII-001-S1',
            'customer_name' => 'Sophea Sok',
            'customer_email' => 'sophea@example.com',
            'customer_phone' => '012111222',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 45.00,
            'total_amount' => 45.00,
            'payment_status' => 'paid',
            'status' => 'processing',
        ]);

        $tx = BakongTransaction::create([
            'store_id' => $store->id,
            'parent_order_id' => $parent->id,
            'child_order_id' => $child->id,
            'bill_number' => 'BILL-PII-001',
            'transaction_reference' => 'TXN-PII-001',
            'amount' => 45.00,
            'currency' => 'USD',
            'khqr_payload' => 'dummy-qr',
            'qr_md5' => md5('pii-001'),
            'payment_status' => 'successful',
            'bakong_hash' => 'HASH-PII-001',
            'verified_at' => now(),
            'expires_at' => now()->addMinutes(15),
            'raw_response' => [
                'responseCode' => 0,
                'data' => [
                    'hash' => 'HASH-PII-001',
                    'fromAccountId' => 'sophea_pay@aclb',
                    'toAccountId' => 'privacy@wing',
                    'amount' => 45.00,
                    'currency' => 'USD',
                ],
            ],
        ]);

        $expectedKeys = [
            'payment_status',
            'amount',
            'currency',
            'verified_at',
            'hash',
            'bill_number',
            'transaction_reference',
            'from_account_id',
            'to_account_id',
            'merchant_name',
            'payer_name',
            'order_number',
            'parent_order_number',
            'parent_order_status',
        ];

        $guestResp = $this->getJson("/api/v1/payments/bakong/{$tx->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonStructure(['data' => $expectedKeys]);
        $this->assertSame('so***@aclb', $guestResp->json('data.from_account_id'));
        $this->assertSame('S*** S***', $guestResp->json('data.payer_name'));
        $this->assertStringNotContainsString('sophea_pay@aclb', $guestResp->getContent());
        $this->assertStringNotContainsString('Sophea Sok', $guestResp->getContent());

        Sanctum::actingAs($otherUser);
        $strangerResp = $this->getJson("/api/v1/payments/bakong/{$tx->bill_number}/status")->assertStatus(200);
        $this->assertSame('so***@aclb', $strangerResp->json('data.from_account_id'));
        $this->assertSame('S*** S***', $strangerResp->json('data.payer_name'));

        Sanctum::actingAs($customer);
        $ownerResp = $this->getJson("/api/v1/payments/bakong/{$tx->bill_number}/status")->assertStatus(200);
        $this->assertSame('sophea_pay@aclb', $ownerResp->json('data.from_account_id'));
        $this->assertSame('Sophea Sok', $ownerResp->json('data.payer_name'));

        Sanctum::actingAs($storeOwner);
        $sellerResp = $this->getJson("/api/v1/payments/bakong/{$tx->bill_number}/status")->assertStatus(200);
        $this->assertSame('sophea_pay@aclb', $sellerResp->json('data.from_account_id'));
        $this->assertSame('Sophea Sok', $sellerResp->json('data.payer_name'));

        Sanctum::actingAs($admin);
        $adminResp = $this->getJson("/api/v1/payments/bakong/{$tx->bill_number}/status")->assertStatus(200);
        $this->assertSame('sophea_pay@aclb', $adminResp->json('data.from_account_id'));
        $this->assertSame('Sophea Sok', $adminResp->json('data.payer_name'));
    }

    public function test_promotions_index_excludes_non_approved_stores_and_exhausted_promotions(): void
    {
        [, $approvedStore] = $this->createStoreWithBakong('Approved Store', 'approved-store', 'app@aclb', 'connected', 'tok1', 'approved');
        [, $suspendedStore] = $this->createStoreWithBakong('Suspended Store', 'suspended-store', 'sus@aclb', 'connected', 'tok2', 'suspended');
        [, $pendingStore] = $this->createStoreWithBakong('Pending Store', 'pending-store', 'pen@aclb', 'connected', 'tok3', 'pending');

        Promotion::create([
            'store_id' => null,
            'code' => 'PLATFORM10',
            'name' => 'Platform Wide 10%',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'usage_limit' => 50,
            'total_used' => 10,
            'is_active' => true,
        ]);

        Promotion::create([
            'store_id' => $approvedStore->id,
            'code' => 'APPROVED20',
            'name' => 'Approved Store 20%',
            'discount_type' => 'percentage',
            'discount_value' => 20,
            'usage_limit' => null,
            'total_used' => 0,
            'is_active' => true,
        ]);

        Promotion::create([
            'store_id' => $suspendedStore->id,
            'code' => 'SUSPENDED30',
            'name' => 'Suspended Store 30%',
            'discount_type' => 'percentage',
            'discount_value' => 30,
            'usage_limit' => 10,
            'total_used' => 0,
            'is_active' => true,
        ]);

        Promotion::create([
            'store_id' => $pendingStore->id,
            'code' => 'PENDING25',
            'name' => 'Pending Store 25%',
            'discount_type' => 'percentage',
            'discount_value' => 25,
            'usage_limit' => null,
            'total_used' => 0,
            'is_active' => true,
        ]);

        Promotion::create([
            'store_id' => $approvedStore->id,
            'code' => 'EXHAUSTED15',
            'name' => 'Exhausted Promo',
            'discount_type' => 'percentage',
            'discount_value' => 15,
            'usage_limit' => 5,
            'total_used' => 5,
            'is_active' => true,
        ]);

        Promotion::create([
            'store_id' => null,
            'code' => 'EXHAUSTED_PLAT',
            'name' => 'Exhausted Platform Promo',
            'discount_type' => 'percentage',
            'discount_value' => 12,
            'usage_limit' => 3,
            'total_used' => 4,
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/v1/promotions')->assertStatus(200);
        $codes = collect($response->json('data'))->pluck('code')->all();

        $this->assertEqualsCanonicalizing(['PLATFORM10', 'APPROVED20'], $codes);

        $suspendedFilter = $this->getJson("/api/v1/promotions?store_id={$suspendedStore->id}")->assertStatus(200);
        $this->assertSame([], $suspendedFilter->json('data'));
    }

    public function test_per_page_clamping_and_cart_bulk_delete_limit(): void
    {
        [$storeOwner] = $this->createStoreWithBakong('Limit Store', 'limit-store', 'limit@aclb');

        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/orders?per_page=999')
            ->assertStatus(200)
            ->assertJsonPath('data.per_page', 100);
        $this->getJson('/api/v1/orders?per_page=0')
            ->assertStatus(200)
            ->assertJsonPath('data.per_page', 1);

        $tooManyIds = range(1, 101);
        $this->postJson('/api/v1/cart/items/bulk-delete', ['item_ids' => $tooManyIds])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['item_ids']);

        Sanctum::actingAs($storeOwner);
        $this->getJson('/api/v1/store-owner/orders?per_page=500')
            ->assertStatus(200)
            ->assertJsonPath('data.per_page', 100);
        $this->getJson('/api/v1/store-owner/orders?per_page=-10')
            ->assertStatus(200)
            ->assertJsonPath('data.per_page', 1);

        $this->getJson('/api/v1/store-owner/bakong/transactions?per_page=1000')
            ->assertStatus(200)
            ->assertJsonPath('data.transactions.per_page', 100);
        $this->getJson('/api/v1/store-owner/bakong/transactions?per_page=0')
            ->assertStatus(200)
            ->assertJsonPath('data.transactions.per_page', 1);
    }

    public function test_cancel_checkout_session_refuses_to_fail_or_cancel_when_transaction_already_paid(): void
    {
        $category = Category::create(['name' => 'Watches', 'slug' => 'watches']);
        [, $store] = $this->createStoreWithBakong('Watch Store', 'watch-store', 'watch@aclb');

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Chrono',
            'slug' => 'chrono',
            'sku' => 'CHR-01',
            'regular_price' => 120.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($customer);

        $resp = $this->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'full_name' => 'Sophea Sok',
                'phone' => '012345678',
                'address_line_1' => 'Street 271',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'bakong_khqr',
            'buy_now_item' => [
                'product_id' => $product->id,
                'quantity' => 1,
            ],
        ])->assertStatus(201);

        $token = $resp->json('data.checkout_session_token');
        $bill = $resp->json('data.order.store_orders.0.khqr.bill_number');

        $tx = BakongTransaction::where('bill_number', $bill)->firstOrFail();
        $tx->update([
            'payment_status' => 'successful',
            'bakong_hash' => 'PAID-HASH-1',
            'verified_at' => now(),
        ]);

        $this->postJson("/api/v1/checkout/sessions/{$token}/cancel")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment']);

        $this->assertDatabaseHas('bakong_transactions', [
            'id' => $tx->id,
            'payment_status' => 'successful',
        ]);
        $this->assertSame(
            'pending',
            CheckoutSession::where('session_token', $token)->value('status')
        );
    }

    public function test_khqr_concurrent_stock_reservation_blocks_overselling(): void
    {
        $category = Category::create(['name' => 'Limited', 'slug' => 'limited']);
        [, $store] = $this->createStoreWithBakong('Drop Shop', 'drop-shop', 'drop@aclb');

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Limited Sneaker',
            'slug' => 'limited-sneaker',
            'sku' => 'SNK-01',
            'regular_price' => 90.00,
            'stock_quantity' => 1,
            'status' => 'published',
        ]);

        $buyer1 = User::factory()->create();
        $buyer1->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $buyer2 = User::factory()->create();
        $buyer2->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $payload = [
            'shipping_address' => [
                'full_name' => 'Buyer One',
                'phone' => '012345678',
                'address_line_1' => 'Street 271',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'bakong_khqr',
            'buy_now_item' => [
                'product_id' => $product->id,
                'quantity' => 1,
            ],
        ];

        Sanctum::actingAs($buyer1);
        $firstResp = $this->postJson('/api/v1/checkout', $payload)->assertStatus(201);
        $firstToken = $firstResp->json('data.checkout_session_token');

        // Buyer 2 cannot reserve the same last unit while Buyer 1's KHQR session is pending & unexpired
        Sanctum::actingAs($buyer2);
        $this->postJson('/api/v1/checkout', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['stock']);

        // Once Buyer 1 cancels, the reservation is released and Buyer 2 can check out
        Sanctum::actingAs($buyer1);
        $this->postJson("/api/v1/checkout/sessions/{$firstToken}/cancel")->assertStatus(200);

        Sanctum::actingAs($buyer2);
        $this->postJson('/api/v1/checkout', $payload)->assertStatus(201);
    }

    public function test_materialize_checkout_session_atomic_decrement_prevents_negative_stock(): void
    {
        $category = Category::create(['name' => 'Gadgets', 'slug' => 'gadgets']);
        [, $store] = $this->createStoreWithBakong('Atomic Shop', 'atomic-shop', 'atomic@aclb');

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Scarce Item',
            'slug' => 'scarce-item',
            'sku' => 'SCR-01',
            'regular_price' => 50.00,
            'stock_quantity' => 1,
            'status' => 'published',
        ]);

        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($customer);

        $resp = $this->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'full_name' => 'Sophea Sok',
                'phone' => '012345678',
                'address_line_1' => 'Street 271',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'bakong_khqr',
            'buy_now_item' => [
                'product_id' => $product->id,
                'quantity' => 1,
            ],
        ])->assertStatus(201);

        $session = CheckoutSession::where('session_token', $resp->json('data.checkout_session_token'))->firstOrFail();

        // Simulate concurrent stock depletion before materialization
        Product::where('id', $product->id)->update(['stock_quantity' => 0]);

        try {
            app(OrderService::class)->materializeCheckoutSession($session);
            $this->fail('Expected ValidationException when stock was concurrently depleted.');
        } catch (ValidationException) {
            $this->assertSame(0, (int) $product->fresh()->stock_quantity);
            $this->assertNull($session->fresh()->parent_order_id);
        }
    }
}
