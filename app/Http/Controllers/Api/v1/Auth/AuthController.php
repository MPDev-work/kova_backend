<?php

namespace App\Http\Controllers\Api\v1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\User;
use App\Services\Auth\GoogleAuthService;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use RuntimeException;

class AuthController extends Controller
{
    public function __construct(
        protected TelegramNotificationService $notificationService,
        protected GoogleAuthService $googleAuthService
    ) {}

    /**
     * Register a new customer or store applicant.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $targetRole = $validated['role'] ?? 'customer';

        $user = DB::transaction(function () use ($validated, $targetRole) {
            $user = User::create([
                'name' => $validated['name'],
                'email' => strtolower($validated['email']),
                'phone' => $validated['phone'] ?? null,
                'password' => Hash::make($validated['password']),
                'status' => 'active',
            ]);

            // Applicants remain customers until Root Admin approves their store application
            $initialRoleSlug = $targetRole === 'store_owner' ? 'customer' : $targetRole;
            $role = Role::where('slug', $initialRoleSlug)->first();
            if ($role) {
                $user->roles()->attach($role->id);
            }

            if ($targetRole === 'store_owner' && ! empty($validated['store_name'])) {
                $application = StoreApplication::create([
                    'user_id' => $user->id,
                    'store_name' => $validated['store_name'],
                    'store_description' => $validated['store_description'] ?? null,
                    'store_address' => $validated['store_address'] ?? null,
                    'phone' => $validated['phone'] ?? 'N/A',
                    'email' => $validated['email'],
                    'status' => 'pending',
                ]);

                Store::create([
                    'user_id' => $user->id,
                    'name' => $validated['store_name'],
                    'slug' => Str::slug($validated['store_name']).'-'.Str::random(4),
                    'description' => $validated['store_description'] ?? null,
                    'address' => $validated['store_address'] ?? null,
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

    /**
     * User login.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = User::where('email', strtolower($validated['email']))->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return $this->errorResponse('Invalid email or password credentials.', [
                'email' => ['These credentials do not match our records.'],
            ], 422);
        }

        if ($user->status !== 'active') {
            return $this->errorResponse("Your account is currently {$user->status}. Please contact support.", null, 403);
        }

        $user->timestamps = false;
        $user->forceFill(['last_active_at' => now()])->save();
        $user->timestamps = true;

        $user->load(['roles', 'store']);
        $token = $user->createToken($validated['device_name'] ?? 'auth-token')->plainTextToken;

        AuditLog::log('user_logged_in', User::class, $user->id, $user->store?->id, null, null, $user->id);

        return $this->successResponse([
            'user' => $this->formatUser($user),
            'token' => $token,
        ], 'Login successful.');
    }

    /**
     * User logout.
     */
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

    /**
     * Get authenticated user profile.
     */
    public function user(Request $request): JsonResponse
    {
        $user = $request->user()->load(['roles', 'store.bakongAccount', 'storeApplication']);

        return $this->successResponse([
            ...$this->formatUser($user),
            'status' => $user->status,
            'store_application' => $user->storeApplication,
        ]);
    }

    /**
     * Initiate Google OAuth 2.0 redirect flow.
     */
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

    /**
     * Handle Google OAuth 2.0 callback and redirect to frontend with Sanctum token.
     */
    public function googleCallback(Request $request): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('services.frontend.url', 'http://localhost:5173'), '/');

        try {
            $result = $this->googleAuthService->authenticateFromCallback();
            $authedUser = $result['user']->load(['roles', 'store']);
            $roleSlugs = $authedUser->roles->pluck('slug');

            $targetPath = '/';
            if ($roleSlugs->contains('admin') || $roleSlugs->contains('root_admin')) {
                $targetPath = '/admin';
            } elseif ($roleSlugs->contains('store_owner') || $authedUser->store !== null) {
                $targetPath = '/seller';
            }

            return redirect()->away(
                $frontendUrl.$targetPath.'?auth_token='.urlencode($result['token'])
            );
        } catch (\Throwable $e) {
            return redirect()->away(
                $frontendUrl.'/login?google_error='.urlencode($e->getMessage() ?: 'Google authentication failed.')
            );
        }
    }

    /**
     * Handle Google OAuth authentication using verified Google access token via Socialite.
     */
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
            return $this->errorResponse($e->getMessage(), null, 422);
        } catch (\Throwable $e) {
            return $this->errorResponse('Invalid or expired Google authentication token.', null, 401);
        }

        return $this->successResponse([
            'user' => $this->formatUser($result['user']),
            'token' => $result['token'],
        ], 'Google authentication successful.');
    }

    /**
     * Forgot Password request.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        $status = Password::sendResetLink(
            $request->only('email')
        );

        return $status === Password::RESET_LINK_SENT
            ? $this->successResponse(null, 'Password reset link sent to your email.')
            : $this->errorResponse('Unable to send password reset link.', ['email' => [__($status)]], 422);
    }

    /**
     * Reset password using password reset token.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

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

        return $status === Password::PASSWORD_RESET
            ? $this->successResponse(null, 'Password has been reset successfully.')
            : $this->errorResponse('Unable to reset password.', ['email' => [__($status)]], 422);
    }

    /**
     * Verify authenticated user's email address via signed link.
     */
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

    /**
     * Resend email verification notification.
     */
    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return $this->successResponse(null, 'Email address is already verified.');
        }

        $user->sendEmailVerificationNotification();

        return $this->successResponse(null, 'Verification link sent to your email.');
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
            'roles' => $user->roles->pluck('slug'),
            'store' => $user->store,
        ];
    }
}
