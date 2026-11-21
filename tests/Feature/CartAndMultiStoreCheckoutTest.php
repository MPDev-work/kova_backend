<?php

namespace Tests\Feature;

use App\Models\BakongAccount;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\StorePaymentConfiguration;
use App\Models\User;
use Database\Seeders\CambodiaProvincesSeeder;
use Database\Seeders\PlatformSettingsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CartAndMultiStoreCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(PlatformSettingsSeeder::class);
        $this->seed(CambodiaProvincesSeeder::class);
    }

    public function test_multi_store_cart_and_checkout_creates_parent_and_child_orders(): void
    {
        $category = Category::create(['name' => 'Fashion', 'slug' => 'fashion']);

        // Setup Store 1
        $owner1 = User::factory()->create();
        $store1 = Store::create([
            'user_id' => $owner1->id,
            'name' => 'Store Alpha',
            'slug' => 'store-alpha',
            'status' => 'approved',
        ]);
        $acc1 = BakongAccount::create([
            'store_id' => $store1->id,
            'bakong_account_id' => 'storealpha@aclb',
            'registered_email' => 'alpha@store.com',
            'merchant_name' => 'Store Alpha',
            'merchant_city' => 'Phnom Penh',
            'encrypted_token' => 'mock_token_1',
            'connection_status' => 'connected',
        ]);
        $acc1->setToken('test_token_alpha');
        $acc1->save();
        StorePaymentConfiguration::create([
            'store_id' => $store1->id,
            'payment_method' => 'bakong',
            'is_enabled' => true,
            'is_connected' => true,
        ]);

        $productA = Product::create([
            'store_id' => $store1->id,
            'category_id' => $category->id,
            'name' => 'Leather Shoes',
            'slug' => 'leather-shoes',
            'sku' => 'SHOES-01',
            'regular_price' => 50.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        // Setup Store 2
        $owner2 = User::factory()->create();
        $store2 = Store::create([
            'user_id' => $owner2->id,
            'name' => 'Store Beta',
            'slug' => 'store-beta',
            'status' => 'approved',
        ]);
        $acc2 = BakongAccount::create([
            'store_id' => $store2->id,
            'bakong_account_id' => 'storebeta@abaa',
            'registered_email' => 'beta@store.com',
            'merchant_name' => 'Store Beta',
            'merchant_city' => 'Siem Reap',
            'encrypted_token' => 'mock_token_2',
            'connection_status' => 'connected',
        ]);
        $acc2->setToken('test_token_beta');
        $acc2->save();
        StorePaymentConfiguration::create([
            'store_id' => $store2->id,
            'payment_method' => 'bakong',
            'is_enabled' => true,
            'is_connected' => true,
        ]);

        $productB = Product::create([
            'store_id' => $store2->id,
            'category_id' => $category->id,
            'name' => 'Cotton Shirt',
            'slug' => 'cotton-shirt',
            'sku' => 'SHIRT-01',
            'regular_price' => 30.00,
            'stock_quantity' => 15,
            'status' => 'published',
        ]);

        // Customer login and add items to cart
        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        $customer->refresh();

        Sanctum::actingAs($customer);

        // Add Product A (quantity 2 -> $100)
        $addResponseA = $this->postJson('/api/v1/cart/items', [
            'product_id' => $productA->id,
            'quantity' => 2,
        ]);
        $addResponseA->assertStatus(200);

        // Add Product B (quantity 1 -> $30)
        $addResponseB = $this->postJson('/api/v1/cart/items', [
            'product_id' => $productB->id,
            'quantity' => 1,
        ]);
        $addResponseB->assertStatus(200);

        // Verify cart summary
        $cartSummaryResponse = $this->getJson('/api/v1/cart');
        $cartSummaryResponse->assertStatus(200)
            ->assertJsonPath('data.total_items', 3)
            ->assertJsonPath('data.total_amount', 130);

        // Checkout
        $checkoutPayload = [
            'shipping_address' => [
                'full_name' => 'Sophea Sok',
                'phone' => '012345678',
                'address_line_1' => 'No 45, Street 360, BKK3',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'bakong_khqr',
            'notes' => 'Deliver during working hours please',
        ];

        $checkoutResponse = $this->postJson('/api/v1/checkout', $checkoutPayload);

        $checkoutResponse->assertStatus(201)
            ->assertJsonPath('success', true);

        // Assert 1 Parent Order created
        $parentOrder = Order::parents()->first();
        $this->assertNotNull($parentOrder);
        $this->assertEquals(130.00, (float) $parentOrder->subtotal_amount);

        // Assert 2 Child Orders created (one for each store)
        $childOrders = $parentOrder->children;
        $this->assertCount(2, $childOrders);

        $childA = $childOrders->firstWhere('store_id', $store1->id);
        $childB = $childOrders->firstWhere('store_id', $store2->id);

        $this->assertNotNull($childA);
        $this->assertNotNull($childB);

        $this->assertEquals(100.00, (float) $childA->subtotal_amount);
        $this->assertEquals(30.00, (float) $childB->subtotal_amount);

        // Assert items within child orders
        $this->assertCount(1, $childA->items);
        $this->assertEquals('Leather Shoes', $childA->items->first()->product_name);
        $this->assertEquals(2, $childA->items->first()->quantity);

        $this->assertCount(1, $childB->items);
        $this->assertEquals('Cotton Shirt', $childB->items->first()->product_name);
        $this->assertEquals(1, $childB->items->first()->quantity);

        // Assert stock deduction
        $productA->refresh();
        $productB->refresh();
        $this->assertEquals(8, $productA->stock_quantity); // 10 - 2 = 8
        $this->assertEquals(14, $productB->stock_quantity); // 15 - 1 = 14

        // Assert cart is cleared
        $this->assertDatabaseMissing('cart_items', [
            'cart_id' => $customer->cart->id,
        ]);
    }
}
