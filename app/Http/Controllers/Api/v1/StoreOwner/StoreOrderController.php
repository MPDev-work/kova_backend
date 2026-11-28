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
            ->with(['parent:id,order_number', 'items', 'bakongTransaction']);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->input('payment_status'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $orderSearch = ltrim($search, '#');
            $orderPattern = stripos($orderSearch, 'ORD-') === 0 ? "{$orderSearch}%" : "%{$orderSearch}%";
            $query->where(function ($q) use ($search, $orderPattern) {
                $q->where('order_number', 'like', $orderPattern)
                    ->orWhereHas('parent', fn ($pq) => $pq->where('order_number', 'like', $orderPattern))
                    ->orWhere('customer_name', 'like', "%{$search}%");
            });
        }

        $orders = $query->latest()->paginate($request->input('per_page', 15));
        $orders->getCollection()->transform(fn (Order $ord) => $this->syncDisplayOrderNumber($ord));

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
            ->with(['parent:id,order_number', 'items', 'statusHistories', 'bakongTransaction', 'commission'])
            ->findOrFail($id);

        return $this->successResponse($this->syncDisplayOrderNumber($order));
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

            $this->orderService->syncParentOrderStatus($order, $request->user()->id);
        }

        AuditLog::log('order_status_updated', Order::class, $order->id, $store->id, ['status' => $oldStatus], ['status' => $order->status], $request->user()->id);

        $order->loadMissing('parent:id,order_number');

        return $this->successResponse($this->syncDisplayOrderNumber($order), 'Order status updated successfully.');
    }

    /**
     * Sync displayed order_number on child orders to match the customer-facing parent order_number.
     */
    private function syncDisplayOrderNumber(Order $order): Order
    {
        $rawChildNumber = (string) $order->order_number;
        $parentNumber = $order->parent?->order_number
            ?? preg_replace('/-S\d+$/', '', $rawChildNumber);

        $order->setAttribute('child_order_number', $rawChildNumber);
        $order->setAttribute('parent_order_number', $parentNumber);
        $order->setAttribute('order_number', $parentNumber);

        return $order;
    }
}
