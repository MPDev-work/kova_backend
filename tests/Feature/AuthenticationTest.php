<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_customer_can_register_successfully(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'John Customer',
            'email' => 'john@example.com',
            'phone' => '012345678',
            'password' => 'Password@123',
            'password_confirmation' => 'Password@123',
            'role' => 'customer',
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'data' => [
                    'user' => [
                        'name' => 'John Customer',
                        'email' => 'john@example.com',
                    ],
                ],
            ]);

        $this->assertDatabaseHas('users', ['email' => 'john@example.com']);
        $user = User::where('email', 'john@example.com')->first();
        $this->assertTrue($user->isCustomer());
    }

    public function test_store_owner_registration_creates_pending_store_and_application(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Alice Merchant',
            'email' => 'alice@merchant.com',
            'phone' => '098765432',
            'password' => 'Password@123',
            'password_confirmation' => 'Password@123',
            'role' => 'store_owner',
            'store_name' => 'Alice Organic Store',
            'store_description' => 'Organic fresh foods and drinks in Phnom Penh',
            'store_address' => 'Street 214, Phnom Penh',
        ]);

        $response->assertStatus(201);
        $user = User::where('email', 'alice@merchant.com')->first();

        $this->assertNotNull($user);
        $this->assertTrue($user->isStoreOwner());
        $this->assertDatabaseHas('store_applications', [
            'user_id' => $user->id,
            'store_name' => 'Alice Organic Store',
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('stores', [
            'user_id' => $user->id,
            'name' => 'Alice Organic Store',
            'status' => 'pending',
        ]);
    }

    public function test_user_can_login_and_logout(): void
    {
        $user = User::factory()->create([
            'email' => 'testuser@kovaglobal.com',
            'password' => 'SecretPassword@123',
            'status' => 'active',
        ]);

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'testuser@kovaglobal.com',
            'password' => 'SecretPassword@123',
        ]);

        $loginResponse->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => ['user', 'token'],
            ]);

        $token = $loginResponse->json('data.token');

        // Access authenticated endpoint
        $meResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me');

        $meResponse->assertStatus(200)
            ->assertJsonPath('data.email', 'testuser@kovaglobal.com');

        // Logout
        $logoutResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/logout');

        $logoutResponse->assertStatus(200);

        // Token should now be invalid
        app('auth')->forgetGuards();
        $afterLogout = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me');

        $afterLogout->assertStatus(401);
    }
}
