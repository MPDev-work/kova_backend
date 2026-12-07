<?php

namespace App\Services\Auth;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use RuntimeException;

class GoogleAuthService
{
    public function isConfigured(): bool
    {
        return ! empty(config('services.google.client_id'))
            && ! empty(config('services.google.client_secret'))
            && ! empty(config('services.google.redirect'));
    }

    public function getRedirectUrl(): string
    {
        if (! $this->isConfigured()) {
            Log::warning('Google OAuth redirect requested but GOOGLE_CLIENT_ID / GOOGLE_CLIENT_SECRET / GOOGLE_REDIRECT_URI are not configured.');

            throw new RuntimeException('Google sign-in is currently unavailable. Please try another sign-in method.', 503);
        }

        return Socialite::driver('google')
            ->stateless()
            ->redirect()
            ->getTargetUrl();
    }

    public function authenticateFromCallback(?string $deviceName = null): array
    {
        if (! $this->isConfigured()) {
            Log::warning('Google OAuth callback invoked but Google OAuth credentials are not configured.');

            throw new RuntimeException('Google sign-in is currently unavailable. Please try another sign-in method.', 503);
        }

        $googleUser = Socialite::driver('google')->stateless()->user();

        return $this->provisionUserAndToken($googleUser, $deviceName ?? 'google-oauth');
    }

    public function authenticateFromToken(string $accessToken, ?string $deviceName = null): array
    {
        if (! $this->isConfigured()) {
            Log::warning('Google OAuth token login invoked but Google OAuth credentials are not configured.');

            throw new RuntimeException('Google sign-in is currently unavailable. Please try another sign-in method.', 503);
        }

        try {
            $googleUser = Socialite::driver('google')->stateless()->userFromToken($accessToken);
        } catch (\Throwable $e) {
            throw new RuntimeException('Invalid or expired Google authentication token.', 401, $e);
        }

        return $this->provisionUserAndToken($googleUser, $deviceName ?? 'google-auth');
    }

    protected function provisionUserAndToken(SocialiteUser $googleUser, string $deviceName): array
    {
        $email = strtolower((string) $googleUser->getEmail());
        $googleId = (string) $googleUser->getId();
        $name = (string) ($googleUser->getName() ?: $email);
        $avatar = $googleUser->getAvatar();

        if (empty($email) || empty($googleId)) {
            throw new RuntimeException('Unable to retrieve verified Google account profile.', 422);
        }

        $user = User::where('google_id', $googleId)
            ->orWhere('email', $email)
            ->first();

        if (! $user) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'google_id' => $googleId,
                'avatar' => $avatar,
                'status' => 'active',
                'email_verified_at' => now(),
            ]);

            $customerRole = Role::where('slug', 'customer')->first();
            if ($customerRole) {
                $user->roles()->attach($customerRole->id);
            }
        } else {
            if ($user->status === 'pending_deletion' && $user->deletion_scheduled_at && now()->gte($user->deletion_scheduled_at)) {
                $user->tokens()->delete();
                $user->forceDelete();

                throw new RuntimeException('This account has been permanently deleted.', 403);
            }

            if (! in_array($user->status, ['active', 'deactivated', 'pending_deletion'], true)) {
                throw new RuntimeException("Your account is currently {$user->status}. Please contact support.", 403);
            }

            if ($user->status === 'deactivated' || $user->status === 'pending_deletion') {
                $previousStatus = $user->status;
                $user->status = 'active';
                $user->deactivated_at = null;
                $user->deletion_scheduled_at = null;
                AuditLog::log(
                    $previousStatus === 'pending_deletion' ? 'account_deletion_cancelled' : 'account_reactivated',
                    User::class,
                    $user->id,
                    $user->store?->id,
                    null,
                    null,
                    $user->id
                );
            }

            if (empty($user->google_id)) {
                $user->google_id = $googleId;
            }
            if ($avatar && empty($user->avatar)) {
                $user->avatar = $avatar;
            }
            if (! $user->email_verified_at) {
                $user->email_verified_at = now();
            }
            $user->save();
        }

        $user->timestamps = false;
        $user->forceFill(['last_active_at' => now()])->save();
        $user->timestamps = true;

        $user->load(['roles', 'store']);
        $token = $user->createToken($deviceName)->plainTextToken;

        AuditLog::log('user_google_logged_in', User::class, $user->id, $user->store?->id, null, null, $user->id);

        return [
            'user' => $user,
            'token' => $token,
        ];
    }
}
