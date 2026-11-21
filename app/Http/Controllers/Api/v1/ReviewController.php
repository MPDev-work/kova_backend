<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\ReviewImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    /**
     * Get approved reviews for a product.
     */
    public function productReviews(int $productId, Request $request): JsonResponse
    {
        $reviews = Review::where('product_id', $productId)
            ->where('status', 'approved')
            ->with(['user:id,name,avatar', 'images'])
            ->latest()
            ->paginate($request->input('per_page', 10));

        $stats = [
            'total_reviews' => Review::where('product_id', $productId)->where('status', 'approved')->count(),
            'average_rating' => round(Review::where('product_id', $productId)->where('status', 'approved')->avg('rating') ?: 5.0, 1),
        ];

        return $this->successResponse([
            'stats' => $stats,
            'reviews' => $reviews,
        ]);
    }

    /**
     * Submit a review.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['nullable', 'string', 'max:255'],
            'comment' => ['required', 'string', 'min:5', 'max:2000'],
            'image_urls' => ['nullable', 'array'],
            'image_urls.*' => ['string', 'url'],
        ]);

        $user = $request->user();
        $product = Product::findOrFail($validated['product_id']);

        // Check verified purchase badge: has user purchased this product with paid/completed order?
        $purchasedItem = OrderItem::where('product_id', $product->id)
            ->whereHas('order', function ($q) use ($user) {
                $q->where('user_id', $user->id)
                    ->where('payment_status', 'paid');
            })
            ->latest()
            ->first();

        $isVerified = $purchasedItem !== null;

        $review = Review::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'store_id' => $product->store_id,
            'order_item_id' => $purchasedItem?->id,
            'rating' => $validated['rating'],
            'title' => $validated['title'] ?? null,
            'comment' => $validated['comment'],
            'is_verified_purchase' => $isVerified,
            'status' => 'approved', // or pending moderation
        ]);

        if (! empty($validated['image_urls'])) {
            foreach ($validated['image_urls'] as $url) {
                ReviewImage::create([
                    'review_id' => $review->id,
                    'image_url' => $url,
                ]);
            }
        }

        return $this->createdResponse(
            $review->load(['images', 'user:id,name,avatar']),
            'Review submitted successfully.'
        );
    }
}
