<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Province;
use App\Models\ShippingMethod;
use App\Models\Store;
use App\Services\Shipping\ShippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShippingController extends Controller
{
    public function __construct(
        protected ShippingService $shippingService
    ) {}

    /**
     * List all active provinces/cities.
     */
    public function provinces(): JsonResponse
    {
        $provinces = Province::where('is_active', true)->orderBy('name')->get();

        return $this->successResponse($provinces);
    }

    /**
     * Get platform shipping options available for checkout (managed by Root Admin).
     */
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
