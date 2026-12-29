<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\ReviewImage;
use App\Services\Cloudinary\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function __construct(
        protected MediaService $mediaService
    ) {}

    public function productReviews(int $productId, Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->input('per_page', 10), 1), 100);

        $reviews = Review::where('product_id', $productId)
            ->where('status', 'approved')
            ->with(['user:id,name,avatar,privacy_preferences', 'images'])
            ->latest()
            ->paginate($perPage);

        $reviews->getCollection()->transform(function (Review $review): Review {
            if ($review->user) {
                $showPublicName = $review->user->allowsPublicReviewName();
                $review->user->makeHidden(['privacy_preferences', 'notification_preferences']);
                if (! $showPublicName) {
                    $review->user->setAttribute('name', 'Kova Shopper');
                    $review->user->setAttribute('avatar', null);
                }
            }

            return $review;
        });

        $stats = [
            'total_reviews' => Review::where('product_id', $productId)->where('status', 'approved')->count(),
            'average_rating' => round(Review::where('product_id', $productId)->where('status', 'approved')->avg('rating') ?: 5.0, 1),
        ];

        return $this->successResponse([
            'stats' => $stats,
            'reviews' => $reviews,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'order_item_id' => ['nullable', 'integer', 'exists:order_items,id'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['nullable', 'string', 'max:255'],
            'comment' => ['required', 'string', 'min:5', 'max:2000'],
            'image_urls' => ['nullable', 'array'],
            'image_urls.*' => ['string', 'url:http,https'],
        ]);

        $user = $request->user();
        $product = Product::findOrFail($validated['product_id']);

        $eligibleOrderScope = function ($q) use ($user) {
            $q->where('user_id', $user->id)
                ->whereNotIn('status', ['cancelled', 'refunded'])
                ->where(function ($oq) {
                    $oq->where('payment_status', 'paid')
                        ->orWhereIn('status', ['shipped', 'delivered', 'completed']);
                });
        };

        $purchasedItem = null;
        if (! empty($validated['order_item_id'])) {
            $purchasedItem = OrderItem::where('id', $validated['order_item_id'])
                ->where('product_id', $product->id)
                ->whereHas('order', $eligibleOrderScope)
                ->first();

            if (! $purchasedItem) {
                return $this->errorResponse(
                    'Only customers who purchased this product can write a review.',
                    null,
                    403
                );
            }

            $existing = Review::where('user_id', $user->id)
                ->where('order_item_id', $purchasedItem->id)
                ->first();
            if ($existing) {
                return $this->errorResponse(
                    'You have already reviewed this purchased item.',
                    null,
                    422
                );
            }
        }

        if (! $purchasedItem) {
            $eligibleItems = OrderItem::where('product_id', $product->id)
                ->whereHas('order', $eligibleOrderScope)
                ->latest()
                ->get();

            if ($eligibleItems->isEmpty()) {
                return $this->errorResponse(
                    'Only customers who purchased this product can write a review.',
                    null,
                    403
                );
            }

            $reviewedItemIds = Review::where('user_id', $user->id)
                ->where('product_id', $product->id)
                ->whereNotNull('order_item_id')
                ->pluck('order_item_id')
                ->all();

            $purchasedItem = $eligibleItems->first(
                fn ($item) => ! in_array($item->id, $reviewedItemIds, true)
            );

            if (! $purchasedItem) {
                return $this->errorResponse(
                    'You have already reviewed this product.',
                    null,
                    422
                );
            }
        }

        $review = Review::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'store_id' => $product->store_id,
            'order_item_id' => $purchasedItem->id,
            'rating' => $validated['rating'],
            'title' => $validated['title'] ?? null,
            'comment' => $validated['comment'],
            'is_verified_purchase' => true,
            'status' => 'approved',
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

    public function destroy(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $review = Review::where('user_id', $user->id)
            ->with('images')
            ->findOrFail($id);

        $images = $review->images->all();
        $review->images()->delete();
        $review->delete();

        $targets = [];
        foreach ($images as $image) {
            $media = $this->mediaService->resolveMedia(
                $image->image_url ?: null,
                $image->media_id ? (int) $image->media_id : null
            );

            if (! $media || ! $this->mediaService->canUserDeleteMedia($media, $user)) {
                continue;
            }

            $targets[] = [
                'media_id' => $media->id,
                'url' => $media->secure_url,
                'public_id' => $media->public_id,
                'resource_type' => $media->resource_type ?: 'image',
                'user_id' => $user->id,
            ];
        }

        if (! empty($targets)) {
            $this->mediaService->scheduleBulkDelete($targets);
        }

        return $this->successResponse(null, 'Review deleted successfully.');
    }
}
