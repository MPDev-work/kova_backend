<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Province;
use App\Models\Role;
use App\Models\ShippingMethod;
use App\Models\Store;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerformanceOptimizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_health_endpoint_reports_ok_and_composite_indexes_exist(): void
    {
        $this->getJson('/api/v1/health')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.db', 'up')
            ->assertJsonPath('data.cache', 'up');

        $this->assertTrue(Schema::hasIndex('stores', 'stores_status_verified_name_idx'));
        $this->assertTrue(Schema::hasIndex('categories', 'categories_active_parent_order_idx'));
        $this->assertTrue(Schema::hasIndex('promotions', 'promotions_active_store_dates_idx'));
        $this->assertTrue(Schema::hasIndex('shipping_methods', 'shipping_methods_store_active_idx'));
        $this->assertTrue(Schema::hasIndex('cart_items', 'cart_items_cart_prod_var_idx'));
        $this->assertTrue(Schema::hasIndex('support_ticket_messages', 'ticket_messages_ticket_id_idx'));
        $this->assertTrue(Schema::hasIndex('provinces', 'provinces_active_name_idx'));
    }

    public function test_api_caching_headers_etag_304_and_gzip_compression(): void
    {
        $category = Category::create([
            'name' => 'Electronics',
            'slug' => 'electronics',
            'is_active' => true,
            'order' => 1,
        ]);

        // Add enough categories so JSON exceeds 1024 bytes for gzip verification
        for ($i = 1; $i <= 12; $i++) {
            Category::create([
                'parent_id' => $category->id,
                'name' => "Electronics Subcategory {$i}",
                'slug' => "electronics-sub-{$i}",
                'is_active' => true,
                'order' => $i,
            ]);
        }

        $first = $this->getJson('/api/v1/categories');
        $first->assertStatus(200);

        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);
        $this->assertStringContainsString('public', (string) $first->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=30', (string) $first->headers->get('Cache-Control'));

        // Conditional GET with matching ETag returns 304 Not Modified with empty body
        $conditional = $this->withHeaders(['If-None-Match' => $etag])
            ->getJson('/api/v1/categories');
        $conditional->assertStatus(304);
        $this->assertSame('', (string) $conditional->getContent());

        // Gzip compression returns valid compressed JSON when Accept-Encoding: gzip is sent
        $this->flushHeaders();
        $gzipped = $this->withHeaders([
            'Accept-Encoding' => 'gzip, deflate',
            'X-Enable-Gzip' => '1',
        ])->get('/api/v1/categories', ['Accept' => 'application/json']);

        $gzipped->assertStatus(200);
        $this->assertSame('gzip', $gzipped->headers->get('Content-Encoding'));
        $decoded = gzdecode((string) $gzipped->getContent());
        $this->assertNotFalse($decoded);
        $json = json_decode($decoded, true);
        $this->assertTrue($json['success'] ?? false);

        // Authenticated endpoints must return Cache-Control: private, no-cache
        $user = User::factory()->create(['status' => 'active']);
        $user->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($user);

        $me = $this->getJson('/api/v1/auth/me');
        $me->assertStatus(200);
        $this->assertStringContainsString('private', (string) $me->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-cache', (string) $me->headers->get('Cache-Control'));
    }

    public function test_pagination_per_page_is_clamped_to_100(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Clamp Test Store',
            'slug' => 'clamp-test-store',
            'status' => 'approved',
        ]);
        $category = Category::create([
            'name' => 'Gadgets',
            'slug' => 'gadgets',
            'is_active' => true,
        ]);

        for ($i = 1; $i <= 3; $i++) {
            Product::create([
                'store_id' => $store->id,
                'category_id' => $category->id,
                'name' => "Item {$i}",
                'slug' => "item-{$i}",
                'sku' => "CLAMP-{$i}",
                'regular_price' => 10,
                'stock_quantity' => 5,
                'status' => 'published',
            ]);
        }

        $this->getJson('/api/v1/products?per_page=99999')
            ->assertStatus(200)
            ->assertJsonPath('data.per_page', 100);

        $this->getJson('/api/v1/stores?per_page=99999')
            ->assertStatus(200)
            ->assertJsonPath('data.per_page', 100);
    }

    public function test_server_side_caches_invalidate_when_models_change(): void
    {
        Cache::flush();

        $initialCatCount = Category::active()->roots()->count();
        Category::create(['name' => 'Initial Cat', 'slug' => 'initial-cat-'.Str::random(4), 'is_active' => true, 'order' => 1]);
        $this->getJson('/api/v1/categories')->assertStatus(200)->assertJsonCount($initialCatCount + 1, 'data');

        Category::create(['name' => 'Added Cat', 'slug' => 'added-cat-'.Str::random(4), 'is_active' => true, 'order' => 2]);
        $this->getJson('/api/v1/categories')->assertStatus(200)->assertJsonCount($initialCatCount + 2, 'data');

        $initialProvinceCount = Province::where('is_active', true)->count();
        Province::firstOrCreate(['code' => 'TEST-PP'], ['name' => 'Test Province A', 'is_active' => true]);
        $this->getJson('/api/v1/shipping/provinces')->assertStatus(200)->assertJsonCount($initialProvinceCount + 1, 'data');

        Province::firstOrCreate(['code' => 'TEST-SR'], ['name' => 'Test Province B', 'is_active' => true]);
        $this->getJson('/api/v1/shipping/provinces')->assertStatus(200)->assertJsonCount($initialProvinceCount + 2, 'data');

        Product::clearGlobalShippingCache();
        $owner = User::factory()->create(['status' => 'active']);
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Ship Cache Store',
            'slug' => 'ship-cache-store',
            'status' => 'approved',
        ]);
        $product = Product::create([
            'store_id' => $store->id,
            'name' => 'Paid Shipping Item',
            'slug' => 'paid-shipping-item',
            'sku' => 'SHIP-1',
            'regular_price' => 10,
            'stock_quantity' => 5,
            'status' => 'published',
            'free_shipping' => false,
        ]);

        $this->assertFalse($product->fresh()->has_free_delivery);

        ShippingMethod::create([
            'store_id' => null,
            'name' => 'Platform Free Delivery',
            'calculation_type' => 'free',
            'base_cost' => 0,
            'is_active' => true,
        ]);

        $this->assertTrue($product->fresh()->has_free_delivery);
    }

    public function test_no_n_plus_one_query_growth_on_products_tickets_and_cart_sync(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'N+1 Store',
            'slug' => 'n-plus-one-store',
            'status' => 'approved',
        ]);
        $category = Category::create([
            'name' => 'Perf Cat',
            'slug' => 'perf-cat',
            'is_active' => true,
        ]);

        $createProducts = function (int $start, int $count) use ($store, $category): array {
            $created = [];
            for ($i = $start; $i < $start + $count; $i++) {
                $p = Product::create([
                    'store_id' => $store->id,
                    'category_id' => $category->id,
                    'name' => "Perf Product {$i}",
                    'slug' => "perf-product-{$i}",
                    'sku' => "PERF-{$i}",
                    'regular_price' => 25,
                    'stock_quantity' => 20,
                    'status' => 'published',
                ]);
                ProductImage::create([
                    'product_id' => $p->id,
                    'image_url' => "https://example.com/p{$i}.jpg",
                    'is_primary' => true,
                    'sort_order' => 0,
                ]);
                $created[] = $p;
            }

            return $created;
        };

        $initialProducts = $createProducts(1, 3);

        // Warm shipping cache first so count comparison measures per-row query scaling
        $this->getJson('/api/v1/products?per_page=50')->assertStatus(200);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/products?per_page=50')->assertStatus(200);
        $queriesWith3 = count(DB::getQueryLog());
        DB::disableQueryLog();

        $moreProducts = $createProducts(4, 9);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/products?per_page=50')->assertStatus(200);
        $queriesWith12 = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($queriesWith3, $queriesWith12, 'Product listing query count grew with item count (N+1 detected).');

        // Tickets N+1 check
        $customer = User::factory()->create(['status' => 'active']);
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        $admin = User::factory()->create(['status' => 'active', 'last_active_at' => now()]);
        $admin->roles()->attach(Role::where('slug', 'admin')->first()->id);

        Sanctum::actingAs($customer);

        for ($i = 1; $i <= 3; $i++) {
            SupportTicket::create([
                'user_id' => $customer->id,
                'store_id' => $i % 2 === 0 ? $store->id : null,
                'ticket_number' => 'TCK-PERF-'.$i.'-'.Str::random(4),
                'subject' => "Ticket {$i}",
                'message' => "Message {$i}",
                'status' => 'open',
            ]);
        }

        // Warm up middleware last_active_at and Sanctum user relations once
        $this->getJson('/api/v1/customer/tickets')->assertStatus(200);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/customer/tickets')->assertStatus(200);
        $log3 = DB::getQueryLog();
        $ticketQueries3 = count($log3);
        DB::disableQueryLog();

        for ($i = 4; $i <= 12; $i++) {
            SupportTicket::create([
                'user_id' => $customer->id,
                'store_id' => $i % 2 === 0 ? $store->id : null,
                'ticket_number' => 'TCK-PERF-'.$i.'-'.Str::random(4),
                'subject' => "Ticket {$i}",
                'message' => "Message {$i}",
                'status' => 'open',
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/customer/tickets')->assertStatus(200);
        $log12 = DB::getQueryLog();
        $ticketQueries12 = count($log12);
        DB::disableQueryLog();

        $this->assertSame(
            $ticketQueries3,
            $ticketQueries12,
            'Customer tickets query count grew with ticket count (N+1 detected). 3='.json_encode(array_column($log3, 'query')).' 12='.json_encode(array_column($log12, 'query'))
        );

        // Guest cart sync check
        $allProds = array_merge($initialProducts, $moreProducts);
        $guestSession = 'guest-perf-sync-'.Str::random(6);
        $guestCart = Cart::create(['session_id' => $guestSession]);
        foreach (array_slice($allProds, 0, 5) as $p) {
            CartItem::create([
                'cart_id' => $guestCart->id,
                'store_id' => $store->id,
                'product_id' => $p->id,
                'quantity' => 1,
            ]);
        }

        $this->withHeader('X-Session-ID', $guestSession)
            ->postJson('/api/v1/cart/sync', ['session_id' => $guestSession])
            ->assertStatus(200)
            ->assertJsonPath('data.total_items', 5);
    }
}
