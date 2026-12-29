<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\Wishlist;
use App\Models\WishlistItem;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserPreferencesAndNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_user_can_fetch_update_and_persist_notification_and_privacy_preferences(): void
    {
        $customer = User::factory()->create(['status' => 'active']);
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/users/preferences')
            ->assertStatus(200)
            ->assertJsonPath('data.notification_preferences.order_updates', true)
            ->assertJsonPath('data.notification_preferences.payment_receipts', true)
            ->assertJsonPath('data.notification_preferences.chat_messages', true)
            ->assertJsonPath('data.notification_preferences.store_promotions', true)
            ->assertJsonPath('data.notification_preferences.wishlist_price_drops', true)
            ->assertJsonPath('data.notification_preferences.live_toast_alerts', true)
            ->assertJsonPath('data.privacy_preferences.share_reviews_publicly', true)
            ->assertJsonPath('data.privacy_preferences.personalized_recs', true)
            ->assertJsonPath('data.privacy_preferences.browsing_history', true);

        $this->putJson('/api/v1/users/preferences', [
            'notification_preferences' => [
                'order_updates' => false,
                'store_promotions' => false,
            ],
            'privacy_preferences' => [
                'share_reviews_publicly' => false,
                'browsing_history' => false,
            ],
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.notification_preferences.order_updates', false)
            ->assertJsonPath('data.notification_preferences.payment_receipts', true)
            ->assertJsonPath('data.notification_preferences.store_promotions', false)
            ->assertJsonPath('data.privacy_preferences.share_reviews_publicly', false)
            ->assertJsonPath('data.privacy_preferences.browsing_history', false)
            ->assertJsonPath('data.privacy_preferences.personalized_recs', true);

        $this->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('data.notification_preferences.order_updates', false)
            ->assertJsonPath('data.privacy_preferences.share_reviews_publicly', false);
    }

    public function test_order_status_updates_respect_order_updates_notification_preference(): void
    {
        $seller = User::factory()->create(['status' => 'active']);
        $seller->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $seller->id,
            'name' => 'Kova Electronics',
            'slug' => 'kova-electronics',
            'status' => 'approved',
        ]);

        $customerEnabled = User::factory()->create(['status' => 'active']);
        $customerMuted = User::factory()->create([
            'status' => 'active',
            'notification_preferences' => ['order_updates' => false],
        ]);

        $parent1 = Order::create([
            'user_id' => $customerEnabled->id,
            'order_number' => 'ORD-PREF-1',
            'customer_name' => $customerEnabled->name,
            'customer_phone' => '012345678',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 50,
            'status' => 'processing',
        ]);
        $child1 = Order::create([
            'parent_id' => $parent1->id,
            'user_id' => $customerEnabled->id,
            'store_id' => $store->id,
            'order_number' => 'ORD-PREF-1-S1',
            'customer_name' => $customerEnabled->name,
            'customer_phone' => '012345678',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 50,
            'status' => 'processing',
        ]);

        $parent2 = Order::create([
            'user_id' => $customerMuted->id,
            'order_number' => 'ORD-PREF-2',
            'customer_name' => $customerMuted->name,
            'customer_phone' => '012345679',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 50,
            'status' => 'processing',
        ]);
        $child2 = Order::create([
            'parent_id' => $parent2->id,
            'user_id' => $customerMuted->id,
            'store_id' => $store->id,
            'order_number' => 'ORD-PREF-2-S1',
            'customer_name' => $customerMuted->name,
            'customer_phone' => '012345679',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 50,
            'status' => 'processing',
        ]);

        Sanctum::actingAs($seller);

        $this->putJson("/api/v1/store-owner/orders/{$child1->id}/status", [
            'status' => 'shipped',
            'tracking_number' => 'KH-TRACK-99',
        ])->assertStatus(200);

        $this->putJson("/api/v1/store-owner/orders/{$child2->id}/status", [
            'status' => 'shipped',
        ])->assertStatus(200);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customerEnabled->id,
            'type' => 'order',
        ]);
        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $customerMuted->id,
            'type' => 'order',
        ]);
    }

    public function test_store_promotions_and_wishlist_price_drops_respect_preferences(): void
    {
        $seller = User::factory()->create(['status' => 'active']);
        $seller->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $seller->id,
            'name' => 'Kova Lifestyle',
            'slug' => 'kova-lifestyle',
            'status' => 'approved',
        ]);

        $product = Product::create([
            'store_id' => $store->id,
            'name' => 'Minimal Desk Lamp',
            'slug' => 'minimal-desk-lamp',
            'sku' => 'LAMP-001',
            'regular_price' => 100.00,
            'discount_price' => null,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $customerEnabled = User::factory()->create(['status' => 'active']);
        $customerMuted = User::factory()->create([
            'status' => 'active',
            'notification_preferences' => [
                'store_promotions' => false,
                'wishlist_price_drops' => false,
            ],
        ]);

        $store->followers()->attach([$customerEnabled->id, $customerMuted->id]);

        $w1 = Wishlist::create(['user_id' => $customerEnabled->id]);
        WishlistItem::create(['wishlist_id' => $w1->id, 'product_id' => $product->id]);
        $w2 = Wishlist::create(['user_id' => $customerMuted->id]);
        WishlistItem::create(['wishlist_id' => $w2->id, 'product_id' => $product->id]);

        Sanctum::actingAs($seller);

        $this->postJson('/api/v1/store-owner/promotions', [
            'code' => 'SAVE20',
            'name' => 'Weekend Deal',
            'discount_type' => 'percentage',
            'discount_value' => 20,
            'start_date' => now()->addMinute()->toIso8601String(),
            'end_date' => now()->addDays(5)->toIso8601String(),
            'is_active' => true,
        ])->assertStatus(201);

        $this->putJson("/api/v1/store-owner/products/{$product->id}", [
            'name' => 'Minimal Desk Lamp',
            'regular_price' => 100.00,
            'discount_price' => 75.00,
            'status' => 'published',
        ])->assertStatus(200);

        $this->assertEquals(1, UserNotification::where('user_id', $customerEnabled->id)->where('type', 'promotion')->count());
        $this->assertEquals(1, UserNotification::where('user_id', $customerEnabled->id)->where('type', 'price_drop')->count());

        $this->assertEquals(0, UserNotification::where('user_id', $customerMuted->id)->where('type', 'promotion')->count());
        $this->assertEquals(0, UserNotification::where('user_id', $customerMuted->id)->where('type', 'price_drop')->count());
    }

    public function test_review_privacy_masks_author_publicly_and_is_reversible(): void
    {
        $seller = User::factory()->create(['status' => 'active']);
        $store = Store::create([
            'user_id' => $seller->id,
            'name' => 'Test Store',
            'slug' => 'test-store',
            'status' => 'approved',
        ]);
        $product = Product::create([
            'store_id' => $store->id,
            'name' => 'Wireless Mouse',
            'slug' => 'wireless-mouse',
            'sku' => 'MOUSE-1',
            'regular_price' => 25.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        $reviewer = User::factory()->create([
            'name' => 'Dara Sok',
            'avatar' => 'https://example.com/dara.jpg',
            'privacy_preferences' => ['share_reviews_publicly' => false],
        ]);
        $order = Order::create([
            'user_id' => $reviewer->id,
            'store_id' => $store->id,
            'order_number' => 'ORD-REV-1',
            'customer_name' => 'Dara Sok',
            'customer_phone' => '012333444',
            'shipping_address' => ['province' => 'Phnom Penh'],
            'total_amount' => 25.00,
            'status' => 'completed',
        ]);
        $item = OrderItem::create([
            'order_id' => $order->id,
            'store_id' => $store->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'quantity' => 1,
            'unit_price' => 25.00,
            'subtotal' => 25.00,
            'total' => 25.00,
        ]);
        Review::create([
            'user_id' => $reviewer->id,
            'product_id' => $product->id,
            'store_id' => $store->id,
            'order_item_id' => $item->id,
            'rating' => 5,
            'comment' => 'Great mouse, very smooth.',
            'is_verified_purchase' => true,
            'status' => 'approved',
        ]);

        $this->getJson("/api/v1/reviews/products/{$product->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.reviews.data.0.user.name', 'Kova Shopper')
            ->assertJsonPath('data.reviews.data.0.user.avatar', null)
            ->assertJsonMissingPath('data.reviews.data.0.user.privacy_preferences');

        $reviewer->update(['privacy_preferences' => ['share_reviews_publicly' => true]]);

        $this->getJson("/api/v1/reviews/products/{$product->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.reviews.data.0.user.name', 'Dara Sok')
            ->assertJsonPath('data.reviews.data.0.user.avatar', 'https://example.com/dara.jpg');
    }
}
