<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Review;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductDetailMetricsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_product_show_returns_paid_sold_count_distinct_cart_users_and_approved_rating(): void
    {
        $owner = User::factory()->create();
        $ownerRole = Role::where('slug', 'store_owner')->firstOrFail();
        $owner->roles()->attach($ownerRole->id);

        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Phnom Penh Studio',
            'slug' => 'phnom-penh-studio',
            'status' => 'approved',
        ]);

        $category = Category::firstOrCreate(
            ['slug' => 'electronic'],
            ['name' => 'Electronic']
        );

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Kova Desk Lamp',
            'slug' => 'kova-desk-lamp',
            'sku' => 'LAMP-001',
            'regular_price' => 40.00,
            'stock_quantity' => 50,
            'status' => 'published',
        ]);

        $variantA = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'White',
            'sku' => 'LAMP-001-WHT',
            'price' => 40.00,
            'stock_quantity' => 25,
            'attributes' => ['Color' => 'White'],
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $variantB = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Black',
            'sku' => 'LAMP-001-BLK',
            'price' => 40.00,
            'stock_quantity' => 25,
            'attributes' => ['Color' => 'Black'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $buyer1 = User::factory()->create();
        $buyer2 = User::factory()->create();

        $createOrderWithItem = function (
            User $buyer,
            string $orderNumber,
            string $paymentStatus,
            string $orderStatus,
            int $quantity,
            bool $softDelete = false
        ) use ($store, $product, $variantA): void {
            $order = Order::create([
                'store_id' => $store->id,
                'user_id' => $buyer->id,
                'order_number' => $orderNumber,
                'customer_name' => $buyer->name,
                'customer_email' => $buyer->email,
                'customer_phone' => '012345678',
                'shipping_address' => ['province' => 'Phnom Penh'],
                'payment_method' => 'bakong_khqr',
                'subtotal_amount' => 40.00 * $quantity,
                'discount_amount' => 0.00,
                'shipping_amount' => 0.00,
                'tax_amount' => 0.00,
                'total_amount' => 40.00 * $quantity,
                'currency' => 'USD',
                'payment_status' => $paymentStatus,
                'status' => $orderStatus,
            ]);

            OrderItem::create([
                'order_id' => $order->id,
                'store_id' => $store->id,
                'product_id' => $product->id,
                'product_variant_id' => $variantA->id,
                'product_name' => $product->name,
                'product_sku' => $variantA->sku,
                'unit_price' => 40.00,
                'quantity' => $quantity,
                'subtotal' => 40.00 * $quantity,
                'discount' => 0.00,
                'tax' => 0.00,
                'total' => 40.00 * $quantity,
            ]);

            if ($softDelete) {
                $order->delete();
            }
        };

        // Counted toward sold_count (2 + 3 = 5)
        $createOrderWithItem($buyer1, 'ORD-PAID-1', 'paid', 'processing', 2);
        $createOrderWithItem($buyer2, 'ORD-PAID-2', 'paid', 'delivered', 3);

        // Excluded from sold_count
        $createOrderWithItem($buyer1, 'ORD-UNPAID', 'pending', 'pending', 4);
        $createOrderWithItem($buyer1, 'ORD-PAID-CANCELLED', 'paid', 'cancelled', 6);
        $createOrderWithItem($buyer2, 'ORD-REFUNDED', 'refunded', 'completed', 2);
        $createOrderWithItem($buyer2, 'ORD-DELETED', 'paid', 'completed', 7, true);

        // Carts: buyer1 has 2 variant rows (counts as 1 user), buyer2 has 1 row (counts as 1 user) -> total 2
        $cart1 = Cart::create(['user_id' => $buyer1->id]);
        CartItem::create([
            'cart_id' => $cart1->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_variant_id' => $variantA->id,
            'quantity' => 1,
        ]);
        CartItem::create([
            'cart_id' => $cart1->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_variant_id' => $variantB->id,
            'quantity' => 2,
        ]);

        $cart2 = Cart::create(['user_id' => $buyer2->id]);
        CartItem::create([
            'cart_id' => $cart2->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_variant_id' => $variantA->id,
            'quantity' => 1,
        ]);

        // Reviews: 2 approved (5 and 4 -> avg 4.5), 1 pending (1 -> excluded)
        Review::create([
            'user_id' => $buyer1->id,
            'product_id' => $product->id,
            'store_id' => $store->id,
            'rating' => 5,
            'comment' => 'Great lamp!',
            'is_verified_purchase' => true,
            'status' => 'approved',
        ]);
        Review::create([
            'user_id' => $buyer2->id,
            'product_id' => $product->id,
            'store_id' => $store->id,
            'rating' => 4,
            'comment' => 'Solid brightness.',
            'is_verified_purchase' => true,
            'status' => 'approved',
        ]);
        Review::create([
            'user_id' => $owner->id,
            'product_id' => $product->id,
            'store_id' => $store->id,
            'rating' => 1,
            'comment' => 'Pending review should not be counted.',
            'is_verified_purchase' => false,
            'status' => 'pending',
        ]);

        $response = $this->getJson('/api/v1/products/'.$product->slug);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sold_count', 5)
            ->assertJsonPath('data.added_to_cart_count', 2)
            ->assertJsonPath('data.reviews_count', 2);

        $this->assertEqualsWithDelta(4.5, (float) $response->json('data.reviews_avg_rating'), 0.001);
    }
}
