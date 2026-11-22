<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Cloudinary\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password as PasswordRule;

class UserController extends Controller
{
    public function __construct(
        protected MediaService $mediaService
    ) {}

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user()->load(['roles', 'store', 'addresses']);

        return $this->successResponse([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar' => $user->avatar,
            'email_verified_at' => $user->email_verified_at,
            'phone_verified_at' => $user->phone_verified_at,
            'roles' => $user->roles->pluck('slug'),
            'store' => $user->store,
            'addresses' => $user->addresses,
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
        ]);

        if (array_key_exists('phone', $validated)) {
            $newPhone = trim((string) ($validated['phone'] ?? '')) ?: null;
            $validated['phone'] = $newPhone;
            if ($newPhone !== $user->phone) {
                $user->phone_verified_at = null;
            }
        }

        $user->fill($validated);
        $user->save();

        return $this->successResponse($user->fresh(), 'Profile updated successfully.');
    }

    /**
     * Send a 6-digit verification code to email or phone (Seller & Customer accounts only).
     */
    public function sendVerificationCode(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return $this->errorResponse('Contact verification is only available for customer and seller accounts.', null, 403);
        }

        $validated = $request->validate([
            'channel' => ['required', 'string', 'in:email,phone'],
            'phone' => ['nullable', 'string', 'max:20'],
        ]);

        $channel = $validated['channel'];

        if ($channel === 'email') {
            if ($user->email_verified_at !== null) {
                return $this->successResponse(['already_verified' => true], 'Email address is already verified.');
            }
            $target = $user->email;
        } else {
            $phoneInput = array_key_exists('phone', $validated) && trim((string) $validated['phone']) !== ''
                ? trim((string) $validated['phone'])
                : trim((string) ($user->phone ?? ''));

            if ($phoneInput === '') {
                return $this->errorResponse('Please enter your phone number first.', [
                    'phone' => ['A phone number is required before verifying.'],
                ], 422);
            }

            if ($phoneInput !== $user->phone) {
                $user->phone = $phoneInput;
                $user->phone_verified_at = null;
                $user->save();
            }

            if ($user->phone_verified_at !== null) {
                return $this->successResponse(['already_verified' => true], 'Phone number is already verified.');
            }
            $target = $phoneInput;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes(10);

        DB::table('user_verification_codes')
            ->where('user_id', $user->id)
            ->where('channel', $channel)
            ->delete();

        DB::table('user_verification_codes')->insert([
            'user_id' => $user->id,
            'channel' => $channel,
            'target' => $target,
            'code_hash' => Hash::make($code),
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($channel === 'email') {
            try {
                Mail::raw(
                    "Your Kova verification code is: {$code}\n\nThis code expires in 10 minutes.",
                    function ($message) use ($target) {
                        $message->to($target)->subject('Kova Email Verification Code');
                    }
                );
            } catch (\Throwable $e) {
                Log::warning('Email OTP delivery failed: '.$e->getMessage());
            }
        }

        Log::info("Kova {$channel} verification code for user #{$user->id} ({$target}): {$code}");

        return $this->successResponse([
            'channel' => $channel,
            'target' => $target,
            'expires_in_seconds' => 600,
        ], $channel === 'email'
            ? "Verification code sent to {$target}."
            : "Verification code sent to {$target}.");
    }

    /**
     * Confirm a 6-digit verification code for email or phone (Seller & Customer accounts only).
     */
    public function confirmVerificationCode(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return $this->errorResponse('Contact verification is only available for customer and seller accounts.', null, 403);
        }

        $validated = $request->validate([
            'channel' => ['required', 'string', 'in:email,phone'],
            'code' => ['required', 'string', 'digits:6'],
        ]);

        $channel = $validated['channel'];

        $record = DB::table('user_verification_codes')
            ->where('user_id', $user->id)
            ->where('channel', $channel)
            ->latest('id')
            ->first();

        if (! $record) {
            return $this->errorResponse('No active verification code found. Please request a new code.', null, 422);
        }

        if (now()->gt($record->expires_at)) {
            DB::table('user_verification_codes')->where('id', $record->id)->delete();

            return $this->errorResponse('Verification code has expired. Please request a new code.', null, 422);
        }

        if (! Hash::check($validated['code'], $record->code_hash)) {
            return $this->errorResponse('Invalid verification code. Please check and try again.', [
                'code' => ['The verification code is incorrect.'],
            ], 422);
        }

        if ($channel === 'email') {
            $user->email_verified_at = now();
        } else {
            $user->phone = $record->target;
            $user->phone_verified_at = now();
        }
        $user->save();

        DB::table('user_verification_codes')
            ->where('user_id', $user->id)
            ->where('channel', $channel)
            ->delete();

        AuditLog::log("{$channel}_verified", get_class($user), $user->id, $user->store?->id, null, ['target' => $record->target], $user->id);

        return $this->successResponse([
            'email_verified_at' => $user->email_verified_at,
            'phone_verified_at' => $user->phone_verified_at,
            'phone' => $user->phone,
        ], $channel === 'email'
            ? 'Email verified successfully.'
            : 'Phone number verified successfully.');
    }

    public function updateAvatar(Request $request): JsonResponse
    {
        $request->validate([
            'avatar' => ['required', 'file', 'mimes:jpeg,png,jpg,webp', 'max:5120'], // 5MB max
        ]);

        $user = $request->user();
        $oldAvatar = $user->avatar;

        $media = $this->mediaService->uploadMedia(
            $request->file('avatar'),
            $user,
            'users'
        );

        $user->avatar = $media->secure_url;
        $user->save();

        if ($oldAvatar && $oldAvatar !== $user->avatar) {
            $this->mediaService->deleteByUrlOrMedia($oldAvatar);
        }

        return $this->successResponse([
            'avatar_url' => $user->avatar,
            'media' => $media,
        ], 'Image uploaded successfully.');
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', PasswordRule::min(8), 'confirmed'],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return $this->errorResponse('Current password does not match.', [
                'current_password' => ['Incorrect current password.'],
            ], 422);
        }

        $user->password = Hash::make($validated['password']);
        $user->save();

        AuditLog::log('password_changed', get_class($user), $user->id, null, null, null, $user->id);

        return $this->successResponse(null, 'Password changed successfully.');
    }

    public function deleteAccount(Request $request): JsonResponse
    {
        $user = $request->user();
        $oldAvatar = $user->avatar;
        $user->status = 'deleted';
        $user->avatar = null;
        $user->save();
        $user->tokens()->delete();
        $user->delete();

        if ($oldAvatar) {
            $this->mediaService->deleteByUrlOrMedia($oldAvatar);
        }

        return $this->successResponse(null, 'Your account has been deleted.');
    }
}
