<?php

namespace Tests\Feature;

use App\Models\BakongAccount;
use App\Models\Category;
use App\Models\CheckoutSession;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\ShippingMethod;
use App\Models\Store;
use App\Models\StorePaymentConfiguration;
use App\Models\User;
use Database\Seeders\CambodiaProvincesSeeder;
use Database\Seeders\PlatformSettingsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ThreeStoreCheckoutAndOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(PlatformSettingsSeeder::class);
        $this->seed(CambodiaProvincesSeeder::class);
    }

    private function createApprovedStoreWithBakong(string $name, string $slug, string $accountId): array
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);

        $store = Store::create([
            'user_id' => $owner->id,
            'name' => $name,
            'slug' => $slug,
            'status' => 'approved',
        ]);

        $bakong = BakongAccount::create([
            'store_id' => $store->id,
            'bakong_account_id' => $accountId,
            'registered_email' => $slug.'@merchant.com',
            'merchant_name' => $name,
            'merchant_city' => 'Phnom Penh',
            'encrypted_token' => '',
            'connection_status' => 'connected',
            'token_expires_at' => now()->addDays(20),
        ]);
        $bakong->setToken('valid-token-for-'.$slug);
        $bakong->save();

        StorePaymentConfiguration::create([
            'store_id' => $store->id,
            'payment_method' => 'bakong',
            'is_enabled' => true,
            'is_connected' => true,
            'connected_at' => now(),
        ]);

        return [$owner, $store, $bakong];
    }

    public function test_three_store_checkout_independent_payments_statuses_and_product_deletion_safety(): void
    {
        $category = Category::create(['name' => 'General', 'slug' => 'general']);

        [$owner1, $store1] = $this->createApprovedStoreWithBakong('Store One', 'store-one', 'store1@aclb');
        [$owner2, $store2] = $this->createApprovedStoreWithBakong('Store Two', 'store-two', 'store2@abaa');
        [$owner3, $store3] = $this->createApprovedStoreWithBakong('Store Three', 'store-three', 'store3@wing');

        ShippingMethod::create([
            'store_id' => $store1->id,
            'name' => 'Flat $3',
            'calculation_type' => 'fixed',
            'base_cost' => 3.00,
            'is_active' => true,
        ]);

        $p1 = Product::create([
            'store_id' => $store1->id,
            'category_id' => $category->id,
            'name' => 'Item One',
            'slug' => 'item-one',
            'sku' => 'SKU-S1',
            'regular_price' => 40.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);
        $p2 = Product::create([
            'store_id' => $store2->id,
            'category_id' => $category->id,
            'name' => 'Item Two',
            'slug' => 'item-two',
            'sku' => 'SKU-S2',
            'regular_price' => 25.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);
        $p3 = Product::create([
            'store_id' => $store3->id,
            'category_id' => $category->id,
            'name' => 'Item Three',
            'slug' => 'item-three',
            'sku' => 'SKU-S3',
            'regular_price' => 60.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', ['product_id' => $p1->id, 'quantity' => 1, 'unit_price' => 0.01])->assertStatus(200);
        $this->postJson('/api/v1/cart/items', ['product_id' => $p2->id, 'quantity' => 2, 'unit_price' => 0.01])->assertStatus(200);
        $this->postJson('/api/v1/cart/items', ['product_id' => $p3->id, 'quantity' => 1, 'unit_price' => 0.01])->assertStatus(200);

        $checkout = $this->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'full_name' => 'Dara Sok',
                'phone' => '012888999',
                'address_line_1' => 'Street 271',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'bakong_khqr',
            'total_amount' => 1.00,
        ])->assertStatus(201);

        $sessionToken = $checkout->json('data.checkout_session_token');
        $session = CheckoutSession::where('session_token', $sessionToken)->firstOrFail();
        $this->assertSame('pending', $session->status);
        $this->assertTrue($session->expires_at->gt(now()->addSeconds(285)));
        $this->assertTrue($session->expires_at->lte(now()->addSeconds(300)));

        $storeOrders = collect($checkout->json('data.order.store_orders'))->keyBy('store_id');
        $this->assertCount(3, $storeOrders);

        // Client-supplied total_amount is ignored; totals are computed from authoritative cart/server data.
        $this->assertEquals(150.00, (float) $checkout->json('data.order.subtotal_amount'));
        $this->assertEquals(3.00, (float) $checkout->json('data.order.shipping_amount'));
        $this->assertEquals(153.00, (float) $checkout->json('data.order.total_amount'));

        $this->assertEquals(43.00, (float) $storeOrders[$store1->id]['total_amount']);
        $this->assertEquals(50.00, (float) $storeOrders[$store2->id]['total_amount']);
        $this->assertEquals(60.00, (float) $storeOrders[$store3->id]['total_amount']);

        $bill1 = $storeOrders[$store1->id]['khqr']['bill_number'];
        $bill2 = $storeOrders[$store2->id]['khqr']['bill_number'];
        $bill3 = $storeOrders[$store3->id]['khqr']['bill_number'];

        $this->assertNotEquals($bill1, $bill2);
        $this->assertNotEquals($storeOrders[$store2->id]['khqr']['qr_md5'], $storeOrders[$store3->id]['khqr']['qr_md5']);

        // KHQR orders are created only when payment is verified.
        $this->assertSame(0, Order::parents()->count());

        Http::fake([
            '*/v1/check_transaction_by_md5*' => Http::sequence()
                ->push([
                    'responseCode' => 0,
                    'responseMessage' => 'Success',
                    'data' => [
                        'hash' => 'HASH-STORE-1',
                        'fromAccountId' => 'cust@wing',
                        'toAccountId' => 'store1@aclb',
                        'amount' => 43.00,
                        'currency' => 'USD',
                    ],
                ], 200)
                ->push([
                    'responseCode' => 0,
                    'data' => ['hash' => 'HASH-2', 'toAccountId' => 'store2@abaa', 'amount' => 50.00, 'currency' => 'USD'],
                ], 200)
                ->push([
                    'responseCode' => 0,
                    'data' => ['hash' => 'HASH-3', 'toAccountId' => 'store3@wing', 'amount' => 60.00, 'currency' => 'USD'],
                ], 200),
        ]);

        $this->getJson("/api/v1/payments/bakong/{$bill1}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.payment_status', 'successful')
            ->assertJsonPath('data.parent_order_status', 'partially_paid');

        $parentOrder = Order::parents()->first();
        $this->assertNotNull($parentOrder);
        $this->assertEquals(150.00, (float) $parentOrder->subtotal_amount);
        $this->assertEquals(3.00, (float) $parentOrder->shipping_amount);
        $this->assertEquals(153.00, (float) $parentOrder->total_amount);

        $children = $parentOrder->children()->with('bakongTransaction')->get();
        $this->assertCount(3, $children);

        $child1 = $children->firstWhere('store_id', $store1->id);
        $child2 = $children->firstWhere('store_id', $store2->id);
        $child3 = $children->firstWhere('store_id', $store3->id);

        $this->assertEquals(43.00, (float) $child1->total_amount);
        $this->assertEquals(50.00, (float) $child2->total_amount);
        $this->assertEquals(60.00, (float) $child3->total_amount);
        $this->assertNotNull($child1->bakongTransaction);
        $this->assertNotNull($child2->bakongTransaction);
        $this->assertNotNull($child3->bakongTransaction);

        $this->getJson('/api/v1/orders')->assertStatus(200)->assertJsonCount(1, 'data.data');
        $this->getJson("/api/v1/orders/{$parentOrder->id}")
            ->assertStatus(200)
            ->assertJsonCount(3, 'data.children');

        $this->assertEquals('paid', $child1->fresh()->payment_status);
        $this->assertEquals('pending', $child2->fresh()->payment_status);
        $this->assertEquals('pending', $child3->fresh()->payment_status);
        $this->assertEquals('partially_paid', $parentOrder->fresh()->payment_status);

        $this->postJson("/api/v1/orders/{$parentOrder->id}/cancel")
            ->assertStatus(422);

        Sanctum::actingAs($owner1);
        $o1List = $this->getJson('/api/v1/store-owner/orders')->assertStatus(200);
        $this->assertCount(1, $o1List->json('data.data'));
        $this->assertEquals($child1->id, $o1List->json('data.data.0.id'));
        $this->putJson("/api/v1/store-owner/orders/{$child1->id}/status", [
            'status' => 'shipped',
            'tracking_number' => 'TRK-001',
            'shipping_carrier' => 'J&T',
        ])->assertStatus(200);

        $this->assertEquals('shipped', $child1->fresh()->status);
        $this->assertEquals('pending', $child2->fresh()->status);

        $this->deleteJson("/api/v1/store-owner/products/{$p1->id}")->assertStatus(200);
        $this->assertSoftDeleted('products', ['id' => $p1->id]);
        $this->assertDatabaseHas('order_items', [
            'order_id' => $child1->id,
            'product_name' => 'Item One',
            'unit_price' => 40.00,
        ]);

        $this->getJson("/api/v1/payments/bakong/{$child2->bakongTransaction->bill_number}/status")->assertStatus(200);
        $this->assertEquals('partially_paid', $parentOrder->fresh()->payment_status);

        $this->getJson("/api/v1/payments/bakong/{$child3->bakongTransaction->bill_number}/status")
            ->assertStatus(200)
            ->assertJsonPath('data.parent_order_status', 'paid');

        $this->assertEquals('paid', $parentOrder->fresh()->payment_status);
        $this->assertEquals('processing', $parentOrder->fresh()->status);
    }

    public function test_guest_cart_sync_wishlist_variant_stock_and_order_cancellation_restore(): void
    {
        $category = Category::create(['name' => 'Apparel', 'slug' => 'apparel']);
        [$owner, $store] = $this->createApprovedStoreWithBakong('Wear Shop', 'wear-shop', 'wear@aclb');

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'T-Shirt',
            'slug' => 't-shirt',
            'sku' => 'TS-01',
            'regular_price' => 20.00,
            'stock_quantity' => 2,
            'status' => 'published',
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'TS-01-L',
            'name' => 'Large',
            'price' => 22.00,
            'stock_quantity' => 5,
        ]);

        $sessionId = 'guest-session-123';
        $add = $this->withHeader('X-Session-ID', $sessionId)
            ->postJson('/api/v1/cart/items', [
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'quantity' => 2,
            ])->assertStatus(200);

        $itemId = $add->json('data.item.id');

        $this->withHeader('X-Session-ID', $sessionId)
            ->putJson("/api/v1/cart/items/{$itemId}", ['quantity' => 10])
            ->assertStatus(422);

        $this->withHeader('X-Session-ID', $sessionId)
            ->putJson("/api/v1/cart/items/{$itemId}", ['quantity' => 3])
            ->assertStatus(200)
            ->assertJsonPath('data.total_items', 3);

        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/sync', ['session_id' => $sessionId])
            ->assertStatus(200)
            ->assertJsonPath('data.total_items', 3);

        $this->postJson('/api/v1/wishlist/toggle', ['product_id' => $product->id])
            ->assertStatus(200)
            ->assertJsonPath('data.is_in_wishlist', true);
        $this->getJson('/api/v1/wishlist')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/wishlist/toggle', ['product_id' => $product->id])
            ->assertStatus(200)
            ->assertJsonPath('data.is_in_wishlist', false);

        $checkout = $this->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'full_name' => 'Guest Buyer',
                'phone' => '012000111',
                'address_line_1' => 'PP',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'cod',
        ])->assertStatus(201);

        $this->assertEquals(2, $variant->fresh()->stock_quantity);
        $this->assertGreaterThanOrEqual(0, $product->fresh()->stock_quantity);

        $parentId = $checkout->json('data.order.id');
        $this->postJson("/api/v1/orders/{$parentId}/cancel", ['reason' => 'Changed mind'])
            ->assertStatus(200);

        $this->assertEquals(5, $variant->fresh()->stock_quantity);
        $this->assertEquals('cancelled', Order::find($parentId)->status);

        $reAdd = $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 1])->assertStatus(200);
        $newItemId = $reAdd->json('data.item.id');
        $this->putJson("/api/v1/cart/items/{$newItemId}", ['quantity' => 0])
            ->assertStatus(200)
            ->assertJsonPath('data.total_items', 0);

        $reAdd2 = $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 1])->assertStatus(200);
        $this->deleteJson('/api/v1/cart/items/'.$reAdd2->json('data.item.id'))->assertStatus(200);
        $this->deleteJson('/api/v1/cart/clear')->assertStatus(200);
    }

    public function test_store_owner_cancelling_child_order_restores_inventory(): void
    {
        $category = Category::create(['name' => 'Home', 'slug' => 'home']);
        [$owner, $store] = $this->createApprovedStoreWithBakong('Home Store', 'home-store', 'home@aclb');

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Lamp',
            'slug' => 'lamp',
            'sku' => 'LAMP-1',
            'regular_price' => 30.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $customer = User::factory()->create();
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 4])->assertStatus(200);
        $checkout = $this->postJson('/api/v1/checkout', [
            'shipping_address' => ['full_name' => 'B', 'phone' => '012', 'address_line_1' => 'St', 'province' => 'Phnom Penh'],
            'payment_method' => 'cod',
        ])->assertStatus(201);

        $this->assertEquals(6, $product->fresh()->stock_quantity);
        $childId = $checkout->json('data.order.store_orders.0.id');

        Sanctum::actingAs($owner);
        $this->putJson("/api/v1/store-owner/orders/{$childId}/status", [
            'status' => 'cancelled',
            'notes' => 'Out of stock in warehouse',
        ])->assertStatus(200);

        $this->assertEquals(10, $product->fresh()->stock_quantity);

        $this->putJson("/api/v1/store-owner/orders/{$childId}/status", [
            'status' => 'shipped',
        ])->assertStatus(422);
    }
}
