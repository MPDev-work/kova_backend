<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminStoreController extends Controller
{
    /**
     * List all stores with filters.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Store::with(['owner:id,name,email,phone', 'bakongAccount'])
            ->where('status', '!=', 'rejected');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $stores = $query->withCount(['products', 'orders'])
            ->latest()
            ->paginate($request->input('per_page', 15));

        return $this->successResponse($stores);
    }

    /**
     * View store details.
     */
    public function show(int $id): JsonResponse
    {
        $store = Store::with(['owner', 'bakongAccount', 'paymentConfiguration'])
            ->withCount(['products', 'orders', 'commissions'])
            ->findOrFail($id);

        return $this->successResponse($store);
    }

    /**
     * Suspend or unsuspend store.
     */
    public function toggleSuspension(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['required', 'string', 'in:approved,suspended'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $store = Store::findOrFail($id);
        $oldStatus = $store->status;
        $store->status = $request->input('status');
        $store->save();

        AuditLog::log('store_status_changed', Store::class, $store->id, $store->id, ['status' => $oldStatus], [
            'status' => $store->status,
            'reason' => $request->input('reason'),
        ], $request->user()->id);

        return $this->successResponse($store, "Store status updated to {$store->status}.");
    }

    /**
     * Update store specific commission percentage.
     */
    public function updateCommission(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $store = Store::findOrFail($id);
        $store->commission_rate = $request->input('commission_rate');
        $store->save();

        AuditLog::log('store_commission_updated', Store::class, $store->id, $store->id, null, ['rate' => $store->commission_rate], $request->user()->id);

        return $this->successResponse($store, 'Store commission rate updated.');
    }

    /**
     * Toggle store verified badge.
     */
    public function toggleVerification(int $id, Request $request): JsonResponse
    {
        $store = Store::findOrFail($id);
        $store->is_verified = ! $store->is_verified;
        $store->save();

        return $this->successResponse($store, 'Store verification set to '.($store->is_verified ? 'verified' : 'unverified'));
    }
}
