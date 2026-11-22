<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    /**
     * Search, filter, and paginate products.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Product::published()
            ->whereHas('store', fn ($q) => $q->where('status', 'approved'))
            ->with([
                'primaryImage',
                'images',
                'variants',
                'store.shippingMethods' => fn ($q) => $q->where('is_active', true),
                'category',
                'brand',
            ])
            ->withCount(['reviews' => fn ($q) => $q->where('status', 'approved')])
            ->withAvg(['reviews' => fn ($q) => $q->where('status', 'approved')], 'rating');

        // Search by keyword
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        // Category filter (by ID or slug, includes subcategories)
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

        // Brand filter
        if ($request->filled('brand_id')) {
            $query->where('brand_id', $request->input('brand_id'));
        } elseif ($request->filled('brand')) {
            $brandSlug = $request->input('brand');
            $query->whereHas('brand', fn ($q) => $q->where('slug', $brandSlug)->orWhere('name', $brandSlug));
        }

        // Store filter
        if ($request->filled('store_id')) {
            $query->where('store_id', $request->input('store_id'));
        } elseif ($request->filled('store')) {
            $storeSlug = $request->input('store');
            $query->whereHas('store', fn ($q) => $q->where('slug', $storeSlug));
        }

        // Discounted / Promotion products
        if ($request->boolean('has_discount')) {
            $query->whereNotNull('discount_price')
                ->where('discount_price', '>', 0)
                ->whereColumn('discount_price', '<', 'regular_price');
        }

        // Verified stores only
        if ($request->boolean('verified_only')) {
            $query->whereHas('store', fn ($q) => $q->where('is_verified', true));
        }

        // Featured only
        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        // Free delivery only (product-level free_shipping OR platform/store free/threshold delivery)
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

        // In-stock only
        if ($request->boolean('in_stock')) {
            $query->where('stock_quantity', '>', 0);
        }

        // Price range
        if ($request->filled('min_price')) {
            $query->where('regular_price', '>=', (float) $request->input('min_price'));
        }
        if ($request->filled('max_price')) {
            $query->where('regular_price', '<=', (float) $request->input('max_price'));
        }

        // Sorting
        $sort = $request->input('sort', 'newest');
        match ($sort) {
            'price_low_to_high' => $query->orderBy('regular_price', 'asc'),
            'price_high_to_low' => $query->orderBy('regular_price', 'desc'),
            'name_asc' => $query->orderBy('name', 'asc'),
            'oldest' => $query->orderBy('id', 'asc'),
            default => $query->orderBy('id', 'desc'),
        };

        $products = $query->paginate($request->input('per_page', 20));

        return $this->successResponse($products);
    }

    /**
     * Show single product details.
     */
    public function show(string $slugOrId): JsonResponse
    {
        $product = Product::where(function ($q) use ($slugOrId) {
            $q->where('slug', $slugOrId)->orWhere('id', $slugOrId);
        })
            ->where('status', 'published')
            ->whereHas('store', fn ($q) => $q->where('status', 'approved'))
            ->with([
                'images',
                'attributes',
                'variants',
                'store.shippingMethods' => fn ($q) => $q->where('is_active', true),
                'category',
                'subcategory',
                'brand',
                'reviews' => fn ($q) => $q->where('status', 'approved')->with('user')->latest()->limit(5),
            ])
            ->firstOrFail();

        return $this->successResponse($product);
    }

    /**
     * Get related products from same category or store.
     */
    public function related(int $id, Request $request): JsonResponse
    {
        $product = Product::published()
            ->whereHas('store', fn ($q) => $q->where('status', 'approved'))
            ->findOrFail($id);

        $relatedQuery = Product::published()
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
                'variants',
                'store.shippingMethods' => fn ($q) => $q->where('is_active', true),
                'category',
                'brand',
            ])
            ->withCount(['reviews' => fn ($q) => $q->where('status', 'approved')])
            ->withAvg(['reviews' => fn ($q) => $q->where('status', 'approved')], 'rating')
            ->limit(min((int) $request->input('limit', 8), 20))
            ->get();

        return $this->successResponse($related);
    }
}
