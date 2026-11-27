<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Store;
use App\Services\Cloudinary\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StoreProfileController extends Controller
{
    public function __construct(
        protected MediaService $mediaService
    ) {}

    public function show(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        if (! $store) {
            return $this->errorResponse('No store found for your account.', null, 404);
        }

        return $this->successResponse($store->load(['paymentConfiguration', 'bakongAccount', 'settings']));
    }

    public function update(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        if (! $store) {
            return $this->errorResponse('No store found.', null, 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'address' => ['nullable', 'string', 'max:255'],
            'province' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'commune' => ['nullable', 'string', 'max:100'],
            'google_maps_url' => ['nullable', 'url', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'social_links' => ['nullable', 'array'],
            'operating_hours' => ['nullable', 'array'],
            'announcements' => ['nullable', 'string', 'max:1000'],
            'policies' => ['nullable', 'string', 'max:5000'],
        ]);

        if (
            array_key_exists('province', $validated) ||
            array_key_exists('district', $validated) ||
            array_key_exists('commune', $validated)
        ) {
            $parts = array_values(array_filter([
                trim((string) ($validated['commune'] ?? $store->commune ?? '')),
                trim((string) ($validated['district'] ?? $store->district ?? '')),
                trim((string) ($validated['province'] ?? $store->province ?? '')),
            ]));
            $validated['address'] = ! empty($parts) ? implode(', ', $parts) : ($validated['address'] ?? null);
        }

        if (isset($validated['name']) && $validated['name'] !== $store->name) {
            $validated['slug'] = Str::slug($validated['name']).'-'.Str::random(4);
        }

        $old = $store->toArray();
        $store->update($validated);

        AuditLog::log('store_profile_updated', Store::class, $store->id, $store->id, $old, $store->toArray(), $request->user()->id);

        return $this->successResponse($store, 'Store profile updated successfully.');
    }

    public function updateBranding(Request $request): JsonResponse
    {
        $request->validate([
            'logo' => ['nullable', 'file', 'mimes:'.MediaService::BROWSER_IMAGE_EXTENSIONS, 'max:'.MediaService::MAX_UPLOAD_KB],
            'banner' => ['nullable', 'file', 'mimes:'.MediaService::BROWSER_IMAGE_EXTENSIONS, 'max:'.MediaService::MAX_UPLOAD_KB],
        ], [
            'logo.max' => 'Store logo exceeds the 20MB maximum size limit.',
            'banner.max' => 'Store banner exceeds the 20MB maximum size limit.',
        ]);

        $user = $request->user();
        $store = $user->store;
        $oldLogo = $store->logo;
        $oldBanner = $store->banner;

        if ($request->hasFile('logo')) {
            $media = $this->mediaService->uploadMedia(
                $request->file('logo'),
                $user,
                'stores',
                $store->id,
                'logo'
            );
            $store->logo = $media->secure_url;
        }

        if ($request->hasFile('banner')) {
            $media = $this->mediaService->uploadMedia(
                $request->file('banner'),
                $user,
                'stores',
                $store->id,
                'banner'
            );
            $store->banner = $media->secure_url;
        }

        $store->save();

        $oldAssetsToDelete = [];

        if ($request->hasFile('logo') && $oldLogo && $oldLogo !== $store->logo) {
            $oldAssetsToDelete[] = ['url' => $oldLogo];
        }

        if ($request->hasFile('banner') && $oldBanner && $oldBanner !== $store->banner) {
            $oldAssetsToDelete[] = ['url' => $oldBanner];
        }

        if (! empty($oldAssetsToDelete)) {
            $this->mediaService->scheduleBulkDelete($oldAssetsToDelete);
        }

        return $this->successResponse([
            'logo' => $store->logo,
            'banner' => $store->banner,
        ], 'Image uploaded successfully.');
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'settings' => ['required', 'array'],
        ]);

        $store = $request->user()->store;

        foreach ($validated['settings'] as $key => $value) {
            $store->settings()->updateOrCreate(
                ['key' => $key],
                ['value' => is_array($value) ? json_encode($value) : (string) $value]
            );
        }

        return $this->successResponse($store->settings, 'Store settings updated.');
    }
}
