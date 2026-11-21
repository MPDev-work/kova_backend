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
     * Get store shipping options for destination province.
     */
    public function storeMethods(int $storeId, Request $request): JsonResponse
    {
        $store = Store::where('status', 'approved')->findOrFail($storeId);
        $methods = ShippingMethod::where('store_id', $store->id)
            ->where('is_active', true)
            ->with(['rates' => fn ($q) => $q->where('is_active', true)])
            ->get();

        return $this->successResponse($methods);
    }
}
