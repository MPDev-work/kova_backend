<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AddressAndOrderDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(['slug' => $roleName], ['name' => ucfirst($roleName)]);
        $user = User::factory()->create(['status' => 'active']);
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_unused_tables_and_columns_are_dropped(): void
    {
        $this->assertFalse(Schema::hasTable('shipping_zones'));
        $this->assertFalse(Schema::hasTable('store_members'));
        $this->assertFalse(Schema::hasTable('store_settings'));

        $this->assertFalse(Schema::hasColumn('disputes', 'store_statement'));
        $this->assertFalse(Schema::hasColumn('payouts', 'processed_by'));
        $this->assertFalse(Schema::hasColumn('refunds', 'store_response'));
        $this->assertFalse(Schema::hasColumn('store_applications', 'store_banner'));
        $this->assertFalse(Schema::hasColumn('stores', 'operating_hours'));
        $this->assertFalse(Schema::hasColumn('shipping_rates', 'district'));
        $this->assertFalse(Schema::hasColumn('shipping_rates', 'commune'));
        $this->assertFalse(Schema::hasColumn('shipping_rates', 'postal_code'));

        $this->assertTrue(Schema::hasColumn('addresses', 'shipping_method_id'));
    }

    public function test_shipping_methods_endpoint_returns_active_platform_methods(): void
    {
        $activeMethod = ShippingMethod::create([
            'store_id' => null,
            'name' => 'J&T Express',
            'calculation_type' => 'fixed',
            'base_cost' => 1.50,
            'estimated_delivery_days' => '1-2 days',
            'is_active' => true,
        ]);
        ShippingRate::create([
            'shipping_method_id' => $activeMethod->id,
            'province' => 'Siem Reap',
            'rate' => 2.50,
            'is_active' => true,
        ]);
        ShippingMethod::create([
            'store_id' => null,
            'name' => 'Disabled Carrier',
            'calculation_type' => 'fixed',
            'base_cost' => 5.00,
            'is_active' => false,
        ]);

        $response = $this->getJson('/api/v1/shipping/methods');
        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $activeMethod->id)
            ->assertJsonPath('data.0.name', 'J&T Express')
            ->assertJsonPath('data.0.rates.0.province', 'Siem Reap');
    }

    public function test_address_requires_and_persists_delivery_method_when_methods_exist(): void
    {
        $customer = $this->createUserWithRole('customer');
        $methodA = ShippingMethod::create([
            'store_id' => null,
            'name' => 'J&T Express',
            'calculation_type' => 'fixed',
            'base_cost' => 1.50,
            'is_active' => true,
        ]);
        $methodB = ShippingMethod::create([
            'store_id' => null,
            'name' => 'Virak Buntham',
            'calculation_type' => 'fixed',
            'base_cost' => 2.00,
            'is_active' => true,
        ]);

        $missing = $this->actingAs($customer, 'sanctum')->postJson('/api/v1/customer/addresses', [
            'full_name' => 'Sok Dara',
            'phone' => '012345678',
            'province' => 'Phnom Penh',
            'address_line_1' => 'Street 271, House 10',
        ]);
        $missing->assertStatus(422)->assertJsonValidationErrors(['shipping_method_id']);

        $created = $this->actingAs($customer, 'sanctum')->postJson('/api/v1/customer/addresses', [
            'full_name' => 'Sok Dara',
            'phone' => '012345678',
            'province' => 'Phnom Penh',
            'address_line_1' => 'Street 271, House 10',
            'shipping_method_id' => $methodA->id,
            'is_default' => true,
        ]);
        $created->assertCreated()
            ->assertJsonPath('data.shipping_method_id', $methodA->id)
            ->assertJsonPath('data.shipping_method.name', 'J&T Express');

        $addressId = $created->json('data.id');

        $updated = $this->actingAs($customer, 'sanctum')->putJson("/api/v1/customer/addresses/{$addressId}", [
            'full_name' => 'Sok Dara',
            'phone' => '012345678',
            'province' => 'Phnom Penh',
            'address_line_1' => 'Street 271, House 10',
            'shipping_method_id' => $methodB->id,
            'is_default' => true,
        ]);
        $updated->assertOk()
            ->assertJsonPath('data.shipping_method_id', $methodB->id)
            ->assertJsonPath('data.shipping_method.name', 'Virak Buntham');

        $this->assertDatabaseHas('addresses', [
            'id' => $addressId,
            'shipping_method_id' => $methodB->id,
        ]);
    }

    public function test_checkout_applies_single_shipping_method_id_across_multiple_stores(): void
    {
        $customer = $this->createUserWithRole('customer');
        $ownerA = $this->createUserWithRole('store_owner');
        $ownerB = $this->createUserWithRole('store_owner');
        $category = Category::create(['name' => 'Tech', 'slug' => 'tech', 'is_active' => true]);

        $storeA = Store::create([
            'user_id' => $ownerA->id,
            'name' => 'Store A',
            'slug' => 'store-a',
            'status' => 'approved',
        ]);
        $storeB = Store::create([
            'user_id' => $ownerB->id,
            'name' => 'Store B',
            'slug' => 'store-b',
            'status' => 'approved',
        ]);

        $productA = Product::create([
            'store_id' => $storeA->id,
            'category_id' => $category->id,
            'name' => 'Item A',
            'slug' => 'item-a',
            'sku' => 'ITEM-A-1',
            'regular_price' => 10.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);
        $productB = Product::create([
            'store_id' => $storeB->id,
            'category_id' => $category->id,
            'name' => 'Item B',
            'slug' => 'item-b',
            'sku' => 'ITEM-B-1',
            'regular_price' => 20.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $method = ShippingMethod::create([
            'store_id' => null,
            'name' => 'VET Express',
            'calculation_type' => 'fixed',
            'base_cost' => 2.50,
            'is_active' => true,
        ]);

        $address = Address::create([
            'user_id' => $customer->id,
            'type' => 'shipping',
            'full_name' => 'Chan Dara',
            'phone' => '012345678',
            'address_line_1' => 'Monivong Blvd',
            'province' => 'Phnom Penh',
            'shipping_method_id' => $method->id,
            'is_default' => true,
        ]);

        $cart = Cart::create(['user_id' => $customer->id]);
        CartItem::create([
            'cart_id' => $cart->id,
            'store_id' => $storeA->id,
            'product_id' => $productA->id,
            'quantity' => 1,
        ]);
        CartItem::create([
            'cart_id' => $cart->id,
            'store_id' => $storeB->id,
            'product_id' => $productB->id,
            'quantity' => 1,
        ]);

        $res = $this->actingAs($customer, 'sanctum')->postJson('/api/v1/checkout', [
            'shipping_address' => [
                'full_name' => $address->full_name,
                'phone' => $address->phone,
                'address_line_1' => $address->address_line_1,
                'province' => $address->province,
            ],
            'payment_method' => 'cod',
            'shipping_method_id' => $method->id,
        ]);

        $res->assertCreated();
        $parentId = $res->json('data.order.id');
        $children = Order::where('parent_id', $parentId)->get();
        $this->assertCount(2, $children);
        foreach ($children as $child) {
            $this->assertSame('VET Express', $child->shipping_method_name);
            $this->assertEquals(2.50, (float) $child->shipping_amount);
        }
    }
}
