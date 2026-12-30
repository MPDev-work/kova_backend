<?php

namespace Tests\Feature;

use App\Mail\LoginVerificationCodeMail;
use App\Models\Role;
use App\Models\User;
use App\Services\Notification\SmsOtpService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

class ProductionAuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function createCustomer(array $overrides = []): User
    {
        $uniquePhone = '+85512'.fake()->unique()->numerify('######');
        $user = User::factory()->create(array_merge([
            'status' => 'active',
            'password' => Hash::make('Password123!'),
            'phone' => $uniquePhone,
            'phone_e164' => $uniquePhone,
        ], $overrides));
        $user->roles()->attach(Role::where('slug', 'customer')->firstOrFail()->id);

        return $user->fresh(['roles']);
    }

    private function insertVerificationCode(User $user, string $channel, string $target, string $plainCode = '123456'): int
    {
        return DB::table('user_verification_codes')->insertGetId([
            'user_id' => $user->id,
            'channel' => $channel,
            'target' => $target,
            'code_hash' => Hash::make($plainCode),
            'attempts' => 0,
            'locked_until' => null,
            'expires_at' => now()->addMinutes(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_db_backed_5_attempt_lockout_across_all_user_verification_code_flows(): void
    {
        $lockoutMsg = "You've tried too many times. Please request a new verification code.";

        // 1. confirmVerificationCode (/api/v1/users/verify/confirm)
        $user1 = $this->createCustomer(['email_verified_at' => null]);
        Sanctum::actingAs($user1);
        $verifyId = $this->insertVerificationCode($user1, 'email', $user1->email, '111111');
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/users/verify/confirm', [
                'channel' => 'email',
                'code' => '999999',
            ])->assertStatus(422);

            $this->assertSame($i, (int) DB::table('user_verification_codes')->where('id', $verifyId)->value('attempts'));
        }
        $this->postJson('/api/v1/users/verify/confirm', [
            'channel' => 'email',
            'code' => '999999',
        ])->assertStatus(429)
            ->assertJsonPath('message', $lockoutMsg);

        $verifyRow = DB::table('user_verification_codes')->where('id', $verifyId)->first();
        $this->assertSame(5, (int) $verifyRow->attempts);
        $this->assertNotNull($verifyRow->locked_until);

        // Even the right code is now locked out with 429
        $this->postJson('/api/v1/users/verify/confirm', [
            'channel' => 'email',
            'code' => '111111',
        ])->assertStatus(429)
            ->assertJsonPath('message', $lockoutMsg);

        // 2. confirmContactChangeCode (/api/v1/users/contact/change/confirm)
        $user2 = $this->createCustomer();
        Sanctum::actingAs($user2);
        $changeId = $this->insertVerificationCode($user2, 'change_email', 'newmail@example.com', '222222');
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/users/contact/change/confirm', [
                'channel' => 'email',
                'code' => '999999',
            ])->assertStatus(422);
        }
        $this->postJson('/api/v1/users/contact/change/confirm', [
            'channel' => 'email',
            'code' => '999999',
        ])->assertStatus(429)
            ->assertJsonPath('message', $lockoutMsg);
        $this->assertNotNull(DB::table('user_verification_codes')->where('id', $changeId)->value('locked_until'));
        $this->postJson('/api/v1/users/contact/change/confirm', [
            'channel' => 'email',
            'code' => '222222',
        ])->assertStatus(429)
            ->assertJsonPath('message', $lockoutMsg);

        // 3. deactivateAccount (/api/v1/users/deactivate)
        $user3 = $this->createCustomer();
        Sanctum::actingAs($user3);
        $deactivateId = $this->insertVerificationCode($user3, 'act_deactivate', $user3->email, '333333');
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/users/deactivate', [
                'code' => '999999',
            ])->assertStatus(422);
        }
        $this->postJson('/api/v1/users/deactivate', [
            'code' => '999999',
        ])->assertStatus(429)
            ->assertJsonPath('message', $lockoutMsg);
        $this->assertNotNull(DB::table('user_verification_codes')->where('id', $deactivateId)->value('locked_until'));
        $this->postJson('/api/v1/users/deactivate', [
            'code' => '333333',
        ])->assertStatus(429)
            ->assertJsonPath('message', $lockoutMsg);
        $this->assertSame('active', $user3->fresh()->status);

        // 4. deleteAccount (/api/v1/users/delete-account)
        $user4 = $this->createCustomer();
        Sanctum::actingAs($user4);
        $deleteId = $this->insertVerificationCode($user4, 'act_delete', $user4->email, '444444');
        for ($i = 1; $i <= 4; $i++) {
            $this->deleteJson('/api/v1/users/delete-account', [
                'code' => '999999',
            ])->assertStatus(422);
        }
        $this->deleteJson('/api/v1/users/delete-account', [
            'code' => '999999',
        ])->assertStatus(429)
            ->assertJsonPath('message', $lockoutMsg);
        $this->assertNotNull(DB::table('user_verification_codes')->where('id', $deleteId)->value('locked_until'));
        $this->deleteJson('/api/v1/users/delete-account', [
            'code' => '444444',
        ])->assertStatus(429)
            ->assertJsonPath('message', $lockoutMsg);
        $this->assertSame('active', $user4->fresh()->status);
    }

    public function test_resend_login_otp_enforces_cooldown_preserves_attempts_and_locks_out_at_5(): void
    {
        Mail::fake();

        $user = $this->createCustomer();
        $challengeToken = Str::random(64);

        $challengeId = DB::table('login_challenges')->insertGetId([
            'user_id' => $user->id,
            'challenge_token' => $challengeToken,
            'channel' => 'email',
            'target' => $user->email,
            'code_hash' => Hash::make('123456'),
            'attempts' => 3,
            'expires_at' => now()->addMinutes(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // First resend succeeds and MUST preserve attempts = 3 (not reset to 0)
        $this->postJson('/api/v1/auth/login/resend', [
            'challenge_token' => $challengeToken,
        ])->assertOk();

        $this->assertSame(3, (int) DB::table('login_challenges')->where('id', $challengeId)->value('attempts'));

        // Immediate second resend hits 60s cooldown -> 429
        $this->postJson('/api/v1/auth/login/resend', [
            'challenge_token' => $challengeToken,
        ])->assertStatus(429);

        // Clear cooldown key and verify attempts >= 5 locks out and deletes challenge
        Cache::forget("login_otp_resend_cooldown:{$challengeToken}");
        DB::table('login_challenges')->where('id', $challengeId)->update(['attempts' => 5]);

        $this->postJson('/api/v1/auth/login/resend', [
            'challenge_token' => $challengeToken,
        ])->assertStatus(429);

        $this->assertDatabaseMissing('login_challenges', ['id' => $challengeId]);
    }

    public function test_oauth_callback_exchange_code_mode_and_security_headers(): void
    {
        Config::set('services.frontend.url', 'http://localhost:5173');
        Config::set('services.google', [
            'client_id' => 'test-google-id',
            'client_secret' => 'test-google-secret',
            'redirect' => 'http://localhost:8000/api/v1/auth/google/callback',
        ]);
        Config::set('services.facebook', [
            'client_id' => 'test-fb-id',
            'client_secret' => 'test-fb-secret',
            'redirect' => 'http://localhost:8000/api/v1/auth/facebook/callback',
        ]);

        $mockGoogleUser = function (string $id, string $email): SocialiteUser {
            $u = Mockery::mock(SocialiteUser::class);
            $u->shouldReceive('getId')->andReturn($id);
            $u->shouldReceive('getEmail')->andReturn($email);
            $u->shouldReceive('getName')->andReturn('OAuth User');
            $u->shouldReceive('getAvatar')->andReturn('https://example.com/avatar.jpg');

            return $u;
        };

        // 1. Default mode (oauth_use_exchange_code = false): keeps ?auth_token= and sets Referrer-Policy: no-referrer
        Config::set('auth.oauth_use_exchange_code', false);
        $googleProviderDefault = Mockery::mock('Laravel\Socialite\Two\GoogleProvider');
        $googleProviderDefault->shouldReceive('stateless')->once()->andReturnSelf();
        $googleProviderDefault->shouldReceive('user')->once()->andReturn($mockGoogleUser('g-101', 'gdefault@example.com'));
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($googleProviderDefault);

        $defaultResp = $this->get('/api/v1/auth/google/callback?code=sample');
        $defaultResp->assertRedirect();
        $defaultResp->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $defaultResp->headers->get('Cache-Control'));
        $this->assertStringContainsString('?auth_token=', (string) $defaultResp->headers->get('Location'));

        // 2. Exchange code mode (oauth_use_exchange_code = true): redirects with ?oauth_code= and single-use exchange works once
        Config::set('auth.oauth_use_exchange_code', true);
        $googleProviderCode = Mockery::mock('Laravel\Socialite\Two\GoogleProvider');
        $googleProviderCode->shouldReceive('stateless')->once()->andReturnSelf();
        $googleProviderCode->shouldReceive('user')->once()->andReturn($mockGoogleUser('g-102', 'gexchange@example.com'));
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($googleProviderCode);

        $codeResp = $this->get('/api/v1/auth/google/callback?code=sample2');
        $codeResp->assertRedirect();
        $codeResp->assertHeader('Referrer-Policy', 'no-referrer');
        $location = (string) $codeResp->headers->get('Location');
        $this->assertStringContainsString('?oauth_code=', $location);
        $this->assertStringNotContainsString('auth_token=', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $oauthCode = $query['oauth_code'] ?? '';
        $this->assertNotEmpty($oauthCode);

        // First exchange succeeds
        $exchangeResp = $this->postJson('/api/v1/auth/oauth/exchange', [
            'code' => $oauthCode,
        ])->assertOk()
            ->assertJsonStructure(['data' => ['user', 'token', 'provider']])
            ->assertJsonPath('data.provider', 'google')
            ->assertJsonPath('data.user.email', 'gexchange@example.com');

        $this->assertNotEmpty($exchangeResp->json('data.token'));

        // Replay of the same single-use code is rejected with 422
        $this->postJson('/api/v1/auth/oauth/exchange', [
            'code' => $oauthCode,
        ])->assertStatus(422);

        // Facebook callback error also sets Referrer-Policy: no-referrer
        $fbErrorResp = $this->get('/api/v1/auth/facebook/callback?error=access_denied&error_reason=user_denied');
        $fbErrorResp->assertRedirect();
        $fbErrorResp->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_sanctum_expiration_is_finite_and_change_password_revokes_other_tokens(): void
    {
        $sanctumConfig = require base_path('config/sanctum.php');
        $this->assertIsInt($sanctumConfig['expiration']);
        $this->assertSame(10080, $sanctumConfig['expiration']);

        $user = $this->createCustomer();
        $stolenToken = $user->createToken('stolen-device');
        $currentToken = $user->createToken('current-device');

        $this->withHeader('Authorization', 'Bearer '.$currentToken->plainTextToken)
            ->postJson('/api/v1/users/change-password', [
                'current_password' => 'Password123!',
                'password' => 'NewStrongPass123!',
                'password_confirmation' => 'NewStrongPass123!',
            ])->assertOk();

        $this->assertNull(PersonalAccessToken::find($stolenToken->accessToken->id));
        $this->assertNotNull(PersonalAccessToken::find($currentToken->accessToken->id));

        // Current token still works while stolen token is rejected
        $this->withHeader('Authorization', 'Bearer '.$currentToken->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$stolenToken->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }

    public function test_admin_cannot_self_deactivate_self_delete_or_self_demote(): void
    {
        $admin = User::where('email', 'admin@kovaglobal.com')->firstOrFail();
        $this->insertVerificationCode($admin, 'act_deactivate', $admin->email, '123456');
        $this->insertVerificationCode($admin, 'act_delete', $admin->email, '123456');

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/users/deactivate', [
            'code' => '123456',
        ])->assertStatus(403);

        $this->deleteJson('/api/v1/users/delete-account', [
            'code' => '123456',
        ])->assertStatus(403);

        $this->putJson("/api/v1/admin/users/{$admin->id}/roles", [
            'roles' => ['customer'],
        ])->assertStatus(403);

        $this->assertSame('active', $admin->fresh()->status);
        $this->assertTrue($admin->fresh()->isAdmin());
    }

    public function test_sms_and_oauth_errors_do_not_leak_env_paths_or_env_key_names(): void
    {
        Config::set('services.google.client_id', '');
        Config::set('services.google.client_secret', '');
        Config::set('services.facebook.client_id', '');
        Config::set('services.facebook.client_secret', '');

        $googleJson = $this->getJson('/api/v1/auth/google/redirect?mode=json')->assertStatus(503);
        $fbJson = $this->getJson('/api/v1/auth/facebook/redirect?mode=json')->assertStatus(503);

        foreach ([$googleJson->getContent(), $fbJson->getContent()] as $body) {
            $this->assertStringNotContainsString('.env', $body);
            $this->assertStringNotContainsString('backend/', $body);
            $this->assertStringNotContainsString('GOOGLE_CLIENT_', $body);
            $this->assertStringNotContainsString('FACEBOOK_CLIENT_', $body);
        }

        $smsService = app(SmsOtpService::class);
        foreach (['', 'plasgate', 'twilio', 'vonage'] as $driver) {
            Config::set('services.sms.driver', $driver);
            Config::set('services.sms.plasgate.private_key', '');
            Config::set('services.sms.plasgate.secret', '');
            Config::set('services.sms.twilio.sid', '');
            Config::set('services.sms.twilio.token', '');
            Config::set('services.sms.twilio.from', '');
            Config::set('services.sms.vonage.api_key', '');
            Config::set('services.sms.vonage.api_secret', '');

            $res = $smsService->sendOtp('+85512345678', '123456');
            $this->assertFalse($res['sent']);
            $err = (string) ($res['error'] ?? '');

            $this->assertStringNotContainsString('.env', $err);
            $this->assertStringNotContainsString('backend/', $err);
            $this->assertStringNotContainsString('SMS_DRIVER', $err);
            $this->assertStringNotContainsString('PLASGATE_', $err);
            $this->assertStringNotContainsString('TWILIO_', $err);
            $this->assertStringNotContainsString('VONAGE_', $err);
        }
    }

    public function test_cors_excludes_localhost_origins_in_production_environment(): void
    {
        $origAppEnv = getenv('APP_ENV');
        $origFrontend = getenv('FRONTEND_URL');
        $origIntro = getenv('INTRO_URL');

        $origEnvArr = [
            'APP_ENV' => $_ENV['APP_ENV'] ?? null,
            'FRONTEND_URL' => $_ENV['FRONTEND_URL'] ?? null,
            'INTRO_URL' => $_ENV['INTRO_URL'] ?? null,
        ];
        $origServerArr = [
            'APP_ENV' => $_SERVER['APP_ENV'] ?? null,
            'FRONTEND_URL' => $_SERVER['FRONTEND_URL'] ?? null,
            'INTRO_URL' => $_SERVER['INTRO_URL'] ?? null,
        ];

        $setEnv = static function (string $key, ?string $value): void {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        };

        try {
            $setEnv('APP_ENV', 'production');
            $setEnv('FRONTEND_URL', 'https://kovashops.store');
            $setEnv('INTRO_URL', 'https://intro.kovashops.store');

            $prodCors = require base_path('config/cors.php');
            $this->assertNotContains('http://localhost:5173', $prodCors['allowed_origins']);
            $this->assertNotContains('http://127.0.0.1:5173', $prodCors['allowed_origins']);
            $this->assertNotContains('http://localhost:5174', $prodCors['allowed_origins']);
            $this->assertNotContains('http://127.0.0.1:5174', $prodCors['allowed_origins']);
            $this->assertContains('https://kovashops.store', $prodCors['allowed_origins']);

            $setEnv('APP_ENV', 'local');
            $localCors = require base_path('config/cors.php');
            $this->assertContains('http://localhost:5173', $localCors['allowed_origins']);
            $this->assertContains('http://127.0.0.1:5173', $localCors['allowed_origins']);
        } finally {
            $setEnv('APP_ENV', $origAppEnv === false ? null : $origAppEnv);
            $setEnv('FRONTEND_URL', $origFrontend === false ? null : $origFrontend);
            $setEnv('INTRO_URL', $origIntro === false ? null : $origIntro);

            foreach ($origEnvArr as $k => $v) {
                if ($v === null) {
                    unset($_ENV[$k]);
                } else {
                    $_ENV[$k] = $v;
                }
            }
            foreach ($origServerArr as $k => $v) {
                if ($v === null) {
                    unset($_SERVER[$k]);
                } else {
                    $_SERVER[$k] = $v;
                }
            }
        }
    }

    public function test_password_login_locks_out_after_5_failed_attempts_and_unlocks_on_expiry_or_reset(): void
    {
        Config::set('auth.login_otp_enabled', false);
        Config::set('auth.login_max_attempts', 5);
        Config::set('auth.login_lockout_seconds', 300);

        $user = $this->createCustomer([
            'email' => 'lockout-user@example.com',
            'password' => Hash::make('CorrectPass123!'),
        ]);
        $otherUser = $this->createCustomer([
            'email' => 'other-user@example.com',
            'password' => Hash::make('OtherPass123!'),
        ]);

        // Attempts 1-4 fail with 422 and decrement attempts_remaining
        foreach ([4, 3, 2, 1] as $expectedRemaining) {
            $res = $this->postJson('/api/v1/auth/login', [
                'identifier' => $user->email,
                'password' => 'WrongPassword!',
            ]);

            $res->assertStatus(422)
                ->assertJsonPath('success', false)
                ->assertJsonPath('data.locked', false)
                ->assertJsonPath('data.max_attempts', 5)
                ->assertJsonPath('data.attempts_remaining', $expectedRemaining);
        }

        // 5th failed attempt immediately locks out with 429
        $lockRes = $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => 'WrongPassword!',
        ]);

        $lockRes->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.locked', true)
            ->assertJsonPath('data.reason', 'too_many_login_attempts')
            ->assertJsonPath('data.max_attempts', 5)
            ->assertJsonPath('data.attempts_remaining', 0);

        $this->assertGreaterThan(0, (int) $lockRes->json('data.retry_after'));
        $this->assertNotEmpty($lockRes->json('data.locked_until'));

        // 6th attempt even with the correct password is blocked while locked
        $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => 'CorrectPass123!',
        ])->assertStatus(429)
            ->assertJsonPath('data.locked', true);

        // A different user from the same IP is unaffected
        $this->postJson('/api/v1/auth/login', [
            'identifier' => $otherUser->email,
            'password' => 'OtherPass123!',
        ])->assertOk()
            ->assertJsonPath('success', true);

        // After lockout window expires, correct password succeeds and resets failed counter
        $this->travel((int) config('auth.login_lockout_seconds') + 1)->seconds();

        $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => 'CorrectPass123!',
        ])->assertOk()
            ->assertJsonPath('success', true);

        // Counter was cleared on success: a new wrong attempt starts fresh at 4 remaining
        $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => 'WrongAgain!',
        ])->assertStatus(422)
            ->assertJsonPath('data.attempts_remaining', 4);
    }

    public function test_deactivated_account_login_always_sends_otp_even_when_login_otp_is_disabled(): void
    {
        Config::set('auth.login_otp_enabled', false);
        Mail::fake();

        $user = $this->createCustomer([
            'email' => 'reactivate-me@example.com',
            'password' => Hash::make('CorrectPass123!'),
            'status' => 'deactivated',
            'deactivated_at' => now()->subDay(),
        ]);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => 'CorrectPass123!',
        ]);

        $loginRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.requires_verification', true)
            ->assertJsonPath('data.channel', 'email');

        $challengeToken = (string) $loginRes->json('data.challenge_token');
        $this->assertNotEmpty($challengeToken);
        $this->assertSame('deactivated', $user->fresh()->status);

        $sentCode = null;
        Mail::assertSent(LoginVerificationCodeMail::class, function (LoginVerificationCodeMail $mail) use ($user, &$sentCode) {
            if ($mail->hasTo($user->email)) {
                $sentCode = $mail->code;

                return true;
            }

            return false;
        });

        $this->assertNotNull($sentCode);

        $verifyRes = $this->postJson('/api/v1/auth/login/verify', [
            'challenge_token' => $challengeToken,
            'code' => $sentCode,
        ]);

        $verifyRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Welcome back! Your account has been reactivated.');

        $this->assertNotEmpty($verifyRes->json('data.token'));
        $this->assertSame('active', $user->fresh()->status);
        $this->assertNull($user->fresh()->deactivated_at);
    }
}
