<?php

namespace App\Services\Cloudinary;

use App\Models\Media;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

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
}
