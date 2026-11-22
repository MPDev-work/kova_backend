<?php

namespace App\Services\Shipping;

use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Models\Store;

class ShippingService
{
    /**
     * Calculate shipping fee for a store order.
     */
    public function calculateStoreShipping(
        Store $store,
        ?int $shippingMethodId,
        string $province,
        float $subtotal,
        float $totalWeightKg = 0.0
    ): array {
        $method = null;
        if ($shippingMethodId) {
            $method = ShippingMethod::where('is_active', true)
                ->where(function ($q) use ($store) {
                    $q->whereNull('store_id')
                        ->orWhere('store_id', $store->id);
                })
                ->find($shippingMethodId);
        }

        // Default to first active platform shipping method (or store fallback) if not specified
        if (! $method) {
            $method = ShippingMethod::where('is_active', true)
                ->where(function ($q) use ($store) {
                    $q->whereNull('store_id')
                        ->orWhere('store_id', $store->id);
                })
                ->orderByRaw('store_id IS NOT NULL')
                ->first();
        }

        if (! $method) {
            return [
                'shipping_method_id' => null,
                'shipping_method_name' => 'Standard Shipping',
                'shipping_fee' => 0.00,
                'estimated_days' => '2-3 days',
            ];
        }

        if ($method->calculation_type === 'free') {
            return [
                'shipping_method_id' => $method->id,
                'shipping_method_name' => $method->name,
                'shipping_fee' => 0.00,
                'estimated_days' => $method->estimated_delivery_days ?? '2-3 days',
            ];
        }

        // Check if subtotal qualifies for free shipping (only when threshold > 0)
        if (
            $method->free_shipping_threshold !== null
            && (float) $method->free_shipping_threshold > 0
            && $subtotal >= (float) $method->free_shipping_threshold
        ) {
            return [
                'shipping_method_id' => $method->id,
                'shipping_method_name' => $method->name.' (Free Shipping)',
                'shipping_fee' => 0.00,
                'estimated_days' => $method->estimated_delivery_days ?? '2-3 days',
            ];
        }

        $baseCost = (float) $method->base_cost;

        // Check region-specific rate override (case-insensitive province match)
        $regionRate = ShippingRate::where('shipping_method_id', $method->id)
            ->whereRaw('LOWER(province) = ?', [strtolower(trim($province))])
            ->where('is_active', true)
            ->first();

        if ($regionRate) {
            $baseCost = (float) $regionRate->rate;
        }

        $weightCost = 0.0;
        if ($method->calculation_type === 'weight_based' && $method->cost_per_kg > 0) {
            $weightCost = $totalWeightKg * (float) $method->cost_per_kg;
        }

        $finalShipping = round($baseCost + $weightCost, 2);

        return [
            'shipping_method_id' => $method->id,
            'shipping_method_name' => $method->name,
            'shipping_fee' => $finalShipping,
            'estimated_days' => $method->estimated_delivery_days ?? '2-3 days',
        ];
    }
}
