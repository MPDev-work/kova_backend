<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Bakong\BakongKhqrService;
use App\Services\Cart\CartService;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        protected OrderService $orderService,
        protected CartService $cartService,
        protected BakongKhqrService $khqrService
    ) {}

    /**
     * Customer order list (Parent Orders with children).
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $orders = Order::where('user_id', $user->id)
            ->parents()
            ->with(['children.store', 'children.items.product.primaryImage', 'children.bakongTransaction'])
            ->latest()
            ->paginate($request->input('per_page', 15));

        return $this->successResponse($orders);
    }

    /**
     * Show single order with all child store orders and payment status.
     */
    public function show(string $orderNumberOrId, Request $request): JsonResponse
    {
        $user = $request->user();
        $normalized = ltrim(trim($orderNumberOrId), '#');

        $order = Order::where('user_id', $user->id)
            ->when(
                ctype_digit($normalized),
                fn ($q) => $q->where('id', (int) $normalized),
                fn ($q) => $q->where('order_number', $normalized)
            )
            ->with([
                'children.store',
                'children.items.product.primaryImage',
                'children.bakongTransaction',
                'statusHistories',
            ])
            ->firstOrFail();

        return $this->successResponse($order);
    }

    /**
     * Cancel an order if it is still pending (optionally restoring items back to cart).
     */
    public function cancel(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $order = Order::where('user_id', $user->id)->findOrFail($id);

        if ($order->payment_status !== 'pending' || $order->status !== 'pending') {
            return $this->errorResponse('Cannot cancel an order that is already paid, partially paid, or processing.', null, 422);
        }

        $reason = $request->input('reason', 'Cancelled by customer');
        $restoreToCart = $request->boolean('restore_to_cart', false);

        $this->orderService->cancelOrder($order, $reason, $user, $restoreToCart);

        $responseData = null;
        if ($restoreToCart) {
            $cart = $this->cartService->getOrCreateCart($user);
            $responseData = [
                'cart' => $this->cartService->getCartSummary($cart),
            ];
        }

        return $this->successResponse(
            $responseData,
            $restoreToCart
                ? 'Payment cancelled and items moved back to your cart.'
                : 'Order cancelled successfully and inventory restored.'
        );
    }

    /**
     * Retrieve active KHQR codes for an awaiting-payment order (or regenerate if timed out).
     */
    public function khqr(string $orderNumberOrId, Request $request): JsonResponse
    {
        $user = $request->user();

        $normalized = ltrim(trim($orderNumberOrId), '#');

        $order = Order::where('user_id', $user->id)
            ->parents()
            ->when(
                ctype_digit($normalized),
                fn ($q) => $q->where('id', (int) $normalized),
                fn ($q) => $q->where('order_number', $normalized)
            )
            ->with(['children.store.bakongAccount', 'children.items.product.primaryImage', 'children.bakongTransaction'])
            ->firstOrFail();

        if ($order->status === 'cancelled') {
            return $this->errorResponse('This order has been cancelled.', null, 422);
        }

        if ($order->payment_status === 'paid') {
            return $this->errorResponse('This order has already been paid.', null, 422);
        }

        $forceRefresh = $request->boolean('refresh', false);

        foreach ($order->children as $child) {
            if ($child->payment_status !== 'paid' && $child->status !== 'cancelled') {
                $this->khqrService->generateForChildOrder($child, $order, $forceRefresh);
            }
        }

        $order->load(['children.store', 'children.items.product.primaryImage', 'children.bakongTransaction']);

        return $this->successResponse($order, 'KHQR ready for payment.');
    }
}
