<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductAndCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_store_owner_can_create_product_with_variants_and_images(): void
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $owner->refresh();

        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Angkor Crafts',
            'slug' => 'angkor-crafts',
            'status' => 'approved',
        ]);

        $category = Category::create([
            'name' => 'Handmade Crafts',
            'slug' => 'handmade-crafts',
        ]);

        $brand = Brand::create([
            'name' => 'Artisan Cambodia',
            'slug' => 'artisan-cambodia',
        ]);

        Sanctum::actingAs($owner);

        $payload = [
            'name' => 'Silk Scarf Premium',
            'sku' => 'SCARF-SILK-001',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'description' => '100% natural Cambodian golden silk scarf.',
            'regular_price' => 45.00,
            'discount_price' => 39.99,
            'stock_quantity' => 20,
            'status' => 'published',
            'images' => [
                [
                    'image_url' => 'https://res.cloudinary.com/simulated-kova/image/upload/kova/products/scarf1.jpg',
                    'is_primary' => true,
                    'sort_order' => 0,
                ],
                [
                    'image_url' => 'https://res.cloudinary.com/simulated-kova/image/upload/kova/products/scarf2.jpg',
                    'is_primary' => false,
                    'sort_order' => 1,
                ],
            ],
            'attributes' => [
                [
                    'name' => 'Color',
                    'values' => ['Golden Yellow', 'Lotus Pink'],
                ],
            ],
            'variants' => [
                [
                    'sku' => 'SCARF-GOLD',
                    'name' => 'Golden Yellow',
                    'price' => 39.99,
                    'stock_quantity' => 10,
                    'attributes' => ['Color' => 'Golden Yellow'],
                ],
                [
                    'sku' => 'SCARF-PINK',
                    'name' => 'Lotus Pink',
                    'price' => 42.00,
                    'stock_quantity' => 10,
                    'attributes' => ['Color' => 'Lotus Pink'],
                ],
            ],
        ];

        $response = $this->postJson('/api/v1/store-owner/products', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Silk Scarf Premium');

        $this->assertDatabaseHas('products', [
            'store_id' => $store->id,
            'sku' => 'SCARF-SILK-001',
            'stock_quantity' => 20,
        ]);

        $this->assertDatabaseHas('product_images', [
            'image_url' => 'https://res.cloudinary.com/simulated-kova/image/upload/kova/products/scarf1.jpg',
            'is_primary' => true,
        ]);

        $this->assertDatabaseHas('product_variants', [
            'sku' => 'SCARF-GOLD',
            'price' => 39.99,
        ]);

        $this->assertDatabaseHas('inventory_movements', [
            'store_id' => $store->id,
            'quantity_change' => 20,
            'type' => 'restock',
        ]);
    }

    public function test_public_user_can_search_and_filter_published_products(): void
    {
        $owner = User::factory()->create();
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Phnom Penh Tech',
            'slug' => 'phnom-penh-tech',
            'status' => 'approved',
        ]);

        $category = Category::create([
            'name' => 'Smartphones',
            'slug' => 'smartphones',
        ]);

        Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Kova Phone X',
            'slug' => 'kova-phone-x',
            'sku' => 'PHONE-X',
            'regular_price' => 599.00,
            'stock_quantity' => 15,
            'status' => 'published',
        ]);

        Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Kova Phone Budget',
            'slug' => 'kova-phone-budget',
            'sku' => 'PHONE-BUDGET',
            'regular_price' => 199.00,
            'stock_quantity' => 25,
            'status' => 'published',
        ]);

        // Draft product - should NOT appear in public catalog
        Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Secret Prototype Phone',
            'slug' => 'secret-prototype-phone',
            'sku' => 'PHONE-SECRET',
            'regular_price' => 999.00,
            'stock_quantity' => 0,
            'status' => 'draft',
        ]);

        // Search test
        $searchResponse = $this->getJson('/api/v1/products?search=Phone');
        $searchResponse->assertStatus(200);
        $this->assertCount(2, $searchResponse->json('data.data'));

        // Price filter test
        $filterResponse = $this->getJson('/api/v1/products?min_price=500');
        $filterResponse->assertStatus(200);
        $this->assertCount(1, $filterResponse->json('data.data'));
        $this->assertEquals('Kova Phone X', $filterResponse->json('data.data.0.name'));
    }
}
