<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Commission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportsController extends Controller
{
    /**
     * Platform financial and sales reports.
     */
    public function sales(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->isAdmin() && ! $user->isStoreOwner()) {
            return $this->errorResponse('Unauthorized access. Only store owners and administrators can view sales reports.', null, 403);
        }

        $storeId = null;
        if (! $user->isAdmin()) {
            $store = $user->store;
            if (! $store || ! $store->isApproved()) {
                return $this->errorResponse('An approved store is required to view store sales reports.', null, 403);
            }
            $storeId = $store->id;
        } elseif ($request->filled('store_id')) {
            $storeId = (int) $request->input('store_id');
        }

        $query = Commission::query();
        if ($storeId !== null) {
            $query->where('store_id', $storeId);
        }

        if ($request->filled('start_date')) {
            $query->where('created_at', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->where('created_at', '<=', $request->input('end_date'));
        }

        $summary = [
            'total_gross_sales' => (float) (clone $query)->sum('gross_amount'),
            'total_commission' => (float) (clone $query)->sum('commission_amount'),
            'total_net_earnings' => (float) (clone $query)->sum('net_store_amount'),
            'orders_count' => (clone $query)->count(),
        ];

        // Daily breakdown
        $daily = (clone $query)
            ->select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('SUM(gross_amount) as daily_gross'),
                DB::raw('SUM(commission_amount) as daily_commission'),
                DB::raw('SUM(net_store_amount) as daily_net'),
                DB::raw('COUNT(*) as total_orders')
            )
            ->groupBy(DB::raw('DATE(created_at)'))
            ->orderBy(DB::raw('DATE(created_at)'), 'desc')
            ->limit(30)
            ->get();

        return $this->successResponse([
            'summary' => $summary,
            'daily_breakdown' => $daily,
        ]);
    }
}
