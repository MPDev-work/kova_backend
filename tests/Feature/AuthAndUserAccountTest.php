<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

class AuthAndUserAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_unauthenticated_requests_return_standardized_401_json(): void
    {
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertStatus(401)
            ->assertJson([
                'success' => false,
                'message' => 'Unauthenticated.',
            ]);
    }

    public function test_invalid_login_credentials_and_suspended_login_are_rejected(): void
    {
        $activeUser = User::factory()->create([
            'email' => 'active@kovaglobal.com',
            'password' => Hash::make('Password@123'),
            'status' => 'active',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $activeUser->email,
            'password' => 'WrongPassword!',
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        $suspended = User::factory()->create([
            'email' => 'suspended@kovaglobal.com',
            'password' => Hash::make('Password@123'),
            'status' => 'suspended',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $suspended->email,
            'password' => 'Password@123',
        ])->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_suspended_user_with_existing_token_is_blocked_on_authenticated_endpoints(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->roles()->attach(Role::where('slug', 'customer')->first()->id);
        $token = $user->createToken('test')->plainTextToken;

        // Suspend after token creation
        $user->update(['status' => 'suspended']);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/users/profile')
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/orders')
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/customer/addresses')
            ->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_google_auth_requires_verified_oauth_token_and_blocks_spoofing(): void
    {
        $admin = User::where('email', 'admin@kovaglobal.com')->first();

        // Attempting raw email/google_id spoofing without a token must fail validation (422)
        $this->postJson('/api/v1/auth/google', [
            'email' => $admin->email,
            'name' => 'Attacker',
            'google_id' => 'spoofed-id',
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        // Invalid Google token must return 401
        $provider = Mockery::mock('Laravel\Socialite\Two\GoogleProvider');
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('userFromToken')->with('invalid-google-token')->andThrow(new \RuntimeException('Invalid token'));
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->postJson('/api/v1/auth/google', [
            'token' => 'invalid-google-token',
        ])->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_google_auth_succeeds_with_valid_socialite_token_and_blocks_suspended(): void
    {
        $socialUser = Mockery::mock(SocialiteUser::class);
        $socialUser->shouldReceive('getEmail')->andReturn('googleuser@example.com');
        $socialUser->shouldReceive('getId')->andReturn('google-uid-999');
        $socialUser->shouldReceive('getName')->andReturn('Google Customer');
        $socialUser->shouldReceive('getAvatar')->andReturn('https://example.com/avatar.jpg');

        $provider = Mockery::mock('Laravel\Socialite\Two\GoogleProvider');
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('userFromToken')->with('valid-google-token')->andReturn($socialUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $response = $this->postJson('/api/v1/auth/google', [
            'token' => 'valid-google-token',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'googleuser@example.com');

        $this->assertDatabaseHas('users', [
            'email' => 'googleuser@example.com',
            'google_id' => 'google-uid-999',
        ]);

        // Suspend user and verify subsequent Google login is blocked (403)
        User::where('email', 'googleuser@example.com')->update(['status' => 'suspended']);

        $this->postJson('/api/v1/auth/google', [
            'token' => 'valid-google-token',
        ])->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_forgot_and_reset_password_and_email_verification_work(): void
    {
        $user = User::factory()->create([
            'email' => 'resetme@example.com',
            'password' => Hash::make('OldPassword@123'),
            'email_verified_at' => null,
            'status' => 'active',
        ]);
        $oldToken = $user->createToken('old-device')->plainTextToken;

        // Forgot password
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $user->email,
        ])->assertStatus(200)
            ->assertJsonPath('success', true);

        // Create reset token and reset password
        $resetToken = Password::broker()->createToken($user);
        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $resetToken,
            'email' => $user->email,
            'password' => 'NewPassword@456',
            'password_confirmation' => 'NewPassword@456',
        ])->assertStatus(200)
            ->assertJsonPath('success', true);

        // Old tokens must be revoked
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $user->id,
        ]);

        // Login with new password succeeds
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'NewPassword@456',
        ])->assertStatus(200);

        $newToken = $login->json('data.token');

        // Resend email verification
        $this->withHeader('Authorization', 'Bearer '.$newToken)
            ->postJson('/api/v1/auth/email/verification-notification')
            ->assertStatus(200);

        // Verify email via signed URL
        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(30),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $this->withHeader('Authorization', 'Bearer '.$newToken)
            ->getJson($signedUrl)
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_user_profile_avatar_change_password_and_delete_account(): void
    {
        $user = User::factory()->create([
            'name' => 'Original Name',
            'password' => Hash::make('CurrentPass@123'),
            'status' => 'active',
        ]);
        $user->roles()->attach(Role::where('slug', 'customer')->first()->id);

        Sanctum::actingAs($user);

        // Get profile
        $this->getJson('/api/v1/users/profile')
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Original Name');

        // Update profile
        $this->putJson('/api/v1/users/profile', [
            'name' => 'Updated Name',
            'phone' => '012999111',
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'Updated Name');

        // Upload avatar
        $avatar = UploadedFile::fake()->create('avatar.jpg', 100, 'image/jpeg');
        $this->postJson('/api/v1/users/avatar', [
            'avatar' => $avatar,
        ])->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['avatar_url', 'media']]);

        // Change password with wrong current password -> 422
        $this->postJson('/api/v1/users/change-password', [
            'current_password' => 'WrongPass@123',
            'password' => 'NewPass@456',
            'password_confirmation' => 'NewPass@456',
        ])->assertStatus(422);

        // Change password with correct current password -> 200
        $this->postJson('/api/v1/users/change-password', [
            'current_password' => 'CurrentPass@123',
            'password' => 'NewPass@456',
            'password_confirmation' => 'NewPass@456',
        ])->assertStatus(200);

        $this->assertTrue(Hash::check('NewPass@456', $user->fresh()->password));

        // Delete account
        $this->deleteJson('/api/v1/users/delete-account')
            ->assertStatus(200);

        $this->assertSoftDeleted('users', ['id' => $user->id]);
    }
}
