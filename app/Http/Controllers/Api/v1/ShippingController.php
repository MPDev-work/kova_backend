<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Province;
use App\Models\ShippingMethod;
use App\Models\Store;
use App\Services\Shipping\ShippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ShippingController extends Controller
{
    public function __construct(
        protected ShippingService $shippingService
    ) {}

    public function provinces(): JsonResponse
    {
        $loadProvinces = static fn (): array => Province::where('is_active', true)
            ->orderBy('name')
            ->get()
            ->toArray();

        $provinces = Cache::remember('active_provinces_list', 3600, $loadProvinces);
        if (! is_array($provinces)) {
            Cache::forget('active_provinces_list');
            $provinces = $loadProvinces();
            Cache::put('active_provinces_list', $provinces, 3600);
        }

        return $this->successResponse($provinces);
    }

    public function methods(): JsonResponse
    {
        $methods = ShippingMethod::where('is_active', true)
            ->whereNull('store_id')
            ->with(['rates' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('id')
            ->get();

        return $this->successResponse($methods);
    }

    public function storeMethods(int $storeId, Request $request): JsonResponse
    {
        $store = Store::where('status', 'approved')->findOrFail($storeId);
        $methods = ShippingMethod::where('is_active', true)
            ->where(function ($q) use ($store) {
                $q->whereNull('store_id')
                    ->orWhere('store_id', $store->id);
            })
            ->with(['rates' => fn ($q) => $q->where('is_active', true)])
            ->orderByRaw('store_id IS NOT NULL')
            ->get();

        return $this->successResponse($methods);
    }
}
