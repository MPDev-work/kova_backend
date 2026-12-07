<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PromotionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $now = now();
        $query = Promotion::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '<=', $now))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $now))
            ->where(fn ($q) => $q->whereNull('usage_limit')->orWhereNull('total_used')->orWhereColumn('total_used', '<', 'usage_limit'))
            ->where(function ($q) {
                $q->whereNull('store_id')
                    ->orWhereHas('store', fn ($sq) => $sq->where('status', 'approved'));
            })
            ->with('store:id,name,slug,logo,is_verified');

        if ($request->filled('store_id')) {
            $query->where('store_id', $request->input('store_id'));
        }

        $promotions = $query->orderByDesc('discount_value')->get();

        return $this->successResponse($promotions);
    }

    public function validateCoupon(Request $request): JsonResponse
    {
        $request->validate([
            'code' => ['required', 'string'],
            'subtotal' => ['nullable', 'numeric'],
            'store_id' => ['nullable', 'integer'],
            'store_subtotals' => ['nullable', 'array'],
        ]);

        $code = strtoupper(trim($request->input('code')));
        $promotion = Promotion::with('store:id,name,slug,logo,is_verified,status')
            ->where('code', $code)
            ->first();

        if (! $promotion || ! $promotion->isValid() || ($promotion->store_id !== null && $promotion->store?->status !== 'approved')) {
            return $this->errorResponse('This promotion code is invalid or has expired.', null, 422);
        }

        $user = $request->user('sanctum');
        if ($user && $promotion->per_customer_limit !== null) {
            $usedByCustomer = $promotion->usages()->where('user_id', $user->id)->count();
            if ($usedByCustomer >= $promotion->per_customer_limit) {
                return $this->errorResponse('You have already reached the usage limit for this promotion code.', null, 422);
            }
        }

        $storeSubtotals = $request->input('store_subtotals');
        $hasStoreSubtotals = is_array($storeSubtotals) && count($storeSubtotals) > 0;
        $storeName = $promotion->store?->name ?? 'this store';

        $storeId = $request->input('store_id');
        if ($promotion->store_id && $storeId && (int) $storeId !== (int) $promotion->store_id) {
            return $this->errorResponse("This voucher only applies to products from {$storeName}.", null, 422);
        }

        if ($promotion->store_id) {
            if ($hasStoreSubtotals) {
                $matchedKey = null;
                foreach ($storeSubtotals as $sid => $sub) {
                    if ((int) $sid === (int) $promotion->store_id) {
                        $matchedKey = $sid;
                        break;
                    }
                }

                if ($matchedKey === null) {
                    return $this->errorResponse("This voucher only applies to products from {$storeName}.", null, 422);
                }

                $eligibleSubtotal = (float) $storeSubtotals[$matchedKey];
                if ($promotion->min_order_amount && $eligibleSubtotal < (float) $promotion->min_order_amount) {
                    return $this->errorResponse("Minimum order of \${$promotion->min_order_amount} from {$storeName} is required.", null, 422);
                }
            } elseif ($request->filled('subtotal')) {
                $subtotal = (float) $request->input('subtotal');
                if ($promotion->min_order_amount && $subtotal < (float) $promotion->min_order_amount) {
                    return $this->errorResponse("Minimum order of \${$promotion->min_order_amount} from {$storeName} is required.", null, 422);
                }
            }
        } else {
            if ($request->filled('subtotal')) {
                $subtotal = (float) $request->input('subtotal');
                if ($promotion->min_order_amount && $subtotal < (float) $promotion->min_order_amount) {
                    return $this->errorResponse("Minimum order amount of \${$promotion->min_order_amount} required.", null, 422);
                }
            }
        }

        return $this->successResponse([
            'id' => $promotion->id,
            'store_id' => $promotion->store_id,
            'store' => $promotion->store ? [
                'id' => $promotion->store->id,
                'name' => $promotion->store->name,
                'slug' => $promotion->store->slug,
                'logo' => $promotion->store->logo,
                'is_verified' => (bool) $promotion->store->is_verified,
            ] : null,
            'code' => $promotion->code,
            'name' => $promotion->name,
            'discount_type' => $promotion->discount_type,
            'discount_value' => (float) $promotion->discount_value,
            'min_order_amount' => $promotion->min_order_amount !== null ? (float) $promotion->min_order_amount : null,
            'max_discount_amount' => $promotion->max_discount_amount !== null ? (float) $promotion->max_discount_amount : null,
        ], $promotion->store ? "Voucher {$promotion->code} applied for {$storeName}." : 'Promotion code applied successfully.');
    }
}
