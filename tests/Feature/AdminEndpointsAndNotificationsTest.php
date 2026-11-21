<?php

namespace Tests\Feature;

use App\Models\Dispute;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Refund;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\User;
use App\Services\Notification\TelegramNotificationService;
use Database\Seeders\PlatformSettingsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminEndpointsAndNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(PlatformSettingsSeeder::class);
    }

    public function test_all_admin_management_endpoints_work_correctly(): void
    {
        $admin = User::where('email', 'admin@kovaglobal.com')->first();
        Sanctum::actingAs($admin);

        // Dashboard
        $this->getJson('/api/v1/admin/dashboard')->assertStatus(200)->assertJsonPath('success', true);

        // Store application lifecycle (including approve without pre-existing Store row!)
        $applicant = User::factory()->create();
        $app1 = StoreApplication::create([
            'user_id' => $applicant->id,
            'store_name' => 'Brand New Merchant',
            'store_address' => 'Phnom Penh',
            'phone' => '012999000',
            'email' => 'new@merchant.com',
            'status' => 'pending',
        ]);

        $this->getJson('/api/v1/admin/store-applications')->assertStatus(200);
        $this->getJson("/api/v1/admin/store-applications/{$app1->id}")->assertStatus(200);
        $this->postJson("/api/v1/admin/store-applications/{$app1->id}/approve")->assertStatus(200);

        $createdStore = Store::where('user_id', $applicant->id)->first();
        $this->assertNotNull($createdStore);
        $this->assertNotEmpty($createdStore->slug);
        $this->assertEquals('approved', $createdStore->status);

        // Cannot reject an already-approved application
        $this->postJson("/api/v1/admin/store-applications/{$app1->id}/reject", [
            'rejection_reason' => 'Mistake',
        ])->assertStatus(422);

        // Reject a pending application
        $applicant2 = User::factory()->create();
        $app2 = StoreApplication::create([
            'user_id' => $applicant2->id,
            'store_name' => 'Rejected Shop',
            'store_address' => 'Kandal',
            'phone' => '012111000',
            'email' => 'rej@merchant.com',
            'status' => 'pending',
        ]);
        $this->postJson("/api/v1/admin/store-applications/{$app2->id}/reject", [
            'rejection_reason' => 'Incomplete business license.',
        ])->assertStatus(200);
        $this->assertEquals('rejected', $app2->fresh()->status);

        // Store management: index, show, commission, verification, suspension
        $this->getJson('/api/v1/admin/stores')->assertStatus(200);
        $this->getJson("/api/v1/admin/stores/{$createdStore->id}")->assertStatus(200);
        $this->putJson("/api/v1/admin/stores/{$createdStore->id}/commission", ['commission_rate' => 7.5])->assertStatus(200);
        $this->assertEquals(7.50, (float) $createdStore->fresh()->commission_rate);
        $this->postJson("/api/v1/admin/stores/{$createdStore->id}/toggle-verification")->assertStatus(200);
        $this->postJson("/api/v1/admin/stores/{$createdStore->id}/toggle-suspension", ['status' => 'suspended', 'reason' => 'Policy review'])->assertStatus(200);
        $this->assertEquals('suspended', $createdStore->fresh()->status);

        // Categories CRUD + duplicate slug collision handling on update
        $cat1 = $this->postJson('/api/v1/admin/categories', ['name' => 'Gadgets', 'commission_rate' => 8])->assertStatus(201)->json('data.id');
        $cat2 = $this->postJson('/api/v1/admin/categories', ['name' => 'Other'])->assertStatus(201)->json('data.id');
        $this->getJson('/api/v1/admin/categories')->assertStatus(200);
        $this->putJson("/api/v1/admin/categories/{$cat2}", ['name' => 'Gadgets'])->assertStatus(200);
        $this->deleteJson("/api/v1/admin/categories/{$cat2}")->assertStatus(200);

        // Brands CRUD + duplicate slug collision handling on update
        $brand1 = $this->postJson('/api/v1/admin/brands', ['name' => 'Apex'])->assertStatus(201)->json('data.id');
        $brand2 = $this->postJson('/api/v1/admin/brands', ['name' => 'Beta'])->assertStatus(201)->json('data.id');
        $this->getJson('/api/v1/admin/brands')->assertStatus(200);
        $this->putJson("/api/v1/admin/brands/{$brand2}", ['name' => 'Apex'])->assertStatus(200);
        $this->deleteJson("/api/v1/admin/brands/{$brand2}")->assertStatus(200);

        // Users management: index, show, toggle-status (revokes tokens, cannot suspend admin), update-roles
        $normalUser = User::factory()->create(['status' => 'active']);
        $normalUser->createToken('device-1');
        $this->getJson('/api/v1/admin/users')->assertStatus(200);
        $this->getJson("/api/v1/admin/users/{$normalUser->id}")->assertStatus(200);
        $this->postJson("/api/v1/admin/users/{$normalUser->id}/toggle-status", ['status' => 'suspended'])->assertStatus(200);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $normalUser->id]);
        $this->postJson("/api/v1/admin/users/{$admin->id}/toggle-status", ['status' => 'suspended'])->assertStatus(403);
        $this->putJson("/api/v1/admin/users/{$normalUser->id}/roles", ['roles' => ['customer']])->assertStatus(200);

        // Bakong admin monitor
        $this->getJson('/api/v1/admin/bakong/overview')->assertStatus(200);
        $this->getJson('/api/v1/admin/bakong/accounts')->assertStatus(200);
        $this->getJson('/api/v1/admin/bakong/transactions')->assertStatus(200);

        // Platform settings
        $this->getJson('/api/v1/admin/settings')->assertStatus(200);
        $this->putJson('/api/v1/admin/settings', [
            'settings' => [
                ['key' => 'global_commission_percentage', 'value' => '12.50'],
            ],
        ])->assertStatus(200);
        $this->assertEquals(12.5, PlatformSetting::get('global_commission_percentage'));

        // Disputes index & show
        $order = Order::create([
            'user_id' => $normalUser->id,
            'store_id' => $createdStore->id,
            'order_number' => 'ORD-DISP-1',
            'customer_name' => 'U',
            'customer_email' => 'u@t.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'PP'],
            'total_amount' => 30.00,
        ]);
        $refund = Refund::create([
            'store_id' => $createdStore->id,
            'parent_order_id' => $order->id,
            'child_order_id' => $order->id,
            'user_id' => $normalUser->id,
            'amount' => 30.00,
            'reason' => 'Damaged',
            'status' => 'pending',
        ]);
        $dispute = Dispute::create([
            'refund_id' => $refund->id,
            'store_id' => $createdStore->id,
            'user_id' => $normalUser->id,
            'status' => 'opened',
            'customer_statement' => 'Item arrived broken',
        ]);
        $this->getJson('/api/v1/admin/disputes')->assertStatus(200)->assertJsonCount(1, 'data.data');
        $this->getJson("/api/v1/admin/disputes/{$dispute->id}")->assertStatus(200);

        // Audit logs & Admin sales report
        $this->getJson('/api/v1/admin/audit-logs')->assertStatus(200);
        $this->getJson('/api/v1/reports/sales')->assertStatus(200);
    }

    public function test_store_application_customer_endpoints_and_telegram_notifications_isolation(): void
    {
        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        PlatformSetting::set('telegram_bot_token', 'fake-bot-token', 'notification', 'string', false);
        PlatformSetting::set('telegram_admin_chat_id', '99999', 'notification', 'string', false);
        PlatformSetting::set('telegram_notifications_enabled', 'true', 'notification', 'boolean', false);

        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/store-applications/apply', [
            'store_name' => 'Shop <One> & Co',
            'store_description' => 'Quality goods',
            'store_address' => 'Phnom Penh',
            'phone' => '012555666',
            'email' => 'shopone@example.com',
        ])->assertStatus(201);

        $this->getJson('/api/v1/store-applications/my')
            ->assertStatus(200)
            ->assertJsonPath('data.store_name', 'Shop <One> & Co');

        // Verify store notification isolates chat_id to the specific store and escapes HTML
        $store = Store::where('user_id', $customer->id)->first();
        $store->settings()->create(['key' => 'telegram_chat_id', 'value' => '77777']);

        $otherOwner = User::factory()->create();
        $otherStore = Store::create(['user_id' => $otherOwner->id, 'name' => 'Other Store', 'slug' => 'other-store', 'status' => 'approved']);
        $otherStore->settings()->create(['key' => 'telegram_chat_id', 'value' => '88888']);

        $childOrder = Order::create([
            'store_id' => $store->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-TG-1',
            'customer_name' => 'Alice',
            'customer_email' => 'alice@test.com',
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'PP'],
            'total_amount' => 20.00,
            'currency' => 'USD',
        ]);

        $sent = app(TelegramNotificationService::class)->notifyStoreNewOrder($childOrder);
        $this->assertTrue($sent);

        Http::assertSent(function ($request) {
            return $request['chat_id'] === '77777'
                && str_contains($request['text'], 'Shop &lt;One&gt; &amp; Co');
        });
        Http::assertNotSent(fn ($request) => ($request['chat_id'] ?? null) === '88888');
    }
}
