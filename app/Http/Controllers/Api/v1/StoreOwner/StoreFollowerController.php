<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StoreFollowerController extends Controller
{
    /**
     * List followers of the authenticated seller's store with follower stats.
     */
    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $totalFollowers = $store->followers()->count();
        $newLast30Days = DB::table('store_followers')
            ->where('store_id', $store->id)
            ->where('created_at', '>=', now()->subDays(30))
            ->count();

        $orderingFollowers = DB::table('store_followers')
            ->where('store_followers.store_id', $store->id)
            ->whereExists(function ($q) use ($store) {
                $q->select(DB::raw(1))
                    ->from('orders')
                    ->whereColumn('orders.user_id', 'store_followers.user_id')
                    ->where('orders.store_id', $store->id);
            })
            ->count();

        $query = $store->followers()
            ->select([
                'users.id',
                'users.name',
                'users.email',
                'users.phone',
                'users.avatar',
                'users.status',
                'store_followers.created_at as followed_at',
            ]);

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('users.name', 'like', "%{$search}%")
                        ->orWhere('users.email', 'like', "%{$search}%")
                        ->orWhere('users.phone', 'like', "%{$search}%");
                });
            }
        }

        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $followers = $query
            ->orderByDesc('store_followers.created_at')
            ->paginate($perPage);

        $userIds = $followers->getCollection()->pluck('id')->all();
        $orderAggregates = [];
        if (! empty($userIds)) {
            $orderAggregates = Order::where('store_id', $store->id)
                ->whereIn('user_id', $userIds)
                ->selectRaw('user_id, COUNT(*) as orders_count, COALESCE(SUM(CASE WHEN payment_status = "paid" THEN total_amount ELSE 0 END), 0) as total_spent')
                ->groupBy('user_id')
                ->get()
                ->keyBy('user_id');
        }

        $followers->getCollection()->transform(function ($follower) use ($orderAggregates) {
            $agg = $orderAggregates[$follower->id] ?? null;

            return [
                'id' => $follower->id,
                'name' => $follower->name,
                'email' => $follower->email,
                'phone' => $follower->phone,
                'avatar' => $follower->avatar,
                'status' => $follower->status,
                'followed_at' => $follower->followed_at,
                'orders_count' => $agg ? (int) $agg->orders_count : 0,
                'total_spent' => $agg ? round((float) $agg->total_spent, 2) : 0.0,
            ];
        });

        return $this->successResponse([
            'stats' => [
                'total_followers' => $totalFollowers,
                'new_last_30_days' => $newLast30Days,
                'ordering_followers' => $orderingFollowers,
            ],
            'followers' => $followers,
        ]);
    }
}
