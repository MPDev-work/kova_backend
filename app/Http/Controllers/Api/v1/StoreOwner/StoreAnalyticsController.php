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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class StoreAnalyticsController extends Controller
{
    public function __construct(
        protected DashboardDateRangeService $dateRangeService
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $storeId = $store->id;

        $range = $this->dateRangeService->resolve($request, 'all');
        $cacheKey = 'store_dashboard:v2:'.$storeId.':'.md5(json_encode([
            'key' => $range['key'],
            'start' => $range['start_date'],
            'end' => $range['end_date'],
        ]));

        $buildPayload = function () use ($storeId, $range): array {
            $from = $range['from'];
            $to = $range['to'];

            $commQuery = $this->dateRangeService->apply(
                Commission::where('store_id', $storeId),
                $from,
                $to
            );
            $commSums = (clone $commQuery)
                ->selectRaw('
                    COALESCE(SUM(gross_amount), 0) as gross_sales,
                    COALESCE(SUM(commission_amount), 0) as platform_commission,
                    COALESCE(SUM(net_store_amount), 0) as net_earnings
                ')
                ->first();
            $grossSales = (float) ($commSums?->gross_sales ?? 0);
            $platformCommission = (float) ($commSums?->platform_commission ?? 0);
            $netEarnings = (float) ($commSums?->net_earnings ?? 0);

            $payoutSums = $this->dateRangeService->apply(
                Payout::where('store_id', $storeId),
                $from,
                $to
            )->selectRaw("
                COALESCE(SUM(CASE WHEN status = 'completed' THEN amount ELSE 0 END), 0) as paid_payouts,
                COALESCE(SUM(CASE WHEN status IN ('requested', 'processing') THEN amount ELSE 0 END), 0) as pending_payouts
            ")->first();
            $paidPayouts = (float) ($payoutSums?->paid_payouts ?? 0);
            $pendingPayouts = (float) ($payoutSums?->pending_payouts ?? 0);
            $availableBalance = max(0, round($netEarnings - $paidPayouts - $pendingPayouts, 2));

            $lifetimeNet = (float) Commission::where('store_id', $storeId)->sum('net_store_amount');
            $lifetimePayoutSums = Payout::where('store_id', $storeId)
                ->selectRaw("
                    COALESCE(SUM(CASE WHEN status = 'completed' THEN amount ELSE 0 END), 0) as paid_payouts,
                    COALESCE(SUM(CASE WHEN status IN ('requested', 'processing') THEN amount ELSE 0 END), 0) as pending_payouts
                ")
                ->first();
            $lifetimePaid = (float) ($lifetimePayoutSums?->paid_payouts ?? 0);
            $lifetimePending = (float) ($lifetimePayoutSums?->pending_payouts ?? 0);
            $lifetimeAvailableBalance = max(0, round($lifetimeNet - $lifetimePaid - $lifetimePending, 2));

            $orderQuery = $this->dateRangeService->apply(
                Order::where('store_id', $storeId)->children(),
                $from,
                $to
            );
            $orderCounts = (clone $orderQuery)
                ->selectRaw("
                    COUNT(*) as total_orders,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_orders,
                    SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing_orders,
                    SUM(CASE WHEN status IN ('delivered', 'completed') THEN 1 ELSE 0 END) as completed_orders,
                    SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_orders
                ")
                ->first();
            $totalOrders = (int) ($orderCounts?->total_orders ?? 0);
            $pendingOrders = (int) ($orderCounts?->pending_orders ?? 0);
            $processingOrders = (int) ($orderCounts?->processing_orders ?? 0);
            $completedOrders = (int) ($orderCounts?->completed_orders ?? 0);
            $cancelledOrders = (int) ($orderCounts?->cancelled_orders ?? 0);

            $productStats = Product::where('store_id', $storeId)
                ->selectRaw("
                    COUNT(*) as total_products,
                    SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) as published_products,
                    SUM(CASE WHEN stock_quantity <= low_stock_threshold THEN 1 ELSE 0 END) as low_stock_products,
                    SUM(CASE WHEN stock_quantity <= 0 THEN 1 ELSE 0 END) as out_of_stock_products
                ")
                ->first();
            $totalProductsAll = (int) ($productStats?->total_products ?? 0);
            $publishedProductsAll = (int) ($productStats?->published_products ?? 0);
            $lowStockProducts = (int) ($productStats?->low_stock_products ?? 0);
            $outOfStockProducts = (int) ($productStats?->out_of_stock_products ?? 0);
            $newProductsInRange = (clone $this->dateRangeService->apply(
                Product::where('store_id', $storeId),
                $from,
                $to
            ))->count();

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
            })->values()->all();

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
                ->values()
                ->all();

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

            return [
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
                'top_products' => $topProducts->toArray(),
                'recent_orders' => $recentOrders,
            ];
        };

        $payload = (! app()->runningUnitTests() && ! $request->boolean('refresh'))
            ? Cache::remember($cacheKey, 30, $buildPayload)
            : $buildPayload();

        return $this->successResponse($payload);
    }
}
