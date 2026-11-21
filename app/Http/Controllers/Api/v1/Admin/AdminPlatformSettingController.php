<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PlatformSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AdminPlatformSettingController extends Controller
{
    /**
     * List all platform settings grouped.
     */
    public function index(Request $request): JsonResponse
    {
        $settings = PlatformSetting::orderBy('group')->orderBy('key')->get();

        return $this->successResponse($settings->groupBy('group'));
    }

    /**
     * Update platform settings in bulk or individually.
     */
    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'settings' => ['required', 'array'],
            'settings.*.key' => ['required', 'string'],
            'settings.*.value' => ['nullable'],
        ]);

        $updated = [];
        foreach ($request->input('settings') as $item) {
            $key = $item['key'];
            $value = $item['value'];

            $setting = PlatformSetting::where('key', $key)->first();
            if ($setting) {
                $old = $setting->value;
                $setting->value = is_array($value) ? json_encode($value) : (string) $value;
                $setting->save();
                Cache::forget("platform_setting_{$key}");

                $updated[] = $setting;
                AuditLog::log('platform_setting_updated', PlatformSetting::class, $setting->id, null, ['val' => $old], ['val' => $setting->value], $request->user()->id);
            }
        }

        return $this->successResponse($updated, 'Platform settings updated successfully.');
    }
}
