<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\Commission;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payout;
use App\Models\Product;
use App\Services\Analytics\DashboardDateRangeService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StoreAnalyticsController extends Controller
{
    public function __construct(
        protected DashboardDateRangeService $dateRangeService
    ) {}

    /**
     * Store owner dashboard analytics filtered by date range.
     */
    public function dashboard(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $storeId = $store->id;

        $range = $this->dateRangeService->resolve($request, 'all');
        $from = $range['from'];
        $to = $range['to'];

        // Financial calculations from commissions (filtered by date range)
        $commQuery = $this->dateRangeService->apply(
            Commission::where('store_id', $storeId),
            $from,
            $to
        );
        $grossSales = (float) (clone $commQuery)->sum('gross_amount');
        $platformCommission = (float) (clone $commQuery)->sum('commission_amount');
        $netEarnings = (float) (clone $commQuery)->sum('net_store_amount');

        $payoutQuery = $this->dateRangeService->apply(
            Payout::where('store_id', $storeId),
            $from,
            $to
        );
        $paidPayouts = (float) (clone $payoutQuery)->where('status', 'completed')->sum('amount');
        $pendingPayouts = (float) (clone $payoutQuery)->whereIn('status', ['requested', 'processing'])->sum('amount');
        $availableBalance = max(0, round($netEarnings - $paidPayouts - $pendingPayouts, 2));

        // Lifetime withdrawable balance reference
        $lifetimeNet = (float) Commission::where('store_id', $storeId)->sum('net_store_amount');
        $lifetimePaid = (float) Payout::where('store_id', $storeId)->where('status', 'completed')->sum('amount');
        $lifetimePending = (float) Payout::where('store_id', $storeId)->whereIn('status', ['requested', 'processing'])->sum('amount');
        $lifetimeAvailableBalance = max(0, round($lifetimeNet - $lifetimePaid - $lifetimePending, 2));

        // Order metrics (filtered by date range)
        $orderQuery = $this->dateRangeService->apply(
            Order::where('store_id', $storeId)->children(),
            $from,
            $to
        );
        $totalOrders = (clone $orderQuery)->count();
        $pendingOrders = (clone $orderQuery)->where('status', 'pending')->count();
        $processingOrders = (clone $orderQuery)->where('status', 'processing')->count();
        $completedOrders = (clone $orderQuery)->whereIn('status', ['delivered', 'completed'])->count();
        $cancelledOrders = (clone $orderQuery)->where('status', 'cancelled')->count();

        // Product & Stock metrics
        $totalProductsAll = Product::where('store_id', $storeId)->count();
        $publishedProductsAll = Product::where('store_id', $storeId)->where('status', 'published')->count();
        $newProductsInRange = (clone $this->dateRangeService->apply(
            Product::where('store_id', $storeId),
            $from,
            $to
        ))->count();
        $lowStockProducts = Product::where('store_id', $storeId)
            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->count();
        $outOfStockProducts = Product::where('store_id', $storeId)
            ->where('stock_quantity', '<=', 0)
            ->count();

        // Best-selling products (filtered by order date range, excluding cancelled)
        $topProductsQuery = OrderItem::query()
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->where('order_items.store_id', $storeId)
            ->whereNotNull('orders.parent_id')
            ->whereNull('orders.deleted_at')
            ->where('orders.status', '!=', 'cancelled');
        $this->dateRangeService->apply($topProductsQuery, $from, $to, 'orders.created_at');

        $topProducts = $topProductsQuery
            ->select(
                'order_items.product_id',
                'order_items.product_name',
                DB::raw('SUM(order_items.quantity) as total_sold'),
                DB::raw('SUM(order_items.total) as revenue')
            )
            ->groupBy('order_items.product_id', 'order_items.product_name')
            ->orderByDesc('total_sold')
            ->limit(5)
            ->get();

        // Category sales breakdown (filtered by order date range, excluding cancelled)
        $categoryQuery = OrderItem::query()
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->leftJoin('products', 'order_items.product_id', '=', 'products.id')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->where('order_items.store_id', $storeId)
            ->whereNotNull('orders.parent_id')
            ->whereNull('orders.deleted_at')
            ->where('orders.status', '!=', 'cancelled');
        $this->dateRangeService->apply($categoryQuery, $from, $to, 'orders.created_at');

        $categoryRows = $categoryQuery
            ->select(
                DB::raw("COALESCE(categories.name, 'Uncategorized') as category_name"),
                DB::raw('COUNT(DISTINCT orders.id) as orders_count'),
                DB::raw('SUM(order_items.quantity) as units_sold'),
                DB::raw('SUM(order_items.total) as revenue')
            )
            ->groupBy(DB::raw("COALESCE(categories.name, 'Uncategorized')"))
            ->orderByDesc('units_sold')
            ->limit(4)
            ->get();

        $totalUnitsInRange = (int) $categoryRows->sum('units_sold');
        $categoryBreakdown = $categoryRows->map(function ($row) use ($totalUnitsInRange) {
            $units = (int) $row->units_sold;

            return [
                'category_name' => (string) $row->category_name,
                'orders_count' => (int) $row->orders_count,
                'units_sold' => $units,
                'revenue' => round((float) $row->revenue, 2),
                'percent' => $totalUnitsInRange > 0 ? (int) round(($units / $totalUnitsInRange) * 100) : 0,
            ];
        })->values();

        // Recent orders within the selected range
        $recentOrders = (clone $orderQuery)
            ->with(['parent:id,order_number'])
            ->latest('created_at')
            ->limit(5)
            ->get()
            ->map(function (Order $ord) {
                $rawChild = (string) $ord->order_number;
                $parentNumber = $ord->parent?->order_number
                    ?? preg_replace('/-S\d+$/', '', $rawChild);

                return [
                    'id' => $ord->id,
                    'order_number' => $parentNumber,
                    'child_order_number' => $rawChild,
                    'customer_name' => $ord->customer_name,
                    'total_amount' => (float) $ord->total_amount,
                    'currency' => $ord->currency,
                    'payment_status' => $ord->payment_status,
                    'status' => $ord->status,
                    'created_at' => $ord->created_at?->toISOString(),
                ];
            })
            ->values();

        // Revenue & net earnings trend buckets (computed across full range)
        $earliestAt = null;
        if (! $from) {
            $earliestComm = Commission::where('store_id', $storeId)->min('created_at');
            $earliestOrder = Order::where('store_id', $storeId)->children()->min('created_at');
            $candidates = array_filter([$earliestComm, $earliestOrder]);
            if (! empty($candidates)) {
                $earliestAt = Carbon::parse(min($candidates));
            }
        }

        $buckets = $this->dateRangeService->buildBuckets($from, $to, $earliestAt);
        $commRows = (clone $commQuery)
            ->select('gross_amount', 'net_store_amount', 'created_at')
            ->orderBy('created_at')
            ->get();

        foreach ($commRows as $row) {
            if ($row->created_at) {
                $this->dateRangeService->addToBuckets(
                    $buckets,
                    $row->created_at,
                    (float) $row->gross_amount,
                    (float) $row->net_store_amount
                );
            }
        }

        return $this->successResponse([
            'range' => [
                'key' => $range['key'],
                'start_date' => $range['start_date'],
                'end_date' => $range['end_date'],
                'label' => $range['label'],
                'is_filtered' => $range['is_filtered'],
            ],
            'financials' => [
                'gross_sales' => round($grossSales, 2),
                'platform_commission' => round($platformCommission, 2),
                'net_earnings' => round($netEarnings, 2),
                'available_balance' => $availableBalance,
                'lifetime_available_balance' => $lifetimeAvailableBalance,
                'paid_payouts' => round($paidPayouts, 2),
                'pending_payouts' => round($pendingPayouts, 2),
            ],
            'orders' => [
                'total' => $totalOrders,
                'pending' => $pendingOrders,
                'processing' => $processingOrders,
                'completed' => $completedOrders,
                'cancelled' => $cancelledOrders,
            ],
            'inventory' => [
                'total_products' => $totalProductsAll,
                'published_products' => $publishedProductsAll,
                'new_products' => $newProductsInRange,
                'low_stock_count' => $lowStockProducts,
                'out_of_stock_count' => $outOfStockProducts,
            ],
            'trend' => $this->dateRangeService->formatBuckets($buckets),
            'category_breakdown' => $categoryBreakdown,
            'top_products' => $topProducts,
            'recent_orders' => $recentOrders,
        ]);
    }
}
