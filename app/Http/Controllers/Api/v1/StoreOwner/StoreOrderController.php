<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreOrderController extends Controller
{
    public function __construct(
        protected OrderService $orderService
    ) {}

    /**
     * List child orders for this store.
     */
    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $query = Order::where('store_id', $store->id)
            ->children()
            ->with(['items', 'bakongTransaction']);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->input('payment_status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%");
            });
        }

        $orders = $query->latest()->paginate($request->input('per_page', 15));

        return $this->successResponse($orders);
    }

    /**
     * Show single store child order details.
     */
    public function show(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $order = Order::where('store_id', $store->id)
            ->children()
            ->with(['items', 'statusHistories', 'bakongTransaction', 'commission'])
            ->findOrFail($id);

        return $this->successResponse($order);
    }

    /**
     * Update order fulfillment status (processing, shipped, delivered, completed).
     */
    public function updateStatus(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:processing,shipped,delivered,completed,cancelled'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'shipping_carrier' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $store = $request->user()->store;
        $order = Order::where('store_id', $store->id)
            ->children()
            ->findOrFail($id);

        if ($order->status === 'cancelled') {
            return $this->errorResponse('Cannot update status of a cancelled order.', null, 422);
        }

        $oldStatus = $order->status;

        if ($validated['status'] === 'cancelled') {
            $this->orderService->cancelOrder($order, $validated['notes'] ?? 'Cancelled by store owner.', $request->user());
            $order->refresh();
        } else {
            $order->status = $validated['status'];
            if (! empty($validated['tracking_number'])) {
                $order->tracking_number = $validated['tracking_number'];
            }
            if (! empty($validated['shipping_carrier'])) {
                $order->shipping_carrier = $validated['shipping_carrier'];
            }
            $order->save();

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'status' => $order->status,
                'notes' => $validated['notes'] ?? "Status updated from {$oldStatus} to {$order->status}",
                'changed_by' => $request->user()->id,
            ]);
        }

        AuditLog::log('order_status_updated', Order::class, $order->id, $store->id, ['status' => $oldStatus], ['status' => $order->status], $request->user()->id);

        return $this->successResponse($order, 'Order status updated successfully.');
    }
}
