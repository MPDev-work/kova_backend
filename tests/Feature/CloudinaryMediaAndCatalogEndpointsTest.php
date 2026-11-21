<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Services\Cloudinary\CloudinaryService;
use Database\Seeders\CambodiaProvincesSeeder;
use Database\Seeders\PlatformSettingsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class CloudinaryMediaAndCatalogEndpointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(PlatformSettingsSeeder::class);
        $this->seed(CambodiaProvincesSeeder::class);
    }

    public function test_cloudinary_media_upload_validation_multiple_video_deletion_and_error_handling(): void
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Media Store',
            'slug' => 'media-store',
            'status' => 'approved',
        ]);

        Sanctum::actingAs($owner);

        // Single image upload
        $img = UploadedFile::fake()->create('photo.jpg', 200, 'image/jpeg');
        $uploadResp = $this->postJson('/api/v1/media/upload', [
            'file' => $img,
            'folder' => 'products',
        ])->assertStatus(201)
            ->assertJsonPath('success', true);

        $mediaId = $uploadResp->json('data.id');
        $this->assertDatabaseHas('media', [
            'id' => $mediaId,
            'user_id' => $owner->id,
            'store_id' => $store->id,
            'resource_type' => 'image',
        ]);

        // Credentials never appear in response
        $this->assertStringNotContainsString('api_secret', $uploadResp->getContent());

        // Multiple images upload
        $this->postJson('/api/v1/media/upload', [
            'files' => [
                UploadedFile::fake()->create('a.png', 100, 'image/png'),
                UploadedFile::fake()->create('b.webp', 100, 'image/webp'),
            ],
            'folder' => 'products',
        ])->assertStatus(201)
            ->assertJsonCount(2, 'data');

        // Video upload
        $video = UploadedFile::fake()->create('promo.mp4', 500, 'video/mp4');
        $this->postJson('/api/v1/media/upload', [
            'file' => $video,
            'folder' => 'products',
        ])->assertStatus(201)
            ->assertJsonPath('data.resource_type', 'video');

        // Disallowed dangerous file formats (.php, .svg, .html) rejected 422
        $phpFile = UploadedFile::fake()->create('shell.php', 10, 'application/x-php');
        $this->postJson('/api/v1/media/upload', [
            'file' => $phpFile,
            'folder' => 'products',
        ])->assertStatus(422);

        $svgFile = UploadedFile::fake()->create('xss.svg', 10, 'image/svg+xml');
        $this->postJson('/api/v1/media/upload', [
            'file' => $svgFile,
            'folder' => 'products',
        ])->assertStatus(422);

        // Non-admin blocked from uploading into global categories/brands folders
        $this->postJson('/api/v1/media/upload', [
            'file' => UploadedFile::fake()->create('cat.jpg', 50, 'image/jpeg'),
            'folder' => 'categories',
        ])->assertStatus(403);

        // Owner deletes own media
        $this->deleteJson("/api/v1/media/{$mediaId}")->assertStatus(200);
        $this->assertSoftDeleted('media', ['id' => $mediaId]);
    }

    public function test_cloudinary_api_error_returns_clean_502_without_leaking_credentials(): void
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        Store::create([
            'user_id' => $owner->id,
            'name' => 'Error Store',
            'slug' => 'error-store',
            'status' => 'approved',
        ]);

        $mockCloud = Mockery::mock(CloudinaryService::class);
        $mockCloud->shouldReceive('upload')->once()->andThrow(new \RuntimeException('Cloudinary API timeout with secret_xyz'));
        $this->app->instance(CloudinaryService::class, $mockCloud);

        Sanctum::actingAs($owner);

        $failResp = $this->postJson('/api/v1/media/upload', [
            'file' => UploadedFile::fake()->create('err.jpg', 50, 'image/jpeg'),
            'folder' => 'products',
        ])->assertStatus(502)
            ->assertJsonPath('success', false);

        $this->assertStringNotContainsString('secret_xyz', $failResp->getContent());
    }

    public function test_public_catalog_store_profile_products_inventory_shipping_and_promotions(): void
    {
        $category = Category::create(['name' => 'Tech', 'slug' => 'tech', 'is_active' => true]);
        $brand = Brand::create(['name' => 'KovaTech', 'slug' => 'kovatech', 'is_active' => true]);

        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Tech Hub',
            'slug' => 'tech-hub',
            'status' => 'approved',
            'is_verified' => true,
        ]);

        // Public endpoints
        $this->getJson('/api/v1/settings')->assertStatus(200)->assertJsonPath('data.site_name', 'Kova Global');
        $this->getJson('/api/v1/stores')->assertStatus(200)->assertJsonCount(1, 'data.data');
        $this->getJson("/api/v1/stores/{$store->slug}")->assertStatus(200)->assertJsonPath('data.name', 'Tech Hub');
        $this->getJson("/api/v1/stores/{$store->id}/products")->assertStatus(200);
        $this->getJson('/api/v1/categories')->assertStatus(200);
        $this->getJson("/api/v1/categories/{$category->slug}")->assertStatus(200);
        $this->getJson('/api/v1/brands')->assertStatus(200);
        $this->getJson("/api/v1/brands/{$brand->slug}")->assertStatus(200);
        $this->getJson('/api/v1/shipping/provinces')->assertStatus(200)->assertJsonCount(25, 'data');

        Sanctum::actingAs($owner);

        // Store profile, branding, settings, dashboard
        $this->getJson('/api/v1/store-owner/profile')->assertStatus(200);
        $this->putJson('/api/v1/store-owner/profile', ['description' => 'Best gadgets'])->assertStatus(200);
        $this->postJson('/api/v1/store-owner/branding', [
            'logo' => UploadedFile::fake()->create('logo.png', 100, 'image/png'),
            'banner' => UploadedFile::fake()->create('banner.jpg', 200, 'image/jpeg'),
        ])->assertStatus(200);
        $this->putJson('/api/v1/store-owner/settings', [
            'settings' => ['telegram_chat_id' => '123456789'],
        ])->assertStatus(200);
        $this->getJson('/api/v1/store-owner/dashboard')->assertStatus(200);

        // Product validation: negative price, negative stock, duplicate variant SKU rejected
        $this->postJson('/api/v1/store-owner/products', [
            'name' => 'Bad Product',
            'sku' => 'BAD-1',
            'category_id' => $category->id,
            'regular_price' => -10,
            'stock_quantity' => -5,
            'status' => 'published',
        ])->assertStatus(422);

        $this->postJson('/api/v1/store-owner/products', [
            'name' => 'Dup Variant',
            'sku' => 'DUP-VAR',
            'category_id' => $category->id,
            'regular_price' => 50,
            'stock_quantity' => 10,
            'status' => 'published',
            'variants' => [
                ['sku' => 'SAME-SKU', 'name' => 'V1', 'price' => 50, 'stock_quantity' => 5],
                ['sku' => 'SAME-SKU', 'name' => 'V2', 'price' => 55, 'stock_quantity' => 5],
            ],
        ])->assertStatus(422);

        // Valid product create, show, update (invalid discount rejected, valid succeeds)
        $prodResp = $this->postJson('/api/v1/store-owner/products', [
            'name' => 'Pro Mouse',
            'sku' => 'MOUSE-01',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'regular_price' => 50.00,
            'stock_quantity' => 10,
            'weight' => 0.5,
            'status' => 'published',
        ])->assertStatus(201);
        $productId = $prodResp->json('data.id');

        $this->getJson('/api/v1/store-owner/products')->assertStatus(200);
        $this->getJson("/api/v1/store-owner/products/{$productId}")->assertStatus(200);
        $this->putJson("/api/v1/store-owner/products/{$productId}", ['discount_price' => 60.00])->assertStatus(422);
        $this->putJson("/api/v1/store-owner/products/{$productId}", ['discount_price' => 45.00])->assertStatus(200);

        // Public product show & related
        $this->getJson("/api/v1/products/{$productId}")->assertStatus(200);
        $this->getJson("/api/v1/products/{$productId}/related")->assertStatus(200);

        // Inventory adjust: negative resulting stock rejected 422, valid restock succeeds
        $this->postJson('/api/v1/store-owner/inventory/adjust', [
            'product_id' => $productId,
            'quantity_change' => -50,
            'type' => 'adjustment',
        ])->assertStatus(422);

        $this->postJson('/api/v1/store-owner/inventory/adjust', [
            'product_id' => $productId,
            'quantity_change' => 5,
            'type' => 'restock',
        ])->assertStatus(200)
            ->assertJsonPath('data.current_stock', 15);
        $this->getJson('/api/v1/store-owner/inventory/movements')->assertStatus(200);

        // Shipping CRUD + public storeMethods
        $shipResp = $this->postJson('/api/v1/store-owner/shipping', [
            'name' => 'Weight Express',
            'calculation_type' => 'weight_based',
            'base_cost' => 2.00,
            'cost_per_kg' => 4.00,
            'free_shipping_threshold' => 200.00,
            'rates' => [
                ['province' => 'Siem Reap', 'rate' => 5.00],
            ],
        ])->assertStatus(201);
        $shipId = $shipResp->json('data.id');

        $this->getJson('/api/v1/store-owner/shipping')->assertStatus(200);
        $this->putJson("/api/v1/store-owner/shipping/{$shipId}", ['base_cost' => 3.00])->assertStatus(200);
        $this->getJson("/api/v1/shipping/stores/{$store->id}/methods")->assertStatus(200)->assertJsonCount(1, 'data');

        // Promotions CRUD + free_shipping NO double-discount + percentage > 100 rejected + per_customer_limit
        $this->postJson('/api/v1/store-owner/promotions', [
            'code' => 'OVER100',
            'name' => 'Invalid %',
            'discount_type' => 'percentage',
            'discount_value' => 150,
        ])->assertStatus(422);

        $promoResp = $this->postJson('/api/v1/store-owner/promotions', [
            'code' => 'freeship',
            'name' => 'Free Shipping Promo',
            'discount_type' => 'free_shipping',
            'discount_value' => 0,
            'min_order_amount' => 40.00,
            'usage_limit' => 5,
            'per_customer_limit' => 1,
            'start_date' => now()->subDay()->toDateTimeString(),
            'end_date' => now()->addDays(5)->toDateTimeString(),
        ])->assertStatus(201);
        $promoId = $promoResp->json('data.id');

        $this->getJson('/api/v1/store-owner/promotions')->assertStatus(200);
        $this->putJson("/api/v1/store-owner/promotions/{$promoId}", ['name' => 'Updated Free Shipping'])->assertStatus(200);

        // Validate coupon (case-insensitive)
        $this->postJson('/api/v1/promotions/validate', [
            'code' => 'freeship',
            'subtotal' => 45.00,
            'store_id' => $store->id,
        ])->assertStatus(200);

        // Checkout with free_shipping coupon: price $45 + shipping ($3 + 0.5kg * $4 = $5) - discount $5 = $45 (NOT $40!)
        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', ['product_id' => $productId, 'quantity' => 1])->assertStatus(200);
        $checkout = $this->postJson('/api/v1/checkout', [
            'shipping_address' => ['full_name' => 'Buyer', 'phone' => '012', 'address_line_1' => 'St 1', 'province' => 'Phnom Penh'],
            'payment_method' => 'cod',
            'coupon_code' => 'freeship',
            'shipping_methods' => [$store->id => $shipId],
        ])->assertStatus(201);

        $this->assertEquals(45.00, (float) $checkout->json('data.order.subtotal_amount'));
        $this->assertEquals(5.00, (float) $checkout->json('data.order.shipping_amount'));
        $this->assertEquals(5.00, (float) $checkout->json('data.order.discount_amount'));
        $this->assertEquals(45.00, (float) $checkout->json('data.order.total_amount'));

        // Reusing same single-use per_customer_limit coupon must fail (422)
        $this->postJson('/api/v1/cart/items', ['product_id' => $productId, 'quantity' => 1])->assertStatus(200);
        $this->postJson('/api/v1/checkout', [
            'shipping_address' => ['full_name' => 'Buyer', 'phone' => '012', 'address_line_1' => 'St 1', 'province' => 'Phnom Penh'],
            'payment_method' => 'cod',
            'coupon_code' => 'FREESHIP',
        ])->assertStatus(422);

        // Delete shipping & promotion as owner
        Sanctum::actingAs($owner);
        $this->deleteJson("/api/v1/store-owner/shipping/{$shipId}")->assertStatus(200);
        $this->deleteJson("/api/v1/store-owner/promotions/{$promoId}")->assertStatus(200);
    }

    public function test_reviews_and_customer_dashboard_addresses_and_support_tickets(): void
    {
        $category = Category::create(['name' => 'Books', 'slug' => 'books']);
        $owner = User::factory()->create();
        $store = Store::create(['user_id' => $owner->id, 'name' => 'Book Shop', 'slug' => 'book-shop', 'status' => 'approved']);
        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Laravel Guide',
            'slug' => 'laravel-guide',
            'sku' => 'BOOK-1',
            'regular_price' => 25.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $customer = User::factory()->create();
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        // Paid order for verified purchase badge
        $order = Order::create([
            'user_id' => $customer->id,
            'store_id' => $store->id,
            'order_number' => 'ORD-REV-1',
            'customer_name' => $customer->name,
            'customer_email' => $customer->email,
            'customer_phone' => '012',
            'shipping_address' => ['province' => 'PP'],
            'total_amount' => 25.00,
            'payment_status' => 'paid',
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_name' => 'Laravel Guide',
            'product_sku' => 'BOOK-1',
            'unit_price' => 25.00,
            'quantity' => 1,
            'subtotal' => 25.00,
            'total' => 25.00,
        ]);

        Sanctum::actingAs($customer);

        // Submit review -> verified purchase = true
        $this->postJson('/api/v1/reviews', [
            'product_id' => $product->id,
            'rating' => 5,
            'title' => 'Excellent!',
            'comment' => 'Super helpful book for Laravel engineers.',
        ])->assertStatus(201)
            ->assertJsonPath('data.is_verified_purchase', true);

        $this->getJson("/api/v1/reviews/products/{$product->id}")->assertStatus(200)->assertJsonPath('data.stats.total_reviews', 1);
        $this->getJson('/api/v1/customer/reviews')->assertStatus(200)->assertJsonCount(1, 'data.data');

        // Customer addresses CRUD
        $addrResp = $this->postJson('/api/v1/customer/addresses', [
            'type' => 'shipping',
            'full_name' => 'Dara',
            'phone' => '012345678',
            'address_line_1' => 'Street 63',
            'province' => 'Phnom Penh',
            'is_default' => true,
        ])->assertStatus(201);
        $addrId = $addrResp->json('data.id');
        $this->getJson('/api/v1/customer/addresses')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->deleteJson("/api/v1/customer/addresses/{$addrId}")->assertStatus(200);

        // Customer support tickets CRUD + reply
        $ticketResp = $this->postJson('/api/v1/customer/tickets', [
            'subject' => 'Delivery Inquiry',
            'message' => 'When will my package arrive?',
            'priority' => 'medium',
            'store_id' => $store->id,
        ])->assertStatus(201);
        $ticketId = $ticketResp->json('data.id');

        $this->getJson('/api/v1/customer/tickets')->assertStatus(200)->assertJsonCount(1, 'data.data');
        $this->getJson("/api/v1/customer/tickets/{$ticketId}")->assertStatus(200);
        $this->postJson("/api/v1/customer/tickets/{$ticketId}/reply", [
            'message' => 'Thanks for checking!',
        ])->assertStatus(201);
    }
}
