<?php

namespace Tests\Feature;

use App\Models\BakongAccount;
use App\Models\Category;
use App\Models\CheckoutSession;
use App\Models\InventoryMovement;
use App\Models\Media;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Store;
use App\Models\StorePaymentConfiguration;
use App\Models\User;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Order\OrderService;
use Database\Seeders\CambodiaProvincesSeeder;
use Database\Seeders\PlatformSettingsSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductVariantsAndCatalogFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(PlatformSettingsSeeder::class);
        $this->seed(CambodiaProvincesSeeder::class);
    }

    private function createSellerWithApprovedStore(): array
    {
        $seller = User::factory()->create();
        $sellerRole = Role::where('slug', 'store_owner')->firstOrFail();
        $seller->roles()->attach($sellerRole->id);
        $seller->refresh();

        $store = Store::create([
            'user_id' => $seller->id,
            'name' => 'Kova Flagship Tech',
            'slug' => 'kova-flagship-tech',
            'status' => 'approved',
        ]);

        $bakong = BakongAccount::create([
            'store_id' => $store->id,
            'bakong_account_id' => 'flagship@aclb',
            'registered_email' => 'flagship@store.com',
            'merchant_name' => 'Kova Flagship Tech',
            'merchant_city' => 'Phnom Penh',
            'encrypted_token' => 'mock_token',
            'connection_status' => 'connected',
        ]);
        $bakong->setToken('test_token_flagship');
        $bakong->save();

        StorePaymentConfiguration::create([
            'store_id' => $store->id,
            'payment_method' => 'bakong',
            'is_enabled' => true,
            'is_connected' => true,
        ]);

        return [$seller, $store];
    }

    private function createCustomer(): User
    {
        $customer = User::factory()->create();
        $customerRole = Role::where('slug', 'customer')->firstOrFail();
        $customer->roles()->attach($customerRole->id);
        $customer->refresh();

        return $customer;
    }

    public function test_seller_can_create_and_update_multi_variant_product_with_auto_sku_and_synced_rollups(): void
    {
        [$seller, $store] = $this->createSellerWithApprovedStore();
        $category = Category::firstOrCreate(
            ['slug' => 'phones-accessories'],
            ['name' => 'Phones & Accessories']
        );

        Sanctum::actingAs($seller);

        $createRes = $this->postJson('/api/v1/store-owner/products', [
            'name' => 'Nova Pro Max Phone',
            'sku' => '',
            'category_id' => $category->id,
            'status' => 'published',
            'specifications' => [
                'Brand' => 'Nova',
                'Warranty' => '1 Year Official',
                'Empty' => '   ',
            ],
            'attributes' => [
                ['name' => 'Color', 'values' => ['Black', 'Blue']],
                ['name' => 'Storage', 'values' => ['128GB', '256GB']],
            ],
            'variants' => [
                [
                    'name' => 'Black / 128GB',
                    'sku' => '',
                    'price' => 799.00,
                    'compare_at_price' => 899.00,
                    'stock_quantity' => 5,
                    'attributes' => ['Color' => 'Black', 'Storage' => '128GB'],
                    'image_url' => 'https://example.com/phone-black.jpg',
                    'is_active' => true,
                ],
                [
                    'name' => 'Black / 256GB',
                    'sku' => '',
                    'price' => 899.00,
                    'stock_quantity' => 3,
                    'attributes' => ['Color' => 'Black', 'Storage' => '256GB'],
                    'image_url' => 'https://example.com/phone-black.jpg',
                    'is_active' => true,
                ],
                [
                    'name' => 'Blue / 128GB',
                    'sku' => '',
                    'price' => 819.00,
                    'stock_quantity' => 4,
                    'attributes' => ['Color' => 'Blue', 'Storage' => '128GB'],
                    'image_url' => 'https://example.com/phone-blue.jpg',
                    'is_active' => true,
                ],
            ],
        ]);

        $createRes->assertStatus(201);
        $productData = $createRes->json('data');
        $product = Product::with(['variants', 'attributes'])->findOrFail($productData['id']);

        $this->assertNotEmpty($product->sku);
        $this->assertSame("{$store->slug}-PD-001", $product->sku);
        $this->assertEquals(12, $product->stock_quantity);
        $this->assertEquals(899.00, (float) $product->regular_price);
        $this->assertEquals(799.00, (float) $product->discount_price);
        $this->assertEquals(['Brand' => 'Nova', 'Warranty' => '1 Year Official'], $product->specifications);
        $this->assertCount(2, $product->attributes);
        $this->assertCount(3, $product->variants);

        $skus = $product->variants->pluck('sku')->all();
        $this->assertCount(3, array_unique($skus));
        foreach ($skus as $generatedSku) {
            $this->assertStringStartsWith($product->sku.'-', $generatedSku);
        }

        $firstVariant = $product->variants->firstWhere('name', 'Black / 128GB');
        $secondVariant = $product->variants->firstWhere('name', 'Black / 256GB');
        $thirdVariant = $product->variants->firstWhere('name', 'Blue / 128GB');

        $updateRes = $this->putJson("/api/v1/store-owner/products/{$product->id}", [
            'attributes' => [
                ['name' => 'Color', 'values' => ['Black', 'Blue']],
                ['name' => 'Storage', 'values' => ['128GB', '256GB']],
            ],
            'variants' => [
                [
                    'id' => $firstVariant->id,
                    'name' => 'Black / 128GB',
                    'sku' => $firstVariant->sku,
                    'price' => 749.00,
                    'compare_at_price' => 849.00,
                    'stock_quantity' => 8,
                    'attributes' => ['Color' => 'Black', 'Storage' => '128GB'],
                    'image_url' => 'https://example.com/phone-black.jpg',
                    'is_active' => true,
                ],
                [
                    'id' => $secondVariant->id,
                    'name' => 'Black / 256GB',
                    'sku' => $secondVariant->sku,
                    'price' => 899.00,
                    'stock_quantity' => 10,
                    'attributes' => ['Color' => 'Black', 'Storage' => '256GB'],
                    'image_url' => 'https://example.com/phone-black.jpg',
                    'is_active' => false,
                ],
                [
                    'name' => 'Blue / 256GB',
                    'sku' => '',
                    'price' => 929.00,
                    'stock_quantity' => 6,
                    'attributes' => ['Color' => 'Blue', 'Storage' => '256GB'],
                    'image_url' => 'https://example.com/phone-blue.jpg',
                    'is_active' => true,
                ],
            ],
        ]);

        $updateRes->assertStatus(200);
        $product->refresh();

        $this->assertEquals(14, $product->stock_quantity);
        $this->assertEquals(849.00, (float) $product->regular_price);
        $this->assertEquals(749.00, (float) $product->discount_price);

        $this->assertSoftDeleted('product_variants', ['id' => $thirdVariant->id]);
        $this->assertDatabaseHas('product_variants', [
            'id' => $firstVariant->id,
            'price' => 749.00,
            'stock_quantity' => 8,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('product_variants', [
            'id' => $secondVariant->id,
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'product_variant_id' => $firstVariant->id,
            'quantity_change' => 3,
            'type' => 'adjustment',
        ]);

        $publicRes = $this->getJson("/api/v1/products/{$product->slug}");
        $publicRes->assertStatus(200);
        $publicVariants = $publicRes->json('data.variants');
        $this->assertCount(2, $publicVariants);
    }

    public function test_inventory_adjustment_requires_and_syncs_variant_stock(): void
    {
        [$seller, $store] = $this->createSellerWithApprovedStore();
        Sanctum::actingAs($seller);

        $product = Product::create([
            'store_id' => $store->id,
            'name' => 'Classic Cotton Tee',
            'slug' => 'classic-cotton-tee',
            'sku' => 'KV-TEE-1',
            'regular_price' => 15.00,
            'stock_quantity' => 15,
            'status' => 'published',
        ]);

        $vSmall = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'KV-TEE-1-BLK-S',
            'name' => 'Black / S',
            'price' => 15.00,
            'stock_quantity' => 5,
            'attributes' => ['Color' => 'Black', 'Size' => 'S'],
            'is_active' => true,
        ]);

        $vXl = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'KV-TEE-1-BLK-XL',
            'name' => 'Black / XL',
            'price' => 17.00,
            'stock_quantity' => 10,
            'attributes' => ['Color' => 'Black', 'Size' => 'XL'],
            'is_active' => true,
        ]);

        $missingVariantRes = $this->postJson('/api/v1/store-owner/inventory/adjust', [
            'product_id' => $product->id,
            'quantity_change' => 5,
            'type' => 'restock',
        ]);
        $missingVariantRes->assertStatus(422)
            ->assertJsonValidationErrors(['variant_id']);

        $adjustRes = $this->postJson('/api/v1/store-owner/inventory/adjust', [
            'product_id' => $product->id,
            'variant_id' => $vSmall->id,
            'quantity_change' => 7,
            'type' => 'restock',
            'notes' => 'Restocked small tees',
        ]);
        $adjustRes->assertStatus(200)
            ->assertJsonPath('data.current_stock', 22)
            ->assertJsonPath('data.variant_stock', 12);

        $vSmall->refresh();
        $vXl->refresh();
        $product->refresh();
        $this->assertEquals(12, $vSmall->stock_quantity);
        $this->assertEquals(10, $vXl->stock_quantity);
        $this->assertEquals(22, $product->stock_quantity);
    }

    public function test_cart_checkout_order_snapshots_and_cancellation_for_variants(): void
    {
        [, $store] = $this->createSellerWithApprovedStore();
        $customer = $this->createCustomer();

        $product = Product::create([
            'store_id' => $store->id,
            'name' => 'Kova Polo Shirt',
            'slug' => 'kova-polo-shirt',
            'sku' => 'KV-POLO-1',
            'regular_price' => 18.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $activeVariant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'KV-POLO-1-NVY-XL',
            'name' => 'Navy / XL',
            'price' => 22.00,
            'stock_quantity' => 6,
            'attributes' => ['Color' => 'Navy', 'Size' => 'XL'],
            'image_url' => 'https://example.com/polo-navy.jpg',
            'is_active' => true,
        ]);

        $inactiveVariant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'KV-POLO-1-RED-S',
            'name' => 'Red / S',
            'price' => 18.00,
            'stock_quantity' => 4,
            'attributes' => ['Color' => 'Red', 'Size' => 'S'],
            'is_active' => false,
        ]);

        Sanctum::actingAs($customer);

        // Must select a variant when product has active variants
        $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['variant_id']);

        // Cannot add paused/inactive variant
        $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'variant_id' => $inactiveVariant->id,
            'quantity' => 1,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['variant_id']);

        // Adding active variant succeeds and exposes variant image/sku/attributes
        $addRes = $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'variant_id' => $activeVariant->id,
            'quantity' => 2,
        ]);
        $addRes->assertStatus(200)
            ->assertJsonPath('data.cart.total_amount', 44)
            ->assertJsonPath('data.cart.stores.0.items.0.product_image', 'https://example.com/polo-navy.jpg')
            ->assertJsonPath('data.cart.stores.0.items.0.variant_sku', 'KV-POLO-1-NVY-XL')
            ->assertJsonPath('data.cart.stores.0.items.0.variant_attributes.Color', 'Navy');

        // COD checkout deducts variant stock, syncs parent stock, and saves attributes_snapshot
        $codCheckoutRes = $this->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'full_name' => 'Dara Chan',
                'phone' => '012999888',
                'address_line_1' => 'Street 271',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'cod',
        ]);
        $codCheckoutRes->assertStatus(201);

        $activeVariant->refresh();
        $product->refresh();
        $this->assertEquals(4, $activeVariant->stock_quantity);
        $this->assertEquals(4, $product->stock_quantity);

        $parentOrder = Order::parents()->latest('id')->firstOrFail();
        $orderItem = $parentOrder->children->first()->items->first();
        $this->assertEquals('Kova Polo Shirt (Navy / XL)', $orderItem->product_name);
        $this->assertEquals('KV-POLO-1-NVY-XL', $orderItem->product_sku);
        $this->assertEquals(22.00, (float) $orderItem->unit_price);
        $this->assertEquals(['Color' => 'Navy', 'Size' => 'XL'], $orderItem->attributes_snapshot);

        // Cancelling order restores variant stock and syncs parent stock
        $this->postJson("/api/v1/orders/{$parentOrder->id}/cancel", [
            'reason' => 'Changed size',
        ])->assertStatus(200);

        $activeVariant->refresh();
        $product->refresh();
        $this->assertEquals(6, $activeVariant->stock_quantity);
        $this->assertEquals(6, $product->stock_quantity);

        // KHQR Buy-Now without variant_id must be rejected on variant products
        $this->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'full_name' => 'Dara Chan',
                'phone' => '012999888',
                'address_line_1' => 'Street 271',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'bakong_khqr',
            'buy_now_item' => [
                'product_id' => $product->id,
                'quantity' => 1,
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['variant']);

        // KHQR Buy-Now with valid variant initiates session and materializes order with snapshot
        $khqrRes = $this->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'full_name' => 'Dara Chan',
                'phone' => '012999888',
                'address_line_1' => 'Street 271',
                'province' => 'Phnom Penh',
            ],
            'payment_method' => 'bakong_khqr',
            'buy_now_item' => [
                'product_id' => $product->id,
                'variant_id' => $activeVariant->id,
                'quantity' => 1,
            ],
        ]);
        $khqrRes->assertStatus(201);

        $sessionToken = $khqrRes->json('data.checkout_session_token');
        $session = CheckoutSession::where('session_token', $sessionToken)->firstOrFail();
        $materializedOrder = app(OrderService::class)->materializeCheckoutSession($session);

        $activeVariant->refresh();
        $product->refresh();
        $this->assertEquals(5, $activeVariant->stock_quantity);
        $this->assertEquals(5, $product->stock_quantity);

        $matItem = $materializedOrder->children->first()->items->first();
        $this->assertEquals('KV-POLO-1-NVY-XL', $matItem->product_sku);
        $this->assertEquals(['Color' => 'Navy', 'Size' => 'XL'], $matItem->attributes_snapshot);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'product_variant_id' => $activeVariant->id,
            'quantity_change' => -1,
            'type' => 'sale',
        ]);
    }

    public function test_auto_generated_product_sku_increments_per_store_order(): void
    {
        [$seller, $store] = $this->createSellerWithApprovedStore();
        Sanctum::actingAs($seller);

        $first = $this->postJson('/api/v1/store-owner/products', [
            'name' => 'First Store Product',
            'sku' => '',
            'regular_price' => 19.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ])->assertStatus(201);

        $second = $this->postJson('/api/v1/store-owner/products', [
            'name' => 'Second Store Product',
            'sku' => '',
            'regular_price' => 29.00,
            'stock_quantity' => 8,
            'status' => 'published',
        ])->assertStatus(201);

        $this->assertSame("{$store->slug}-PD-001", $first->json('data.sku'));
        $this->assertSame("{$store->slug}-PD-002", $second->json('data.sku'));
    }

    public function test_converting_standard_product_to_variant_deletes_old_standard_images_from_cloud(): void
    {
        $deletedAssets = [];
        $fakeCloudinary = new class($deletedAssets) extends CloudinaryService
        {
            public array $deleted;

            public function __construct(array &$deleted)
            {
                parent::__construct();
                $this->deleted = &$deleted;
            }

            public function delete(string $publicId, string $resourceType = 'image'): bool
            {
                $this->deleted[] = ['public_id' => $publicId, 'resource_type' => $resourceType];

                return true;
            }
        };
        $this->app->instance(CloudinaryService::class, $fakeCloudinary);

        [$seller, $store] = $this->createSellerWithApprovedStore();
        Sanctum::actingAs($seller);

        $oldUrl = 'https://res.cloudinary.com/demo/image/upload/v1/kova/products/old-standard.jpg';
        $media = Media::create([
            'user_id' => $seller->id,
            'store_id' => $store->id,
            'file_name' => 'old-standard.jpg',
            'public_id' => 'kova/products/old-standard',
            'secure_url' => $oldUrl,
            'resource_type' => 'image',
            'file_format' => 'jpg',
            'file_size' => 1024,
            'folder' => 'kova/products',
        ]);

        $product = Product::create([
            'store_id' => $store->id,
            'name' => 'Standard Tee',
            'slug' => 'standard-tee',
            'sku' => "{$store->slug}-PD-001",
            'regular_price' => 20.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'media_id' => $media->id,
            'image_url' => $oldUrl,
            'public_id' => $media->public_id,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->putJson("/api/v1/store-owner/products/{$product->id}", [
            'attributes' => [
                ['name' => 'Color', 'values' => ['Black']],
            ],
            'variants' => [
                [
                    'name' => 'Black',
                    'sku' => '',
                    'price' => 22.00,
                    'stock_quantity' => 6,
                    'attributes' => ['Color' => 'Black'],
                    'is_active' => true,
                ],
            ],
        ])->assertStatus(200);

        $this->app->terminate();

        $this->assertDatabaseMissing('product_images', [
            'product_id' => $product->id,
            'image_url' => $oldUrl,
        ]);
        $this->assertSoftDeleted('media', ['id' => $media->id]);
        $this->assertCount(1, $deletedAssets);
        $this->assertSame('kova/products/old-standard', $deletedAssets[0]['public_id']);
    }
}
