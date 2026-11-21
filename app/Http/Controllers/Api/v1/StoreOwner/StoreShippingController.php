<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreShippingController extends Controller
{
    /**
     * List all shipping methods for current store.
     */
    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $methods = ShippingMethod::where('store_id', $store->id)
            ->with('rates')
            ->get();

        return $this->successResponse($methods);
    }

    /**
     * Create a shipping method with optional province rate overrides.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'calculation_type' => ['required', 'string', 'in:fixed,weight_based,free,distance_based'],
            'base_cost' => ['required', 'numeric', 'min:0'],
            'cost_per_kg' => ['nullable', 'numeric', 'min:0'],
            'free_shipping_threshold' => ['nullable', 'numeric', 'min:0'],
            'estimated_delivery_days' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
            'rates' => ['nullable', 'array'],
            'rates.*.province' => ['required', 'string'],
            'rates.*.rate' => ['required', 'numeric', 'min:0'],
        ]);

        if ($validated['calculation_type'] === 'free') {
            $validated['base_cost'] = 0;
            $validated['free_shipping_threshold'] = null;
        } elseif (isset($validated['free_shipping_threshold']) && (float) $validated['free_shipping_threshold'] <= 0) {
            $validated['free_shipping_threshold'] = null;
        }

        $store = $request->user()->store;

        $method = ShippingMethod::create(array_merge($validated, [
            'store_id' => $store->id,
            'is_active' => $validated['is_active'] ?? true,
        ]));

        if (! empty($validated['rates'])) {
            foreach ($validated['rates'] as $rate) {
                ShippingRate::create([
                    'shipping_method_id' => $method->id,
                    'province' => $rate['province'],
                    'rate' => $rate['rate'],
                    'is_active' => true,
                ]);
            }
        }

        return $this->createdResponse($method->load('rates'), 'Shipping method created successfully.');
    }

    /**
     * Update shipping method.
     */
    public function update(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $method = ShippingMethod::where('store_id', $store->id)->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'calculation_type' => ['sometimes', 'string', 'in:fixed,weight_based,free,distance_based'],
            'base_cost' => ['sometimes', 'numeric', 'min:0'],
            'cost_per_kg' => ['nullable', 'numeric', 'min:0'],
            'free_shipping_threshold' => ['nullable', 'numeric', 'min:0'],
            'estimated_delivery_days' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $effectiveType = $validated['calculation_type'] ?? $method->calculation_type;
        if ($effectiveType === 'free') {
            $validated['base_cost'] = 0;
            $validated['free_shipping_threshold'] = null;
        } elseif (array_key_exists('free_shipping_threshold', $validated) && ($validated['free_shipping_threshold'] === null || (float) $validated['free_shipping_threshold'] <= 0)) {
            $validated['free_shipping_threshold'] = null;
        }

        $method->update($validated);

        return $this->successResponse($method->load('rates'), 'Shipping method updated successfully.');
    }

    /**
     * Delete shipping method.
     */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $method = ShippingMethod::where('store_id', $store->id)->findOrFail($id);
        $method->delete();

        return $this->successResponse(null, 'Shipping method deleted.');
    }
}
