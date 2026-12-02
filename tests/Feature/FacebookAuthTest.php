<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Config;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

class FacebookAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        Config::set('services.facebook', [
            'client_id' => 'test-fb-app-id',
            'client_secret' => 'test-fb-app-secret',
            'redirect' => 'http://localhost:8000/api/v1/auth/facebook/callback',
        ]);
        Config::set('services.frontend.url', 'http://localhost:5173');
    }

    public function test_facebook_redirect_returns_oauth_url_and_handles_missing_credentials(): void
    {
        $provider = Mockery::mock('Laravel\Socialite\Two\FacebookProvider');
        $provider->shouldReceive('stateless')->once()->andReturnSelf();
        $provider->shouldReceive('scopes')->with(['email', 'public_profile'])->once()->andReturnSelf();
        $provider->shouldReceive('redirect')->once()->andReturn(
            new RedirectResponse('https://www.facebook.com/v23.0/dialog/oauth?client_id=test-fb-app-id')
        );
        Socialite::shouldReceive('driver')->with('facebook')->once()->andReturn($provider);

        $this->getJson('/api/v1/auth/facebook/redirect?mode=json')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.url', 'https://www.facebook.com/v23.0/dialog/oauth?client_id=test-fb-app-id');

        Config::set('services.facebook.client_id', '');
        Config::set('services.facebook.client_secret', '');

        $this->getJson('/api/v1/auth/facebook/redirect?mode=json')
            ->assertStatus(503)
            ->assertJsonPath('success', false);
    }

    public function test_facebook_callback_handles_user_cancellation(): void
    {
        $response = $this->get('/api/v1/auth/facebook/callback?error=access_denied&error_reason=user_denied');

        $response->assertRedirect(
            'http://localhost:5173/login?facebook_error='.urlencode('Facebook sign-in was cancelled.')
        );
    }

    public function test_facebook_callback_creates_customer_and_redirects_with_token_and_provider(): void
    {
        $socialUser = Mockery::mock(SocialiteUser::class);
        $socialUser->shouldReceive('getId')->andReturn('fb-uid-12345');
        $socialUser->shouldReceive('getEmail')->andReturn('fbuser@example.com');
        $socialUser->shouldReceive('getName')->andReturn('Facebook Customer');
        $socialUser->shouldReceive('getAvatar')->andReturn('https://graph.facebook.com/fb-uid-12345/picture');

        $provider = Mockery::mock('Laravel\Socialite\Two\FacebookProvider');
        $provider->shouldReceive('stateless')->once()->andReturnSelf();
        $provider->shouldReceive('fields')->with(['name', 'email', 'picture.width(500)'])->once()->andReturnSelf();
        $provider->shouldReceive('user')->once()->andReturn($socialUser);
        Socialite::shouldReceive('driver')->with('facebook')->once()->andReturn($provider);

        $response = $this->get('/api/v1/auth/facebook/callback?code=sample-auth-code');

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('http://localhost:5173/?auth_token=', $location);
        $this->assertStringContainsString('&auth_provider=facebook', $location);

        $this->assertDatabaseHas('users', [
            'email' => 'fbuser@example.com',
            'facebook_id' => 'fb-uid-12345',
            'status' => 'active',
        ]);

        $user = User::where('facebook_id', 'fb-uid-12345')->first();
        $this->assertNotNull($user);
        $this->assertTrue($user->roles()->where('slug', 'customer')->exists());
    }

    public function test_facebook_auth_token_endpoint_validates_rejects_invalid_and_blocks_suspended(): void
    {
        $this->postJson('/api/v1/auth/facebook', [
            'email' => 'spoof@example.com',
            'facebook_id' => 'spoofed-id',
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        $invalidProvider = Mockery::mock('Laravel\Socialite\Two\FacebookProvider');
        $invalidProvider->shouldReceive('stateless')->once()->andReturnSelf();
        $invalidProvider->shouldReceive('fields')->with(['name', 'email', 'picture.width(500)'])->once()->andReturnSelf();
        $invalidProvider->shouldReceive('userFromToken')->with('bad-fb-token')->once()->andThrow(new \RuntimeException('Invalid OAuth access token'));
        Socialite::shouldReceive('driver')->with('facebook')->once()->andReturn($invalidProvider);

        $this->postJson('/api/v1/auth/facebook', [
            'token' => 'bad-fb-token',
        ])->assertStatus(401)
            ->assertJsonPath('success', false);

        $socialUser = Mockery::mock(SocialiteUser::class);
        $socialUser->shouldReceive('getId')->andReturn('fb-uid-999');
        $socialUser->shouldReceive('getEmail')->andReturn('linked@example.com');
        $socialUser->shouldReceive('getName')->andReturn('Linked User');
        $socialUser->shouldReceive('getAvatar')->andReturn('https://example.com/fb-avatar.jpg');

        $existingUser = User::factory()->create([
            'email' => 'linked@example.com',
            'facebook_id' => null,
            'status' => 'active',
        ]);
        $customerRole = Role::where('slug', 'customer')->first();
        if ($customerRole) {
            $existingUser->roles()->attach($customerRole->id);
        }

        $validProvider = Mockery::mock('Laravel\Socialite\Two\FacebookProvider');
        $validProvider->shouldReceive('stateless')->twice()->andReturnSelf();
        $validProvider->shouldReceive('fields')->with(['name', 'email', 'picture.width(500)'])->twice()->andReturnSelf();
        $validProvider->shouldReceive('userFromToken')->with('valid-fb-token')->twice()->andReturn($socialUser);
        Socialite::shouldReceive('driver')->with('facebook')->twice()->andReturn($validProvider);

        $this->postJson('/api/v1/auth/facebook', [
            'token' => 'valid-fb-token',
        ])->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'linked@example.com');

        $this->assertDatabaseHas('users', [
            'id' => $existingUser->id,
            'facebook_id' => 'fb-uid-999',
            'status' => 'active',
        ]);

        $existingUser->update(['status' => 'suspended']);

        $this->postJson('/api/v1/auth/facebook', [
            'token' => 'valid-fb-token',
        ])->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_facebook_auth_allows_account_without_email_and_exposes_settings_flag(): void
    {
        $socialUser = Mockery::mock(SocialiteUser::class);
        $socialUser->shouldReceive('getId')->andReturn('fb-no-email-1');
        $socialUser->shouldReceive('getEmail')->andReturn(null);
        $socialUser->shouldReceive('getName')->andReturn('No Email User');
        $socialUser->shouldReceive('getAvatar')->andReturn(null);

        $provider = Mockery::mock('Laravel\Socialite\Two\FacebookProvider');
        $provider->shouldReceive('stateless')->twice()->andReturnSelf();
        $provider->shouldReceive('fields')->with(['name', 'email', 'picture.width(500)'])->twice()->andReturnSelf();
        $provider->shouldReceive('userFromToken')->with('no-email-token')->twice()->andReturn($socialUser);
        Socialite::shouldReceive('driver')->with('facebook')->twice()->andReturn($provider);

        $firstResponse = $this->postJson('/api/v1/auth/facebook', [
            'token' => 'no-email-token',
        ]);

        $firstResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.name', 'No Email User')
            ->assertJsonPath('data.user.email', null);

        $this->assertDatabaseHas('users', [
            'facebook_id' => 'fb-no-email-1',
            'email' => null,
            'status' => 'active',
        ]);

        // Repeat login with same Facebook ID reuses existing user without duplicating
        $secondResponse = $this->postJson('/api/v1/auth/facebook', [
            'token' => 'no-email-token',
        ]);
        $secondResponse->assertStatus(200)
            ->assertJsonPath('data.user.id', $firstResponse->json('data.user.id'));

        $this->assertSame(1, User::where('facebook_id', 'fb-no-email-1')->count());

        $this->getJson('/api/v1/settings')
            ->assertStatus(200)
            ->assertJsonPath('data.services.facebook_oauth_enabled', true);
    }
}
