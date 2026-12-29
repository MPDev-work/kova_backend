<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class StorePromotionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);
        $promotions = Promotion::where('store_id', $store->id)
            ->latest()
            ->paginate($perPage);

        return $this->successResponse($promotions);
    }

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
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'discount_type' => ['required', 'string', 'in:percentage,fixed_amount'],
            'discount_value' => $discountValueRules,
            'min_order_amount' => ['nullable', 'numeric', 'min:0'],
            'max_discount_amount' => ['nullable', 'numeric', 'min:0'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'is_active' => ['nullable', 'boolean'],
            'applicable_to' => ['nullable', 'string', 'in:all,category,product'],
            'applicable_ids' => ['nullable', 'array'],
        ]);

        $startAt = Carbon::parse($validated['start_date'])->utc();
        $endAt = Carbon::parse($validated['end_date'])->utc();
        $minStart = now('Asia/Phnom_Penh')->startOfDay()->utc();

        if ($startAt->lt($minStart)) {
            return $this->errorResponse('Start date must be today or later.', [
                'start_date' => ['Start date must be today or later.'],
            ], 422);
        }

        $store = $request->user()->store;

        $promotion = Promotion::create(array_merge($validated, [
            'store_id' => $store->id,
            'code' => strtoupper(trim($validated['code'])),
            'name' => trim((string) ($validated['name'] ?? '')),
            'start_date' => $startAt,
            'end_date' => $endAt,
            'is_active' => $validated['is_active'] ?? true,
        ]));

        if ($promotion->is_active) {
            $discountText = $promotion->discount_type === 'percentage'
                ? rtrim(rtrim(number_format((float) $promotion->discount_value, 2, '.', ''), '0'), '.').'% off'
                : '$'.number_format((float) $promotion->discount_value, 2).' off';
            $promoBody = "Use code {$promotion->code} for {$discountText}";

            $store->followers()
                ->select(['users.id', 'users.notification_preferences'])
                ->where('users.id', '!=', $request->user()->id)
                ->chunkById(200, function ($followers) use ($store, $promotion, $promoBody): void {
                    foreach ($followers as $follower) {
                        if (! $follower instanceof User || ! $follower->allowsNotification('store_promotions')) {
                            continue;
                        }
                        UserNotification::create([
                            'user_id' => $follower->id,
                            'type' => 'promotion',
                            'title' => "New voucher from {$store->name}",
                            'body' => $promoBody,
                            'avatar_url' => $store->logo,
                            'action_url' => "/store/{$store->slug}",
                            'data' => [
                                'store_id' => $store->id,
                                'store_slug' => $store->slug,
                                'promotion_id' => $promotion->id,
                                'code' => $promotion->code,
                                'sender_name' => $store->name,
                            ],
                        ]);
                    }
                }, 'users.id', 'id');
        }

        return $this->createdResponse($promotion, 'Promotion created successfully.');
    }

    public function update(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $promotion = Promotion::where('store_id', $store->id)->findOrFail($id);

        if ($request->has('code')) {
            $request->merge([
                'code' => strtoupper(trim((string) $request->input('code', ''))),
            ]);
        }

        $validated = $request->validate([
            'code' => ['sometimes', 'string', 'max:50', 'unique:promotions,code,'.$promotion->id],
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'discount_type' => ['sometimes', 'string', 'in:percentage,fixed_amount'],
            'discount_value' => ['sometimes', 'numeric', 'min:0.01'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0'],
            'max_discount_amount' => ['nullable', 'numeric', 'min:0'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after:start_date'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $effectiveType = $validated['discount_type'] ?? $promotion->discount_type;
        $effectiveValue = isset($validated['discount_value'])
            ? (float) $validated['discount_value']
            : (float) $promotion->discount_value;

        if ($effectiveType === 'percentage' && $effectiveValue > 100) {
            return $this->errorResponse('Percentage discount cannot exceed 100%.', [
                'discount_value' => ['The discount value must not be greater than 100 for percentage promotions.'],
            ], 422);
        }

        if (array_key_exists('name', $validated)) {
            $validated['name'] = trim((string) ($validated['name'] ?? ''));
        }
        if (array_key_exists('start_date', $validated) && $validated['start_date']) {
            $validated['start_date'] = Carbon::parse($validated['start_date'])->utc();
        }
        if (array_key_exists('end_date', $validated) && $validated['end_date']) {
            $validated['end_date'] = Carbon::parse($validated['end_date'])->utc();
        }

        $promotion->update($validated);

        return $this->successResponse($promotion, 'Promotion updated successfully.');
    }

    public function destroy(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $promotion = Promotion::where('store_id', $store->id)->findOrFail($id);
        $promotion->delete();

        return $this->successResponse(null, 'Promotion deleted.');
    }
}
