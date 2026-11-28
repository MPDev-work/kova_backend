<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreController extends Controller
{
    /**
     * Public list of approved stores with pagination and search.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Store::where('status', 'approved');

        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('verified_only')) {
            $query->where('is_verified', true);
        }

        $stores = $query->withCount(['products', 'followers'])
            ->orderBy('is_verified', 'desc')
            ->orderBy('name')
            ->paginate($request->input('per_page', 15));

        $authUser = $request->user('sanctum');
        $followedIds = [];
        if ($authUser && $stores->count() > 0) {
            $storeIds = $stores->getCollection()->pluck('id')->all();
            $followedIds = $authUser->followedStores()
                ->whereIn('stores.id', $storeIds)
                ->pluck('stores.id')
                ->all();
        }
        $followedLookup = array_flip($followedIds);
        $stores->getCollection()->transform(function (Store $store) use ($followedLookup) {
            $store->setAttribute('is_following', isset($followedLookup[$store->id]));

            return $store;
        });

        return $this->successResponse($stores);
    }

    /**
     * Public store profile by slug or ID.
     */
    public function show(Request $request, string $slugOrId): JsonResponse
    {
        $store = Store::where('status', 'approved')
            ->when(
                ctype_digit($slugOrId),
                fn ($query) => $query->where('id', (int) $slugOrId),
                fn ($query) => $query->where('slug', $slugOrId)
            )
            ->withCount(['products', 'reviews', 'followers'])
            ->with(['shippingMethods' => fn ($q) => $q->where('is_active', true)])
            ->firstOrFail();

        $authUser = $request->user('sanctum');
        $store->setAttribute(
            'is_following',
            $authUser ? $authUser->followedStores()->where('stores.id', $store->id)->exists() : false
        );

        return $this->successResponse($store);
    }

    /**
     * Public products of a specific store.
     */
    public function products(string $slugOrId, Request $request): JsonResponse
    {
        $store = Store::where('status', 'approved')
            ->when(
                ctype_digit($slugOrId),
                fn ($query) => $query->where('id', (int) $slugOrId),
                fn ($query) => $query->where('slug', $slugOrId)
            )
            ->firstOrFail();

        $query = $store->products()
            ->where('status', 'published')
            ->with([
                'primaryImage',
                'images',
                'variants',
                'category',
                'store.shippingMethods' => fn ($q) => $q->where('is_active', true),
            ])
            ->withCount(['reviews' => fn ($q) => $q->where('status', 'approved')])
            ->withAvg(['reviews' => fn ($q) => $q->where('status', 'approved')], 'rating');

        if ($request->has('category_id')) {
            $query->where('category_id', $request->input('category_id'));
        }

        $products = $query->paginate($request->input('per_page', 20));

        return $this->successResponse([
            'store' => [
                'id' => $store->id,
                'name' => $store->name,
                'slug' => $store->slug,
                'logo' => $store->logo,
                'banner' => $store->banner,
            ],
            'products' => $products,
        ]);
    }
}
