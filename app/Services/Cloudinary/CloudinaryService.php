<?php

namespace App\Services\Cloudinary;

use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

class CloudinaryService
{
    protected ?Cloudinary $cloudinary = null;

    protected bool $isConfigured = false;

    public function __construct()
    {
        $cloudName = config('cloudinary.cloud_name');
        $apiKey = config('cloudinary.api_key');
        $apiSecret = config('cloudinary.api_secret');

        if (! empty($cloudName) && ! empty($apiKey) && ! empty($apiSecret)) {
            $this->cloudinary = new Cloudinary([
                'cloud' => [
                    'cloud_name' => $cloudName,
                    'api_key' => $apiKey,
                    'api_secret' => $apiSecret,
                ],
                'url' => [
                    'secure' => (bool) config('cloudinary.secure', true),
                ],
            ]);
            $this->isConfigured = true;
        }
    }

    public function isConfigured(): bool
    {
        return $this->isConfigured;
    }

    /**
     * Upload an uploaded file or local path to Cloudinary.
     *
     * @param  string  $folder  e.g. 'kova/products'
     */
    public function upload(UploadedFile|string $file, string $folder = 'kova/general', array $options = []): array
    {
        $filePath = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        $originalFilename = $file instanceof UploadedFile ? $file->getClientOriginalName() : basename($file);
        $fileSize = $file instanceof UploadedFile ? $file->getSize() : filesize($file);
        $mimeType = strtolower((string) ($file instanceof UploadedFile ? $file->getMimeType() : mime_content_type($file)));
        $extension = strtolower((string) ($file instanceof UploadedFile ? $file->getClientOriginalExtension() : pathinfo((string) $file, PATHINFO_EXTENSION)));

        $audioExtensions = ['webm', 'weba', 'ogg', 'oga', 'mp3', 'mpga', 'wav', 'm4a', 'mp4a', 'aac', 'adts', 'opus', 'mpeg'];
        $videoExtensions = ['mp4', 'mov'];

        if (isset($options['resource_type'])) {
            $resourceType = (string) $options['resource_type'];
        } elseif (
            str_starts_with($mimeType, 'video/')
            || str_starts_with($mimeType, 'audio/')
            || in_array($extension, array_merge($audioExtensions, $videoExtensions), true)
        ) {
            $resourceType = 'video';
        } elseif ($mimeType === 'application/pdf' || $extension === 'pdf') {
            $resourceType = 'raw';
        } else {
            $resourceType = 'image';
        }

        if (! $this->isConfigured) {
            throw new \RuntimeException(
                'Cloudinary credentials are not configured. Set CLOUDINARY_CLOUD_NAME, CLOUDINARY_API_KEY, and CLOUDINARY_API_SECRET in backend/.env.'
            );
        }

        $params = array_merge([
            'folder' => $folder,
            'resource_type' => $resourceType,
            'overwrite' => true,
        ], $options);

        $result = $this->cloudinary->uploadApi()->upload($filePath, $params);

        return [
            'public_id' => $result['public_id'],
            'secure_url' => $result['secure_url'],
            'resource_type' => $result['resource_type'] ?? $resourceType,
            'format' => $result['format'] ?? '',
            'bytes' => $result['bytes'] ?? $fileSize,
            'original_filename' => $originalFilename,
        ];
    }

    /**
     * Delete an asset from Cloudinary.
     */
    public function delete(string $publicId, string $resourceType = 'image'): bool
    {
        if (! $this->isConfigured) {
            return true;
        }

        try {
            $response = $this->cloudinary->uploadApi()->destroy($publicId, [
                'resource_type' => $resourceType,
                'invalidate' => true,
            ]);

            return ($response['result'] ?? '') === 'ok';
        } catch (\Throwable $e) {
            Log::error('Cloudinary asset deletion error: '.$e->getMessage(), ['public_id' => $publicId]);

            return false;
        }
    }
}
