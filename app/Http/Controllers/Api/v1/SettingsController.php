<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class SettingsController extends Controller
{
    /**
     * Get public platform settings for frontend / mobile app bootstrapping.
     */
    public function index(): JsonResponse
    {
        $publicSettings = PlatformSetting::where('is_public', true)->get();

        $formatted = [];
        foreach ($publicSettings as $setting) {
            $formatted[$setting->key] = match ($setting->type) {
                'number' => is_numeric($setting->value) ? (float) $setting->value : $setting->value,
                'boolean' => filter_var($setting->value, FILTER_VALIDATE_BOOLEAN),
                'json' => json_decode($setting->value, true) ?? $setting->value,
                default => $setting->value,
            };
        }

        $formatted['services'] = [
            'google_oauth_enabled' => ! empty(config('services.google.client_id')) && ! empty(config('services.google.client_secret')),
            'cloudinary_enabled' => ! empty(config('cloudinary.cloud_name')) && ! empty(config('cloudinary.api_key')) && ! empty(config('cloudinary.api_secret')),
            'bakong_environment' => config('bakong.environment', 'production'),
            'acleda_enabled' => (bool) config('acleda.enabled', true),
        ];

        $formatted['stats'] = Cache::remember('public_platform_stats', 60, function (): array {
            return [
                'total_users' => User::where('status', 'active')->count(),
                'total_products' => Product::published()
                    ->whereHas('store', fn ($q) => $q->where('status', 'approved'))
                    ->count(),
                'total_stores' => Store::where('status', 'approved')->count(),
                'verified_stores' => Store::where('status', 'approved')
                    ->where('is_verified', true)
                    ->count(),
                'total_categories' => Category::where('is_active', true)->count(),
            ];
        });

        return $this->successResponse($formatted);
    }
}
