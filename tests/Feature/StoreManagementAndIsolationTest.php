<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StoreManagementAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_admin_can_approve_store_application(): void
    {
        $admin = User::where('email', 'admin@kovaglobal.com')->first();

        $applicant = User::factory()->create();
        $application = StoreApplication::create([
            'user_id' => $applicant->id,
            'store_name' => 'Kandal Electronics',
            'store_address' => 'National Road 21, Kandal',
            'phone' => '012999888',
            'email' => 'kandal@electronics.com',
            'status' => 'pending',
        ]);

        Store::create([
            'user_id' => $applicant->id,
            'name' => 'Kandal Electronics',
            'slug' => 'kandal-electronics',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($admin);

        $response = $this->postJson("/api/v1/admin/store-applications/{$application->id}/approve");

        $response->assertStatus(200);
        $this->assertDatabaseHas('store_applications', [
            'id' => $application->id,
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('stores', [
            'user_id' => $applicant->id,
            'status' => 'approved',
            'is_verified' => true,
        ]);

        $applicant->refresh();
        $this->assertTrue($applicant->isStoreOwner());
    }

    public function test_pending_store_owner_cannot_access_store_owner_dashboard(): void
    {
        $owner = User::factory()->create();
        $storeOwnerRole = Role::where('slug', 'store_owner')->first();
        $owner->roles()->attach($storeOwnerRole->id);
        $owner->refresh();

        Store::create([
            'user_id' => $owner->id,
            'name' => 'Pending Boutique',
            'slug' => 'pending-boutique',
            'status' => 'pending', // Not yet approved
        ]);

        Sanctum::actingAs($owner);

        $response = $this->getJson('/api/v1/store-owner/dashboard');
        // dump($response->json());

        $response->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('store_status', 'pending');
    }

    public function test_store_owner_cannot_access_or_modify_another_stores_product(): void
    {
        $category = Category::create([
            'name' => 'Gadgets',
            'slug' => 'gadgets',
        ]);

        // Store 1 (Owner 1)
        $owner1 = User::factory()->create();
        $owner1->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store1 = Store::create([
            'user_id' => $owner1->id,
            'name' => 'Store 1',
            'slug' => 'store-1',
            'status' => 'approved',
        ]);

        $product1 = Product::create([
            'store_id' => $store1->id,
            'category_id' => $category->id,
            'name' => 'Store 1 Drone',
            'slug' => 'store-1-drone',
            'sku' => 'DRONE-01',
            'regular_price' => 299.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        // Store 2 (Owner 2)
        $owner2 = User::factory()->create();
        $owner2->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $owner2->refresh();
        $store2 = Store::create([
            'user_id' => $owner2->id,
            'name' => 'Store 2',
            'slug' => 'store-2',
            'status' => 'approved',
        ]);

        // Owner 2 tries to access Owner 1's product via Store Product Controller
        Sanctum::actingAs($owner2);

        $showResponse = $this->getJson("/api/v1/store-owner/products/{$product1->id}");
        $showResponse->assertStatus(404);

        $updateResponse = $this->putJson("/api/v1/store-owner/products/{$product1->id}", [
            'name' => 'Hacked Product Name',
        ]);
        $updateResponse->assertStatus(404);

        $deleteResponse = $this->deleteJson("/api/v1/store-owner/products/{$product1->id}");
        $deleteResponse->assertStatus(404);

        // Assert product 1 remains untouched
        $this->assertDatabaseHas('products', [
            'id' => $product1->id,
            'name' => 'Store 1 Drone',
            'store_id' => $store1->id,
        ]);
    }
}
