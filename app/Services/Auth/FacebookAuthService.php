<?php

namespace App\Services\Auth;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use RuntimeException;

class FacebookAuthService
{
    public function isConfigured(): bool
    {
        return ! empty(config('services.facebook.client_id'))
            && ! empty(config('services.facebook.client_secret'))
            && ! empty(config('services.facebook.redirect'));
    }

    public function getRedirectUrl(): string
    {
        if (! $this->isConfigured()) {
            Log::warning('Facebook OAuth redirect requested but FACEBOOK_CLIENT_ID / FACEBOOK_CLIENT_SECRET / FACEBOOK_REDIRECT_URI are not configured.');

            throw new RuntimeException('Facebook sign-in is currently unavailable. Please try another sign-in method.', 503);
        }

        return Socialite::driver('facebook')
            ->stateless()
            ->scopes(['email', 'public_profile'])
            ->redirect()
            ->getTargetUrl();
    }

    public function authenticateFromCallback(?string $deviceName = null): array
    {
        if (! $this->isConfigured()) {
            Log::warning('Facebook OAuth callback invoked but Facebook OAuth credentials are not configured.');

            throw new RuntimeException('Facebook sign-in is currently unavailable. Please try another sign-in method.', 503);
        }

        $facebookUser = Socialite::driver('facebook')
            ->stateless()
            ->fields(['name', 'email', 'picture.width(500)'])
            ->user();

        return $this->provisionUserAndToken($facebookUser, $deviceName ?? 'facebook-oauth');
    }

    public function authenticateFromToken(string $accessToken, ?string $deviceName = null): array
    {
        if (! $this->isConfigured()) {
            Log::warning('Facebook OAuth token login invoked but Facebook OAuth credentials are not configured.');

            throw new RuntimeException('Facebook sign-in is currently unavailable. Please try another sign-in method.', 503);
        }

        try {
            $facebookUser = Socialite::driver('facebook')
                ->stateless()
                ->fields(['name', 'email', 'picture.width(500)'])
                ->userFromToken($accessToken);
        } catch (\Throwable $e) {
            throw new RuntimeException('Invalid or expired Facebook authentication token.', 401, $e);
        }

        return $this->provisionUserAndToken($facebookUser, $deviceName ?? 'facebook-auth');
    }

    protected function provisionUserAndToken(SocialiteUser $facebookUser, string $deviceName): array
    {
        $facebookId = trim((string) $facebookUser->getId());
        $email = strtolower(trim((string) ($facebookUser->getEmail() ?? '')));
        $name = trim((string) ($facebookUser->getName() ?: $email ?: 'Facebook User'));
        $avatar = $facebookUser->getAvatar();

        if ($facebookId === '') {
            throw new RuntimeException('Unable to retrieve verified Facebook account profile.', 422);
        }

        $user = User::where('facebook_id', $facebookId)->first();
        if (! $user && $email !== '') {
            $user = User::where('email', $email)->first();
        }

        if (! $user) {
            $user = User::create([
                'name' => $name,
                'email' => $email !== '' ? $email : null,
                'facebook_id' => $facebookId,
                'avatar' => $avatar,
                'status' => 'active',
                'email_verified_at' => $email !== '' ? now() : null,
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

            if (empty($user->facebook_id)) {
                $user->facebook_id = $facebookId;
            }
            if (empty($user->email) && $email !== '') {
                $emailTaken = User::withTrashed()
                    ->where('email', $email)
                    ->where('id', '!=', $user->id)
                    ->exists();
                if (! $emailTaken) {
                    $user->email = $email;
                    $user->email_verified_at = now();
                }
            }
            if ($avatar && empty($user->avatar)) {
                $user->avatar = $avatar;
            }
            if (! empty($user->email) && $email !== '' && ! $user->email_verified_at) {
                $user->email_verified_at = now();
            }
            $user->save();
        }

        $user->timestamps = false;
        $user->forceFill(['last_active_at' => now()])->save();
        $user->timestamps = true;

        $user->load(['roles', 'store']);
        $token = $user->createToken($deviceName)->plainTextToken;

        AuditLog::log('user_facebook_logged_in', User::class, $user->id, $user->store?->id, null, null, $user->id);

        return [
            'user' => $user,
            'token' => $token,
        ];
    }
}
