<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Cloudinary\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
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

        $user->update($validated);

        return $this->successResponse($user, 'Profile updated successfully.');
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
