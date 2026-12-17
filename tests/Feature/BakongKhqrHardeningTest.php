<?php

namespace Tests\Feature;

use App\Models\BakongAccount;
use App\Models\BakongTransaction;
use App\Models\Category;
use App\Models\CheckoutSession;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\StorePaymentConfiguration;
use App\Models\User;
use App\Services\Bakong\BakongExpiryService;
use App\Services\Bakong\BakongKhqrService;
use App\Services\Bakong\BakongService;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Bakong\BakongVerificationService;
use Database\Seeders\CambodiaProvincesSeeder;
use Database\Seeders\PlatformSettingsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use KHQR\BakongKHQR;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BakongKhqrHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(PlatformSettingsSeeder::class);
        $this->seed(CambodiaProvincesSeeder::class);

        config([
            'bakong.environment' => 'production',
            'bakong.api_url' => BakongService::PRODUCTION_API_URL,
            'bakong.api_token' => null,
            'bakong.late_payment_recovery_window_minutes' => 60,
        ]);
    }

    private function createStoreWithBakong(
        string $slug = 'hardening-shop',
        string $name = 'Hardening Shop',
        string $accountId = 'hardening@aclb'
    ): array {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);

        $store = Store::create([
            'user_id' => $owner->id,
            'name' => $name,
            'slug' => $slug,
            'status' => 'approved',
        ]);

        $account = BakongAccount::create([
            'store_id' => $store->id,
            'bakong_account_id' => $accountId,
            'registered_email' => $slug.'@merchant.com',
            'merchant_name' => $name,
            'merchant_city' => 'Phnom Penh',
            'encrypted_token' => '',
            'connection_status' => 'connected',
            'token_expires_at' => now()->addDays(20),
        ]);
        $account->setToken('valid-store-token-123456');
        $account->save();

        StorePaymentConfiguration::create([
            'store_id' => $store->id,
            'payment_method' => 'bakong',
            'is_enabled' => true,
            'is_connected' => true,
            'connected_at' => now(),
        ]);

        return [$owner, $store, $account];
    }

    private function createOrderWithTransaction(Store $store, array $txOverrides = []): array
    {
        $customer = User::factory()->create();

        $parent = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-HRD-'.Str::upper(Str::random(8)),
            'customer_name' => 'Hardening Buyer',
            'customer_email' => 'buyer@example.com',
            'customer_phone' => '012345678',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 100.00,
            'total_amount' => 100.00,
            'currency' => 'USD',
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        $child = Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => $parent->order_number.'-S1',
            'customer_name' => 'Hardening Buyer',
            'customer_email' => 'buyer@example.com',
            'customer_phone' => '012345678',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 100.00,
            'total_amount' => 100.00,
            'currency' => 'USD',
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        $tx = BakongTransaction::create(array_merge([
            'store_id' => $store->id,
            'parent_order_id' => $parent->id,
            'child_order_id' => $child->id,
            'bill_number' => 'KV'.$child->id.Str::upper(Str::random(6)),
            'transaction_reference' => 'TXN-'.Str::uuid()->toString(),
            'amount' => 100.00,
            'currency' => 'USD',
            'khqr_payload' => 'dummy-khqr-payload-'.$child->id,
            'qr_md5' => md5('tx-'.$child->id.'-'.Str::random(8)),
            'payment_status' => 'pending',
            'expires_at' => now()->addSeconds(BakongKhqrService::QR_EXPIRY_SECONDS),
        ], $txOverrides));

        return [$parent, $child, $tx];
    }

    /**
     * @return array<string, string>
     */
    private function parseTopLevelTags(string $payload): array
    {
        $tags = [];
        $offset = 0;
        $length = strlen($payload);

        while ($offset + 4 <= $length) {
            $tag = substr($payload, $offset, 2);
            $lenRaw = substr($payload, $offset + 2, 2);
            if (! ctype_digit($tag) || ! ctype_digit($lenRaw)) {
                break;
            }
            $valueLength = (int) $lenRaw;
            if ($offset + 4 + $valueLength > $length) {
                break;
            }
            $tags[$tag] = substr($payload, $offset + 4, $valueLength);
            $offset += 4 + $valueLength;
        }

        return $tags;
    }

    private function assertExactFiveMinuteExpiry(string $payload, int $expectedCreatedNearMs): void
    {
        $tags = $this->parseTopLevelTags($payload);
        $this->assertArrayHasKey('99', $tags);
        $this->assertMatchesRegularExpression('/0013(\d{13})0113(\d{13})/', $tags['99']);
        preg_match('/0013(\d{13})0113(\d{13})/', $tags['99'], $matches);

        $createdMs = (int) $matches[1];
        $expiresMs = (int) $matches[2];
        $this->assertSame(300000, $expiresMs - $createdMs);
        $this->assertEqualsWithDelta($expectedCreatedNearMs, $createdMs, 10000);
    }

    public function test_fixed_amount_dynamic_khqr_expires_exactly_five_minutes_and_locks_amount(): void
    {
        [, $store] = $this->createStoreWithBakong();
        $customer = User::factory()->create();

        $parent = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-HARDEN-USD',
            'customer_name' => 'C',
            'customer_email' => 'c@example.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 19.75,
            'currency' => 'USD',
        ]);

        $childUsd = Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-HARDEN-USD-S1',
            'customer_name' => 'C',
            'customer_email' => 'c@example.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 19.75,
            'currency' => 'USD',
        ]);

        $childKhr = Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-HARDEN-KHR-S1',
            'customer_name' => 'C',
            'customer_email' => 'c@example.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 41000.00,
            'currency' => 'KHR',
        ]);

        $service = app(BakongKhqrService::class);
        $nowMs = (int) floor(microtime(true) * 1000);
        $txUsd = $service->generateForChildOrder($childUsd, $parent);
        $txKhr = $service->generateForChildOrder($childKhr, $parent);

        $this->assertTrue(BakongKHQR::verify($txUsd->khqr_payload)->isValid);
        $this->assertTrue(BakongKHQR::verify($txKhr->khqr_payload)->isValid);

        $usdTags = $this->parseTopLevelTags($txUsd->khqr_payload);
        $this->assertSame('12', $usdTags['01'], 'Tag 01 must be 12 (dynamic KHQR)');
        $this->assertSame('840', $usdTags['53'], 'USD must use currency code 840');
        $this->assertSame('19.75', $usdTags['54']);
        $this->assertExactFiveMinuteExpiry($txUsd->khqr_payload, $nowMs);

        $khrTags = $this->parseTopLevelTags($txKhr->khqr_payload);
        $this->assertSame('12', $khrTags['01']);
        $this->assertSame('116', $khrTags['53'], 'KHR must use currency code 116');
        $this->assertSame(41000.0, (float) $khrTags['54']);
        $this->assertExactFiveMinuteExpiry($txKhr->khqr_payload, $nowMs);

        $this->assertEqualsWithDelta(300, $txUsd->expires_at->getTimestamp() - now()->getTimestamp(), 2);
        $this->assertEqualsWithDelta(300, $txKhr->expires_at->getTimestamp() - now()->getTimestamp(), 2);

        $this->expectException(\LogicException::class);
        $txUsd->amount = 1.00;
        $txUsd->save();
    }

    public function test_checkout_generates_fixed_amount_khqr_from_server_total_and_cannot_override_amount(): void
    {
        [, $store] = $this->createStoreWithBakong();
        $category = Category::create(['name' => 'Audio', 'slug' => 'audio']);

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Studio Headphones',
            'slug' => 'studio-headphones',
            'sku' => 'HP-HARD-1',
            'regular_price' => 35.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($customer);

        $beforeCheckoutMs = (int) floor(microtime(true) * 1000);
        $response = $this->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'full_name' => 'Dara Sok',
                'phone' => '012888999',
                'address_line_1' => 'Street 271',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'bakong_khqr',
            'amount' => 0.01,
            'total_amount' => 0.01,
            'buy_now_item' => [
                'product_id' => $product->id,
                'quantity' => 1,
            ],
        ])->assertStatus(201);

        $storeOrder = $response->json('data.order.store_orders.0');
        $this->assertEquals(35.00, (float) $storeOrder['total_amount']);
        $this->assertEquals(35.00, (float) $storeOrder['khqr']['amount']);
        $this->assertSame('USD', $storeOrder['khqr']['currency']);

        $tx = BakongTransaction::where('bill_number', $storeOrder['khqr']['bill_number'])->firstOrFail();
        $this->assertEquals(35.00, (float) $tx->amount);
        $this->assertStringNotContainsString('0.01', $tx->khqr_payload);

        $tags = $this->parseTopLevelTags($tx->khqr_payload);
        $this->assertSame('12', $tags['01']);
        $this->assertSame('840', $tags['53']);
        $this->assertSame(35.0, (float) $tags['54']);
        $this->assertExactFiveMinuteExpiry($tx->khqr_payload, $beforeCheckoutMs);

        $session = CheckoutSession::where('session_token', $response->json('data.checkout_session_token'))->firstOrFail();
        $this->assertSame('pending', $session->status);
        $this->assertTrue($session->expires_at->between(now()->addSeconds(295), now()->addSeconds(302)));

        // Client tampering with the amount after QR generation is rejected at the model level.
        try {
            $tx->update(['amount' => 0.01]);
            $this->fail('Expected amount mutation after KHQR generation to be rejected.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }
        $this->assertEquals(35.00, (float) $tx->fresh()->amount);
    }

    public function test_currency_mismatch_from_bakong_does_not_mark_payment_paid(): void
    {
        [, $store] = $this->createStoreWithBakong();
        [, $child, $tx] = $this->createOrderWithTransaction($store, [
            'amount' => 100.00,
            'currency' => 'USD',
        ]);

        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::response([
                'responseCode' => 0,
                'data' => [
                    'hash' => 'HASH-CURRENCY-MISMATCH',
                    'toAccountId' => 'hardening@aclb',
                    'amount' => 100.00,
                    'currency' => 'KHR',
                ],
            ], 200),
        ]);

        $this->getJson("/api/v1/payments/bakong/{$tx->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');

        $this->assertSame('pending', $tx->fresh()->payment_status);
        $this->assertSame('pending', $child->fresh()->payment_status);
    }

    public function test_reference_and_bill_number_mismatches_are_rejected_until_matching_reference_arrives(): void
    {
        [, $store] = $this->createStoreWithBakong();
        [, $child, $tx] = $this->createOrderWithTransaction($store, [
            'bill_number' => 'KVREFERENCE001',
            'amount' => 100.00,
            'currency' => 'USD',
        ]);

        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::sequence()
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-WRONG-EXTERNAL-REF',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 100.00,
                        'currency' => 'USD',
                        'externalRef' => 'WRONG-REFERENCE-999',
                    ],
                ], 200)
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-WRONG-DESCRIPTION-REF',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 100.00,
                        'currency' => 'USD',
                        'description' => 'Payment for KVOTHER999',
                    ],
                ], 200)
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-MATCHING-REF',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 100.00,
                        'currency' => 'USD',
                        'externalRef' => 'KVREFERENCE001',
                    ],
                ], 200),
        ]);

        $this->getJson("/api/v1/payments/bakong/{$tx->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');
        Cache::forget("bakong_verify_cooldown_{$tx->id}");

        $this->getJson("/api/v1/payments/bakong/{$tx->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');
        $this->assertSame('pending', $tx->fresh()->payment_status);
        Cache::forget("bakong_verify_cooldown_{$tx->id}");

        $this->getJson("/api/v1/payments/bakong/{$tx->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'successful');

        $this->assertSame('successful', $tx->fresh()->payment_status);
        $this->assertSame('paid', $child->fresh()->payment_status);
    }

    public function test_bakong_api_timeout_is_handled_as_pending_not_server_error(): void
    {
        [, $store] = $this->createStoreWithBakong();
        [, , $tx] = $this->createOrderWithTransaction($store);

        $attempted = false;
        Http::fake([
            '*/v1/check_transaction_by_md5*' => function () use (&$attempted): never {
                $attempted = true;
                throw new ConnectionException('cURL error 28: Operation timed out after 30000 milliseconds');
            },
        ]);

        $this->getJson("/api/v1/payments/bakong/{$tx->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');

        $this->assertSame('pending', $tx->fresh()->payment_status);
        $this->assertTrue($attempted);
    }

    public function test_late_payment_after_expiry_recovers_within_window_and_returns_410_outside_window(): void
    {
        [, $store] = $this->createStoreWithBakong();

        [$parentRecover, $childRecover, $txRecover] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'expired',
            'expires_at' => now()->subMinutes(2),
        ]);

        [$parentOutside, $childOutside, $txOutside] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'expired',
            'expires_at' => now()->subMinutes(90),
        ]);

        [$parentWebhook, $childWebhook, $txWebhook] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'expired',
            'expires_at' => now()->subMinutes(1),
        ]);

        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::sequence()
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-LATE-STATUS',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 100.00,
                        'currency' => 'USD',
                    ],
                ], 200)
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-LATE-WEBHOOK',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 100.00,
                        'currency' => 'USD',
                    ],
                ], 200),
        ]);

        $this->getJson("/api/v1/payments/bakong/{$txRecover->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'successful');

        $this->assertSame('successful', $txRecover->fresh()->payment_status);
        $this->assertSame('paid', $childRecover->fresh()->payment_status);
        $this->assertSame('paid', $parentRecover->fresh()->payment_status);

        $this->getJson("/api/v1/payments/bakong/{$txOutside->bill_number}/status")
            ->assertStatus(410)
            ->assertJsonPath('errors.payment_status', 'expired');
        $this->assertSame('expired', $txOutside->fresh()->payment_status);
        $this->assertSame('pending', $childOutside->fresh()->payment_status);

        $this->postJson('/api/v1/payments/bakong/webhook', ['md5' => $txWebhook->qr_md5])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertSame('successful', $txWebhook->fresh()->payment_status);
        $this->assertSame('paid', $childWebhook->fresh()->payment_status);
        $this->assertSame('paid', $parentWebhook->fresh()->payment_status);

        // Outside-window expired transactions are never re-verified against Bakong.
        Http::assertSentCount(2);
    }

    public function test_scheduled_expiry_command_expires_pending_materializes_session_and_preserves_successful_payments(): void
    {
        [, $store] = $this->createStoreWithBakong();
        $category = Category::create(['name' => 'Bags', 'slug' => 'bags']);

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Travel Backpack',
            'slug' => 'travel-backpack',
            'sku' => 'BAG-HARD-1',
            'regular_price' => 25.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($customer);

        $checkout = $this->postJson('/api/v1/checkout', [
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

        $session = CheckoutSession::where('session_token', $checkout->json('data.checkout_session_token'))->firstOrFail();
        $tx = BakongTransaction::where('bill_number', $checkout->json('data.order.store_orders.0.khqr.bill_number'))->firstOrFail();

        // A successful payment that happens to be past expires_at must never be touched.
        [$successParent, $successChild, $successTx] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'successful',
            'bakong_hash' => 'HASH-ALREADY-PAID',
            'verified_at' => now()->subMinutes(20),
            'expires_at' => now()->subMinutes(10),
        ]);
        $successParent->update([
            'payment_status' => 'paid',
            'status' => 'processing',
            'paid_at' => now()->subMinutes(20),
        ]);
        $successChild->update([
            'payment_status' => 'paid',
            'status' => 'processing',
            'paid_at' => now()->subMinutes(20),
        ]);

        // A pending payment that is not overdue yet must remain pending.
        [, $futureChild, $futureTx] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'pending',
            'expires_at' => now()->addMinutes(20),
        ]);

        $this->travel(6)->minutes();

        $this->artisan('bakong:expire-pending')
            ->expectsOutputToContain('Expired 1 Bakong transaction')
            ->assertSuccessful();

        $this->assertSame('expired', $tx->fresh()->payment_status);
        $this->assertSame('timed_out', $session->fresh()->status);
        $this->assertNotNull($session->fresh()->parent_order_id);

        $materializedParent = Order::findOrFail($session->fresh()->parent_order_id);
        $this->assertSame('pending', $materializedParent->payment_status);
        $this->assertSame('pending', $materializedParent->status);
        $materializedChild = $materializedParent->children()->firstOrFail();
        $this->assertSame('pending', $materializedChild->payment_status);
        $this->assertSame('pending', $materializedChild->status);
        $this->assertSame(4, (int) $product->fresh()->stock_quantity);

        $this->assertSame('successful', $successTx->fresh()->payment_status);
        $this->assertSame('paid', $successChild->fresh()->payment_status);
        $this->assertSame('processing', $successChild->fresh()->status);
        $this->assertSame('paid', $successParent->fresh()->payment_status);

        $this->assertSame('pending', $futureTx->fresh()->payment_status);
        $this->assertSame('pending', $futureChild->fresh()->payment_status);

        $scheduleList = Artisan::call('schedule:list');
        $output = Artisan::output();
        $this->assertSame(0, $scheduleList);
        $line = collect(preg_split('/\R/', $output))
            ->first(fn (string $row): bool => str_contains($row, 'bakong:expire-pending'));
        $this->assertNotNull($line, 'bakong:expire-pending should be registered in the scheduler.');
        $this->assertStringContainsString('* * * * *', $line);
    }

    public function test_exact_minor_unit_amount_check_rejects_one_cent_and_one_riel_differences(): void
    {
        [, $store] = $this->createStoreWithBakong();

        [, $child10, $tx10] = $this->createOrderWithTransaction($store, [
            'amount' => 10.00,
            'currency' => 'USD',
        ]);
        [, $child50, $tx50] = $this->createOrderWithTransaction($store, [
            'amount' => 50.00,
            'currency' => 'USD',
        ]);
        [, $childKhr, $txKhr] = $this->createOrderWithTransaction($store, [
            'amount' => 41000.00,
            'currency' => 'KHR',
        ]);

        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::sequence()
                // $9.99 vs $10.00 (IEEE-754 abs diff < 0.01) — must be rejected
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-UNDER-10',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 9.99,
                        'currency' => 'USD',
                    ],
                ], 200)
                // $10.01 vs $10.00 — must be rejected
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-OVER-10',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 10.01,
                        'currency' => 'USD',
                    ],
                ], 200)
                // $49.99 vs $50.00 — must be rejected
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-UNDER-50',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 49.99,
                        'currency' => 'USD',
                    ],
                ], 200)
                // 40999 vs 41000 KHR — must be rejected
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-UNDER-KHR',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 40999,
                        'currency' => 'KHR',
                    ],
                ], 200)
                // Exact $10.00 — must succeed
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-EXACT-10',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 10.00,
                        'currency' => 'USD',
                    ],
                ], 200),
        ]);

        $this->getJson("/api/v1/payments/bakong/{$tx10->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');
        Cache::forget("bakong_verify_cooldown_{$tx10->id}");

        $this->getJson("/api/v1/payments/bakong/{$tx10->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');
        Cache::forget("bakong_verify_cooldown_{$tx10->id}");

        $this->getJson("/api/v1/payments/bakong/{$tx50->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');

        $this->getJson("/api/v1/payments/bakong/{$txKhr->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');

        $this->assertSame('pending', $child10->fresh()->payment_status);
        $this->assertSame('pending', $child50->fresh()->payment_status);
        $this->assertSame('pending', $childKhr->fresh()->payment_status);

        $this->getJson("/api/v1/payments/bakong/{$tx10->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'successful');
        $this->assertSame('paid', $child10->fresh()->payment_status);
    }

    public function test_multi_store_expiry_preserves_partially_paid_parent_and_keeps_session_pending_until_all_settle(): void
    {
        [, $store1] = $this->createStoreWithBakong('multi-one', 'Multi One', 'multi1@aclb');
        [, $store2] = $this->createStoreWithBakong('multi-two', 'Multi Two', 'multi2@aclb');
        $customer = User::factory()->create();

        // Scenario A: Parent already partially_paid (child 1 paid); child 2 expires.
        $parent = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-MULTI-PARTIAL',
            'customer_name' => 'Multi Buyer',
            'customer_email' => 'multi@example.com',
            'customer_phone' => '012345678',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 100.00,
            'total_amount' => 100.00,
            'currency' => 'USD',
            'payment_status' => 'partially_paid',
            'status' => 'pending',
        ]);

        Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store1->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-MULTI-PARTIAL-S1',
            'customer_name' => 'Multi Buyer',
            'customer_email' => 'multi@example.com',
            'customer_phone' => '012345678',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 40.00,
            'total_amount' => 40.00,
            'currency' => 'USD',
            'payment_status' => 'paid',
            'status' => 'processing',
            'paid_at' => now()->subMinutes(4),
        ]);

        $child2 = Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store2->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-MULTI-PARTIAL-S2',
            'customer_name' => 'Multi Buyer',
            'customer_email' => 'multi@example.com',
            'customer_phone' => '012345678',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 60.00,
            'total_amount' => 60.00,
            'currency' => 'USD',
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        $tx2 = BakongTransaction::create([
            'store_id' => $store2->id,
            'parent_order_id' => $parent->id,
            'child_order_id' => $child2->id,
            'bill_number' => 'KVMULTIEXP002',
            'transaction_reference' => 'TXN-'.Str::uuid()->toString(),
            'amount' => 60.00,
            'currency' => 'USD',
            'khqr_payload' => 'dummy-payload-multi-2',
            'qr_md5' => md5('multi-exp-2'),
            'payment_status' => 'pending',
            'expires_at' => now()->subSeconds(5),
        ]);

        $this->artisan('bakong:expire-pending')->assertSuccessful();

        $this->assertSame('expired', $tx2->fresh()->payment_status);
        $this->assertSame('pending', $child2->fresh()->payment_status);
        $this->assertSame(
            'partially_paid',
            $parent->fresh()->payment_status,
            'Expiring an unpaid store QR must never clobber a partially_paid parent order back to pending.'
        );

        // Scenario B: Two-store checkout session where txA expires while txB is still pending.
        $session = CheckoutSession::create([
            'user_id' => $customer->id,
            'session_token' => 'CHK-'.Str::upper(Str::random(24)),
            'shipping_address' => [
                'full_name' => 'Multi Buyer',
                'phone' => '012345678',
                'province' => 'Phnom Penh',
            ],
            'billing_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 70.00,
            'shipping_amount' => 0.00,
            'discount_amount' => 0.00,
            'total_amount' => 70.00,
            'currency' => 'USD',
            'checkout_snapshot' => [
                'subtotal_amount' => 70.00,
                'shipping_amount' => 0.00,
                'discount_amount' => 0.00,
                'total_amount' => 70.00,
                'currency' => 'USD',
                'packages' => [
                    [
                        'store_id' => $store1->id,
                        'subtotal_amount' => 30.00,
                        'shipping_amount' => 0.00,
                        'discount_amount' => 0.00,
                        'total_amount' => 30.00,
                        'currency' => 'USD',
                        'items' => [],
                    ],
                    [
                        'store_id' => $store2->id,
                        'subtotal_amount' => 40.00,
                        'shipping_amount' => 0.00,
                        'discount_amount' => 0.00,
                        'total_amount' => 40.00,
                        'currency' => 'USD',
                        'items' => [],
                    ],
                ],
            ],
            'status' => 'pending',
            'expires_at' => now()->addSeconds(30),
        ]);

        $txA = BakongTransaction::create([
            'store_id' => $store1->id,
            'checkout_session_id' => $session->id,
            'bill_number' => 'KVSESSONE001',
            'transaction_reference' => 'TXN-'.Str::uuid()->toString(),
            'amount' => 30.00,
            'currency' => 'USD',
            'khqr_payload' => 'dummy-payload-sess-1',
            'qr_md5' => md5('sess-1'),
            'payment_status' => 'pending',
            'expires_at' => now()->subSeconds(5),
        ]);

        $txB = BakongTransaction::create([
            'store_id' => $store2->id,
            'checkout_session_id' => $session->id,
            'bill_number' => 'KVSESSTWO002',
            'transaction_reference' => 'TXN-'.Str::uuid()->toString(),
            'amount' => 40.00,
            'currency' => 'USD',
            'khqr_payload' => 'dummy-payload-sess-2',
            'qr_md5' => md5('sess-2'),
            'payment_status' => 'pending',
            'expires_at' => now()->addSeconds(30),
        ]);

        $expiryService = app(BakongExpiryService::class);
        $this->assertTrue($expiryService->expireIfOverdue($txA));

        $session->refresh();
        $this->assertNotNull($session->parent_order_id);
        $this->assertSame(
            'pending',
            $session->status,
            'Checkout session must stay pending while another store transaction is still pending.'
        );

        // Materialization should not duplicate OrderStatusHistory rows on the parent order.
        $this->assertSame(
            1,
            OrderStatusHistory::where('order_id', $session->parent_order_id)->count()
        );

        $txB->update(['expires_at' => now()->subSeconds(1)]);
        $this->assertTrue($expiryService->expireIfOverdue($txB));
        $this->assertSame('timed_out', $session->fresh()->status);
    }

    public function test_late_recovery_and_webhook_respect_cooldown_rate_limit_and_ignore_failed_transactions(): void
    {
        [, $store] = $this->createStoreWithBakong();

        [, $failedChild, $failedTx] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'failed',
            'expires_at' => now()->subMinute(),
        ]);

        [, , $expiredTx] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'expired',
            'expires_at' => now()->subMinutes(2),
        ]);

        [, , $rateLimitedTx] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'pending',
            'expires_at' => now()->addMinutes(4),
        ]);

        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::sequence()
                ->push(['responseCode' => 1, 'responseMessage' => 'Transaction could not be found'], 200)
                ->push(['responseCode' => 1, 'responseMessage' => 'Too Many Requests'], 429),
        ]);

        // Failed/cancelled transactions must never be re-verified via webhook.
        $this->postJson('/api/v1/payments/bakong/webhook', ['md5' => $failedTx->qr_md5])
            ->assertStatus(200);
        $this->assertSame('failed', $failedTx->fresh()->payment_status);
        $this->assertSame('pending', $failedChild->fresh()->payment_status);
        Http::assertSentCount(0);

        // Expired transaction within recovery window obeys cooldown on consecutive polls.
        $this->getJson("/api/v1/payments/bakong/{$expiredTx->bill_number}/status")->assertStatus(410);
        $this->getJson("/api/v1/payments/bakong/{$expiredTx->bill_number}/status")->assertStatus(410);
        Http::assertSentCount(1);

        // HTTP 429 triggers a global backoff that even force=true cannot bypass.
        $verificationService = app(BakongVerificationService::class);
        $this->assertNull($verificationService->verifyTransaction($rateLimitedTx, true));
        Http::assertSentCount(2);
        $this->assertTrue(Cache::has(BakongVerificationService::RATE_LIMIT_CACHE_KEY));

        $this->assertNull($verificationService->verifyTransaction($rateLimitedTx, true));
        Http::assertSentCount(2);
    }

    public function test_retry_khqr_supersedes_old_qr_verifies_prior_payment_and_guards_against_duplicate_payment_transactions(): void
    {
        [, $store] = $this->createStoreWithBakong();

        // Case A: Prior QR expired and unpaid -> retry supersedes old QR as failed so it cannot recover later.
        [$parentA, $childA, $txA1] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'expired',
            'expires_at' => now()->subMinutes(2),
        ]);
        $customerA = User::findOrFail($parentA->user_id);
        Sanctum::actingAs($customerA);

        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::sequence()
                ->push([
                    'responseCode' => 1,
                    'responseMessage' => 'Transaction could not be found',
                ], 200)
                ->push([
                    'responseCode' => 0,
                    'data' => [
                        'hash' => 'HASH-PAID-BEFORE-RETRY',
                        'toAccountId' => 'hardening@aclb',
                        'amount' => 100.00,
                        'currency' => 'USD',
                    ],
                ], 200),
        ]);

        $retryResponse = $this->postJson("/api/v1/orders/{$parentA->id}/khqr", ['refresh' => true])
            ->assertStatus(200);

        $newBill = $retryResponse->json('data.children.0.bakong_transaction.bill_number');
        $this->assertNotSame($txA1->bill_number, $newBill);
        $this->assertSame('failed', $txA1->fresh()->payment_status);

        // Polling the superseded QR returns 410 cancelled and never recovers it.
        $this->getJson("/api/v1/payments/bakong/{$txA1->bill_number}/status")
            ->assertStatus(410)
            ->assertJsonPath('errors.payment_status', 'failed');

        // Case B: Prior QR actually succeeded right before retry -> retry settles order instead of issuing a second QR.
        [$parentB, $childB, $txB1] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'expired',
            'expires_at' => now()->subMinute(),
        ]);
        $customerB = User::findOrFail($parentB->user_id);
        Sanctum::actingAs($customerB);

        $this->postJson("/api/v1/orders/{$parentB->id}/khqr", ['refresh' => true])
            ->assertStatus(422);

        $this->assertSame('successful', $txB1->fresh()->payment_status);
        $this->assertSame('paid', $childB->fresh()->payment_status);
        $this->assertSame('paid', $parentB->fresh()->payment_status);
        $this->assertSame(1, BakongTransaction::where('child_order_id', $childB->id)->count());

        // Case C: Defensive guard prevents creating a second PaymentTransaction if a second QR is marked successful.
        $txB2 = BakongTransaction::create([
            'store_id' => $store->id,
            'parent_order_id' => $parentB->id,
            'child_order_id' => $childB->id,
            'bill_number' => 'KVDUPGUARD002',
            'transaction_reference' => 'TXN-'.Str::uuid()->toString(),
            'amount' => 100.00,
            'currency' => 'USD',
            'khqr_payload' => 'dummy-dup-payload',
            'qr_md5' => md5('dup-guard-2'),
            'payment_status' => 'pending',
            'expires_at' => now()->addMinutes(5),
        ]);

        app(BakongTransactionService::class)->markAsSuccessful($txB2, [
            'verified' => true,
            'hash' => 'HASH-DUPLICATE-SECOND-QR',
            'raw' => ['responseCode' => 0],
        ]);

        $this->assertSame(
            1,
            PaymentTransaction::where('child_order_id', $childB->id)->count(),
            'Duplicate Bakong payment on an already-paid child order must not create a second PaymentTransaction.'
        );
    }

    public function test_out_of_stock_timeout_returns_order_saved_false(): void
    {
        [, $store] = $this->createStoreWithBakong();
        $category = Category::create(['name' => 'Limited', 'slug' => 'limited']);
        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Last Item',
            'slug' => 'last-item',
            'sku' => 'LAST-ITEM-1',
            'regular_price' => 20.00,
            'stock_quantity' => 1,
            'status' => 'published',
        ]);

        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($customer);

        $checkout = $this->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'full_name' => 'Vanna Sok',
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

        $billNumber = $checkout->json('data.order.store_orders.0.khqr.bill_number');

        // Deplete stock before the checkout session expires.
        $product->update(['stock_quantity' => 0]);

        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::response([
                'responseCode' => 1,
                'responseMessage' => 'Transaction could not be found',
            ], 200),
        ]);

        $this->travel(6)->minutes();

        $this->getJson("/api/v1/payments/bakong/{$billNumber}/status")
            ->assertStatus(410)
            ->assertJsonPath('errors.payment_status', 'expired')
            ->assertJsonPath('errors.order_saved', false)
            ->assertJsonPath('errors.parent_order_number', null);
    }

    public function test_paid_qr_payload_is_redacted_and_cannot_be_regenerated_or_rescanned_from_api(): void
    {
        [, $store] = $this->createStoreWithBakong();
        [$parent, $child, $txPaid] = $this->createOrderWithTransaction($store, [
            'payment_status' => 'pending',
            'expires_at' => now()->addSeconds(BakongKhqrService::QR_EXPIRY_SECONDS),
        ]);

        // Sibling older expired QR for the same child order should be deactivated when $txPaid succeeds.
        $txSibling = BakongTransaction::create([
            'store_id' => $store->id,
            'parent_order_id' => $parent->id,
            'child_order_id' => $child->id,
            'bill_number' => 'KVSIBLING001',
            'transaction_reference' => 'TXN-'.Str::uuid()->toString(),
            'amount' => 100.00,
            'currency' => 'USD',
            'khqr_payload' => 'dummy-sibling-payload',
            'qr_md5' => md5('sibling-1'),
            'payment_status' => 'expired',
            'expires_at' => now()->subMinute(),
        ]);

        // Pending transaction exposes khqr_payload in API serialization; expired/failed do not.
        $this->assertNotNull($txPaid->toArray()['khqr_payload']);
        $this->assertNull($txSibling->toArray()['khqr_payload']);

        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::response([
                'responseCode' => 0,
                'data' => [
                    'hash' => 'HASH-PAID-DEACTIVATE',
                    'toAccountId' => 'hardening@aclb',
                    'amount' => 100.00,
                    'currency' => 'USD',
                ],
            ], 200),
        ]);

        $this->getJson("/api/v1/payments/bakong/{$txPaid->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'successful');

        $this->assertSame('successful', $txPaid->fresh()->payment_status);
        $this->assertSame('failed', $txSibling->fresh()->payment_status);
        $this->assertNull($txPaid->fresh()->toArray()['khqr_payload']);
        $this->assertNotEmpty($txPaid->fresh()->khqr_payload, 'DB payload stays preserved for audit/MD5.');

        $customer = User::findOrFail($parent->user_id);
        Sanctum::actingAs($customer);

        // Order detail and order list APIs must redact khqr_payload once paid.
        $this->getJson("/api/v1/orders/{$parent->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.children.0.bakong_transaction.khqr_payload', null);

        $this->getJson('/api/v1/orders')
            ->assertStatus(200)
            ->assertJsonPath('data.data.0.children.0.bakong_transaction.khqr_payload', null);

        // Requesting a KHQR for a paid order is rejected at both controller and service level.
        $this->postJson("/api/v1/orders/{$parent->id}/khqr", ['refresh' => true])
            ->assertStatus(422);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(BakongKhqrService::class)->generateForChildOrder($child->fresh(), $parent->fresh(), true);
    }
}
