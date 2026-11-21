<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(
        protected OrderService $orderService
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

        $order = Order::where('user_id', $user->id)
            ->where(function ($q) use ($orderNumberOrId) {
                $q->where('order_number', $orderNumberOrId)->orWhere('id', $orderNumberOrId);
            })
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
     * Cancel an order if it is still pending.
     */
    public function cancel(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $order = Order::where('user_id', $user->id)->findOrFail($id);

        if ($order->payment_status !== 'pending' || $order->status !== 'pending') {
            return $this->errorResponse('Cannot cancel an order that is already paid, partially paid, or processing.', null, 422);
        }

        $reason = $request->input('reason', 'Cancelled by customer');
        $this->orderService->cancelOrder($order, $reason, $user);

        return $this->successResponse(null, 'Order cancelled successfully and inventory restored.');
    }
}
