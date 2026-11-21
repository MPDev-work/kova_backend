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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminDashboardController extends Controller
{
    /**
     * Root administrator platform dashboard analytics.
     */
    public function index(Request $request): JsonResponse
    {
        $totalGrossRevenue = (float) Order::parents()->where('payment_status', 'paid')->sum('total_amount');
        $totalPlatformCommission = (float) Commission::where('status', 'settled')->sum('commission_amount');
        $totalOrders = Order::parents()->count();
        $totalStores = Store::where('status', 'approved')->count();
        $totalCustomers = User::whereHas('roles', fn ($q) => $q->where('slug', 'customer'))->count();
        $totalProducts = Product::count();

        $pendingStoreApplications = StoreApplication::where('status', 'pending')->count();
        $pendingPaymentsCount = BakongTransaction::where('payment_status', 'pending')->count();
        $successfulPaymentsVolume = (float) BakongTransaction::where('payment_status', 'successful')->sum('amount');

        // Top-performing stores by gross sales
        $topStores = Store::select('stores.id', 'stores.name', 'stores.slug', 'stores.logo', DB::raw('SUM(commissions.gross_amount) as total_sales'))
            ->join('commissions', 'stores.id', '=', 'commissions.store_id')
            ->groupBy('stores.id', 'stores.name', 'stores.slug', 'stores.logo')
            ->orderByDesc('total_sales')
            ->limit(5)
            ->get();

        // Best-selling products platform-wide
        $bestSellingProducts = Product::select('products.id', 'products.name', 'products.sku', 'products.store_id', DB::raw('SUM(order_items.quantity) as units_sold'))
            ->join('order_items', 'products.id', '=', 'order_items.product_id')
            ->groupBy('products.id', 'products.name', 'products.sku', 'products.store_id')
            ->orderByDesc('units_sold')
            ->limit(5)
            ->with('store:id,name')
            ->get();

        return $this->successResponse([
            'metrics' => [
                'total_gross_revenue' => $totalGrossRevenue,
                'total_platform_commission' => $totalPlatformCommission,
                'total_orders' => $totalOrders,
                'total_stores' => $totalStores,
                'total_customers' => $totalCustomers,
                'total_products' => $totalProducts,
                'pending_store_applications' => $pendingStoreApplications,
                'pending_payments_count' => $pendingPaymentsCount,
                'successful_payments_volume' => $successfulPaymentsVolume,
            ],
            'top_stores' => $topStores,
            'best_selling_products' => $bestSellingProducts,
        ]);
    }
}
