<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminShippingController extends Controller
{
    public function __construct(
        protected OrderService $orderService
    ) {}

    /**
     * List all global shipping methods, logistics stats, and active shipments across Kova.
     */
    public function index(Request $request): JsonResponse
    {
        $methods = ShippingMethod::whereNull('store_id')
            ->with('rates')
            ->latest()
            ->get();

        $baseShipments = Order::whereNotNull('parent_id')->where('status', '!=', 'cancelled');

        $stats = [
            'active_methods' => $methods->where('is_active', true)->count(),
            'total_methods' => $methods->count(),
            'pending_dispatch' => (clone $baseShipments)->whereIn('status', ['pending', 'confirmed', 'processing'])->count(),
            'in_transit' => (clone $baseShipments)->where('status', 'shipped')->count(),
            'delivered' => (clone $baseShipments)->whereIn('status', ['delivered', 'completed'])->count(),
        ];

        $shipmentsQuery = Order::whereNotNull('parent_id')
            ->where('status', '!=', 'cancelled')
            ->with(['parent:id,order_number', 'store:id,name,slug,is_verified']);

        if ($request->filled('status')) {
            $shipmentsQuery->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $cleanSearch = ltrim($search, '#');
            if ($search !== '') {
                $orderPattern = stripos($cleanSearch, 'ORD-') === 0 ? "{$cleanSearch}%" : "%{$cleanSearch}%";
                $shipmentsQuery->where(function ($q) use ($search, $cleanSearch, $orderPattern) {
                    $q->where('order_number', 'like', $orderPattern)
                        ->orWhere('tracking_number', 'like', "%{$cleanSearch}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('shipping_carrier', 'like', "%{$search}%")
                        ->orWhereHas('parent', fn ($pq) => $pq->where('order_number', 'like', $orderPattern))
                        ->orWhereHas('store', fn ($sq) => $sq->where('name', 'like', "%{$search}%"));
                });
            }
        }

        $shipments = $shipmentsQuery
            ->latest()
            ->limit(50)
            ->get()
            ->map(function (Order $order) {
                $rawChild = (string) $order->order_number;
                $parentNumber = $order->parent?->order_number
                    ?? preg_replace('/-S\d+$/', '', $rawChild);
                $order->setAttribute('child_order_number', $rawChild);
                $order->setAttribute('order_number', $parentNumber);

                return $order;
            });

        return $this->successResponse([
            'stats' => $stats,
            'methods' => $methods,
            'shipments' => $shipments,
        ]);
    }

    /**
     * Create a platform-wide shipping method.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'calculation_type' => ['required', 'string', 'in:fixed,weight_based,free,distance_based'],
            'base_cost' => ['required', 'numeric', 'min:0'],
            'cost_per_kg' => ['nullable', 'numeric', 'min:0'],
            'free_shipping_threshold' => ['nullable', 'numeric', 'min:0'],
            'estimated_delivery_days' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'rates' => ['nullable', 'array'],
            'rates.*.province' => ['required', 'string'],
            'rates.*.rate' => ['required', 'numeric', 'min:0'],
        ]);

        if ($validated['calculation_type'] === 'free') {
            $validated['base_cost'] = 0;
            $validated['free_shipping_threshold'] = null;
        } elseif (isset($validated['free_shipping_threshold']) && (float) $validated['free_shipping_threshold'] <= 0) {
            $validated['free_shipping_threshold'] = null;
        }

        $method = ShippingMethod::create(array_merge($validated, [
            'store_id' => null,
            'is_active' => $validated['is_active'] ?? true,
        ]));

        if (! empty($validated['rates'])) {
            foreach ($validated['rates'] as $rate) {
                ShippingRate::create([
                    'shipping_method_id' => $method->id,
                    'province' => $rate['province'],
                    'rate' => $rate['rate'],
                    'is_active' => true,
                ]);
            }
        }

        AuditLog::log('shipping_method_created', ShippingMethod::class, $method->id, null, null, $method->toArray(), $request->user()->id);

        return $this->createdResponse($method->load('rates'), 'Shipping method created successfully.');
    }

    /**
     * Update a platform-wide shipping method.
     */
    public function update(int $id, Request $request): JsonResponse
    {
        $method = ShippingMethod::whereNull('store_id')->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'calculation_type' => ['sometimes', 'string', 'in:fixed,weight_based,free,distance_based'],
            'base_cost' => ['sometimes', 'numeric', 'min:0'],
            'cost_per_kg' => ['nullable', 'numeric', 'min:0'],
            'free_shipping_threshold' => ['nullable', 'numeric', 'min:0'],
            'estimated_delivery_days' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $effectiveType = $validated['calculation_type'] ?? $method->calculation_type;
        if ($effectiveType === 'free') {
            $validated['base_cost'] = 0;
            $validated['free_shipping_threshold'] = null;
        } elseif (array_key_exists('free_shipping_threshold', $validated) && ($validated['free_shipping_threshold'] === null || (float) $validated['free_shipping_threshold'] <= 0)) {
            $validated['free_shipping_threshold'] = null;
        }

        $old = $method->toArray();
        $method->update($validated);

        AuditLog::log('shipping_method_updated', ShippingMethod::class, $method->id, null, $old, $method->fresh()->toArray(), $request->user()->id);

        return $this->successResponse($method->load('rates'), 'Shipping method updated successfully.');
    }

    /**
     * Delete a platform-wide shipping method.
     */
    public function destroy(int $id, Request $request): JsonResponse
    {
        $method = ShippingMethod::whereNull('store_id')->findOrFail($id);
        $old = $method->toArray();
        $method->delete();

        AuditLog::log('shipping_method_deleted', ShippingMethod::class, $id, null, $old, null, $request->user()->id);

        return $this->successResponse(null, 'Shipping method deleted.');
    }

    /**
     * Update shipment tracking, carrier, and delivery status for a child order.
     */
    public function updateShipment(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:processing,shipped,delivered,completed'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'shipping_carrier' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $order = Order::whereNotNull('parent_id')->findOrFail($id);

        if ($order->status === 'cancelled') {
            return $this->errorResponse('Cannot update shipment for a cancelled order.', null, 422);
        }

        $oldStatus = $order->status;
        $order->status = $validated['status'];
        if (array_key_exists('tracking_number', $validated)) {
            $order->tracking_number = $validated['tracking_number'] ?: null;
        }
        if (array_key_exists('shipping_carrier', $validated)) {
            $order->shipping_carrier = $validated['shipping_carrier'] ?: null;
        }
        $order->save();

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'status' => $order->status,
            'notes' => $validated['notes'] ?? "Shipment updated by Root Admin from {$oldStatus} to {$order->status}",
            'changed_by' => $request->user()->id,
        ]);

        $this->orderService->syncParentOrderStatus($order, $request->user()->id);

        AuditLog::log('shipment_updated', Order::class, $order->id, $order->store_id, ['status' => $oldStatus], [
            'status' => $order->status,
            'tracking_number' => $order->tracking_number,
            'shipping_carrier' => $order->shipping_carrier,
        ], $request->user()->id);

        $order->load(['parent:id,order_number', 'store:id,name,slug,is_verified']);
        $rawChild = (string) $order->order_number;
        $parentNumber = $order->parent?->order_number ?? preg_replace('/-S\d+$/', '', $rawChild);
        $order->setAttribute('child_order_number', $rawChild);
        $order->setAttribute('order_number', $parentNumber);

        return $this->successResponse($order, 'Shipment updated successfully.');
    }
}
