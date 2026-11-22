<?php

namespace App\Services\Cloudinary;

use App\Models\Media;
use App\Models\ProductImage;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MediaService
{
    public const FOLDERS = [
        'users' => 'kova/users',
        'stores' => 'kova/stores',
        'products' => 'kova/products',
        'categories' => 'kova/categories',
        'brands' => 'kova/brands',
        'reviews' => 'kova/reviews',
        'documents' => 'kova/documents',
        'messages' => 'kova/messages',
    ];

    public function __construct(
        protected CloudinaryService $cloudinaryService
    ) {}

    /**
     * Store uploaded media.
     *
     * @param  string  $folderType  ('users', 'stores', 'products', 'categories', 'brands', 'reviews', 'documents')
     *
     * @throws ValidationException
     */
    public function uploadMedia(
        UploadedFile $file,
        User $user,
        string $folderType = 'products',
        ?int $storeId = null
    ): Media {
        $folder = self::FOLDERS[$folderType] ?? 'kova/general';

        // Perform Cloudinary upload
        $result = $this->cloudinaryService->upload($file, $folder);

        return DB::transaction(function () use ($user, $storeId, $result, $folder) {
            return Media::create([
                'user_id' => $user->id,
                'store_id' => $storeId,
                'file_name' => $result['original_filename'],
                'public_id' => $result['public_id'],
                'secure_url' => $result['secure_url'],
                'resource_type' => $result['resource_type'],
                'file_format' => $result['format'],
                'file_size' => $result['bytes'],
                'folder' => $folder,
            ]);
        });
    }

    /**
     * Delete media and its Cloudinary asset with authorization check.
     *
     * @throws AuthorizationException
     */
    public function deleteMedia(Media $media, User $user): bool
    {
        // Check ownership or admin status
        if (! $user->isAdmin() && $media->user_id !== $user->id) {
            if (! $media->store_id || ! $user->store || $media->store_id !== $user->store->id) {
                throw new AuthorizationException('You are not authorized to delete this media asset.');
            }
        }

        // Delete from Cloudinary
        $this->cloudinaryService->delete($media->public_id, $media->resource_type);

        // Delete DB record
        return (bool) $media->delete();
    }

    /**
     * Best-effort cleanup of an old/removed Cloudinary asset by URL, media_id, or public_id.
     * Safely ignores external (non-Cloudinary) URLs and never throws if remote cleanup fails.
     */
    public function deleteByUrlOrMedia(?string $url = null, ?int $mediaId = null, ?string $publicId = null): bool
    {
        if (empty($url) && empty($mediaId) && empty($publicId)) {
            return false;
        }

        try {
            $media = null;
            if ($mediaId) {
                $media = Media::find($mediaId);
            }
            if (! $media && $url) {
                $media = Media::where('secure_url', $url)->first();
            }
            if (! $media && $publicId) {
                $media = Media::where('public_id', $publicId)->first();
            }

            $checkUrl = $media?->secure_url ?? $url;
            if ($checkUrl && ProductImage::where('image_url', $checkUrl)->exists()) {
                // Still referenced by another product image — keep the cloud asset intact
                return false;
            }

            if ($media) {
                $deleted = $this->cloudinaryService->delete(
                    $media->public_id,
                    $media->resource_type ?: 'image'
                );
                $media->delete();

                return $deleted;
            }

            if ($publicId) {
                return $this->cloudinaryService->delete($publicId, 'image');
            }

            $parsed = $this->extractCloudinaryAsset($url);
            if ($parsed) {
                return $this->cloudinaryService->delete($parsed['public_id'], $parsed['resource_type']);
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to clean up old cloud image: '.$e->getMessage(), [
                'url' => $url,
                'media_id' => $mediaId,
                'public_id' => $publicId,
            ]);
        }

        return false;
    }

    /**
     * Parse Cloudinary public_id and resource_type from a standard res.cloudinary.com URL.
     *
     * @return array{public_id: string, resource_type: string}|null
     */
    protected function extractCloudinaryAsset(?string $url): ?array
    {
        if (empty($url) || ! str_contains($url, 'res.cloudinary.com')) {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path)) {
            return null;
        }

        // Matches: /{cloud_name}/{resource_type}/upload/(optional transforms/)(v12345/)?{public_id}.{ext}
        if (! preg_match('#^/[^/]+/(image|video|raw)/upload/(?:.+/)?v\d+/(.+)\.[a-zA-Z0-9]+$#', $path, $matches)) {
            if (! preg_match('#^/[^/]+/(image|video|raw)/upload/(.+)\.[a-zA-Z0-9]+$#', $path, $matches)) {
                return null;
            }
        }

        $resourceType = $matches[1];
        $extractedPublicId = trim(urldecode($matches[2]), '/');

        if ($extractedPublicId === '') {
            return null;
        }

        return [
            'public_id' => $extractedPublicId,
            'resource_type' => $resourceType,
        ];
    }
}
