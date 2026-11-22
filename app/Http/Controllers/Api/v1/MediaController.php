<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Services\Cloudinary\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MediaController extends Controller
{
    public function __construct(
        protected MediaService $mediaService
    ) {}

    /**
     * Upload one or multiple media files to Cloudinary.
     */
    public function upload(Request $request): JsonResponse
    {
        $folder = (string) $request->input('folder', 'products');
        $allowedMimes = match ($folder) {
            'documents' => 'mimes:jpeg,png,jpg,webp,pdf',
            'branding' => 'mimes:jpeg,png,jpg,webp,gif,svg,ico',
            default => 'mimes:jpeg,png,jpg,webp,gif,mp4,mov,webm',
        };

        $request->validate([
            'file' => ['required_without:files', 'file', $allowedMimes, 'max:20480'], // max 20MB
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => ['file', $allowedMimes, 'max:20480'],
            'folder' => ['nullable', 'string', 'in:users,stores,products,categories,reviews,documents,messages,branding'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
        ]);

        $user = $request->user();

        // Only admins may upload into global categories/branding folders
        if (in_array($folder, ['categories', 'branding'], true) && ! $user->isAdmin()) {
            return $this->errorResponse('Unauthorized to upload media to this folder.', null, 403);
        }

        $storeId = $request->input('store_id') ? (int) $request->input('store_id') : null;

        // Check store ownership if store_id passed
        if ($storeId !== null && ! $user->isAdmin()) {
            if (! $user->store || $user->store->id !== $storeId) {
                return $this->errorResponse('Unauthorized to upload media for this store.', null, 403);
            }
        } elseif ($storeId === null && in_array($folder, ['stores', 'products'], true) && $user->store) {
            $storeId = $user->store->id;
        }

        try {
            // Single file upload
            if ($request->hasFile('file')) {
                $media = $this->mediaService->uploadMedia(
                    $request->file('file'),
                    $user,
                    $folder,
                    $storeId
                );

                return $this->createdResponse($media, 'Image uploaded successfully.');
            }

            // Multiple files upload
            if ($request->hasFile('files')) {
                $uploaded = [];
                foreach ($request->file('files') as $file) {
                    $uploaded[] = $this->mediaService->uploadMedia(
                        $file,
                        $user,
                        $folder,
                        $storeId
                    );
                }

                return $this->createdResponse($uploaded, 'Image uploaded successfully.');
            }
        } catch (\Throwable $e) {
            Log::error('Cloudinary upload failed', [
                'user_id' => $user->id,
                'folder' => $folder,
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to upload media asset to storage provider.', null, 502);
        }

        return $this->errorResponse('No file uploaded.', null, 422);
    }

    /**
     * Delete media asset from Cloudinary and database.
     */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $media = Media::findOrFail($id);

        $this->mediaService->deleteMedia($media, $request->user());

        return $this->successResponse(null, 'Image deleted successfully.');
    }
}
