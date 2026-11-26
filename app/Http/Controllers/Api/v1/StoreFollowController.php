<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreFollowController extends Controller
{
    /**
     * List all approved stores followed by the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $stores = $request->user()
            ->followedStores()
            ->where('stores.status', 'approved')
            ->withCount(['products', 'followers'])
            ->orderByDesc('store_followers.created_at')
            ->get()
            ->map(function (Store $store) {
                $store->setAttribute('is_following', true);
                $store->setAttribute('followed_at', $store->pivot?->created_at?->toISOString());

                return $store;
            });

        return $this->successResponse($stores);
    }

    /**
     * Follow a store.
     */
    public function follow(Request $request, string $slugOrId): JsonResponse
    {
        $store = Store::where('status', 'approved')
            ->where(function ($query) use ($slugOrId) {
                $query->where('slug', $slugOrId)->orWhere('id', $slugOrId);
            })
            ->firstOrFail();

        $request->user()->followedStores()->syncWithoutDetaching([$store->id]);

        $followersCount = $store->followers()->count();

        return $this->successResponse([
            'store_id' => $store->id,
            'is_following' => true,
            'followers_count' => $followersCount,
        ], "Following {$store->name}.");
    }

    /**
     * Unfollow a store.
     */
    public function unfollow(Request $request, string $slugOrId): JsonResponse
    {
        $store = Store::where(function ($query) use ($slugOrId) {
            $query->where('slug', $slugOrId)->orWhere('id', $slugOrId);
        })->firstOrFail();

        $request->user()->followedStores()->detach($store->id);

        $followersCount = $store->followers()->count();

        return $this->successResponse([
            'store_id' => $store->id,
            'is_following' => false,
            'followers_count' => $followersCount,
        ], "Unfollowed {$store->name}.");
    }
}
