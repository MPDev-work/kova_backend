<?php

namespace App\Services\Cloudinary;

use App\Models\Category;
use App\Models\Media;
use App\Models\PlatformSetting;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\ReviewImage;
use App\Models\Store;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MediaService
{
    public const MAX_UPLOAD_KB = 20480;

    public const BROWSER_IMAGE_EXTENSIONS = 'jpeg,jpg,png,gif,webp,avif,bmp,ico,tif,tiff,jfif,heic,heif,apng';

    public const CHAT_AUDIO_EXTENSIONS = 'webm,weba,ogg,oga,mp3,mpga,wav,m4a,mp4a,mp4,aac,adts,mpeg,opus';

    public const FOLDERS = [
        'users' => 'kova/users',
        'stores' => 'kova/stores',
        'products' => 'kova/products',
        'categories' => 'kova/categories',
        'brands' => 'kova/brands',
        'reviews' => 'kova/reviews',
        'documents' => 'kova/documents',
        'messages' => 'kova/messages',
        'branding' => 'kova/branding',
    ];

    public function __construct(
        protected CloudinaryService $cloudinaryService
    ) {}

    public function uploadMedia(
        UploadedFile $file,
        User $user,
        string $folderType = 'products',
        ?int $storeId = null,
        string $preset = 'standard'
    ): Media {
        $folder = self::FOLDERS[$folderType] ?? 'kova/general';
        $options = $this->buildUploadOptions($file, $preset, $folderType);

        $result = $this->cloudinaryService->upload($file, $folder, $options);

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

    protected function buildUploadOptions(UploadedFile $file, string $preset, string $folderType): array
    {
        $mime = strtolower((string) $file->getMimeType());
        $ext = strtolower((string) $file->getClientOriginalExtension());

        $audioExts = explode(',', self::CHAT_AUDIO_EXTENSIONS);
        if (str_starts_with($mime, 'audio/') || ($folderType === 'messages' && in_array($ext, $audioExts, true))) {
            return [
                'resource_type' => 'video',
                'format' => 'mp3',
            ];
        }

        if (
            str_starts_with($mime, 'video/')
            || $mime === 'application/pdf'
            || $ext === 'pdf'
            || $ext === 'ico'
            || str_contains($mime, 'icon')
        ) {
            return [];
        }

        if ($preset === 'full') {
            return [];
        }

        if ($preset === 'banner') {
            return [
                'transformation' => [
                    ['width' => 2560, 'height' => 1440, 'crop' => 'limit', 'quality' => 'auto'],
                ],
            ];
        }

        if ($preset === 'avatar' || $preset === 'logo') {
            return [
                'transformation' => [
                    ['width' => 256, 'height' => 256, 'crop' => 'limit', 'quality' => 'auto'],
                ],
            ];
        }

        $maxW = 1280;
        $maxH = 720;
        $realPath = $file->getRealPath();
        if (is_string($realPath) && $realPath !== '') {
            $dimensions = @getimagesize($realPath);
            if (is_array($dimensions) && isset($dimensions[0], $dimensions[1]) && $dimensions[1] > $dimensions[0]) {
                $maxW = 720;
                $maxH = 1280;
            }
        }

        return [
            'transformation' => [
                ['width' => $maxW, 'height' => $maxH, 'crop' => 'limit', 'quality' => 'auto'],
            ],
        ];
    }

    public function canUserDeleteMedia(Media $media, User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ((int) $media->user_id === (int) $user->id) {
            return true;
        }

        if ($media->store_id && $user->store && (int) $media->store_id === (int) $user->store->id) {
            return true;
        }

        return false;
    }

    public function deleteMedia(Media $media, User $user): bool
    {
        if (! $this->canUserDeleteMedia($media, $user)) {
            throw new AuthorizationException('You are not authorized to delete this media asset.');
        }

        if ($this->isAssetStillReferenced($media->secure_url, $media->id)) {
            return false;
        }

        $this->cloudinaryService->delete($media->public_id, $media->resource_type ?: 'image');

        return (bool) $media->delete();
    }

    public function scheduleDeleteMedia(Media $media, User $user): void
    {
        if (! $this->canUserDeleteMedia($media, $user)) {
            throw new AuthorizationException('You are not authorized to delete this media asset.');
        }

        $this->scheduleBulkDelete([[
            'url' => $media->secure_url,
            'media_id' => $media->id,
            'public_id' => $media->public_id,
            'resource_type' => $media->resource_type ?: 'image',
        ]]);
    }

    public function resolveMedia(?string $url = null, ?int $mediaId = null, ?string $publicId = null): ?Media
    {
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
        if (! $media && $url) {
            $parsed = $this->extractCloudinaryAsset($url);
            if ($parsed) {
                $media = Media::where('public_id', $parsed['public_id'])->first();
            }
        }

        return $media;
    }

    public function scheduleDeleteByUrlOrMedia(
        ?string $url = null,
        ?int $mediaId = null,
        ?string $publicId = null,
        ?string $resourceType = null
    ): void {
        if (empty($url) && empty($mediaId) && empty($publicId)) {
            return;
        }

        $this->scheduleBulkDelete([[
            'url' => $url,
            'media_id' => $mediaId,
            'public_id' => $publicId,
            'resource_type' => $resourceType,
        ]]);
    }

    public function scheduleDeleteByUrlOrMediaForUser(
        User $user,
        ?string $url = null,
        ?int $mediaId = null,
        ?string $publicId = null,
        ?string $resourceType = null
    ): void {
        $this->scheduleBulkDeleteForUser($user, [[
            'url' => $url,
            'media_id' => $mediaId,
            'public_id' => $publicId,
            'resource_type' => $resourceType,
        ]]);
    }

    public function scheduleBulkDeleteForUser(User $user, array $items): int
    {
        $targets = [];

        foreach ($items as $item) {
            $url = isset($item['url']) && is_string($item['url']) && trim($item['url']) !== ''
                ? trim($item['url'])
                : null;
            $mediaId = isset($item['media_id']) && is_numeric($item['media_id']) && (int) $item['media_id'] > 0
                ? (int) $item['media_id']
                : null;
            $publicId = isset($item['public_id']) && is_string($item['public_id']) && trim($item['public_id']) !== ''
                ? trim($item['public_id'])
                : null;
            $resourceType = isset($item['resource_type']) && is_string($item['resource_type']) && trim($item['resource_type']) !== ''
                ? trim($item['resource_type'])
                : null;

            if ($url === null && $mediaId === null && $publicId === null) {
                continue;
            }

            $media = $this->resolveMedia($url, $mediaId, $publicId);
            if (! $media || ! $this->canUserDeleteMedia($media, $user)) {
                continue;
            }

            $targets[] = [
                'media_id' => $media->id,
                'url' => $media->secure_url,
                'public_id' => $media->public_id,
                'resource_type' => $media->resource_type ?: ($resourceType ?: 'image'),
                'user_id' => $user->id,
            ];
        }

        if (empty($targets)) {
            return 0;
        }

        $this->scheduleBulkDelete($targets);

        return count($targets);
    }

    public function scheduleBulkDelete(array $items): void
    {
        $normalized = [];
        $seen = [];

        foreach ($items as $item) {
            $url = isset($item['url']) && is_string($item['url']) && trim($item['url']) !== ''
                ? trim($item['url'])
                : null;
            $mediaId = isset($item['media_id']) && is_numeric($item['media_id']) && (int) $item['media_id'] > 0
                ? (int) $item['media_id']
                : null;
            $publicId = isset($item['public_id']) && is_string($item['public_id']) && trim($item['public_id']) !== ''
                ? trim($item['public_id'])
                : null;
            $resourceType = isset($item['resource_type']) && is_string($item['resource_type']) && trim($item['resource_type']) !== ''
                ? trim($item['resource_type'])
                : null;
            $userId = isset($item['user_id']) && is_numeric($item['user_id']) && (int) $item['user_id'] > 0
                ? (int) $item['user_id']
                : null;

            if ($url === null && $mediaId === null && $publicId === null) {
                continue;
            }

            $dedupeKey = ($mediaId ?? '').'|'.($publicId ?? '').'|'.($url ?? '').'|'.($userId ?? '');
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $normalized[] = [
                'url' => $url,
                'media_id' => $mediaId,
                'public_id' => $publicId,
                'resource_type' => $resourceType,
                'user_id' => $userId,
            ];
        }

        if (empty($normalized)) {
            return;
        }

        dispatch(static function () use ($normalized): void {
            app(self::class)->deleteMany($normalized);
        })->afterResponse();
    }

    public function deleteMany(array $items): int
    {
        $deletedCount = 0;

        foreach ($items as $item) {
            $user = null;
            if (isset($item['user_id']) && is_numeric($item['user_id']) && (int) $item['user_id'] > 0) {
                $user = User::find((int) $item['user_id']);
                if (! $user) {
                    continue;
                }
            }

            if ($this->deleteByUrlOrMedia(
                $item['url'] ?? null,
                $item['media_id'] ?? null,
                $item['public_id'] ?? null,
                $item['resource_type'] ?? null,
                $user
            )) {
                $deletedCount++;
            }
        }

        return $deletedCount;
    }

    public function isAssetStillReferenced(?string $url, ?int $mediaId = null): bool
    {
        if ($mediaId && (ProductImage::where('media_id', $mediaId)->exists() || ReviewImage::where('media_id', $mediaId)->exists())) {
            return true;
        }

        if (! $url) {
            return false;
        }

        if (ProductImage::where('image_url', $url)->exists()) {
            return true;
        }

        if (ReviewImage::where('image_url', $url)->exists()) {
            return true;
        }

        if (ProductVariant::where('image_url', $url)->exists()) {
            return true;
        }

        if (User::where('avatar', $url)->exists()) {
            return true;
        }

        if (Store::where('logo', $url)->orWhere('banner', $url)->exists()) {
            return true;
        }

        if (Category::where('image', $url)->exists()) {
            return true;
        }

        if (PlatformSetting::where('value', $url)->exists()) {
            return true;
        }

        if (SupportTicket::whereJsonContains('attachments', $url)->exists()) {
            return true;
        }

        if (SupportTicketMessage::whereJsonContains('attachments', $url)->exists()) {
            return true;
        }

        if ($this->isUrlInSupportTicketMessageMetadata($url)) {
            return true;
        }

        return false;
    }

    protected function isUrlInSupportTicketMessageMetadata(string $url): bool
    {
        if (
            SupportTicketMessage::whereNotNull('metadata')
                ->where(function ($q) use ($url) {
                    $q->where('metadata->voice->url', $url)
                        ->orWhere('metadata->receipt->image_url', $url)
                        ->orWhere('metadata->context_card->image_url', $url);
                })
                ->exists()
        ) {
            return true;
        }

        $query = SupportTicketMessage::whereNotNull('metadata')->select(['id', 'metadata']);

        $tokens = preg_split('/[^A-Za-z0-9.-]+/', $url) ?: [];
        usort($tokens, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $longestToken = $tokens[0] ?? '';
        if (strlen($longestToken) >= 4) {
            $query->where('metadata', 'like', '%'.$longestToken.'%');
        }

        foreach ($query->cursor() as $message) {
            $metadata = $message->metadata;
            if (! is_array($metadata)) {
                continue;
            }
            $found = false;
            array_walk_recursive($metadata, static function ($value) use ($url, &$found): void {
                if (is_string($value) && $value === $url) {
                    $found = true;
                }
            });
            if ($found) {
                return true;
            }
        }

        return false;
    }

    public function deleteByUrlOrMedia(
        ?string $url = null,
        ?int $mediaId = null,
        ?string $publicId = null,
        ?string $resourceType = null,
        ?User $user = null
    ): bool {
        if (empty($url) && empty($mediaId) && empty($publicId)) {
            return false;
        }

        try {
            $parsed = $url ? $this->extractCloudinaryAsset($url) : null;
            $media = $this->resolveMedia($url, $mediaId, $publicId);

            if ($user !== null && (! $media || ! $this->canUserDeleteMedia($media, $user))) {
                return false;
            }

            $checkUrl = $media?->secure_url ?? $url;
            $checkMediaId = $media?->id ?? $mediaId;
            if ($this->isAssetStillReferenced($checkUrl, $checkMediaId)) {
                return false;
            }

            if ($media) {
                $deleted = $this->cloudinaryService->delete(
                    $media->public_id,
                    $media->resource_type ?: ($resourceType ?: 'image')
                );
                $media->delete();

                return $deleted;
            }

            if ($publicId) {
                return $this->cloudinaryService->delete($publicId, $resourceType ?: 'image');
            }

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

    public function extractCloudinaryAsset(?string $url): ?array
    {
        if (empty($url) || ! str_contains($url, 'res.cloudinary.com')) {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path)) {
            return null;
        }

        if (! preg_match('#^/[^/]+/(image|video|raw)/upload/(.+)$#', $path, $matches)) {
            return null;
        }

        $resourceType = $matches[1];
        $rest = trim($matches[2], '/');

        $segments = explode('/', $rest);

        if (count($segments) > 1 && preg_match('/^s--[^\/]+--$/', $segments[0])) {
            array_shift($segments);
        }

        while (count($segments) > 1 && (str_contains($segments[0], ',') || preg_match('/^[a-z]{1,3}_[^\/]+$/', $segments[0]))) {
            array_shift($segments);
        }

        if (count($segments) > 1 && preg_match('/^v\d+$/', $segments[0])) {
            array_shift($segments);
        }

        $assetPath = trim(urldecode(implode('/', $segments)), '/');
        if ($assetPath === '') {
            return null;
        }

        $extractedPublicId = $resourceType === 'raw'
            ? $assetPath
            : preg_replace('/\.[a-zA-Z0-9]+$/', '', $assetPath);

        $extractedPublicId = trim((string) $extractedPublicId, '/');
        if ($extractedPublicId === '') {
            return null;
        }

        return [
            'public_id' => $extractedPublicId,
            'resource_type' => $resourceType,
        ];
    }
}
