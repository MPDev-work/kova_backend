<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreReviewController extends Controller
{
    /**
     * List customer reviews for this seller's store with rating stats.
     */
    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $baseQuery = Review::where('store_id', $store->id);

        $totalReviews = (clone $baseQuery)->count();
        $averageRating = $totalReviews > 0
            ? round((float) (clone $baseQuery)->avg('rating'), 1)
            : 0.0;
        $fiveStarCount = (clone $baseQuery)->where('rating', 5)->count();
        $verifiedCount = (clone $baseQuery)->where('is_verified_purchase', true)->count();

        $ratingCounts = (clone $baseQuery)
            ->selectRaw('rating, COUNT(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $ratingBreakdown = [
            5 => (int) ($ratingCounts[5] ?? 0),
            4 => (int) ($ratingCounts[4] ?? 0),
            3 => (int) ($ratingCounts[3] ?? 0),
            2 => (int) ($ratingCounts[2] ?? 0),
            1 => (int) ($ratingCounts[1] ?? 0),
        ];

        $query = Review::where('store_id', $store->id)
            ->with([
                'user:id,name,email,avatar',
                'product:id,name,slug,sku',
                'product.primaryImage',
                'images',
            ]);

        if ($request->filled('rating')) {
            $rating = (int) $request->input('rating');
            if ($rating >= 1 && $rating <= 5) {
                $query->where('rating', $rating);
            }
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('comment', 'like', "%{$search}%")
                        ->orWhere('title', 'like', "%{$search}%")
                        ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                        ->orWhereHas('product', fn ($pq) => $pq->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"));
                });
            }
        }

        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);
        $reviews = $query->latest()->paginate($perPage);

        return $this->successResponse([
            'stats' => [
                'total_reviews' => $totalReviews,
                'average_rating' => $averageRating,
                'five_star_count' => $fiveStarCount,
                'verified_count' => $verifiedCount,
                'rating_breakdown' => $ratingBreakdown,
            ],
            'reviews' => $reviews,
        ]);
    }
}
