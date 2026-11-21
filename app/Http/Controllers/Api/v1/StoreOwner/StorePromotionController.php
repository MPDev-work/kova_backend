<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StorePromotionController extends Controller
{
    /**
     * List promotions created by this store.
     */
    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $promotions = Promotion::where('store_id', $store->id)
            ->latest()
            ->paginate($request->input('per_page', 15));

        return $this->successResponse($promotions);
    }

    /**
     * Create a new store promotion.
     */
    public function store(Request $request): JsonResponse
    {
        $request->merge([
            'code' => strtoupper(trim((string) $request->input('code', ''))),
        ]);

        $discountValueRules = ['required', 'numeric', 'min:0'];
        if ($request->input('discount_type') === 'percentage') {
            $discountValueRules[] = 'max:100';
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:promotions,code'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'discount_type' => ['required', 'string', 'in:percentage,fixed_amount,free_shipping'],
            'discount_value' => $discountValueRules,
            'min_order_amount' => ['nullable', 'numeric', 'min:0'],
            'max_discount_amount' => ['nullable', 'numeric', 'min:0'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'is_active' => ['nullable', 'boolean'],
            'applicable_to' => ['nullable', 'string', 'in:all,category,product'],
            'applicable_ids' => ['nullable', 'array'],
        ]);

        $store = $request->user()->store;

        $promotion = Promotion::create(array_merge($validated, [
            'store_id' => $store->id,
            'code' => strtoupper(trim($validated['code'])),
            'is_active' => $validated['is_active'] ?? true,
        ]));

        return $this->createdResponse($promotion, 'Promotion created successfully.');
    }

    /**
     * Update promotion.
     */
    public function update(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $promotion = Promotion::where('store_id', $store->id)->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'discount_value' => ['sometimes', 'numeric', 'min:0'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0'],
            'max_discount_amount' => ['nullable', 'numeric', 'min:0'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (isset($validated['discount_value']) && $promotion->discount_type === 'percentage' && (float) $validated['discount_value'] > 100) {
            return $this->errorResponse('Percentage discount cannot exceed 100%.', [
                'discount_value' => ['The discount value must not be greater than 100 for percentage promotions.'],
            ], 422);
        }

        $promotion->update($validated);

        return $this->successResponse($promotion, 'Promotion updated successfully.');
    }

    /**
     * Delete promotion.
     */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $promotion = Promotion::where('store_id', $store->id)->findOrFail($id);
        $promotion->delete();

        return $this->successResponse(null, 'Promotion deleted.');
    }
}
