<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    public function __construct(
        protected OrderService $orderService
    ) {}

    /**
     * Process checkout for the authenticated customer.
     */
    public function checkout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'shipping_address' => ['required', 'array'],
            'shipping_address.full_name' => ['required', 'string', 'max:255'],
            'shipping_address.phone' => ['required', 'string', 'max:20'],
            'shipping_address.address_line_1' => ['required', 'string', 'max:255'],
            'shipping_address.address_line_2' => ['nullable', 'string', 'max:255'],
            'shipping_address.province' => ['required', 'string', 'max:100'],
            'shipping_address.district' => ['nullable', 'string', 'max:100'],
            'shipping_address.commune' => ['nullable', 'string', 'max:100'],
            'shipping_address.postal_code' => ['nullable', 'string', 'max:20'],
            'billing_address' => ['nullable', 'array'],
            'payment_method' => ['required', 'string', 'in:bakong_khqr,cod'],
            'coupon_code' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:500'],
            'shipping_methods' => ['nullable', 'array'], // [store_id => method_id]
        ]);

        $user = $request->user();
        $billingAddress = $validated['billing_address'] ?? $validated['shipping_address'];

        $parentOrder = $this->orderService->checkout(
            $user,
            $validated['shipping_address'],
            $billingAddress,
            $validated['payment_method'],
            $validated['coupon_code'] ?? null,
            $validated['notes'] ?? null,
            $validated['shipping_methods'] ?? []
        );

        // Format response with KHQR information for each child order
        $childOrdersData = [];
        foreach ($parentOrder->children as $child) {
            $childOrdersData[] = [
                'id' => $child->id,
                'order_number' => $child->order_number,
                'store' => [
                    'id' => $child->store->id,
                    'name' => $child->store->name,
                    'slug' => $child->store->slug,
                    'logo' => $child->store->logo,
                ],
                'subtotal_amount' => (float) $child->subtotal_amount,
                'shipping_amount' => (float) $child->shipping_amount,
                'discount_amount' => (float) $child->discount_amount,
                'total_amount' => (float) $child->total_amount,
                'currency' => $child->currency,
                'payment_status' => $child->payment_status,
                'status' => $child->status,
                'items' => $child->items,
                'khqr' => $child->bakongTransaction ? [
                    'bill_number' => $child->bakongTransaction->bill_number,
                    'amount' => (float) $child->bakongTransaction->amount,
                    'currency' => $child->bakongTransaction->currency,
                    'khqr_payload' => $child->bakongTransaction->khqr_payload,
                    'qr_md5' => $child->bakongTransaction->qr_md5,
                    'expires_at' => $child->bakongTransaction->expires_at,
                    'payment_status' => $child->bakongTransaction->payment_status,
                ] : null,
            ];
        }

        return $this->createdResponse([
            'order' => [
                'id' => $parentOrder->id,
                'order_number' => $parentOrder->order_number,
                'customer_name' => $parentOrder->customer_name,
                'customer_email' => $parentOrder->customer_email,
                'subtotal_amount' => (float) $parentOrder->subtotal_amount,
                'shipping_amount' => (float) $parentOrder->shipping_amount,
                'discount_amount' => (float) $parentOrder->discount_amount,
                'total_amount' => (float) $parentOrder->total_amount,
                'currency' => $parentOrder->currency,
                'payment_status' => $parentOrder->payment_status,
                'status' => $parentOrder->status,
                'payment_method' => $parentOrder->payment_method,
                'created_at' => $parentOrder->created_at,
                'store_orders' => $childOrdersData,
            ],
        ], 'Checkout completed successfully. Orders created.');
    }
}
