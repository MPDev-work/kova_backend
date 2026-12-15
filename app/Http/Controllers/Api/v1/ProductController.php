<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\CartItem;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Product::published()
            ->inStock()
            ->whereHas('store', fn ($q) => $q->where('status', 'approved'))
            ->with([
                'primaryImage',
                'images',
                'attributes',
                'variants' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')->orderBy('id'),
                'store.shippingMethods' => fn ($q) => $q->where('is_active', true),
                'category',
            ])
            ->withCount(['reviews' => fn ($q) => $q->where('status', 'approved')])
            ->withAvg(['reviews' => fn ($q) => $q->where('status', 'approved')], 'rating');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhereHas('variants', fn ($vq) => $vq->where('is_active', true)->where('sku', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('category_id')) {
            $catId = $request->input('category_id');
            $query->where(function ($q) use ($catId) {
                $q->where('category_id', $catId)
                    ->orWhere('subcategory_id', $catId);
            });
        } elseif ($request->filled('category')) {
            $catSlug = $request->input('category');
            $query->whereHas('category', fn ($q) => $q->where('slug', $catSlug)->orWhere('name', $catSlug));
        }

        if ($request->filled('store_id')) {
            $query->where('store_id', $request->input('store_id'));
        } elseif ($request->filled('store')) {
            $storeSlug = $request->input('store');
            $query->whereHas('store', fn ($q) => $q->where('slug', $storeSlug));
        }

        if ($request->boolean('has_discount')) {
            $query->whereNotNull('discount_price')
                ->where('discount_price', '>', 0)
                ->whereColumn('discount_price', '<', 'regular_price');
        }

        if ($request->boolean('verified_only')) {
            $query->whereHas('store', fn ($q) => $q->where('is_verified', true));
        }

        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        if ($request->boolean('free_shipping')) {
            $globalFree = \App\Models\ShippingMethod::whereNull('store_id')
                ->where('is_active', true)
                ->where('calculation_type', 'free')
                ->exists();
            $minGlobalThreshold = \App\Models\ShippingMethod::whereNull('store_id')
                ->where('is_active', true)
                ->whereNotNull('free_shipping_threshold')
                ->where('free_shipping_threshold', '>', 0)
                ->min('free_shipping_threshold');

            if (! $globalFree) {
                $query->where(function ($q) use ($minGlobalThreshold) {
                    $q->where('free_shipping', true);
                    if ($minGlobalThreshold !== null) {
                        $q->orWhereRaw('COALESCE(NULLIF(products.discount_price, 0), products.regular_price) >= ?', [(float) $minGlobalThreshold]);
                    }
                    $q->orWhereHas('store.shippingMethods', function ($sq) {
                        $sq->where('is_active', true)
                            ->where(function ($mq) {
                                $mq->where('calculation_type', 'free')
                                    ->orWhere(function ($tq) {
                                        $tq->whereNotNull('free_shipping_threshold')
                                            ->where('free_shipping_threshold', '>', 0)
                                            ->whereRaw('COALESCE(NULLIF(products.discount_price, 0), products.regular_price) >= shipping_methods.free_shipping_threshold');
                                    });
                            });
                    });
                });
            }
        }

        if ($request->boolean('in_stock')) {
            $query->where('stock_quantity', '>', 0);
        }

        $effectivePriceExpr = 'CASE WHEN products.discount_price IS NOT NULL AND products.discount_price > 0 AND products.discount_price < products.regular_price THEN products.discount_price ELSE products.regular_price END';

        if ($request->filled('min_price')) {
            $query->whereRaw("({$effectivePriceExpr}) >= (? + 0)", [(float) $request->input('min_price')]);
        }
        if ($request->filled('max_price')) {
            $query->whereRaw("({$effectivePriceExpr}) <= (? + 0)", [(float) $request->input('max_price')]);
        }

        $sort = $request->input('sort', 'newest');
        match ($sort) {
            'price_low_to_high' => $query->orderByRaw("({$effectivePriceExpr}) ASC"),
            'price_high_to_low' => $query->orderByRaw("({$effectivePriceExpr}) DESC"),
            'name_asc' => $query->orderBy('name', 'asc'),
            'oldest' => $query->orderBy('id', 'asc'),
            default => $query->orderBy('id', 'desc'),
        };

        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $products = $query->paginate($perPage);

        return $this->successResponse($products);
    }

    public function show(string $slugOrId): JsonResponse
    {
        $query = Product::query();
        if (ctype_digit($slugOrId)) {
            $query->where('id', (int) $slugOrId);
        } else {
            $query->where('slug', $slugOrId);
        }

        $product = $query
            ->where('status', 'published')
            ->whereHas('store', fn ($q) => $q->where('status', 'approved'))
            ->with([
                'images',
                'attributes',
                'variants' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')->orderBy('id'),
                'store.shippingMethods' => fn ($q) => $q->where('is_active', true),
                'category',
                'subcategory',
                'reviews' => fn ($q) => $q->where('status', 'approved')->with('user')->latest()->limit(5),
            ])
            ->withCount(['reviews' => fn ($q) => $q->where('status', 'approved')])
            ->withAvg(['reviews' => fn ($q) => $q->where('status', 'approved')], 'rating')
            ->firstOrFail();

        $soldCount = (int) OrderItem::query()
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->where('order_items.product_id', $product->id)
            ->whereNull('orders.deleted_at')
            ->where('orders.payment_status', 'paid')
            ->where('orders.status', '!=', 'cancelled')
            ->sum('order_items.quantity');

        $addedToCartCount = (int) CartItem::query()
            ->where('product_id', $product->id)
            ->distinct('cart_id')
            ->count('cart_id');

        $product->setAttribute('sold_count', $soldCount);
        $product->setAttribute('added_to_cart_count', $addedToCartCount);

        return $this->successResponse($product);
    }

    public function related(int $id, Request $request): JsonResponse
    {
        $product = Product::published()
            ->whereHas('store', fn ($q) => $q->where('status', 'approved'))
            ->findOrFail($id);

        $relatedQuery = Product::published()
            ->inStock()
            ->whereHas('store', fn ($q) => $q->where('status', 'approved'))
            ->where('id', '!=', $product->id);

        if ($product->category_id) {
            $relatedQuery->where('category_id', $product->category_id);
        } else {
            $relatedQuery->where('store_id', $product->store_id);
        }

        $related = $relatedQuery
            ->with([
                'primaryImage',
                'images',
                'attributes',
                'variants' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')->orderBy('id'),
                'store.shippingMethods' => fn ($q) => $q->where('is_active', true),
                'category',
            ])
            ->withCount(['reviews' => fn ($q) => $q->where('status', 'approved')])
            ->withAvg(['reviews' => fn ($q) => $q->where('status', 'approved')], 'rating')
            ->limit(min((int) $request->input('limit', 8), 20))
            ->get();

        return $this->successResponse($related);
    }
}
