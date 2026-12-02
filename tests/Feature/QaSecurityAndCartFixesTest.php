<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Services\Cart\CartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QaSecurityAndCartFixesTest extends TestCase
{
    use RefreshDatabase;

    private function createApprovedStoreProduct(array $overrides = []): array
    {
        $owner = User::factory()->create(['status' => 'active']);
        $category = Category::create([
            'name' => 'Audio',
            'slug' => 'audio',
            'is_active' => true,
        ]);
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Kova Official',
            'slug' => 'kova-official',
            'status' => 'approved',
            'is_verified' => true,
        ]);
        $product = Product::create(array_merge([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'AirPods Pro',
            'slug' => 'airpods-pro',
            'sku' => 'APP-001',
            'regular_price' => 259.00,
            'discount_price' => 0.10,
            'stock_quantity' => 4,
            'status' => 'published',
        ], $overrides));

        return [$store, $product];
    }

    public function test_cors_allows_both_apex_and_www_origins(): void
    {
        $origins = config('cors.allowed_origins');

        $this->assertContains('https://kovashops.store', $origins);
        $this->assertContains('https://www.kovashops.store', $origins);
    }

    public function test_cart_service_merges_duplicate_rows_and_enforces_aggregate_stock_cap(): void
    {
        [$store, $product] = $this->createApprovedStoreProduct(['stock_quantity' => 4]);
        $user = User::factory()->create(['status' => 'active']);
        $cart = Cart::create(['user_id' => $user->id]);

        CartItem::create([
            'cart_id' => $cart->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_variant_id' => null,
            'quantity' => 2,
            'price' => 0.10,
        ]);
        CartItem::create([
            'cart_id' => $cart->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_variant_id' => null,
            'quantity' => 1,
            'price' => 0.10,
        ]);

        $service = app(CartService::class);
        $merged = $service->addItem($cart, $product->id, 1, null);

        $this->assertSame(4, (int) $merged->quantity);
        $this->assertSame(1, CartItem::where('cart_id', $cart->id)->where('product_id', $product->id)->count());

        $this->expectException(ValidationException::class);
        $service->addItem($cart, $product->id, 1, null);
    }

    public function test_catalog_price_filter_and_sort_evaluate_effective_sale_price(): void
    {
        [$store, $saleProduct] = $this->createApprovedStoreProduct([
            'name' => 'Discounted Earbuds',
            'slug' => 'discounted-earbuds',
            'sku' => 'SKU-SALE',
            'regular_price' => 259.00,
            'discount_price' => 0.10,
        ]);

        Product::create([
            'store_id' => $store->id,
            'category_id' => $saleProduct->category_id,
            'name' => 'Midrange Speaker',
            'slug' => 'midrange-speaker',
            'sku' => 'SKU-MID',
            'regular_price' => 190.00,
            'discount_price' => null,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $under15 = $this->getJson('/api/v1/products?max_price=15');
        $under15->assertOk();
        $ids = collect($under15->json('data.data'))->pluck('id')->all();
        $this->assertSame([$saleProduct->id], $ids);

        $sorted = $this->getJson('/api/v1/products?sort=price_low_to_high');
        $sorted->assertOk();
        $sortedIds = collect($sorted->json('data.data'))->pluck('id')->all();
        $this->assertSame($saleProduct->id, $sortedIds[0]);
    }

    public function test_address_endpoint_rejects_invalid_phone_numbers(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        Sanctum::actingAs($user);

        $bad = $this->postJson('/api/v1/customer/addresses', [
            'full_name' => 'QA Buyer',
            'phone' => 'abc',
            'address_line_1' => 'Street 123',
            'province' => 'Phnom Penh',
        ]);
        $bad->assertStatus(422)->assertJsonValidationErrors(['phone']);

        $good = $this->postJson('/api/v1/customer/addresses', [
            'full_name' => 'QA Buyer',
            'phone' => '012 345 678',
            'address_line_1' => 'Street 123',
            'province' => 'Phnom Penh',
        ]);
        $good->assertStatus(201);
    }

    public function test_register_validation_and_forgot_password_anti_enumeration(): void
    {
        Role::firstOrCreate(
            ['name' => 'customer'],
            ['slug' => 'customer', 'description' => 'Customer']
        );

        $badReg = $this->postJson('/api/v1/auth/register', [
            'name' => str_repeat('A', 120),
            'email' => 'a@b.c',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);
        $badReg->assertStatus(422)->assertJsonValidationErrors(['name', 'email']);

        $forgotUnknown = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'does-not-exist-qa@example.com',
        ]);
        $forgotUnknown->assertOk();
        $this->assertStringContainsString(
            'If an account exists',
            (string) $forgotUnknown->json('message')
        );
    }
}
