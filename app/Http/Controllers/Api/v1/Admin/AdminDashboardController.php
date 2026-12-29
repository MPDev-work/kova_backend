<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\BakongTransaction;
use App\Models\Commission;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\User;
use App\Services\Analytics\DashboardDateRangeService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AdminDashboardController extends Controller
{
    public function __construct(
        protected DashboardDateRangeService $dateRangeService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $range = $this->dateRangeService->resolve($request, 'all');
        $cacheKey = 'admin_dashboard:v3:'.md5(json_encode([
            'key' => $range['key'],
            'start' => $range['start_date'],
            'end' => $range['end_date'],
        ]));

        $buildPayload = function () use ($range): array {
            $from = $range['from'];
            $to = $range['to'];

            $paidOrderQuery = $this->dateRangeService->apply(
                Order::parents()->where('payment_status', 'paid'),
                $from,
                $to
            );
            $totalGrossRevenue = (float) (clone $paidOrderQuery)->sum('total_amount');

            $settledCommQuery = $this->dateRangeService->apply(
                Commission::where('status', 'settled'),
                $from,
                $to
            );
            $totalPlatformCommission = (float) (clone $settledCommQuery)->sum('commission_amount');

            $totalOrders = (clone $this->dateRangeService->apply(Order::parents(), $from, $to))->count();

            $totalStoresAll = Store::where('status', 'approved')->count();
            $totalStoresInRange = (clone $this->dateRangeService->apply(
                Store::where('status', 'approved'),
                $from,
                $to
            ))->count();

            $totalCustomersAll = User::whereHas('roles', fn ($q) => $q->where('slug', 'customer'))->count();
            $totalCustomersInRange = (clone $this->dateRangeService->apply(
                User::whereHas('roles', fn ($q) => $q->where('slug', 'customer')),
                $from,
                $to
            ))->count();

            $totalProductsAll = Product::count();
            $totalProductsInRange = (clone $this->dateRangeService->apply(Product::query(), $from, $to))->count();

            $pendingStoreApplicationsAll = StoreApplication::where('status', 'pending')->count();
            $pendingStoreApplicationsInRange = (clone $this->dateRangeService->apply(
                StoreApplication::where('status', 'pending'),
                $from,
                $to
            ))->count();

            $bakongStats = $this->dateRangeService->apply(BakongTransaction::query(), $from, $to)
                ->selectRaw("
                    SUM(CASE WHEN payment_status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                    SUM(CASE WHEN payment_status = 'successful' THEN 1 ELSE 0 END) as successful_count,
                    SUM(CASE WHEN payment_status IN ('failed', 'expired') THEN 1 ELSE 0 END) as failed_count,
                    COALESCE(SUM(CASE WHEN payment_status = 'successful' THEN amount ELSE 0 END), 0) as successful_volume
                ")
                ->first();

            $pendingPaymentsCount = (int) ($bakongStats?->pending_count ?? 0);
            $successfulPaymentsCount = (int) ($bakongStats?->successful_count ?? 0);
            $failedPaymentsCount = (int) ($bakongStats?->failed_count ?? 0);
            $successfulPaymentsVolume = (float) ($bakongStats?->successful_volume ?? 0);

            $topStoresQuery = Store::select(
                'stores.id',
                'stores.name',
                'stores.slug',
                'stores.logo',
                DB::raw('SUM(commissions.gross_amount) as total_sales')
            )
                ->join('commissions', 'stores.id', '=', 'commissions.store_id');
            $this->dateRangeService->apply($topStoresQuery, $from, $to, 'commissions.created_at');

            $topStores = $topStoresQuery
                ->groupBy('stores.id', 'stores.name', 'stores.slug', 'stores.logo')
                ->orderByDesc('total_sales')
                ->limit(5)
                ->get();

            $bestSellingQuery = Product::select(
                'products.id',
                'products.name',
                'products.sku',
                'products.store_id',
                DB::raw('SUM(order_items.quantity) as units_sold')
            )
                ->join('order_items', 'products.id', '=', 'order_items.product_id')
                ->join('orders', 'order_items.order_id', '=', 'orders.id')
                ->whereNull('orders.deleted_at')
                ->where('orders.status', '!=', 'cancelled');
            $this->dateRangeService->apply($bestSellingQuery, $from, $to, 'orders.created_at');

            $bestSellingProducts = $bestSellingQuery
                ->groupBy('products.id', 'products.name', 'products.sku', 'products.store_id')
                ->orderByDesc('units_sold')
                ->limit(5)
                ->with('store:id,name')
                ->get();

            $earliestAt = null;
            if (! $from) {
                $earliestOrder = Order::parents()->min('created_at');
                $earliestTx = BakongTransaction::min('created_at');
                $candidates = array_filter([$earliestOrder, $earliestTx]);
                if (! empty($candidates)) {
                    $earliestAt = Carbon::parse(min($candidates));
                }
            }

            $buckets = $this->dateRangeService->buildBuckets($from, $to, $earliestAt, $range['key']);

            $paidOrders = (clone $paidOrderQuery)->select('total_amount', 'created_at')->orderBy('created_at')->get();
            foreach ($paidOrders as $ord) {
                if ($ord->created_at) {
                    $this->dateRangeService->addToBuckets($buckets, $ord->created_at, (float) $ord->total_amount, 0.0);
                }
            }

            $settledComms = (clone $settledCommQuery)->select('commission_amount', 'created_at')->orderBy('created_at')->get();
            foreach ($settledComms as $comm) {
                if ($comm->created_at) {
                    $this->dateRangeService->addToBuckets($buckets, $comm->created_at, 0.0, (float) $comm->commission_amount);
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
                'metrics' => [
                    'total_gross_revenue' => round($totalGrossRevenue, 2),
                    'total_platform_commission' => round($totalPlatformCommission, 2),
                    'total_orders' => $totalOrders,
                    'total_stores' => $range['is_filtered'] ? $totalStoresInRange : $totalStoresAll,
                    'total_stores_all' => $totalStoresAll,
                    'total_customers' => $range['is_filtered'] ? $totalCustomersInRange : $totalCustomersAll,
                    'total_customers_all' => $totalCustomersAll,
                    'total_products' => $range['is_filtered'] ? $totalProductsInRange : $totalProductsAll,
                    'total_products_all' => $totalProductsAll,
                    'pending_store_applications' => $range['is_filtered'] ? $pendingStoreApplicationsInRange : $pendingStoreApplicationsAll,
                    'pending_store_applications_all' => $pendingStoreApplicationsAll,
                    'pending_payments_count' => $pendingPaymentsCount,
                    'successful_payments_count' => $successfulPaymentsCount,
                    'failed_payments_count' => $failedPaymentsCount,
                    'successful_payments_volume' => round($successfulPaymentsVolume, 2),
                ],
                'trend' => $this->dateRangeService->formatBuckets($buckets),
                'top_stores' => $topStores->toArray(),
                'best_selling_products' => $bestSellingProducts->toArray(),
            ];
        };

        $payload = (! app()->runningUnitTests() && ! $request->boolean('refresh'))
            ? Cache::remember($cacheKey, 30, $buildPayload)
            : $buildPayload();

        return $this->successResponse($payload);
    }
}
