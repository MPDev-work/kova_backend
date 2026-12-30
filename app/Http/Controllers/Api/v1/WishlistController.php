<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Wishlist;
use App\Models\WishlistItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WishlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $wishlist = Wishlist::firstOrCreate(['user_id' => $user->id]);

        $items = WishlistItem::where('wishlist_id', $wishlist->id)
            ->with([
                'product.primaryImage',
                'product.images',
                'product.variants' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')->orderBy('id'),
                'product.store.shippingMethods' => fn ($q) => $q->where('is_active', true),
            ])
            ->get();

        return $this->successResponse($items);
    }

    public function toggle(Request $request): JsonResponse
    {
        $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
        ]);

        $user = $request->user();
        $productId = (int) $request->input('product_id');

        $wishlist = Wishlist::firstOrCreate(['user_id' => $user->id]);

        $existing = WishlistItem::where('wishlist_id', $wishlist->id)
            ->where('product_id', $productId)
            ->first();

        if ($existing) {
            $existing->delete();

            return $this->successResponse(['is_in_wishlist' => false], 'Removed from wishlist.');
        }

        WishlistItem::create([
            'wishlist_id' => $wishlist->id,
            'product_id' => $productId,
        ]);

        return $this->successResponse(['is_in_wishlist' => true], 'Added to wishlist.');
    }
}
