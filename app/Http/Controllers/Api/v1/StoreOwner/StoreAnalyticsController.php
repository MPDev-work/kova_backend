<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\Commission;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payout;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StoreAnalyticsController extends Controller
{
    /**
     * Store owner dashboard analytics.
     */
    public function dashboard(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $storeId = $store->id;

        // Financial calculations from commissions
        $grossSales = (float) Commission::where('store_id', $storeId)->sum('gross_amount');
        $platformCommission = (float) Commission::where('store_id', $storeId)->sum('commission_amount');
        $netEarnings = (float) Commission::where('store_id', $storeId)->sum('net_store_amount');

        $paidPayouts = (float) Payout::where('store_id', $storeId)->where('status', 'completed')->sum('amount');
        $pendingPayouts = (float) Payout::where('store_id', $storeId)->whereIn('status', ['requested', 'processing'])->sum('amount');
        $availableBalance = max(0, round($netEarnings - $paidPayouts - $pendingPayouts, 2));

        // Order metrics
        $totalOrders = Order::where('store_id', $storeId)->children()->count();
        $pendingOrders = Order::where('store_id', $storeId)->children()->where('status', 'pending')->count();
        $processingOrders = Order::where('store_id', $storeId)->children()->where('status', 'processing')->count();
        $completedOrders = Order::where('store_id', $storeId)->children()->where('status', 'completed')->count();

        // Product & Stock metrics
        $totalProducts = Product::where('store_id', $storeId)->count();
        $lowStockProducts = Product::where('store_id', $storeId)
            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->count();

        // Best-selling products
        $topProducts = OrderItem::where('store_id', $storeId)
            ->select('product_id', 'product_name', DB::raw('SUM(quantity) as total_sold'), DB::raw('SUM(total) as revenue'))
            ->groupBy('product_id', 'product_name')
            ->orderByDesc('total_sold')
            ->limit(5)
            ->get();

        return $this->successResponse([
            'financials' => [
                'gross_sales' => $grossSales,
                'platform_commission' => $platformCommission,
                'net_earnings' => $netEarnings,
                'available_balance' => $availableBalance,
                'paid_payouts' => $paidPayouts,
                'pending_payouts' => $pendingPayouts,
            ],
            'orders' => [
                'total' => $totalOrders,
                'pending' => $pendingOrders,
                'processing' => $processingOrders,
                'completed' => $completedOrders,
            ],
            'inventory' => [
                'total_products' => $totalProducts,
                'low_stock_count' => $lowStockProducts,
            ],
            'top_products' => $topProducts,
        ]);
    }
}
