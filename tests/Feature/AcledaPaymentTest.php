<?php

namespace Tests\Feature;

use App\Models\AcledaTransaction;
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
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AcledaPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(PlatformSettingsSeeder::class);
    }

    /**
     * @return array{customer: User, store: Store, parentOrder: Order, childOrder: Order, bakongTx: BakongTransaction}
     */
    protected function seedOrderFixture(): array
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $owner->refresh();

        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Phnom Penh Electronics',
            'slug' => 'phnom-penh-electronics',
            'status' => 'approved',
        ]);

        $account = BakongAccount::create([
            'store_id' => $store->id,
            'bakong_account_id' => 'ppelectronics@aclb',
            'registered_email' => 'merchant@ppelectronics.com',
            'merchant_name' => 'Phnom Penh Electronics',
            'merchant_city' => 'Phnom Penh',
            'encrypted_token' => '',
            'connection_status' => 'connected',
        ]);
        $account->setToken('valid_test_bakong_token');
        $account->save();

        $customer = User::factory()->create();

        $parentOrder = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-ACL-001',
            'customer_name' => 'Sophea Sok',
            'customer_email' => 'sophea@example.com',
            'customer_phone' => '012999888',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 45.00,
            'total_amount' => 45.00,
            'currency' => 'USD',
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        $childOrder = Order::create([
            'parent_id' => $parentOrder->id,
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-ACL-001-S1',
            'customer_name' => 'Sophea Sok',
            'customer_email' => 'sophea@example.com',
            'customer_phone' => '012999888',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'payment_method' => 'bakong_khqr',
            'subtotal_amount' => 45.00,
            'total_amount' => 45.00,
            'currency' => 'USD',
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        OrderItem::create([
            'order_id' => $childOrder->id,
            'store_id' => $store->id,
            'product_name' => 'Wireless Headphones',
            'product_sku' => 'WH-100',
            'unit_price' => 45.00,
            'quantity' => 1,
            'subtotal' => 45.00,
            'total' => 45.00,
        ]);

        $bakongTx = BakongTransaction::create([
            'store_id' => $store->id,
            'parent_order_id' => $parentOrder->id,
            'child_order_id' => $childOrder->id,
            'bill_number' => 'KV-ACL-1001',
            'transaction_reference' => 'TXN-ACL-REF-1001',
            'amount' => 45.00,
            'currency' => 'USD',
            'khqr_payload' => '00020101021229220018ppelectronics@aclb5303840540545.005802KH6304ABCD',
            'qr_md5' => md5('00020101021229220018ppelectronics@aclb5303840540545.005802KH6304ABCD'),
            'payment_status' => 'pending',
            'expires_at' => now()->addMinutes(15),
        ]);

        return compact('customer', 'store', 'parentOrder', 'childOrder', 'bakongTx');
    }

    public function test_create_acleda_payment_calls_gateway_and_returns_deeplink_and_qr(): void
    {
        $fixture = $this->seedOrderFixture();

        Config::set('acleda.api_base_url', 'https://epaymentuat.acledabank.com.kh');
        Config::set('acleda.create_endpoint', '/XPAY/v1/payments/create');
        Config::set('acleda.merchant_id', 'KOVA_MERCHANT_001');
        Config::set('acleda.login_id', 'kova_api');
        Config::set('acleda.password', 'super_secret_pw');
        Config::set('acleda.signature_secret', 'acleda_hmac_secret_123');

        Http::fake([
            'https://epaymentuat.acledabank.com.kh/XPAY/v1/payments/create' => Http::response([
                'data' => [
                    'transaction_id' => 'XPAY-GW-998877',
                    'deeplink' => 'acledamobile://xpay?token=XPAY-GW-998877',
                    'qr_string' => '000201010212ACLEDAKHQRSTRING63041234',
                ],
            ], 200),
        ]);

        Sanctum::actingAs($fixture['customer']);

        // Intentionally pass tampered amount (1.00) — backend MUST enforce authoritative DB amount (45.00)
        $response = $this->postJson('/api/payments/acleda/create', [
            'order_id' => $fixture['parentOrder']->order_number,
            'bill_number' => $fixture['bakongTx']->bill_number,
            'amount' => 1.00,
            'currency' => 'USD',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.gateway_mode', 'xpay')
            ->assertJsonPath('data.gateway_transaction_id', 'XPAY-GW-998877')
            ->assertJsonPath('data.deeplink', 'acledamobile://xpay?token=XPAY-GW-998877')
            ->assertJsonPath('data.qr_string', '000201010212ACLEDAKHQRSTRING63041234')
            ->assertJsonPath('data.amount', 45)
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.status', 'pending');

        $txId = $response->json('data.transaction_id');
        $this->assertNotEmpty($txId);

        // Ensure sensitive password was NOT persisted in gateway_request JSON
        $record = AcledaTransaction::where('transaction_id', $txId)->firstOrFail();
        $this->assertArrayNotHasKey('password', $record->gateway_request ?? []);
        $this->assertEquals(45.00, (float) $record->amount);
    }

    public function test_create_acleda_payment_uses_bakong_khqr_deeplink_by_default(): void
    {
        $fixture = $this->seedOrderFixture();

        Config::set('acleda.api_base_url', '');
        Config::set('acleda.merchant_id', '');

        Http::fake([
            '*/v1/generate_deeplink_by_qr*' => Http::response([
                'responseCode' => 0,
                'responseMessage' => 'Success',
                'data' => [
                    'shortLink' => 'https://bakong.page.link/kovaTestShortLink123',
                ],
            ], 200),
            '*/v1/check_transaction_by_md5*' => Http::response([
                'responseCode' => 0,
                'responseMessage' => 'Success',
                'data' => [
                    'hash' => 'BAKONG_DEEPLINK_HASH_999',
                    'fromAccountId' => 'customer@aclb',
                    'toAccountId' => 'ppelectronics@aclb',
                    'amount' => 45.00,
                    'currency' => 'USD',
                ],
            ], 200),
        ]);

        Sanctum::actingAs($fixture['customer']);

        $response = $this->postJson('/api/v1/payments/acleda/create', [
            'order_id' => $fixture['parentOrder']->order_number,
            'bill_number' => $fixture['bakongTx']->bill_number,
            'amount' => 45.00,
            'currency' => 'USD',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.gateway_mode', 'bakong_deeplink')
            ->assertJsonPath('data.deeplink', 'https://bakong.page.link/kovaTestShortLink123')
            ->assertJsonPath('data.qr_string', $fixture['bakongTx']->khqr_payload);

        $txId = (string) $response->json('data.transaction_id');

        // Polling status endpoint verifies via Bakong MD5 API and confirms order
        $statusRes = $this->getJson("/api/v1/payments/acleda/status/{$txId}");
        $statusRes->assertStatus(200)
            ->assertJsonPath('data.status', 'successful');

        $this->assertEquals('paid', $fixture['parentOrder']->fresh()->payment_status);
        $this->assertEquals('successful', $fixture['bakongTx']->fresh()->payment_status);
    }

    public function test_create_acleda_payment_fallback_scheme_when_gateway_and_bakong_deeplink_unavailable(): void
    {
        $fixture = $this->seedOrderFixture();

        Config::set('acleda.api_base_url', '');
        Config::set('acleda.merchant_id', '');
        Config::set('acleda.deeplink_scheme', 'acledamobile://');

        Http::fake([
            '*/v1/generate_deeplink_by_qr*' => Http::response([
                'responseCode' => 1,
                'responseMessage' => 'Temporarily unavailable',
            ], 503),
        ]);

        Sanctum::actingAs($fixture['customer']);

        $response = $this->postJson('/api/v1/payments/acleda/create', [
            'order_id' => $fixture['parentOrder']->order_number,
            'bill_number' => $fixture['bakongTx']->bill_number,
            'amount' => 45.00,
            'currency' => 'USD',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.gateway_mode', 'scheme_fallback')
            ->assertJsonPath('data.qr_string', $fixture['bakongTx']->khqr_payload);

        $this->assertStringStartsWith('acledamobile://', (string) $response->json('data.deeplink'));
    }

    public function test_webhook_rejects_invalid_signature_and_confirms_order_on_valid_signature(): void
    {
        $fixture = $this->seedOrderFixture();
        $secret = 'test_webhook_secret_key_xyz';
        Config::set('acleda.signature_secret', $secret);

        $acledaTx = AcledaTransaction::create([
            'user_id' => $fixture['customer']->id,
            'store_id' => $fixture['store']->id,
            'parent_order_id' => $fixture['parentOrder']->id,
            'child_order_id' => $fixture['childOrder']->id,
            'bakong_transaction_id' => $fixture['bakongTx']->id,
            'order_reference' => $fixture['parentOrder']->order_number,
            'transaction_id' => 'ACL-WEBHOOK-TEST-01',
            'gateway_transaction_id' => 'GW-WEBHOOK-01',
            'gateway_mode' => 'xpay',
            'amount' => 45.00,
            'currency' => 'USD',
            'deeplink' => 'acledamobile://xpay?token=GW-WEBHOOK-01',
            'qr_string' => $fixture['bakongTx']->khqr_payload,
            'status' => 'pending',
            'expires_at' => now()->addMinutes(15),
        ]);

        $payload = [
            'transaction_id' => 'ACL-WEBHOOK-TEST-01',
            'order_id' => $fixture['parentOrder']->order_number,
            'amount' => '45.00',
            'currency' => 'USD',
            'status' => 'SUCCESS',
            'bank_reference' => 'ACLEDA-REF-888999',
        ];

        // 1. Invalid signature MUST be rejected with 401
        $badResponse = $this->postJson('/api/payments/acleda/webhook', $payload, [
            'X-Acleda-Signature' => 'forged-signature',
        ]);
        $badResponse->assertStatus(401);
        $this->assertEquals('pending', $fixture['parentOrder']->fresh()->payment_status);

        // 2. Valid HMAC-SHA256 signature over raw JSON body MUST confirm the payment and order
        $rawJson = json_encode($payload, JSON_THROW_ON_ERROR);
        $validSignature = hash_hmac('sha256', $rawJson, $secret);

        $okResponse = $this->call(
            'POST',
            '/api/payments/acleda/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_ACLEDA_SIGNATURE' => $validSignature,
            ],
            $rawJson
        );

        $okResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'successful');

        $acledaTx->refresh();
        $this->assertEquals('successful', $acledaTx->status);
        $this->assertNotNull($acledaTx->paid_at);

        $this->assertEquals('paid', $fixture['childOrder']->fresh()->payment_status);
        $this->assertEquals('processing', $fixture['childOrder']->fresh()->status);
        $this->assertEquals('paid', $fixture['parentOrder']->fresh()->payment_status);
        $this->assertEquals('successful', $fixture['bakongTx']->fresh()->payment_status);

        $commission = Commission::where('child_order_id', $fixture['childOrder']->id)->first();
        $this->assertNotNull($commission);
        $this->assertEquals(45.00, (float) $commission->gross_amount);
    }

    public function test_status_polling_verifies_with_acleda_gateway_and_handles_failed_state(): void
    {
        $fixture = $this->seedOrderFixture();

        Config::set('acleda.api_base_url', 'https://epaymentuat.acledabank.com.kh');
        Config::set('acleda.status_endpoint', '/XPAY/v1/payments/status');
        Config::set('acleda.merchant_id', 'KOVA_MERCHANT_001');
        Config::set('acleda.signature_secret', 'acleda_hmac_secret_123');

        $acledaTx = AcledaTransaction::create([
            'user_id' => $fixture['customer']->id,
            'store_id' => $fixture['store']->id,
            'parent_order_id' => $fixture['parentOrder']->id,
            'child_order_id' => $fixture['childOrder']->id,
            'order_reference' => $fixture['parentOrder']->order_number,
            'transaction_id' => 'ACL-POLL-TEST-02',
            'gateway_transaction_id' => 'GW-POLL-02',
            'gateway_mode' => 'xpay',
            'amount' => 45.00,
            'currency' => 'USD',
            'deeplink' => 'acledamobile://xpay?token=GW-POLL-02',
            'status' => 'pending',
            'expires_at' => now()->addMinutes(15),
        ]);

        Http::fake([
            'https://epaymentuat.acledabank.com.kh/XPAY/v1/payments/status' => Http::response([
                'data' => [
                    'transaction_id' => 'GW-POLL-02',
                    'status' => 'FAILED',
                    'message' => 'Insufficient balance',
                ],
            ], 200),
        ]);

        $response = $this->getJson('/api/payments/acleda/status/ACL-POLL-TEST-02');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.failure_reason', 'Insufficient balance');

        $this->assertEquals('failed', $acledaTx->fresh()->status);
        $this->assertEquals('pending', $fixture['parentOrder']->fresh()->payment_status);
    }

    public function test_user_cannot_create_acleda_payment_for_another_users_order(): void
    {
        $fixture = $this->seedOrderFixture();
        $otherUser = User::factory()->create();

        Sanctum::actingAs($otherUser);

        $response = $this->postJson('/api/payments/acleda/create', [
            'order_id' => $fixture['parentOrder']->order_number,
            'bill_number' => $fixture['bakongTx']->bill_number,
            'amount' => 45.00,
            'currency' => 'USD',
        ]);

        $response->assertStatus(422);
    }
}
