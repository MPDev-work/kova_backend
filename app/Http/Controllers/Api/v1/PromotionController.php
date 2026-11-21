<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PromotionController extends Controller
{
    /**
     * List currently active public promotions.
     */
    public function index(Request $request): JsonResponse
    {
        $now = now();
        $query = Promotion::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '<=', $now))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $now))
            ->with('store:id,name,slug');

        if ($request->filled('store_id')) {
            $query->where('store_id', $request->input('store_id'));
        }

        $promotions = $query->orderByDesc('discount_value')->get();

        return $this->successResponse($promotions);
    }

    /**
     * Validate coupon code for checkout.
     */
    public function validateCoupon(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string'],
            'subtotal' => ['nullable', 'numeric'],
            'store_id' => ['nullable', 'integer'],
        ]);

        $code = strtoupper(trim($request->input('code')));
        $promotion = Promotion::whereRaw('UPPER(code) = ?', [$code])->first();

        if (! $promotion || ! $promotion->isValid()) {
            return $this->errorResponse('This promotion code is invalid or has expired.', null, 422);
        }

        $user = $request->user('sanctum');
        if ($user && $promotion->per_customer_limit !== null) {
            $usedByCustomer = $promotion->usages()->where('user_id', $user->id)->count();
            if ($usedByCustomer >= $promotion->per_customer_limit) {
                return $this->errorResponse('You have already reached the usage limit for this promotion code.', null, 422);
            }
        }

        // Check store eligibility if promotion is store-specific
        $storeId = $request->input('store_id');
        if ($promotion->store_id && $storeId && (int) $storeId !== (int) $promotion->store_id) {
            return $this->errorResponse('This promotion code is not valid for this store.', null, 422);
        }

        // Check minimum order amount if provided
        $subtotal = (float) $request->input('subtotal', 0);
        if ($promotion->min_order_amount && $subtotal < (float) $promotion->min_order_amount) {
            return $this->errorResponse("Minimum order amount of \${$promotion->min_order_amount} required.", null, 422);
        }

        return $this->successResponse([
            'id' => $promotion->id,
            'code' => $promotion->code,
            'name' => $promotion->name,
            'discount_type' => $promotion->discount_type,
            'discount_value' => (float) $promotion->discount_value,
            'max_discount_amount' => (float) $promotion->max_discount_amount,
        ], 'Promotion code applied successfully.');
    }
}
