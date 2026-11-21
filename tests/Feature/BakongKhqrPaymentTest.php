<?php

namespace Tests\Feature;

use App\Models\BakongAccount;
use App\Models\BakongTransaction;
use App\Models\Commission;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PlatformSettingsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BakongKhqrPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(PlatformSettingsSeeder::class);
    }

    public function test_store_owner_can_configure_bakong_credentials_securely(): void
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $owner->refresh();

        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Angkor Silk Shop',
            'slug' => 'angkor-silk-shop',
            'status' => 'approved',
        ]);

        Sanctum::actingAs($owner);

        $response = $this->postJson('/api/v1/store-owner/bakong/connect', [
            'bakong_account_id' => 'angkorsilk@aclb',
            'registered_email' => 'merchant@angkorsilk.com',
            'api_token' => 'SECRET_BAKONG_TOKEN_XYZ_123',
            'merchant_name' => 'Angkor Silk Shop',
            'merchant_city' => 'Siem Reap',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.account_id', 'angkorsilk@aclb');

        // Verify token is NOT exposed in response
        $this->assertArrayNotHasKey('api_token', $response->json('data'));
        $this->assertArrayNotHasKey('encrypted_token', $response->json('data'));

        // Verify encrypted in database
        $account = BakongAccount::where('store_id', $store->id)->first();
        $this->assertNotNull($account);
        $this->assertNotEquals('SECRET_BAKONG_TOKEN_XYZ_123', $account->encrypted_token);
        $this->assertEquals('SECRET_BAKONG_TOKEN_XYZ_123', $account->getDecryptedToken());
    }

    public function test_bakong_payment_verification_updates_orders_and_calculates_commission(): void
    {
        // Setup store with Bakong
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $owner->refresh();

        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Battambang Rice Mill',
            'slug' => 'battambang-rice-mill',
            'status' => 'approved',
        ]);

        $account = BakongAccount::create([
            'store_id' => $store->id,
            'bakong_account_id' => 'bambangrice@wing',
            'registered_email' => 'owner@ricemill.com',
            'merchant_name' => 'Battambang Rice Mill',
            'merchant_city' => 'Battambang',
            'encrypted_token' => '',
            'connection_status' => 'connected',
        ]);
        $account->setToken('valid_bakong_token_wing');
        $account->save();

        $customer = User::factory()->create();

        // Create Parent Order
        $parentOrder = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-TEST-001',
            'customer_name' => 'Chanthy Chea',
            'customer_email' => 'chanthy@example.com',
            'customer_phone' => '012111222',
            'shipping_address' => ['province' => 'Battambang'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 50.00,
            'total_amount' => 50.00,
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        // Create Child Order
        $childOrder = Order::create([
            'parent_id' => $parentOrder->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-TEST-001-S1',
            'customer_name' => 'Chanthy Chea',
            'customer_email' => 'chanthy@example.com',
            'customer_phone' => '012111222',
            'shipping_address' => ['province' => 'Battambang'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 50.00,
            'total_amount' => 50.00,
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        OrderItem::create([
            'order_id' => $childOrder->id,
            'store_id' => $store->id,
            'product_name' => 'Fragrant Rice 25kg',
            'product_sku' => 'RICE-25KG',
            'unit_price' => 50.00,
            'quantity' => 1,
            'subtotal' => 50.00,
            'total' => 50.00,
        ]);

        // Create BakongTransaction
        $billNumber = 'BILL-TEST-888';
        $qrMd5 = '9e107d9d372bb6826bd81d3542a419d6';
        $transaction = BakongTransaction::create([
            'store_id' => $store->id,
            'parent_order_id' => $parentOrder->id,
            'child_order_id' => $childOrder->id,
            'bill_number' => $billNumber,
            'transaction_reference' => 'TXN-REF-888',
            'amount' => 50.00,
            'currency' => 'USD',
            'khqr_payload' => 'dummy_khqr_payload_string',
            'qr_md5' => $qrMd5,
            'payment_status' => 'pending',
            'expires_at' => now()->addMinutes(15),
        ]);

        // Mock Bakong Open API check_transaction_by_md5 response
        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::response([
                'responseCode' => 0,
                'responseMessage' => 'Success',
                'data' => [
                    'hash' => 'HASH_ABC_777',
                    'fromAccountId' => 'customer@wing',
                    'toAccountId' => 'bambangrice@wing',
                    'amount' => 50.00,
                    'currency' => 'USD',
                    'createdDateMs' => now()->timestamp * 1000,
                ],
            ], 200),
        ]);

        // Verify status endpoint
        $statusResponse = $this->getJson("/api/v1/payments/bakong/{$billNumber}/status");

        $statusResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment_status', 'successful');

        // Assert transaction updated in database
        $transaction->refresh();
        $this->assertEquals('successful', $transaction->payment_status);
        $this->assertEquals('HASH_ABC_777', $transaction->bakong_hash);
        $this->assertNotNull($transaction->verified_at);

        // Assert child order paid
        $childOrder->refresh();
        $this->assertEquals('paid', $childOrder->payment_status);
        $this->assertEquals('processing', $childOrder->status);
        $this->assertNotNull($childOrder->paid_at);

        // Assert parent order paid
        $parentOrder->refresh();
        $this->assertEquals('paid', $parentOrder->payment_status);
        $this->assertEquals('processing', $parentOrder->status);

        // Assert Platform Commission calculation (10% default)
        // Gross: $50.00, Commission Rate: 10%, Commission Amount: $5.00, Net: $45.00
        $commission = Commission::where('child_order_id', $childOrder->id)->first();
        $this->assertNotNull($commission);
        $this->assertEquals(50.00, (float) $commission->gross_amount);
        $this->assertEquals(10.00, (float) $commission->commission_rate);
        $this->assertEquals(5.00, (float) $commission->commission_amount);
        $this->assertEquals(45.00, (float) $commission->net_store_amount);
        $this->assertEquals('settled', $commission->status);

        // Assert Financial Transactions recorded
        $this->assertDatabaseHas('financial_transactions', [
            'store_id' => $store->id,
            'type' => 'order_revenue',
            'amount' => 50.00,
        ]);
        $this->assertDatabaseHas('financial_transactions', [
            'store_id' => $store->id,
            'type' => 'commission_fee',
            'amount' => -5.00,
        ]);
    }
}
