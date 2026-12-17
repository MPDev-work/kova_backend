<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\BakongTransaction;
use App\Models\Order;
use App\Services\Bakong\BakongKhqrService;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Bakong\BakongVerificationService;
use App\Services\Cart\CartService;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        protected OrderService $orderService,
        protected CartService $cartService,
        protected BakongKhqrService $khqrService,
        protected BakongVerificationService $verificationService,
        protected BakongTransactionService $transactionService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $orders = Order::where('user_id', $user->id)
            ->parents()
            ->with(['children.store', 'children.items.product.primaryImage', 'children.items.variant', 'children.bakongTransaction'])
            ->latest()
            ->paginate($perPage);

        return $this->successResponse($orders);
    }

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
                'children.items.variant',
                'children.bakongTransaction',
                'statusHistories',
            ])
            ->firstOrFail();

        return $this->successResponse($order);
    }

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
            ->with(['children.store.bakongAccount', 'children.items.product.primaryImage', 'children.items.variant', 'children.bakongTransaction'])
            ->firstOrFail();

        if ($order->status === 'cancelled') {
            return $this->errorResponse('This order has been cancelled.', null, 422);
        }

        if ($order->payment_status === 'paid') {
            return $this->errorResponse('This order has already been paid.', null, 422);
        }

        $forceRefresh = $request->boolean('refresh', false);

        foreach ($order->children as $child) {
            if ($child->payment_status === 'paid' || $child->status === 'cancelled') {
                continue;
            }

            if ($forceRefresh) {
                $priorTx = BakongTransaction::where('child_order_id', $child->id)
                    ->whereIn('payment_status', ['pending', 'expired'])
                    ->latest('id')
                    ->first();

                if (
                    $priorTx
                    && ($priorTx->payment_status === 'pending' || $priorTx->isWithinLateRecoveryWindow())
                ) {
                    try {
                        $verification = $this->verificationService->verifyTransaction($priorTx, false);
                    } catch (\Throwable) {
                        $verification = null;
                    }

                    if (is_array($verification) && ! empty($verification['verified'])) {
                        $this->transactionService->markAsSuccessful($priorTx, $verification);
                        $child->refresh();
                    }
                }
            }

            if ($child->payment_status !== 'paid' && $child->status !== 'cancelled') {
                $this->khqrService->generateForChildOrder($child, $order, $forceRefresh);
            }
        }

        $order->refresh();
        if ($order->payment_status === 'paid') {
            return $this->errorResponse('This order has already been paid.', null, 422);
        }

        $order->load(['children.store', 'children.items.product.primaryImage', 'children.items.variant', 'children.bakongTransaction']);

        return $this->successResponse($order, 'KHQR ready for payment.');
    }
}
