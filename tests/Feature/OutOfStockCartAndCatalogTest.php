<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OutOfStockCartAndCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_catalog_and_store_endpoints_exclude_out_of_stock_products(): void
    {
        $owner = User::factory()->create();
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Tech Hub',
            'slug' => 'tech-hub',
            'status' => 'approved',
        ]);
        $category = Category::create([
            'name' => 'Audio',
            'slug' => 'audio',
            'is_active' => true,
        ]);

        $inStock = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'In Stock Earbuds',
            'slug' => 'in-stock-earbuds',
            'sku' => 'SKU-IN-1',
            'regular_price' => 45.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        $outOfStock = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Out Of Stock Earbuds',
            'slug' => 'out-of-stock-earbuds',
            'sku' => 'SKU-OUT-1',
            'regular_price' => 55.00,
            'stock_quantity' => 0,
            'status' => 'published',
        ]);

        $catalogRes = $this->getJson('/api/v1/products');
        $catalogRes->assertOk();
        $catalogIds = collect($catalogRes->json('data.data'))->pluck('id')->all();
        $this->assertContains($inStock->id, $catalogIds);
        $this->assertNotContains($outOfStock->id, $catalogIds);

        $storeRes = $this->getJson('/api/v1/stores/tech-hub/products');
        $storeRes->assertOk();
        $storeIds = collect($storeRes->json('data.products.data'))->pluck('id')->all();
        $this->assertContains($inStock->id, $storeIds);
        $this->assertNotContains($outOfStock->id, $storeIds);
    }

    public function test_cart_preserves_item_that_becomes_out_of_stock_with_category_metadata(): void
    {
        $owner = User::factory()->create();
        $customer = User::factory()->create();
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Apple Flagship',
            'slug' => 'apple-flagship',
            'status' => 'approved',
        ]);
        $category = Category::create([
            'name' => 'Headphones',
            'slug' => 'headphones',
            'is_active' => true,
        ]);

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Apple AirPods Pro',
            'slug' => 'apple-airpods-pro',
            'sku' => 'AIRPODS-1',
            'regular_price' => 199.00,
            'stock_quantity' => 3,
            'status' => 'published',
        ]);

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/cart/items', [
                'product_id' => $product->id,
                'quantity' => 1,
            ])
            ->assertOk();

        // Simulate product selling out later
        $product->update(['stock_quantity' => 0]);

        $cartRes = $this->actingAs($customer, 'sanctum')->getJson('/api/v1/cart');
        $cartRes->assertOk();

        $items = $cartRes->json('data.stores.0.items');
        $this->assertCount(1, $items);
        $this->assertSame($product->id, $items[0]['product_id']);
        $this->assertSame(0, $items[0]['stock_available']);
        $this->assertTrue($items[0]['is_out_of_stock']);
        $this->assertSame('headphones', $items[0]['category_slug']);
    }
}
