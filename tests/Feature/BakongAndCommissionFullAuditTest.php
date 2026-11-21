<?php

namespace Tests\Feature;

use App\Jobs\VerifyBakongPaymentJob;
use App\Models\BakongAccount;
use App\Models\BakongTransaction;
use App\Models\Category;
use App\Models\Commission;
use App\Models\Dispute;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Role;
use App\Models\Store;
use App\Models\StorePaymentConfiguration;
use App\Models\User;
use App\Services\Bakong\BakongKhqrService;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Bakong\BakongVerificationService;
use App\Services\Commission\CommissionService;
use Database\Seeders\PlatformSettingsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use KHQR\BakongKHQR;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BakongAndCommissionFullAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(PlatformSettingsSeeder::class);
    }

    public function test_bakong_connect_validation_health_renew_toggle_and_disconnect(): void
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Khmer Coffee',
            'slug' => 'khmer-coffee',
            'status' => 'approved',
        ]);

        Sanctum::actingAs($owner);

        // Invalid account ID (no @bankcode) rejected
        $this->postJson('/api/v1/store-owner/bakong/connect', [
            'bakong_account_id' => 'invalid_account_without_at',
            'registered_email' => 'coffee@khmer.com',
            'api_token' => 'VALID_SECRET_TOKEN_123456',
            'merchant_name' => 'Khmer Coffee',
        ])->assertStatus(422);

        // Short token rejected
        $this->postJson('/api/v1/store-owner/bakong/connect', [
            'bakong_account_id' => 'khmercoffee@aclb',
            'registered_email' => 'coffee@khmer.com',
            'api_token' => 'short',
            'merchant_name' => 'Khmer Coffee',
        ])->assertStatus(422);

        // Valid connect
        $this->postJson('/api/v1/store-owner/bakong/connect', [
            'bakong_account_id' => 'khmercoffee@aclb',
            'registered_email' => 'coffee@khmer.com',
            'api_token' => 'VALID_SECRET_TOKEN_123456',
            'merchant_name' => 'Khmer Coffee',
            'merchant_city' => 'Phnom Penh',
        ])->assertStatus(200);

        // Status never leaks encrypted_token
        $status = $this->getJson('/api/v1/store-owner/bakong/status')->assertStatus(200);
        $this->assertStringNotContainsString('VALID_SECRET_TOKEN_123456', $status->getContent());
        $this->assertStringNotContainsString('encrypted_token', $status->getContent());

        // Mock SIT health check & token renewal
        Http::fake([
            'https://sit-api-bakong.nbc.gov.kh/v1/check_bakong_account' => Http::response([
                'responseCode' => 0,
                'responseMessage' => 'Account exists',
            ], 200),
            'https://sit-api-bakong.nbc.gov.kh/v1/renew_token' => Http::response([
                'responseCode' => 0,
                'responseMessage' => 'Renewed',
                'data' => [
                    'token' => 'NEW_RENEWED_TOKEN_987654321',
                    'tokenExpiresAt' => now()->addDays(30)->toIso8601String(),
                ],
            ], 200),
        ]);

        $this->getJson('/api/v1/store-owner/bakong/health')
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'connected');

        $this->postJson('/api/v1/store-owner/bakong/renew-token')
            ->assertStatus(200)
            ->assertJsonPath('data.success', true);

        $this->assertEquals('NEW_RENEWED_TOKEN_987654321', $store->bakongAccount->fresh()->getDecryptedToken());

        // Toggle & Disconnect
        $this->postJson('/api/v1/store-owner/bakong/toggle', ['enabled' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.is_enabled', false);

        $this->postJson('/api/v1/store-owner/bakong/disconnect')->assertStatus(200);
        $this->assertEquals('disconnected', $store->bakongAccount->fresh()->connection_status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'bakong_account_disconnected',
            'entity_type' => Store::class,
        ]);
    }

    public function test_khqr_generation_produces_crc16_valid_payloads_for_usd_and_khr(): void
    {
        $owner = User::factory()->create();
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Very Long Cambodian Artisan Marketplace Name Exceeding 25 Chars',
            'slug' => 'long-artisan-store',
            'status' => 'approved',
        ]);
        $account = BakongAccount::create([
            'store_id' => $store->id,
            'bakong_account_id' => 'artisan@aclb',
            'registered_email' => 'art@kova.com',
            'merchant_name' => 'Very Long Merchant Name Over 25 Characters',
            'merchant_city' => 'Phnom Penh Municipality Extra',
            'encrypted_token' => '',
            'connection_status' => 'connected',
            'token_expires_at' => now()->addDays(20),
        ]);
        $account->setToken('valid-token-123456');
        $account->save();
        StorePaymentConfiguration::create([
            'store_id' => $store->id,
            'payment_method' => 'bakong',
            'is_enabled' => true,
            'is_connected' => true,
        ]);

        $customer = User::factory()->create();
        $parent = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-QR-USD',
            'customer_name' => 'C',
            'customer_email' => 'c@t.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'PP'],
            'total_amount' => 19.75,
            'currency' => 'USD',
        ]);
        $childUsd = Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-QR-USD-S1',
            'customer_name' => 'C',
            'customer_email' => 'c@t.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'PP'],
            'total_amount' => 19.75,
            'currency' => 'USD',
        ]);
        $childKhr = Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-QR-KHR-S1',
            'customer_name' => 'C',
            'customer_email' => 'c@t.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'PP'],
            'total_amount' => 41000.00,
            'currency' => 'KHR',
        ]);

        $service = app(BakongKhqrService::class);
        $txUsd = $service->generateForChildOrder($childUsd, $parent);
        $txKhr = $service->generateForChildOrder($childKhr, $parent);

        $this->assertTrue(BakongKHQR::verify($txUsd->khqr_payload)->isValid);
        $this->assertEquals(md5($txUsd->khqr_payload), $txUsd->qr_md5);
        $this->assertTrue(BakongKHQR::verify($txKhr->khqr_payload)->isValid);
        $this->assertEquals(md5($txKhr->khqr_payload), $txKhr->qr_md5);
    }

    public function test_bakong_verification_rejects_mismatches_expired_401_and_is_idempotent(): void
    {
        $owner = User::factory()->create();
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Secure Store',
            'slug' => 'secure-store',
            'status' => 'approved',
        ]);
        $account = BakongAccount::create([
            'store_id' => $store->id,
            'bakong_account_id' => 'secure@aclb',
            'registered_email' => 'sec@kova.com',
            'merchant_name' => 'Secure Store',
            'merchant_city' => 'Phnom Penh',
            'encrypted_token' => '',
            'connection_status' => 'connected',
            'token_expires_at' => now()->addDays(20),
        ]);
        $account->setToken('secure-token-123456');
        $account->save();

        $customer = User::factory()->create();
        $parent = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-SEC-1',
            'customer_name' => 'C',
            'customer_email' => 'c@t.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'PP'],
            'total_amount' => 100.00,
            'currency' => 'USD',
        ]);
        $child = Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-SEC-1-S1',
            'customer_name' => 'C',
            'customer_email' => 'c@t.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'PP'],
            'total_amount' => 100.00,
            'currency' => 'USD',
        ]);

        $tx = BakongTransaction::create([
            'store_id' => $store->id,
            'parent_order_id' => $parent->id,
            'child_order_id' => $child->id,
            'bill_number' => 'BILL-SEC-01',
            'transaction_reference' => 'TXN-SEC-01',
            'amount' => 100.00,
            'currency' => 'USD',
            'khqr_payload' => 'qr',
            'qr_md5' => md5('qr-sec-01'),
            'payment_status' => 'pending',
            'expires_at' => now()->addMinutes(10),
        ]);

        // Configure sequential Bakong Open API responses:
        // 1) Amount mismatch, 2) Destination account mismatch, 3) HTTP 401 unauthorized, 4) Valid success
        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::sequence()
                ->push([
                    'responseCode' => 0,
                    'data' => ['hash' => 'H1', 'toAccountId' => 'secure@aclb', 'amount' => 1.00, 'currency' => 'USD'],
                ], 200)
                ->push([
                    'responseCode' => 0,
                    'data' => ['hash' => 'H2', 'toAccountId' => 'attacker@wing', 'amount' => 100.00, 'currency' => 'USD'],
                ], 200)
                ->push(['responseMessage' => 'Unauthorized'], 401)
                ->push([
                    'responseCode' => 0,
                    'data' => ['hash' => 'HASH-VALID', 'toAccountId' => 'secure@aclb', 'amount' => 100.00, 'currency' => 'USD'],
                ], 200),
        ]);

        // 1. Amount mismatch -> remains pending
        $this->getJson('/api/v1/payments/bakong/BILL-SEC-01/status')
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');
        $this->assertEquals('pending', $child->fresh()->payment_status);

        // 2. Destination account mismatch -> remains pending
        $this->getJson('/api/v1/payments/bakong/BILL-SEC-01/status')
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');

        // 3. HTTP 401 -> marks account expired, order remains pending
        $this->getJson('/api/v1/payments/bakong/BILL-SEC-01/status')
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'pending');
        $this->assertEquals('expired', $account->fresh()->connection_status);

        // Restore connection status and test valid webhook + repeated status checks (strict idempotency)
        $account->update(['connection_status' => 'connected']);

        // Webhook call verifies via Bakong Open API
        $this->postJson('/api/v1/payments/bakong/webhook', ['md5' => $tx->qr_md5])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // Repeated status check and job run must NOT duplicate financial records
        $this->getJson('/api/v1/payments/bakong/BILL-SEC-01/status')->assertStatus(200);
        (new VerifyBakongPaymentJob($tx->fresh()))->handle(
            app(BakongVerificationService::class),
            app(BakongTransactionService::class)
        );

        $this->assertEquals(1, PaymentTransaction::where('child_order_id', $child->id)->count());
        $this->assertEquals(1, Commission::where('child_order_id', $child->id)->count());
        $this->assertEquals(2, FinancialTransaction::where('store_id', $store->id)->count());

        // 4. Expired transaction returns 410
        $expiredTx = BakongTransaction::create([
            'store_id' => $store->id,
            'parent_order_id' => $parent->id,
            'child_order_id' => $child->id,
            'bill_number' => 'BILL-EXPIRED-01',
            'transaction_reference' => 'TXN-EXP-01',
            'amount' => 10.00,
            'currency' => 'USD',
            'khqr_payload' => 'qr-exp',
            'qr_md5' => md5('qr-exp'),
            'payment_status' => 'pending',
            'expires_at' => now()->subMinute(),
        ]);

        $this->getJson('/api/v1/payments/bakong/BILL-EXPIRED-01/status')
            ->assertStatus(410);
        $this->assertEquals('expired', $expiredTx->fresh()->payment_status);
    }

    public function test_commission_hierarchy_decimal_precision_payout_and_refund_ledger(): void
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $admin = User::where('email', 'admin@kovaglobal.com')->first();

        $category = Category::create([
            'name' => 'Jewelry',
            'slug' => 'jewelry',
            'commission_rate' => 15.00,
        ]);

        // Store with NO override -> inherits category 15%
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Gem Store',
            'slug' => 'gem-store',
            'status' => 'approved',
            'commission_rate' => null,
        ]);

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Ruby Ring',
            'slug' => 'ruby-ring',
            'sku' => 'RUBY-1',
            'regular_price' => 33.33,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        $customer = User::factory()->create();
        $parent = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-COM-1',
            'customer_name' => 'C',
            'customer_email' => 'c@t.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'PP'],
            'total_amount' => 33.33,
        ]);
        $child = Order::create([
            'parent_id' => $parent->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-COM-1-S1',
            'customer_name' => 'C',
            'customer_email' => 'c@t.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'PP'],
            'total_amount' => 33.33,
            'payment_status' => 'paid',
        ]);
        OrderItem::create([
            'order_id' => $child->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_name' => 'Ruby Ring',
            'product_sku' => 'RUBY-1',
            'unit_price' => 33.33,
            'quantity' => 1,
            'subtotal' => 33.33,
            'total' => 33.33,
        ]);

        // 33.33 * 15% = 4.9995 -> rounds to 5.00; net = 28.33
        $commission = app(CommissionService::class)->processCommissionForChildOrder($child);
        $this->assertEquals('15.00', $commission->commission_rate);
        $this->assertEquals('5.00', $commission->commission_amount);
        $this->assertEquals('28.33', $commission->net_store_amount);

        // Running balance_after must equal 28.33
        $lastTx = FinancialTransaction::where('store_id', $store->id)->latest('id')->first();
        $this->assertEquals('28.33', $lastTx->balance_after);

        // Store payout request: > 28.33 rejected (422), 20.00 succeeds
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/store-owner/payouts', ['amount' => 50.00])->assertStatus(422);
        $this->postJson('/api/v1/store-owner/payouts', ['amount' => 20.00])->assertStatus(201);
        $this->getJson('/api/v1/store-owner/payouts')->assertStatus(200)->assertJsonCount(1, 'data.data');

        // Running balance after $20 payout is 8.33
        $this->assertEquals('8.33', app(CommissionService::class)->getStoreLedgerBalance($store->id));

        // Partial refund via Admin Dispute resolution updates ledger cleanly
        $refund = Refund::create([
            'store_id' => $store->id,
            'parent_order_id' => $parent->id,
            'child_order_id' => $child->id,
            'user_id' => $customer->id,
            'amount' => 10.00,
            'reason' => 'Minor scratch',
            'status' => 'pending',
        ]);
        $dispute = Dispute::create([
            'refund_id' => $refund->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'status' => 'opened',
            'customer_statement' => 'Partial refund please',
        ]);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/disputes/{$dispute->id}/resolve", [
            'status' => 'resolved_customer',
            'admin_resolution' => 'Approved partial refund of $10',
        ])->assertStatus(200);

        $this->assertDatabaseHas('financial_transactions', [
            'store_id' => $store->id,
            'type' => 'refund',
            'amount' => -10.00,
        ]);
        $this->assertEquals('admin_approved', $refund->fresh()->status);
    }
}
