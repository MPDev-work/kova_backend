<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Mail\AccountVerificationCodeMail;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Cloudinary\MediaService;
use App\Services\Notification\PhoneNumberService;
use App\Services\Notification\SmsOtpService;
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
        protected MediaService $mediaService,
        protected PhoneNumberService $phoneNumberService,
        protected SmsOtpService $smsOtpService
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
            'created_at' => $user->created_at,
            'notification_preferences' => $user->resolvedNotificationPreferences(),
            'privacy_preferences' => $user->resolvedPrivacyPreferences(),
            'roles' => $user->roles->pluck('slug'),
            'store' => $user->store,
            'addresses' => $user->addresses,
        ]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->successResponse([
            'notification_preferences' => $user->resolvedNotificationPreferences(),
            'privacy_preferences' => $user->resolvedPrivacyPreferences(),
        ]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'notification_preferences' => ['sometimes', 'array'],
            'notification_preferences.order_updates' => ['sometimes', 'boolean'],
            'notification_preferences.payment_receipts' => ['sometimes', 'boolean'],
            'notification_preferences.chat_messages' => ['sometimes', 'boolean'],
            'notification_preferences.store_promotions' => ['sometimes', 'boolean'],
            'notification_preferences.wishlist_price_drops' => ['sometimes', 'boolean'],
            'notification_preferences.live_toast_alerts' => ['sometimes', 'boolean'],
            'privacy_preferences' => ['sometimes', 'array'],
            'privacy_preferences.personalized_recs' => ['sometimes', 'boolean'],
            'privacy_preferences.share_reviews_publicly' => ['sometimes', 'boolean'],
            'privacy_preferences.browsing_history' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['notification_preferences'])) {
            $mergedNotif = $user->resolvedNotificationPreferences();
            foreach ($validated['notification_preferences'] as $key => $value) {
                if (array_key_exists($key, User::DEFAULT_NOTIFICATION_PREFERENCES)) {
                    $mergedNotif[$key] = (bool) $value;
                }
            }
            $user->notification_preferences = $mergedNotif;
        }

        if (isset($validated['privacy_preferences'])) {
            $mergedPrivacy = $user->resolvedPrivacyPreferences();
            foreach ($validated['privacy_preferences'] as $key => $value) {
                if (array_key_exists($key, User::DEFAULT_PRIVACY_PREFERENCES)) {
                    $mergedPrivacy[$key] = (bool) $value;
                }
            }
            $user->privacy_preferences = $mergedPrivacy;
        }

        $user->save();

        return $this->successResponse([
            'notification_preferences' => $user->resolvedNotificationPreferences(),
            'privacy_preferences' => $user->resolvedPrivacyPreferences(),
        ], 'Preferences saved.');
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

            if ($newPhone !== null) {
                $normalized = $this->phoneNumberService->normalize($newPhone);
                if ($normalized === null) {
                    return $this->errorResponse('Please enter a valid phone number.', [
                        'phone' => ['Please enter a valid phone number (e.g. 012 345 678 or +855 12 345 678).'],
                    ], 422);
                }
                if ($this->phoneNumberService->isTakenByAnotherUser($normalized, $user->id)) {
                    return $this->errorResponse('This phone number is already used by another account.', [
                        'phone' => ['This phone number is already used by another account.'],
                    ], 422);
                }
                $validated['phone_e164'] = $normalized;
            } else {
                $validated['phone_e164'] = null;
            }

            $validated['phone'] = $newPhone;
            if ($validated['phone_e164'] !== $user->phone_e164) {
                $user->phone_verified_at = null;
            }
        }

        $user->fill($validated);
        $user->save();

        return $this->successResponse($user->fresh(), 'Profile updated successfully.');
    }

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
        $phoneE164 = null;

        if ($channel === 'email') {
            if ($user->email_verified_at !== null) {
                return $this->successResponse(['already_verified' => true], 'Email address is already verified.');
            }
            $email = trim((string) ($user->email ?? ''));
            if ($email === '') {
                return $this->errorResponse('Please add an email address first in Account Security.', null, 422);
            }
            $target = $email;
        } else {
            $phoneInput = array_key_exists('phone', $validated) && trim((string) $validated['phone']) !== ''
                ? trim((string) $validated['phone'])
                : trim((string) ($user->phone ?? ''));

            if ($phoneInput === '') {
                return $this->errorResponse('Please enter your phone number first.', [
                    'phone' => ['A phone number is required before verifying.'],
                ], 422);
            }

            $phoneE164 = $this->phoneNumberService->normalize($phoneInput);
            if ($phoneE164 === null) {
                return $this->errorResponse('Please enter a valid phone number.', [
                    'phone' => ['Please enter a valid phone number (e.g. 012 345 678 or +855 12 345 678).'],
                ], 422);
            }

            if ($this->phoneNumberService->isTakenByAnotherUser($phoneE164, $user->id)) {
                return $this->errorResponse('This phone number is already used by another account.', [
                    'phone' => ['This phone number is already used by another account.'],
                ], 422);
            }

            if ($user->phone_verified_at !== null && $user->phone_e164 === $phoneE164) {
                return $this->successResponse(['already_verified' => true], 'Phone number is already verified.');
            }

            $target = $phoneE164;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes(10);

        DB::table('user_verification_codes')
            ->where('user_id', $user->id)
            ->where('channel', $channel)
            ->delete();

        $codeRowId = DB::table('user_verification_codes')->insertGetId([
            'user_id' => $user->id,
            'channel' => $channel,
            'target' => $target,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'locked_until' => null,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($channel === 'email') {
            try {
                Mail::to($target)->send(new AccountVerificationCodeMail(
                    user: $user,
                    code: $code,
                    subjectLine: 'Your Kova email verification code',
                    introText: 'Enter this verification code to confirm your email address on Kova.',
                    securityNote: "If you didn't request this email, you can safely ignore it.",
                    footerNote: "You're receiving this email because an email verification code was requested for {$target}.",
                    expiresMinutes: 10,
                ));
            } catch (\Throwable $e) {
                DB::table('user_verification_codes')->where('id', $codeRowId)->delete();
                Log::warning('Email OTP delivery failed: '.$e->getMessage());

                return $this->errorResponse('Unable to send verification email right now. Please try again later.', null, 503);
            }
        } else {
            $delivery = $this->smsOtpService->sendOtp($phoneE164, $code);
            if (! $delivery['sent']) {
                DB::table('user_verification_codes')->where('id', $codeRowId)->delete();

                return $this->errorResponse(
                    $delivery['error'] ?? 'Unable to send SMS verification code right now.',
                    ['phone' => [$delivery['error'] ?? 'Unable to send SMS verification code.']],
                    503
                );
            }
        }

        return $this->successResponse([
            'channel' => $channel,
            'target' => $target,
            'expires_in_seconds' => 600,
        ], "Verification code sent to {$target}.");
    }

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
        $record = $this->verifyUserVerificationCode(
            $user,
            $channel,
            $validated['code'],
            'No active verification code found. Please request a new code.'
        );

        if ($record instanceof JsonResponse) {
            return $record;
        }

        if ($channel === 'email') {
            $user->email_verified_at = now();
        } else {
            $normalized = $this->phoneNumberService->normalize($record->target);
            if ($normalized === null || $this->phoneNumberService->isTakenByAnotherUser($normalized, $user->id)) {
                return $this->errorResponse('This phone number is already used by another account.', [
                    'phone' => ['This phone number is already used by another account.'],
                ], 422);
            }

            $user->phone = $normalized;
            $user->phone_e164 = $normalized;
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
            'avatar' => ['required', 'file', 'mimes:'.MediaService::BROWSER_IMAGE_EXTENSIONS, 'max:'.MediaService::MAX_UPLOAD_KB],
        ], [
            'avatar.max' => 'File exceeds the 20MB maximum size limit and was ignored.',
        ]);

        $user = $request->user();
        $oldAvatar = $user->avatar;

        $media = $this->mediaService->uploadMedia(
            $request->file('avatar'),
            $user,
            'users',
            null,
            'avatar'
        );

        $user->avatar = $media->secure_url;
        $user->save();

        if ($oldAvatar && $oldAvatar !== $user->avatar) {
            $this->mediaService->scheduleDeleteByUrlOrMedia($oldAvatar);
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
            return $this->errorResponse('Your current password is not correct.', [
                'current_password' => ['Your current password is not correct.'],
            ], 422);
        }

        $user->password = Hash::make($validated['password']);
        $user->save();

        $currentToken = $user->currentAccessToken();
        $currentTokenId = $currentToken && isset($currentToken->id) && is_numeric($currentToken->id)
            ? (int) $currentToken->id
            : null;

        if ($currentTokenId !== null) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        } else {
            $user->tokens()->delete();
        }

        AuditLog::log('password_changed', get_class($user), $user->id, null, null, null, $user->id);

        return $this->successResponse(null, 'Password changed successfully.');
    }

    public function sendContactChangeCode(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'channel' => ['required', 'string', 'in:email,phone'],
            'value' => ['required', 'string', 'max:255'],
        ]);

        $channel = $validated['channel'];
        $rawValue = trim($validated['value']);
        $codeChannel = $channel === 'email' ? 'change_email' : 'change_phone';

        $currentEmail = strtolower(trim((string) ($user->email ?? '')));
        $hasCurrentEmail = $currentEmail !== '' && (bool) filter_var($currentEmail, FILTER_VALIDATE_EMAIL);

        if ($channel === 'email') {
            $newEmail = strtolower($rawValue);
            if (! filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                return $this->errorResponse('Please enter a valid email address.', [
                    'value' => ['Please enter a valid email address.'],
                ], 422);
            }
            if ($hasCurrentEmail && $newEmail === $currentEmail) {
                return $this->errorResponse('This is already your current email address.', [
                    'value' => ['Please enter a different email address.'],
                ], 422);
            }
            $exists = User::withTrashed()
                ->where('email', $newEmail)
                ->where('id', '!=', $user->id)
                ->exists();
            if ($exists) {
                return $this->errorResponse('This email address is already used by another account.', [
                    'value' => ['This email address is already used by another account.'],
                ], 422);
            }
            $target = $newEmail;
        } else {
            $normalized = $this->phoneNumberService->normalize($rawValue);
            if ($normalized === null) {
                return $this->errorResponse('Please enter a valid phone number.', [
                    'value' => ['Please enter a valid phone number (e.g. 012 345 678 or +855 12 345 678).'],
                ], 422);
            }
            if ($normalized === $user->phone_e164 && $user->phone_verified_at !== null) {
                return $this->errorResponse('This is already your current verified phone number.', [
                    'value' => ['Please enter a different phone number.'],
                ], 422);
            }
            if ($this->phoneNumberService->isTakenByAnotherUser($normalized, $user->id)) {
                return $this->errorResponse('This phone number is already used by another account.', [
                    'value' => ['This phone number is already used by another account.'],
                ], 422);
            }
            $target = $normalized;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes(10);

        DB::table('user_verification_codes')
            ->where('user_id', $user->id)
            ->where('channel', $codeChannel)
            ->delete();

        $rowId = DB::table('user_verification_codes')->insertGetId([
            'user_id' => $user->id,
            'channel' => $codeChannel,
            'target' => $target,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'locked_until' => null,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $emailDeliveryTarget = $hasCurrentEmail ? $currentEmail : $target;

        if ($channel === 'email') {
            try {
                $intro = $hasCurrentEmail
                    ? "Enter this code to confirm changing your email address from {$currentEmail} to {$target}."
                    : "Enter this code to add {$target} to your Kova account.";
                $subject = $hasCurrentEmail
                    ? 'Confirm your Kova email address change'
                    : 'Verify your Kova email address';
                $securityNote = $hasCurrentEmail
                    ? 'If you did not request this change, please secure your account immediately.'
                    : "If you didn't request this email, you can safely ignore it.";

                Mail::to($emailDeliveryTarget)->send(new AccountVerificationCodeMail(
                    user: $user,
                    code: $code,
                    subjectLine: $subject,
                    introText: $intro,
                    securityNote: $securityNote,
                    footerNote: "You're receiving this email because a contact email update was requested for your Kova account.",
                    expiresMinutes: 10,
                ));
            } catch (\Throwable $e) {
                DB::table('user_verification_codes')->where('id', $rowId)->delete();
                Log::warning('Contact change email OTP failed: '.$e->getMessage());

                return $this->errorResponse('Unable to send verification email right now. Please try again shortly.', null, 503);
            }
        } else {
            $delivery = $this->smsOtpService->sendOtp($target, $code);
            if (! $delivery['sent']) {
                DB::table('user_verification_codes')->where('id', $rowId)->delete();

                return $this->errorResponse(
                    $delivery['error'] ?? 'Unable to send SMS verification code right now.',
                    ['value' => [$delivery['error'] ?? 'Unable to send SMS verification code.']],
                    503
                );
            }
        }

        $sentTo = $channel === 'email' ? $emailDeliveryTarget : $target;

        return $this->successResponse([
            'channel' => $channel,
            'target' => $target,
            'sent_to' => $sentTo,
            'expires_in_seconds' => 600,
        ], "Verification code sent to {$sentTo}.");
    }

    public function confirmContactChangeCode(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'channel' => ['required', 'string', 'in:email,phone'],
            'code' => ['required', 'string', 'digits:6'],
        ]);

        $channel = $validated['channel'];
        $codeChannel = $channel === 'email' ? 'change_email' : 'change_phone';

        $record = $this->verifyUserVerificationCode(
            $user,
            $codeChannel,
            $validated['code'],
            'No pending verification code found. Please request a new code.'
        );

        if ($record instanceof JsonResponse) {
            return $record;
        }

        if ($channel === 'email') {
            $newEmail = strtolower(trim($record->target));
            $exists = User::withTrashed()
                ->where('email', $newEmail)
                ->where('id', '!=', $user->id)
                ->exists();
            if ($exists) {
                return $this->errorResponse('This email address is already used by another account.', null, 422);
            }

            $oldEmail = $user->email;
            $user->email = $newEmail;
            $user->email_verified_at = now();
            $user->save();

            AuditLog::log('email_changed', get_class($user), $user->id, $user->store?->id, ['email' => $oldEmail], ['email' => $newEmail], $user->id);
        } else {
            $normalized = $this->phoneNumberService->normalize($record->target);
            if ($normalized === null || $this->phoneNumberService->isTakenByAnotherUser($normalized, $user->id)) {
                return $this->errorResponse('This phone number is already used by another account.', null, 422);
            }

            $oldPhone = $user->phone;
            $user->phone = $normalized;
            $user->phone_e164 = $normalized;
            $user->phone_verified_at = now();
            $user->save();

            AuditLog::log('phone_changed', get_class($user), $user->id, $user->store?->id, ['phone' => $oldPhone], ['phone' => $normalized], $user->id);
        }

        DB::table('user_verification_codes')
            ->where('user_id', $user->id)
            ->where('channel', $codeChannel)
            ->delete();

        return $this->successResponse($user->fresh()->load(['roles', 'store']), $channel === 'email'
            ? 'Email address updated and verified.'
            : 'Phone number updated and verified.');
    }

    public function sendSecurityActionCode(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:deactivate,delete'],
            'channel' => ['required', 'string', 'in:email,phone'],
        ]);

        $action = $validated['action'];
        $channel = $validated['channel'];
        $codeChannel = $action === 'deactivate' ? 'act_deactivate' : 'act_delete';

        if ($channel === 'email') {
            $target = strtolower(trim((string) ($user->email ?? '')));
            if ($target === '') {
                return $this->errorResponse('No email address is linked to your account.', null, 422);
            }
        } else {
            $target = $this->phoneNumberService->normalize($user->phone_e164 ?: $user->phone);
            if ($target === null) {
                return $this->errorResponse('No valid phone number is linked to your account.', null, 422);
            }
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes(10);

        DB::table('user_verification_codes')
            ->where('user_id', $user->id)
            ->where('channel', $codeChannel)
            ->delete();

        $rowId = DB::table('user_verification_codes')->insertGetId([
            'user_id' => $user->id,
            'channel' => $codeChannel,
            'target' => $target,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'locked_until' => null,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $actionLabel = $action === 'deactivate' ? 'account deactivation' : 'account deletion (30-day grace period)';

        if ($channel === 'email') {
            try {
                $subject = $action === 'deactivate'
                    ? 'Confirm Kova account deactivation'
                    : 'Confirm Kova account deletion';

                Mail::to($target)->send(new AccountVerificationCodeMail(
                    user: $user,
                    code: $code,
                    subjectLine: $subject,
                    introText: "Enter this verification code to confirm {$actionLabel} for your Kova account.",
                    securityNote: 'If you did not request this action, please secure your account and change your password immediately.',
                    footerNote: "You're receiving this email because a security verification code was requested for {$target}.",
                    expiresMinutes: 10,
                ));
            } catch (\Throwable $e) {
                DB::table('user_verification_codes')->where('id', $rowId)->delete();
                Log::warning("Security action ({$action}) email OTP failed: ".$e->getMessage());

                return $this->errorResponse('Unable to send verification email right now. Please try again shortly.', null, 503);
            }
        } else {
            $delivery = $this->smsOtpService->sendOtp($target, $code);
            if (! $delivery['sent']) {
                DB::table('user_verification_codes')->where('id', $rowId)->delete();

                return $this->errorResponse(
                    $delivery['error'] ?? 'Unable to send SMS verification code right now.',
                    null,
                    503
                );
            }
        }

        return $this->successResponse([
            'action' => $action,
            'channel' => $channel,
            'target' => $target,
            'expires_in_seconds' => 600,
        ], "Verification code sent to {$target}.");
    }

    public function deactivateAccount(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return $this->errorResponse('Root administrator accounts cannot be deactivated.', null, 403);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'digits:6'],
        ]);

        $record = $this->verifyUserVerificationCode(
            $user,
            'act_deactivate',
            $validated['code'],
            'Please request a verification code first.'
        );

        if ($record instanceof JsonResponse) {
            return $record;
        }

        DB::table('user_verification_codes')
            ->where('user_id', $user->id)
            ->where('channel', 'act_deactivate')
            ->delete();

        $user->status = 'deactivated';
        $user->deactivated_at = now();
        $user->save();
        $user->tokens()->delete();

        AuditLog::log('account_deactivated', get_class($user), $user->id, $user->store?->id, null, null, $user->id);

        return $this->successResponse(null, 'Your account has been deactivated. Sign back in anytime to reactivate it.');
    }

    public function deleteAccount(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return $this->errorResponse('Root administrator accounts cannot be deleted.', null, 403);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'digits:6'],
        ]);

        $record = $this->verifyUserVerificationCode(
            $user,
            'act_delete',
            $validated['code'],
            'Please request a verification code first.'
        );

        if ($record instanceof JsonResponse) {
            return $record;
        }

        DB::table('user_verification_codes')
            ->where('user_id', $user->id)
            ->where('channel', 'act_delete')
            ->delete();

        $scheduledAt = now()->addDays(30);
        $user->status = 'pending_deletion';
        $user->deletion_scheduled_at = $scheduledAt;
        $user->save();
        $user->tokens()->delete();

        AuditLog::log('account_deletion_scheduled', get_class($user), $user->id, $user->store?->id, null, [
            'deletion_scheduled_at' => $scheduledAt->toIso8601String(),
        ], $user->id);

        return $this->successResponse([
            'deletion_scheduled_at' => $scheduledAt->toIso8601String(),
            'grace_period_days' => 30,
        ], 'Your account is scheduled for permanent deletion in 30 days. Sign back in before then to cancel.');
    }

    /**
     * Validate a verification code record with DB-backed lockout tracking.
     */
    protected function verifyUserVerificationCode(User $user, string $channel, string $code, string $missingMessage): object
    {
        $record = DB::table('user_verification_codes')
            ->where('user_id', $user->id)
            ->where('channel', $channel)
            ->latest('id')
            ->first();

        if (! $record) {
            return $this->errorResponse($missingMessage, null, 422);
        }

        if ((! empty($record->locked_until) && now()->lt($record->locked_until)) || (int) ($record->attempts ?? 0) >= 5) {
            $msg = "You've tried too many times. Please request a new verification code.";

            return $this->errorResponse($msg, [
                'code' => [$msg],
            ], 429);
        }

        if (now()->gt($record->expires_at)) {
            DB::table('user_verification_codes')->where('id', $record->id)->delete();

            return $this->errorResponse('Verification code has expired. Please request a new code.', null, 422);
        }

        if (! Hash::check($code, $record->code_hash)) {
            return $this->handleInvalidVerificationCode((int) $record->id);
        }

        return $record;
    }

    /**
     * Record a failed verification attempt in the database and lock after 5 attempts.
     */
    protected function handleInvalidVerificationCode(int $recordId): JsonResponse
    {
        $attempts = DB::transaction(function () use ($recordId): int {
            DB::table('user_verification_codes')
                ->where('id', $recordId)
                ->increment('attempts', 1, ['updated_at' => now()]);

            $row = DB::table('user_verification_codes')
                ->where('id', $recordId)
                ->first();

            $count = (int) ($row->attempts ?? 0);
            if ($count >= 5) {
                DB::table('user_verification_codes')
                    ->where('id', $recordId)
                    ->update([
                        'locked_until' => now()->addMinutes(10),
                        'updated_at' => now(),
                    ]);
            }

            return $count;
        });

        if ($attempts >= 5) {
            $msg = "You've tried too many times. Please request a new verification code.";

            return $this->errorResponse($msg, [
                'code' => [$msg],
            ], 429);
        }

        $remaining = 5 - $attempts;
        $msg = $remaining === 1
            ? 'That verification code is not correct. You have 1 try left.'
            : 'That verification code is not correct. Please check and try again.';

        return $this->errorResponse($msg, [
            'code' => [$msg],
        ], 422);
    }
}
