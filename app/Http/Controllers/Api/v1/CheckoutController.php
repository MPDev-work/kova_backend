<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\CheckoutSession;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    public function __construct(
        protected OrderService $orderService
    ) {}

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
            'shipping_method_id' => ['nullable', 'integer', 'exists:shipping_methods,id'],
            'shipping_methods' => ['nullable', 'array'],
            'cart_item_ids' => ['nullable', 'array'],
            'cart_item_ids.*' => ['integer', 'min:1'],
            'buy_now_item' => ['nullable', 'array'],
            'buy_now_item.product_id' => ['required_with:buy_now_item', 'integer', 'exists:products,id'],
            'buy_now_item.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'buy_now_item.quantity' => ['required_with:buy_now_item', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $billingAddress = $validated['billing_address'] ?? $validated['shipping_address'];
        $cartItemIds = ! empty($validated['cart_item_ids'])
            ? array_values(array_unique(array_map('intval', $validated['cart_item_ids'])))
            : null;
        $buyNowItem = $validated['buy_now_item'] ?? null;

        if ($validated['payment_method'] === 'bakong_khqr') {
            $result = $this->orderService->initiateKhqrCheckoutSession(
                $user,
                $validated['shipping_address'],
                $billingAddress,
                $validated['coupon_code'] ?? null,
                $validated['notes'] ?? null,
                $validated['shipping_methods'] ?? [],
                $cartItemIds,
                $buyNowItem,
                isset($validated['shipping_method_id']) ? (int) $validated['shipping_method_id'] : null
            );

            $session = $result['session'];
            $snapshot = $session->checkout_snapshot ?? [];

            return $this->createdResponse([
                'checkout_session_token' => $session->session_token,
                'order' => [
                    'id' => 0,
                    'order_number' => '',
                    'checkout_session_token' => $session->session_token,
                    'customer_name' => $validated['shipping_address']['full_name'] ?? $user->name,
                    'customer_email' => $user->email,
                    'subtotal_amount' => (float) ($snapshot['subtotal_amount'] ?? 0),
                    'shipping_amount' => (float) ($snapshot['shipping_amount'] ?? 0),
                    'discount_amount' => (float) ($snapshot['discount_amount'] ?? 0),
                    'total_amount' => (float) ($snapshot['total_amount'] ?? 0),
                    'currency' => (string) ($snapshot['currency'] ?? 'USD'),
                    'payment_status' => 'pending',
                    'status' => 'pending',
                    'payment_method' => 'bakong_khqr',
                    'created_at' => $session->created_at,
                    'store_orders' => $result['store_orders'],
                ],
            ], 'KHQR payment ready. Scan to complete your order.');
        }

        $parentOrder = $this->orderService->checkout(
            $user,
            $validated['shipping_address'],
            $billingAddress,
            $validated['payment_method'],
            $validated['coupon_code'] ?? null,
            $validated['notes'] ?? null,
            $validated['shipping_methods'] ?? [],
            $cartItemIds,
            $buyNowItem,
            isset($validated['shipping_method_id']) ? (int) $validated['shipping_method_id'] : null
        );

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
                    'khqr_payload' => ($child->payment_status !== 'paid' && $child->bakongTransaction->payment_status === 'pending')
                        ? $child->bakongTransaction->khqr_payload
                        : null,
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

    public function cancelSession(string $token, Request $request): JsonResponse
    {
        $user = $request->user();
        $session = CheckoutSession::where('user_id', $user->id)
            ->where('session_token', $token)
            ->first();

        if ($session) {
            $this->orderService->cancelCheckoutSession($session);
        }

        return $this->successResponse(null, 'Payment cancelled.');
    }
}
