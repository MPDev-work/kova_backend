<?php

namespace App\Http\Controllers\Api\v1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Mail\LoginVerificationCodeMail;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\User;
use App\Services\Auth\FacebookAuthService;
use App\Services\Auth\GoogleAuthService;
use App\Services\Notification\PhoneNumberService;
use App\Services\Notification\SmsOtpService;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;

class AuthController extends Controller
{
    public function __construct(
        protected TelegramNotificationService $notificationService,
        protected GoogleAuthService $googleAuthService,
        protected FacebookAuthService $facebookAuthService,
        protected PhoneNumberService $phoneNumberService,
        protected SmsOtpService $smsOtpService
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $targetRole = $validated['role'] ?? 'customer';

        $phoneService = app(PhoneNumberService::class);
        $rawPhone = isset($validated['phone']) ? trim((string) $validated['phone']) : null;
        $phoneE164 = $rawPhone ? $phoneService->normalize($rawPhone) : null;

        $user = DB::transaction(function () use ($validated, $targetRole, $rawPhone, $phoneE164) {
            $user = User::create([
                'name' => $validated['name'],
                'email' => strtolower($validated['email']),
                'phone' => $rawPhone ?: null,
                'phone_e164' => $phoneE164,
                'password' => Hash::make($validated['password']),
                'status' => 'active',
            ]);

            $initialRoleSlug = $targetRole === 'store_owner' ? 'customer' : $targetRole;
            $role = Role::where('slug', $initialRoleSlug)->first();
            if ($role) {
                $user->roles()->attach($role->id);
            }

            if ($targetRole === 'store_owner' && ! empty($validated['store_name'])) {
                $addressParts = array_values(array_filter([
                    trim((string) ($validated['commune'] ?? '')),
                    trim((string) ($validated['district'] ?? '')),
                    trim((string) ($validated['province'] ?? '')),
                ]));
                $resolvedAddress = $validated['store_address'] ?? (! empty($addressParts) ? implode(', ', $addressParts) : null);

                $application = StoreApplication::create([
                    'user_id' => $user->id,
                    'store_name' => $validated['store_name'],
                    'store_description' => $validated['store_description'] ?? null,
                    'store_address' => $resolvedAddress,
                    'province' => $validated['province'] ?? null,
                    'district' => $validated['district'] ?? null,
                    'commune' => $validated['commune'] ?? null,
                    'google_maps_url' => $validated['google_maps_url'] ?? null,
                    'phone' => $validated['phone'] ?? 'N/A',
                    'email' => $validated['email'],
                    'status' => 'pending',
                ]);

                Store::create([
                    'user_id' => $user->id,
                    'name' => $validated['store_name'],
                    'slug' => Str::slug($validated['store_name']).'-'.Str::random(4),
                    'description' => $validated['store_description'] ?? null,
                    'address' => $resolvedAddress,
                    'province' => $validated['province'] ?? null,
                    'district' => $validated['district'] ?? null,
                    'commune' => $validated['commune'] ?? null,
                    'google_maps_url' => $validated['google_maps_url'] ?? null,
                    'phone' => $validated['phone'] ?? null,
                    'email' => $validated['email'],
                    'status' => 'pending',
                ]);

                $this->notificationService->notifyAdminNewStoreApplication($application);
            }

            AuditLog::log('user_registered', User::class, $user->id, null, null, ['email' => $user->email], $user->id);

            return $user;
        });

        $user->timestamps = false;
        $user->forceFill(['last_active_at' => now()])->save();
        $user->timestamps = true;

        $user->load(['roles', 'store']);
        $token = $user->createToken($validated['device_name'] ?? 'auth-token')->plainTextToken;

        return $this->createdResponse([
            'user' => $this->formatUser($user),
            'token' => $token,
        ], 'Registration successful.');
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $identifier = trim((string) ($validated['identifier'] ?? $validated['email'] ?? ''));

        if ($identifier === '') {
            return $this->errorResponse('Please enter your email address or phone number.', [
                'identifier' => ['An email address or phone number is required.'],
            ], 422);
        }

        $maxAttempts = max(1, (int) config('auth.login_max_attempts', 5));
        $lockoutSeconds = max(30, (int) config('auth.login_lockout_seconds', 300));
        $accountMaxAttempts = $maxAttempts * 2;
        $accountLockoutSeconds = $lockoutSeconds * 3;
        $ip = (string) $request->ip();

        $normalizedIdentifier = $this->normalizeLoginThrottleIdentifier($identifier);
        $throttleKeys = $this->loginThrottleKeys($normalizedIdentifier, $ip);

        $primaryLocked = RateLimiter::tooManyAttempts($throttleKeys['primary'], $maxAttempts);
        $accountLocked = RateLimiter::tooManyAttempts($throttleKeys['account'], $accountMaxAttempts);
        if ($primaryLocked || $accountLocked) {
            $retryAfter = max(
                1,
                $primaryLocked ? RateLimiter::availableIn($throttleKeys['primary']) : 0,
                $accountLocked ? RateLimiter::availableIn($throttleKeys['account']) : 0
            );

            return $this->loginLockoutResponse($retryAfter, $maxAttempts);
        }

        $isEmailLogin = str_contains($identifier, '@');
        $user = null;

        if ($isEmailLogin) {
            $user = User::where('email', strtolower($identifier))->first();
        } else {
            $normalizedPhone = $this->phoneNumberService->normalize($identifier);
            if ($normalizedPhone !== null) {
                $user = User::where('phone_e164', $normalizedPhone)
                    ->orWhere('phone', $identifier)
                    ->first();
            } else {
                $user = User::where('phone', $identifier)->first();
            }
        }

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            RateLimiter::hit($throttleKeys['primary'], $lockoutSeconds);
            RateLimiter::hit($throttleKeys['account'], $accountLockoutSeconds);

            $primaryNowLocked = RateLimiter::tooManyAttempts($throttleKeys['primary'], $maxAttempts);
            $accountNowLocked = RateLimiter::tooManyAttempts($throttleKeys['account'], $accountMaxAttempts);
            if ($primaryNowLocked || $accountNowLocked) {
                $retryAfter = max(
                    1,
                    $primaryNowLocked ? RateLimiter::availableIn($throttleKeys['primary']) : 0,
                    $accountNowLocked ? RateLimiter::availableIn($throttleKeys['account']) : 0
                );

                return $this->loginLockoutResponse($retryAfter, $maxAttempts);
            }

            $attemptsRemaining = max(0, min(
                RateLimiter::remaining($throttleKeys['primary'], $maxAttempts),
                RateLimiter::remaining($throttleKeys['account'], $accountMaxAttempts)
            ));
            $attemptsUsed = max(1, $maxAttempts - $attemptsRemaining);

            return response()->json([
                'success' => false,
                'message' => 'Email or phone number or password was not correct.',
                'errors' => [
                    'identifier' => ['Email or phone number or password was not correct.'],
                ],
                'data' => [
                    'locked' => false,
                    'max_attempts' => $maxAttempts,
                    'attempts_used' => $attemptsUsed,
                    'attempts_remaining' => $attemptsRemaining,
                    'lockout_seconds' => $lockoutSeconds,
                ],
            ], 422);
        }

        $this->clearLoginThrottle([
            $identifier,
            $user->email,
            $user->phone_e164,
            $user->phone,
        ], $ip);

        if ($user->status === 'pending_deletion' && $user->deletion_scheduled_at && now()->gte($user->deletion_scheduled_at)) {
            $user->tokens()->delete();
            $user->forceDelete();

            return $this->errorResponse('This account has been permanently deleted.', null, 403);
        }

        if (! in_array($user->status, ['active', 'deactivated', 'pending_deletion'], true)) {
            return $this->errorResponse('Your account is currently unavailable. Please contact support for help.', null, 403);
        }

        $requiresReactivationOtp = in_array($user->status, ['deactivated', 'pending_deletion'], true);

        if (! config('auth.login_otp_enabled', false) && ! $requiresReactivationOtp) {
            return $this->completeLogin($user, $validated['device_name'] ?? 'auth-token');
        }

        $channel = $isEmailLogin ? 'email' : 'phone';
        $target = $this->resolveUserChannelTarget($user, $channel);

        if ($target === null) {
            $fallbackChannel = $channel === 'email' ? 'phone' : 'email';
            $fallbackTarget = $this->resolveUserChannelTarget($user, $fallbackChannel);
            if ($fallbackTarget !== null) {
                $channel = $fallbackChannel;
                $target = $fallbackTarget;
            }
        }

        if ($target === null) {
            return $this->errorResponse(
                $channel === 'phone'
                    ? 'This account does not have a valid phone number on file.'
                    : 'This account does not have a valid email address on file.',
                null,
                422
            );
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $challengeToken = Str::random(64);
        $expiresAt = now()->addMinutes(10);

        DB::table('login_challenges')
            ->where('user_id', $user->id)
            ->delete();

        $challengeId = DB::table('login_challenges')->insertGetId([
            'user_id' => $user->id,
            'challenge_token' => $challengeToken,
            'channel' => $channel,
            'target' => $target,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $delivery = $this->deliverLoginOtp($user, $channel, $target, $code);
        if (! $delivery['sent']) {
            DB::table('login_challenges')->where('id', $challengeId)->delete();

            return $this->errorResponse(
                $delivery['error'] ?? 'Unable to send verification code right now.',
                null,
                503
            );
        }

        return $this->successResponse([
            'requires_verification' => true,
            'challenge_token' => $challengeToken,
            'channel' => $channel,
            'masked_target' => $this->maskTarget($channel, $target),
            'available_channels' => $this->availableVerificationChannels($user),
            'expires_in_seconds' => 600,
        ], $channel === 'email'
            ? 'Verification code sent to your email address.'
            : 'Verification code sent to your phone number.');
    }

    public function verifyLoginOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        $challenge = DB::table('login_challenges')
            ->where('challenge_token', $validated['challenge_token'])
            ->first();

        if (! $challenge) {
            return $this->errorResponse('Your sign-in session expired. Please sign in again.', null, 422);
        }

        if (now()->gt($challenge->expires_at)) {
            DB::table('login_challenges')->where('id', $challenge->id)->delete();
            Cache::forget("login_otp_resend_cooldown:{$challenge->challenge_token}");

            return $this->errorResponse('This verification code has expired. Please request a new one.', null, 422);
        }

        if ((int) $challenge->attempts >= 5) {
            DB::table('login_challenges')->where('id', $challenge->id)->delete();
            Cache::forget("login_otp_resend_cooldown:{$challenge->challenge_token}");

            return $this->errorResponse("You've tried too many times. Please sign in again to get a new code.", null, 429);
        }

        if (! Hash::check($validated['code'], $challenge->code_hash)) {
            $nextAttempts = (int) $challenge->attempts + 1;
            if ($nextAttempts >= 5) {
                DB::table('login_challenges')->where('id', $challenge->id)->delete();
                Cache::forget("login_otp_resend_cooldown:{$challenge->challenge_token}");

                return $this->errorResponse("You've tried too many times. Please sign in again to get a new code.", [
                    'code' => ["You've tried too many times. Please sign in again to get a new code."],
                ], 429);
            }

            DB::table('login_challenges')
                ->where('id', $challenge->id)
                ->update([
                    'attempts' => $nextAttempts,
                    'updated_at' => now(),
                ]);

            $remaining = 5 - $nextAttempts;
            $codeErr = $remaining === 1
                ? 'That verification code is not correct. You have 1 try left.'
                : 'That verification code is not correct. Please check and try again.';

            return $this->errorResponse($codeErr, [
                'code' => [$codeErr],
            ], 422);
        }

        $user = User::find($challenge->user_id);
        if (! $user) {
            DB::table('login_challenges')->where('id', $challenge->id)->delete();

            return $this->errorResponse('This account is no longer active.', null, 403);
        }

        if ($user->status === 'pending_deletion' && $user->deletion_scheduled_at && now()->gte($user->deletion_scheduled_at)) {
            DB::table('login_challenges')->where('id', $challenge->id)->delete();
            $user->tokens()->delete();
            $user->forceDelete();

            return $this->errorResponse('This account has been permanently deleted.', null, 403);
        }

        if (! in_array($user->status, ['active', 'deactivated', 'pending_deletion'], true)) {
            DB::table('login_challenges')->where('id', $challenge->id)->delete();

            return $this->errorResponse('This account is no longer active.', null, 403);
        }

        DB::table('login_challenges')->where('id', $challenge->id)->delete();
        Cache::forget("login_otp_resend_cooldown:{$challenge->challenge_token}");

        return $this->completeLogin(
            $user,
            $validated['device_name'] ?? 'auth-token',
            $challenge->channel
        );
    }

    protected function completeLogin(User $user, string $deviceName = 'auth-token', ?string $verifiedVia = null): JsonResponse
    {
        $previousStatus = $user->status;
        $updates = ['last_active_at' => now()];
        if ($previousStatus === 'deactivated' || $previousStatus === 'pending_deletion') {
            $updates['status'] = 'active';
            $updates['deactivated_at'] = null;
            $updates['deletion_scheduled_at'] = null;
        }
        if ($verifiedVia === 'email' && $user->email_verified_at === null) {
            $updates['email_verified_at'] = now();
        }
        if ($verifiedVia === 'phone' && $user->phone_verified_at === null) {
            $updates['phone_verified_at'] = now();
        }

        $user->timestamps = false;
        $user->forceFill($updates)->save();
        $user->timestamps = true;

        $user->load(['roles', 'store']);
        $token = $user->createToken($deviceName)->plainTextToken;

        if ($previousStatus === 'pending_deletion') {
            AuditLog::log('account_deletion_cancelled', User::class, $user->id, $user->store?->id, null, null, $user->id);
        } elseif ($previousStatus === 'deactivated') {
            AuditLog::log('account_reactivated', User::class, $user->id, $user->store?->id, null, null, $user->id);
        }

        AuditLog::log('user_logged_in', User::class, $user->id, $user->store?->id, null, array_filter([
            'verified_via' => $verifiedVia ?? 'password',
        ]), $user->id);

        $loginMessage = match ($previousStatus) {
            'pending_deletion' => 'Welcome back! Your scheduled account deletion has been cancelled.',
            'deactivated' => 'Welcome back! Your account has been reactivated.',
            default => 'Login successful.',
        };

        return $this->successResponse([
            'user' => $this->formatUser($user),
            'token' => $token,
        ], $loginMessage);
    }

    public function resendLoginOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'max:100'],
            'channel' => ['nullable', 'string', 'in:email,phone'],
        ]);

        $challenge = DB::table('login_challenges')
            ->where('challenge_token', $validated['challenge_token'])
            ->first();

        if (! $challenge) {
            return $this->errorResponse('Your sign-in session expired. Please enter your credentials again.', null, 422);
        }

        if ((int) $challenge->attempts >= 5) {
            DB::table('login_challenges')->where('id', $challenge->id)->delete();
            Cache::forget("login_otp_resend_cooldown:{$challenge->challenge_token}");

            return $this->errorResponse("You've tried too many times. Please sign in again to get a new code.", null, 429);
        }

        $cooldownKey = "login_otp_resend_cooldown:{$challenge->challenge_token}";
        if (Cache::has($cooldownKey)) {
            return $this->errorResponse('Please wait 60 seconds before requesting another verification code.', null, 429);
        }

        $user = User::find($challenge->user_id);
        if (! $user || ! in_array($user->status, ['active', 'deactivated', 'pending_deletion'], true)) {
            DB::table('login_challenges')->where('id', $challenge->id)->delete();
            Cache::forget($cooldownKey);

            return $this->errorResponse('This account is no longer active.', null, 403);
        }

        $channel = $validated['channel'] ?? $challenge->channel;
        $target = $this->resolveUserChannelTarget($user, $channel);

        if ($target === null) {
            return $this->errorResponse(
                $channel === 'phone'
                    ? 'No phone number is linked to this account.'
                    : 'No email address is linked to this account.',
                null,
                422
            );
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $delivery = $this->deliverLoginOtp($user, $channel, $target, $code);

        if (! $delivery['sent']) {
            return $this->errorResponse(
                $delivery['error'] ?? 'Unable to resend verification code right now.',
                null,
                503
            );
        }

        Cache::put($cooldownKey, true, now()->addSeconds(60));

        DB::table('login_challenges')
            ->where('id', $challenge->id)
            ->update([
                'channel' => $channel,
                'target' => $target,
                'code_hash' => Hash::make($code),
                'attempts' => (int) $challenge->attempts,
                'expires_at' => now()->addMinutes(10),
                'updated_at' => now(),
            ]);

        return $this->successResponse([
            'requires_verification' => true,
            'challenge_token' => $challenge->challenge_token,
            'channel' => $channel,
            'masked_target' => $this->maskTarget($channel, $target),
            'available_channels' => $this->availableVerificationChannels($user),
            'expires_in_seconds' => 600,
        ], $channel === 'email'
            ? 'A new verification code has been sent to your email.'
            : 'A new verification code has been sent to your phone.');
    }

    protected function resolveUserChannelTarget(User $user, string $channel): ?string
    {
        if ($channel === 'email') {
            $email = trim((string) ($user->email ?? ''));

            return $email !== '' ? strtolower($email) : null;
        }

        $rawPhone = $user->phone_e164 ?: $user->phone;

        return $this->phoneNumberService->normalize($rawPhone);
    }

    protected function availableVerificationChannels(User $user): array
    {
        $channels = [];
        if ($this->resolveUserChannelTarget($user, 'email') !== null) {
            $channels[] = 'email';
        }
        if ($this->resolveUserChannelTarget($user, 'phone') !== null) {
            $channels[] = 'phone';
        }

        return $channels;
    }

    protected function deliverLoginOtp(User $user, string $channel, string $target, string $code): array
    {
        if ($channel === 'email') {
            try {
                Mail::to($target)->send(new LoginVerificationCodeMail($user, $code, 10));

                return ['sent' => true];
            } catch (\Throwable $e) {
                Log::warning('Login email OTP delivery failed: '.$e->getMessage());

                return [
                    'sent' => false,
                    'error' => 'Unable to send verification email right now. Please try again shortly.',
                ];
            }
        }

        $result = $this->smsOtpService->sendOtp($target, $code);

        return [
            'sent' => $result['sent'],
            'error' => $result['error'] ?? null,
        ];
    }

    protected function maskTarget(string $channel, string $target): string
    {
        if ($channel === 'email' && str_contains($target, '@')) {
            [$local, $domain] = explode('@', $target, 2);
            $visible = substr($local, 0, min(2, strlen($local)));

            return $visible.'***@'.$domain;
        }

        $len = strlen($target);
        if ($len <= 6) {
            return $target;
        }

        return substr($target, 0, 4).' •••• '.substr($target, -3);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user) {
            $user->timestamps = false;
            $user->forceFill(['last_active_at' => null])->save();
            $user->timestamps = true;
            $user->currentAccessToken()->delete();
        }

        return $this->successResponse(null, 'Logged out successfully.');
    }

    public function user(Request $request): JsonResponse
    {
        $user = $request->user()->load(['roles', 'store.bakongAccount', 'storeApplication']);

        return $this->successResponse([
            ...$this->formatUser($user),
            'status' => $user->status,
            'store_application' => $user->storeApplication,
        ]);
    }

    public function googleRedirect(Request $request): JsonResponse|RedirectResponse
    {
        try {
            $url = $this->googleAuthService->getRedirectUrl();
        } catch (RuntimeException $e) {
            if ($request->expectsJson() || $request->input('mode') === 'json') {
                return $this->errorResponse($e->getMessage(), null, 503);
            }

            $frontendUrl = rtrim((string) config('services.frontend.url', 'http://localhost:5173'), '/');

            return redirect()->away($frontendUrl.'/login?google_error='.urlencode($e->getMessage()));
        }

        if ($request->input('mode') === 'json') {
            return $this->successResponse(['url' => $url]);
        }

        return redirect()->away($url);
    }

    public function googleCallback(Request $request): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('services.frontend.url', 'http://localhost:5173'), '/');

        try {
            $result = $this->googleAuthService->authenticateFromCallback();

            return $this->buildOAuthCallbackRedirect($result['user'], $result['token'], 'google', $frontendUrl);
        } catch (RuntimeException $e) {
            return redirect()->away(
                $frontendUrl.'/login?google_error='.urlencode($e->getMessage() ?: 'Google authentication failed.')
            )
                ->header('Referrer-Policy', 'no-referrer')
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        } catch (\Throwable $e) {
            Log::warning('Google OAuth callback failed: '.$e->getMessage());

            return redirect()->away(
                $frontendUrl.'/login?google_error='.urlencode('Google authentication failed.')
            )
                ->header('Referrer-Policy', 'no-referrer')
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }
    }

    public function googleAuth(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $this->googleAuthService->authenticateFromToken(
                $validated['token'],
                $validated['device_name'] ?? 'google-auth'
            );
        } catch (RuntimeException $e) {
            $status = in_array($e->getCode(), [401, 403, 422, 503], true) ? $e->getCode() : 422;

            return $this->errorResponse($e->getMessage(), null, $status);
        } catch (\Throwable $e) {
            return $this->errorResponse('Invalid or expired Google authentication token.', null, 401);
        }

        return $this->successResponse([
            'user' => $this->formatUser($result['user']),
            'token' => $result['token'],
        ], 'Google authentication successful.');
    }

    public function facebookRedirect(Request $request): JsonResponse|RedirectResponse
    {
        try {
            $url = $this->facebookAuthService->getRedirectUrl();
        } catch (RuntimeException $e) {
            if ($request->expectsJson() || $request->input('mode') === 'json') {
                return $this->errorResponse($e->getMessage(), null, 503);
            }

            $frontendUrl = rtrim((string) config('services.frontend.url', 'http://localhost:5173'), '/');

            return redirect()->away($frontendUrl.'/login?facebook_error='.urlencode($e->getMessage()));
        }

        if ($request->input('mode') === 'json') {
            return $this->successResponse(['url' => $url]);
        }

        return redirect()->away($url);
    }

    public function facebookCallback(Request $request): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('services.frontend.url', 'http://localhost:5173'), '/');

        if ($request->filled('error')) {
            $errorReason = (string) $request->query('error_reason', '');
            $message = $errorReason === 'user_denied' || $request->query('error') === 'access_denied'
                ? 'Facebook sign-in was cancelled.'
                : ((string) $request->query('error_description') ?: 'Facebook authentication failed.');

            return redirect()->away(
                $frontendUrl.'/login?facebook_error='.urlencode($message)
            )
                ->header('Referrer-Policy', 'no-referrer')
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        try {
            $result = $this->facebookAuthService->authenticateFromCallback();

            return $this->buildOAuthCallbackRedirect($result['user'], $result['token'], 'facebook', $frontendUrl);
        } catch (RuntimeException $e) {
            return redirect()->away(
                $frontendUrl.'/login?facebook_error='.urlencode($e->getMessage() ?: 'Facebook authentication failed.')
            )
                ->header('Referrer-Policy', 'no-referrer')
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        } catch (\Throwable $e) {
            Log::warning('Facebook OAuth callback failed: '.$e->getMessage());

            return redirect()->away(
                $frontendUrl.'/login?facebook_error='.urlencode('Facebook authentication failed.')
            )
                ->header('Referrer-Policy', 'no-referrer')
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }
    }

    public function exchangeOAuthCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        $payload = Cache::pull("oauth_exchange:{$validated['code']}");

        if (! is_array($payload) || empty($payload['user_id'])) {
            return $this->errorResponse('Invalid or expired OAuth exchange code.', null, 422);
        }

        $user = User::with(['roles', 'store'])->find($payload['user_id']);
        if (! $user || $user->status !== 'active') {
            if ($user && ! empty($payload['token'])) {
                $user->tokens()->delete();
            }

            return $this->errorResponse('This account is no longer active.', null, 403);
        }

        $provider = (string) ($payload['provider'] ?? 'oauth');
        $token = ! empty($payload['token']) && empty($validated['device_name'])
            ? (string) $payload['token']
            : $user->createToken($validated['device_name'] ?? "{$provider}-oauth")->plainTextToken;

        return $this->successResponse([
            'user' => $this->formatUser($user),
            'token' => $token,
            'provider' => $provider,
        ], 'OAuth authentication successful.');
    }

    protected function buildOAuthCallbackRedirect(User $user, string $token, string $provider, string $frontendUrl): RedirectResponse
    {
        $authedUser = $user->load(['roles', 'store']);
        $roleSlugs = $authedUser->roles->pluck('slug');

        $targetPath = '/';
        if ($roleSlugs->contains('admin') || $roleSlugs->contains('root_admin')) {
            $targetPath = '/admin';
        } elseif ($roleSlugs->contains('store_owner') || ($authedUser->store && $authedUser->store->isApproved())) {
            $targetPath = '/seller';
        }

        $useExchangeCode = filter_var(
            config('auth.oauth_use_exchange_code', env('OAUTH_USE_EXCHANGE_CODE', false)),
            FILTER_VALIDATE_BOOLEAN
        );

        if ($useExchangeCode) {
            $oauthCode = Str::random(64);
            Cache::put("oauth_exchange:{$oauthCode}", [
                'user_id' => $authedUser->id,
                'provider' => $provider,
                'token' => $token,
            ], now()->addSeconds(60));

            $redirectUrl = $frontendUrl.$targetPath.'?oauth_code='.urlencode($oauthCode).'&auth_provider='.urlencode($provider);
        } else {
            $redirectUrl = $frontendUrl.$targetPath.'?auth_token='.urlencode($token).'&auth_provider='.urlencode($provider);
        }

        return redirect()->away($redirectUrl)
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    public function facebookAuth(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $this->facebookAuthService->authenticateFromToken(
                $validated['token'],
                $validated['device_name'] ?? 'facebook-auth'
            );
        } catch (RuntimeException $e) {
            $status = in_array($e->getCode(), [401, 403, 422, 503], true) ? $e->getCode() : 422;

            return $this->errorResponse($e->getMessage(), null, $status);
        } catch (\Throwable $e) {
            return $this->errorResponse('Invalid or expired Facebook authentication token.', null, 401);
        }

        return $this->successResponse([
            'user' => $this->formatUser($result['user']),
            'token' => $result['token'],
        ], 'Facebook authentication successful.');
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'email']]);
        $email = strtolower(trim((string) $validated['email']));

        $user = User::where('email', $email)->first();
        if (! $user) {
            return $this->successResponse(
                null,
                'If an account exists for that email address, we have sent a password reset link.'
            );
        }

        $throttleSeconds = (int) config('auth.passwords.users.throttle', 60);
        if ($throttleSeconds > 0) {
            $existingToken = DB::table('password_reset_tokens')
                ->where('email', $user->email)
                ->first();

            if ($existingToken && ! empty($existingToken->created_at)) {
                $retryAt = Carbon::parse($existingToken->created_at)->addSeconds($throttleSeconds);
                if (now()->lt($retryAt)) {
                    $waitSeconds = max(1, (int) ceil(now()->diffInSeconds($retryAt, false)));
                    $waitMessage = "Please wait {$waitSeconds} seconds before requesting another reset link.";

                    return $this->errorResponse($waitMessage, ['email' => [$waitMessage]], 429);
                }
            }
        }

        try {
            $status = Password::sendResetLink(['email' => $user->email]);
        } catch (\Throwable $e) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            Log::warning('Password reset email delivery failed: '.$e->getMessage());

            return $this->errorResponse(
                'We could not send the reset email right now. Please try again in a moment.',
                null,
                503
            );
        }

        if ($status === Password::RESET_LINK_SENT || $status === Password::INVALID_USER) {
            return $this->successResponse(
                null,
                'If an account exists for that email address, we have sent a password reset link.'
            );
        }

        if ($status === Password::RESET_THROTTLED) {
            $msg = 'Please wait a minute before requesting another reset link.';

            return $this->errorResponse($msg, ['email' => [$msg]], 429);
        }

        $fallbackMsg = 'We could not send the password reset link right now. Please try again.';

        return $this->errorResponse($fallbackMsg, ['email' => [$fallbackMsg]], 422);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $email = strtolower(trim((string) $validated['email']));
        $user = User::where('email', $email)->first();
        $validated['email'] = $user?->email ?? $email;

        $status = Password::reset(
            $validated,
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                $user->tokens()->delete();

                event(new PasswordReset($user));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            $this->clearLoginThrottle([
                $email,
                $user?->phone_e164,
                $user?->phone,
            ], (string) $request->ip());

            return $this->successResponse(
                null,
                'Your password has been updated. Please sign in with your new password.'
            );
        }

        if ($status === Password::INVALID_TOKEN) {
            $msg = 'This reset link has expired or was already used. Please request a new one.';

            return $this->errorResponse($msg, ['email' => [$msg]], 422);
        }

        if ($status === Password::INVALID_USER) {
            $msg = 'We could not find an account with that email address.';

            return $this->errorResponse($msg, ['email' => [$msg]], 422);
        }

        $fallbackMsg = 'We could not reset your password. Please request a new reset link.';

        return $this->errorResponse($fallbackMsg, ['email' => [$fallbackMsg]], 422);
    }

    public function verifyEmail(int $id, string $hash, Request $request): JsonResponse
    {
        $user = $request->user();

        if ((int) $user->getKey() !== $id || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return $this->errorResponse('Invalid verification link.', null, 403);
        }

        if ($user->hasVerifiedEmail()) {
            return $this->successResponse(null, 'Email address is already verified.');
        }

        $user->markEmailAsVerified();

        return $this->successResponse(null, 'Email address verified successfully.');
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return $this->successResponse(null, 'Email address is already verified.');
        }

        $user->sendEmailVerificationNotification();

        return $this->successResponse(null, 'Verification link sent to your email.');
    }

    protected function normalizeLoginThrottleIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier);
        if (str_contains($trimmed, '@')) {
            return strtolower($trimmed);
        }

        $normalizedPhone = $this->phoneNumberService->normalize($trimmed);
        if ($normalizedPhone !== null) {
            return $normalizedPhone;
        }

        return strtolower(preg_replace('/\s+/', '', $trimmed) ?? $trimmed);
    }

    /**
     * @return array{primary: string, account: string}
     */
    protected function loginThrottleKeys(string $normalizedIdentifier, string $ip): array
    {
        return [
            'primary' => 'auth_login:id_ip:'.sha1($normalizedIdentifier.'|'.$ip),
            'account' => 'auth_login:acct:'.sha1($normalizedIdentifier),
        ];
    }

    protected function formatLoginLockoutMessage(int $retryAfter): string
    {
        if ($retryAfter >= 60) {
            $mins = (int) ceil($retryAfter / 60);

            return "You've reached the sign-in attempt limit. Please wait {$mins} ".($mins === 1 ? 'minute' : 'minutes').' before trying again.';
        }

        return "You've reached the sign-in attempt limit. Please wait {$retryAfter} ".($retryAfter === 1 ? 'second' : 'seconds').' before trying again.';
    }

    protected function loginLockoutResponse(int $retryAfter, int $maxAttempts): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $this->formatLoginLockoutMessage($retryAfter),
            'errors' => (object) [],
            'data' => [
                'locked' => true,
                'reason' => 'too_many_login_attempts',
                'retry_after' => $retryAfter,
                'locked_until' => now()->addSeconds($retryAfter)->toIso8601String(),
                'max_attempts' => $maxAttempts,
                'attempts_remaining' => 0,
            ],
        ], 429)->header('Retry-After', (string) $retryAfter);
    }

    protected function clearLoginThrottle(array $rawIdentifiers, ?string $ip = null): void
    {
        $seen = [];
        foreach ($rawIdentifiers as $raw) {
            $value = is_string($raw) ? trim($raw) : '';
            if ($value === '') {
                continue;
            }
            $normalized = $this->normalizeLoginThrottleIdentifier($value);
            if ($normalized === '' || isset($seen[$normalized])) {
                continue;
            }
            $seen[$normalized] = true;

            $keys = $this->loginThrottleKeys($normalized, $ip ?? '');
            RateLimiter::clear($keys['account']);
            if ($ip !== null) {
                RateLimiter::clear($keys['primary']);
            }
        }
    }

    protected function formatUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar' => $user->avatar,
            'email_verified_at' => $user->email_verified_at,
            'phone_verified_at' => $user->phone_verified_at,
            'created_at' => $user->created_at,
            'notification_preferences' => $user->resolvedNotificationPreferences(),
            'privacy_preferences' => $user->resolvedPrivacyPreferences(),
            'roles' => $user->roles->pluck('slug'),
            'store' => $user->store,
        ];
    }
}
