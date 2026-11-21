<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Dispute;
use App\Services\Commission\CommissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminDisputeController extends Controller
{
    public function __construct(
        protected CommissionService $commissionService
    ) {}

    /**
     * List all customer/store refund disputes.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Dispute::with(['refund.childOrder', 'store:id,name', 'user:id,name,email']);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $disputes = $query->latest()->paginate($request->input('per_page', 15));

        return $this->successResponse($disputes);
    }

    /**
     * View single dispute detail.
     */
    public function show(int $id): JsonResponse
    {
        $dispute = Dispute::with(['refund.childOrder', 'store', 'user', 'resolver'])
            ->findOrFail($id);

        return $this->successResponse($dispute);
    }

    /**
     * Resolve a dispute.
     */
    public function resolve(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:resolved_customer,resolved_store,closed'],
            'admin_resolution' => ['required', 'string', 'max:2000'],
        ]);

        $dispute = Dispute::with('refund.childOrder')->findOrFail($id);
        $admin = $request->user();

        DB::transaction(function () use ($dispute, $validated, $admin): void {
            $dispute->update([
                'status' => $validated['status'],
                'admin_resolution' => $validated['admin_resolution'],
                'resolved_by' => $admin->id,
                'resolved_at' => now(),
            ]);

            // If resolved in favor of customer, update refund status and record financial ledger adjustment
            if ($validated['status'] === 'resolved_customer' && $dispute->refund) {
                $dispute->refund->update([
                    'status' => 'admin_approved',
                    'admin_notes' => $validated['admin_resolution'],
                    'processed_at' => now(),
                ]);

                $this->commissionService->processRefundForChildOrder($dispute->refund);
            } elseif ($validated['status'] === 'resolved_store' && $dispute->refund) {
                $dispute->refund->update([
                    'status' => 'rejected',
                    'admin_notes' => $validated['admin_resolution'],
                    'processed_at' => now(),
                ]);
            }

            AuditLog::log('dispute_resolved', Dispute::class, $dispute->id, $dispute->store_id, null, ['status' => $dispute->status], $admin->id);
        });

        return $this->successResponse($dispute->fresh(), 'Dispute resolved successfully.');
    }
}
