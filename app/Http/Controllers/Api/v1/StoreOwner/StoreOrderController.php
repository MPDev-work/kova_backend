<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\UserNotification;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreOrderController extends Controller
{
    public function __construct(
        protected OrderService $orderService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $query = Order::where('store_id', $store->id)
            ->children()
            ->with(['parent:id,order_number', 'user:id,name,email,avatar,created_at', 'items.variant', 'items.product.primaryImage', 'bakongTransaction']);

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

        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);
        $orders = $query->latest()->paginate($perPage);

        $userIds = $orders->getCollection()
            ->pluck('user_id')
            ->filter()
            ->unique()
            ->values();
        $customerOrderCounts = $userIds->isNotEmpty()
            ? Order::where('store_id', $store->id)
                ->children()
                ->whereIn('user_id', $userIds)
                ->selectRaw('user_id, COUNT(*) as aggregate')
                ->groupBy('user_id')
                ->pluck('aggregate', 'user_id')
            : collect();

        $orders->getCollection()->transform(function (Order $ord) use ($customerOrderCounts) {
            $ord->setAttribute(
                'customer_orders_count',
                $ord->user_id ? (int) ($customerOrderCounts[$ord->user_id] ?? 1) : null
            );

            return $this->syncDisplayOrderNumber($ord);
        });

        return $this->successResponse($orders);
    }

    public function show(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $order = Order::where('store_id', $store->id)
            ->children()
            ->with(['parent:id,order_number', 'user:id,name,email,avatar,created_at', 'items.variant', 'items.product.primaryImage', 'statusHistories', 'bakongTransaction', 'commission'])
            ->findOrFail($id);

        $order->setAttribute(
            'customer_orders_count',
            $order->user_id
                ? (int) Order::where('store_id', $store->id)->children()->where('user_id', $order->user_id)->count()
                : null
        );

        return $this->successResponse($this->syncDisplayOrderNumber($order));
    }

    public function updateStatus(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:processing,shipped,delivered,completed,cancelled'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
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

        $order->loadMissing(['parent:id,order_number', 'user:id,name,email,avatar,created_at', 'items.variant', 'items.product.primaryImage']);

        if ($order->user_id && $oldStatus !== $order->status) {
            $parentNumber = $order->parent?->order_number
                ?? preg_replace('/-S\d+$/', '', (string) $order->order_number);
            $statusTitle = match ($order->status) {
                'processing' => "Order #{$parentNumber} is being prepared",
                'shipped' => "Order #{$parentNumber} has shipped",
                'delivered' => "Order #{$parentNumber} was delivered",
                'completed' => "Order #{$parentNumber} is complete",
                'cancelled' => "Order #{$parentNumber} was cancelled",
                default => "Order #{$parentNumber} status updated",
            };
            $statusBody = $store->name;
            if (! empty($order->tracking_number)) {
                $statusBody .= " · Tracking {$order->tracking_number}";
            } elseif (! empty($validated['notes'])) {
                $statusBody .= ' · '.mb_substr(trim((string) $validated['notes']), 0, 100);
            }

            UserNotification::notifyUser(
                (int) $order->user_id,
                'order',
                $statusTitle,
                $statusBody,
                "/account/orders?order={$parentNumber}",
                $store->logo,
                [
                    'order_id' => $order->parent_id ?? $order->id,
                    'order_number' => $parentNumber,
                    'store_id' => $store->id,
                    'status' => $order->status,
                    'sender_name' => $store->name,
                ]
            );
        }
        $order->setAttribute(
            'customer_orders_count',
            $order->user_id
                ? (int) Order::where('store_id', $store->id)->children()->where('user_id', $order->user_id)->count()
                : null
        );

        return $this->successResponse($this->syncDisplayOrderNumber($order), 'Order status updated successfully.');
    }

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
