<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\BakongTransaction;
use App\Models\Category;
use App\Models\Commission;
use App\Models\Media;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Role;
use App\Models\ShippingMethod;
use App\Models\Store;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoleAuthorizationAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_customer_cannot_access_store_owner_admin_or_sales_report_endpoints(): void
    {
        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/store-owner/dashboard')->assertStatus(403)->assertJsonPath('success', false);
        $this->getJson('/api/v1/store-owner/products')->assertStatus(403)->assertJsonPath('success', false);
        $this->getJson('/api/v1/store-owner/orders')->assertStatus(403)->assertJsonPath('success', false);
        $this->getJson('/api/v1/store-owner/bakong/status')->assertStatus(403)->assertJsonPath('success', false);
        $this->getJson('/api/v1/admin/dashboard')->assertStatus(403)->assertJsonPath('success', false);
        $this->getJson('/api/v1/admin/users')->assertStatus(403)->assertJsonPath('success', false);
        $this->getJson('/api/v1/admin/stores')->assertStatus(403)->assertJsonPath('success', false);
        $this->getJson('/api/v1/admin/audit-logs')->assertStatus(403)->assertJsonPath('success', false);
        $this->getJson('/api/v1/reports/sales')->assertStatus(403)->assertJsonPath('success', false);
    }

    public function test_store_owner_cannot_access_admin_endpoints_or_other_stores_resources_idor(): void
    {
        $category = Category::create(['name' => 'Electronics', 'slug' => 'electronics']);

        // Store A
        $ownerA = User::factory()->create();
        $ownerA->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $storeA = Store::create([
            'user_id' => $ownerA->id,
            'name' => 'Store A',
            'slug' => 'store-a',
            'status' => 'approved',
        ]);

        $productA = Product::create([
            'store_id' => $storeA->id,
            'category_id' => $category->id,
            'name' => 'Store A Laptop',
            'slug' => 'store-a-laptop',
            'sku' => 'LAP-A-01',
            'regular_price' => 1000.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        $shippingA = ShippingMethod::create([
            'store_id' => $storeA->id,
            'name' => 'Store A Express',
            'calculation_type' => 'fixed',
            'base_cost' => 5.00,
            'is_active' => true,
        ]);

        $promoA = Promotion::create([
            'store_id' => $storeA->id,
            'code' => 'STOREA10',
            'name' => 'Store A 10%',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'is_active' => true,
        ]);

        $customer = User::factory()->create();
        $parentOrder = Order::create([
            'user_id' => $customer->id,
            'order_number' => 'ORD-ISO-1',
            'customer_name' => 'Buyer',
            'customer_email' => 'buyer@test.com',
            'customer_phone' => '012333444',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 1000.00,
        ]);
        $childOrderA = Order::create([
            'parent_id' => $parentOrder->id,
            'store_id' => $storeA->id,
            'user_id' => $customer->id,
            'order_number' => 'ORD-ISO-1-SA',
            'customer_name' => 'Buyer',
            'customer_email' => 'buyer@test.com',
            'customer_phone' => '012333444',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 1000.00,
        ]);

        BakongTransaction::create([
            'store_id' => $storeA->id,
            'parent_order_id' => $parentOrder->id,
            'child_order_id' => $childOrderA->id,
            'bill_number' => 'BILL-ISO-A',
            'transaction_reference' => 'TXN-ISO-A',
            'amount' => 1000.00,
            'currency' => 'USD',
            'khqr_payload' => 'payload',
            'qr_md5' => md5('payload-a'),
            'payment_status' => 'successful',
            'expires_at' => now()->addMinutes(15),
        ]);

        Commission::create([
            'store_id' => $storeA->id,
            'child_order_id' => $childOrderA->id,
            'gross_amount' => 1000.00,
            'commission_rate' => 10.00,
            'commission_amount' => 100.00,
            'net_store_amount' => 900.00,
            'status' => 'settled',
        ]);

        $mediaA = Media::create([
            'user_id' => $ownerA->id,
            'store_id' => $storeA->id,
            'file_name' => 'secret.jpg',
            'public_id' => 'kova/products/secret_a',
            'secure_url' => 'https://res.cloudinary.com/test/image/upload/secret_a.jpg',
            'resource_type' => 'image',
            'file_format' => 'jpg',
            'file_size' => 1024,
            'folder' => 'kova/products',
        ]);

        // Store B
        $ownerB = User::factory()->create();
        $ownerB->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $storeB = Store::create([
            'user_id' => $ownerB->id,
            'name' => 'Store B',
            'slug' => 'store-b',
            'status' => 'approved',
        ]);

        Sanctum::actingAs($ownerB);

        // Cannot access admin
        $this->getJson('/api/v1/admin/dashboard')->assertStatus(403);

        // TenantIsolationMiddleware blocks explicit store_id spoofing
        $this->getJson("/api/v1/store-owner/products?store_id={$storeA->id}")->assertStatus(403);

        // IDOR checks across products, inventory, orders, shipping, promotions, media, bakong, reports
        $this->getJson("/api/v1/store-owner/products/{$productA->id}")->assertStatus(404);
        $this->putJson("/api/v1/store-owner/products/{$productA->id}", ['name' => 'Hacked'])->assertStatus(404);
        $this->deleteJson("/api/v1/store-owner/products/{$productA->id}")->assertStatus(404);

        $this->postJson('/api/v1/store-owner/inventory/adjust', [
            'product_id' => $productA->id,
            'quantity_change' => 5,
            'type' => 'restock',
        ])->assertStatus(404);

        $this->getJson("/api/v1/store-owner/orders/{$childOrderA->id}")->assertStatus(404);
        $this->putJson("/api/v1/store-owner/orders/{$childOrderA->id}/status", ['status' => 'shipped'])->assertStatus(404);

        $this->putJson("/api/v1/store-owner/shipping/{$shippingA->id}", ['base_cost' => 0])->assertStatus(404);
        $this->deleteJson("/api/v1/store-owner/shipping/{$shippingA->id}")->assertStatus(404);

        $this->putJson("/api/v1/store-owner/promotions/{$promoA->id}", ['name' => 'Hacked'])->assertStatus(404);
        $this->deleteJson("/api/v1/store-owner/promotions/{$promoA->id}")->assertStatus(404);

        // Store B sees 0 of Store A's Bakong transactions
        $txResp = $this->getJson('/api/v1/store-owner/bakong/transactions')->assertStatus(200);
        $this->assertCount(0, $txResp->json('data.transactions.data'));

        // Store B cannot see Store A's sales via reports?store_id=A
        $reportResp = $this->getJson("/api/v1/reports/sales?store_id={$storeA->id}")->assertStatus(200);
        $this->assertEquals(0.0, (float) $reportResp->json('data.summary.total_gross_sales'));

        // Store B cannot upload media to Store A or delete Store A's media
        $this->postJson('/api/v1/media/upload', [
            'file' => UploadedFile::fake()->create('pic.jpg', 50, 'image/jpeg'),
            'folder' => 'products',
            'store_id' => $storeA->id,
        ])->assertStatus(403);

        $this->deleteJson("/api/v1/media/{$mediaA->id}")->assertStatus(403);
        $this->assertDatabaseHas('media', ['id' => $mediaA->id, 'deleted_at' => null]);
    }

    public function test_customer_idor_protection_on_orders_addresses_and_tickets(): void
    {
        $customerA = User::factory()->create();
        $customerA->roles()->attach(Role::where('slug', 'customer')->first()->id);
        $customerB = User::factory()->create();
        $customerB->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $orderA = Order::create([
            'user_id' => $customerA->id,
            'order_number' => 'ORD-CUST-A',
            'customer_name' => $customerA->name,
            'customer_email' => $customerA->email,
            'customer_phone' => '012111222',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 50.00,
        ]);

        $addressA = Address::create([
            'user_id' => $customerA->id,
            'full_name' => $customerA->name,
            'phone' => '012111222',
            'address_line_1' => 'Street 1',
            'province' => 'Phnom Penh',
        ]);

        $ticketA = SupportTicket::create([
            'user_id' => $customerA->id,
            'ticket_number' => 'TCK-A-001',
            'subject' => 'Private Issue',
            'message' => 'My private details',
            'status' => 'open',
        ]);

        Sanctum::actingAs($customerB);

        $this->getJson("/api/v1/orders/{$orderA->id}")->assertStatus(404);
        $this->postJson("/api/v1/orders/{$orderA->id}/cancel")->assertStatus(404);
        $this->deleteJson("/api/v1/customer/addresses/{$addressA->id}")->assertStatus(404);
        $this->getJson("/api/v1/customer/tickets/{$ticketA->id}")->assertStatus(404);
        $this->postJson("/api/v1/customer/tickets/{$ticketA->id}/reply", ['message' => 'Hack'])->assertStatus(404);
    }

    public function test_suspended_store_cannot_manage_store_or_reapply_to_reset_status(): void
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Suspended Shop',
            'slug' => 'suspended-shop',
            'status' => 'suspended',
        ]);

        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/store-owner/dashboard')->assertStatus(403);

        $this->postJson('/api/v1/store-applications/apply', [
            'store_name' => 'Sneaky Reopen',
            'store_address' => 'Phnom Penh',
            'phone' => '012345678',
            'email' => 'sneaky@shop.com',
        ])->assertStatus(403);

        $this->assertEquals('suspended', $store->fresh()->status);
    }

    public function test_mass_assignment_and_error_format_without_model_class_leak(): void
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Honest Shop',
            'slug' => 'honest-shop',
            'status' => 'approved',
            'commission_rate' => 12.00,
            'is_verified' => false,
        ]);

        Sanctum::actingAs($owner);

        // Attempt to tamper with commission_rate, is_verified, status via store profile update
        $this->putJson('/api/v1/store-owner/profile', [
            'description' => 'Updated bio',
            'commission_rate' => 0.00,
            'is_verified' => true,
            'status' => 'pending',
        ])->assertStatus(200);

        $store->refresh();
        $this->assertEquals(12.00, (float) $store->commission_rate);
        $this->assertFalse($store->is_verified);
        $this->assertEquals('approved', $store->status);

        // 404 must NOT leak App\Models\Product class name
        $notFound = $this->getJson('/api/v1/products/999999')->assertStatus(404);
        $notFound->assertJson([
            'success' => false,
            'message' => 'Resource not found.',
        ]);
        $this->assertStringNotContainsString('App\\Models', $notFound->getContent());

        // 405 Method Not Allowed must follow standardized error structure
        $this->deleteJson('/api/v1/settings')
            ->assertStatus(405)
            ->assertJson([
                'success' => false,
                'message' => 'Method not allowed.',
            ]);
    }
}
