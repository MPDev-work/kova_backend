<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Province;
use App\Models\Role;
use App\Models\ShippingMethod;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use Tests\TestCase;

class CacheSerializationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    protected function tearDown(): void
    {
        $fileCache = Cache::store('file');
        $fileCache->forget('global_active_shipping_methods');
        $fileCache->forget('public_categories_tree');
        $fileCache->forget('active_provinces_list');
        parent::tearDown();
    }

    public function test_public_endpoints_survive_strict_cache_unserialization_and_self_heal(): void
    {
        config()->set('cache.default', 'file');
        config()->set('cache.serializable_classes', false);
        Cache::forgetDriver(['file']);

        $owner = User::factory()->create(['status' => 'active']);
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);

        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Cache Test Store',
            'slug' => 'cache-test-store',
            'status' => 'approved',
        ]);

        $category = Category::firstOrCreate(
            ['slug' => 'electronics-cache-test'],
            [
                'name' => 'Electronics Cache Test',
                'is_active' => true,
                'order' => 1,
            ]
        );

        ShippingMethod::create([
            'store_id' => null,
            'name' => 'Free National Shipping',
            'calculation_type' => 'free',
            'base_cost' => 0,
            'is_active' => true,
        ]);

        Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Cached Test Product',
            'slug' => 'cached-test-product',
            'sku' => 'CACHE-PROD-1',
            'regular_price' => 29.99,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        Province::firstOrCreate(
            ['code' => 'CACHE-PP'],
            ['name' => 'Phnom Penh', 'is_active' => true]
        );

        Product::clearGlobalShippingCache();
        Cache::forget('public_categories_tree');
        Cache::forget('active_provinces_list');

        // First request (cache miss) populates the file store
        $this->getJson('/api/v1/products')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.data.0.has_free_delivery', true);

        // Simulate a fresh PHP worker by clearing Product::$cachedGlobalShippingMethods only
        $prop = new ReflectionProperty(Product::class, 'cachedGlobalShippingMethods');
        $prop->setValue(null, null);

        // Second request (cache hit from serialized file store) must not throw __PHP_Incomplete_Class
        $this->getJson('/api/v1/products')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.data.0.has_free_delivery', true);

        $this->assertIsArray(Cache::get('global_active_shipping_methods'));

        // Simulate stale poisoned object in cache and verify self-healing
        $prop->setValue(null, null);
        Cache::put('global_active_shipping_methods', new \stdClass(), 300);

        $this->getJson('/api/v1/products')
            ->assertStatus(200)
            ->assertJsonPath('data.data.0.has_free_delivery', true);
        $this->assertIsArray(Cache::get('global_active_shipping_methods'));

        // Categories cache miss + hit under strict unserialization
        $this->getJson('/api/v1/categories')
            ->assertStatus(200)
            ->assertJsonFragment(['slug' => 'electronics-cache-test']);
        $this->getJson('/api/v1/categories')
            ->assertStatus(200)
            ->assertJsonFragment(['slug' => 'electronics-cache-test']);
        $this->assertIsArray(Cache::get('public_categories_tree'));

        // Provinces cache miss + hit under strict unserialization
        $this->getJson('/api/v1/shipping/provinces')
            ->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->getJson('/api/v1/shipping/provinces')
            ->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertIsArray(Cache::get('active_provinces_list'));
    }
}
