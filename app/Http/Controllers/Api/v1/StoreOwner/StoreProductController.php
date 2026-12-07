<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\InventoryMovement;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Cloudinary\MediaService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StoreProductController extends Controller
{
    public function __construct(
        protected MediaService $mediaService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $query = Product::where('store_id', $store->id)
            ->with(['primaryImage', 'category'])
            ->withAvg('reviews', 'rating')
            ->withCount('reviews');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);
        $products = $query->latest()->paginate($perPage);

        return $this->successResponse($products);
    }

    public function store(Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['required', 'string', 'max:100', 'unique:products,sku'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'subcategory_id' => ['nullable', 'integer', 'exists:categories,id'],
            'description' => ['nullable', 'string'],
            'short_description' => ['nullable', 'string', 'max:500'],
            'regular_price' => ['required', 'numeric', 'min:0'],
            'discount_price' => ['nullable', 'numeric', 'min:0', 'lt:regular_price'],
            'stock_quantity' => ['required', 'integer', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'dimensions' => ['nullable', 'array'],
            'status' => ['required', 'string', 'in:draft,published,archived'],
            'is_featured' => ['nullable', 'boolean'],
            'free_shipping' => ['nullable', 'boolean'],
            'video_url' => ['nullable', 'url:http,https'],
            'specifications' => ['nullable', 'array'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
            'seo_keywords' => ['nullable', 'string', 'max:255'],

            'images' => ['nullable', 'array'],
            'images.*.image_url' => ['required', 'string', 'url:http,https'],
            'images.*.media_id' => ['nullable', 'integer'],
            'images.*.sort_order' => ['nullable', 'integer'],
            'images.*.is_primary' => ['nullable', 'boolean'],

            'attributes' => ['nullable', 'array'],
            'attributes.*.name' => ['required', 'string'],
            'attributes.*.values' => ['required', 'array'],

            'variants' => ['nullable', 'array'],
            'variants.*.sku' => ['required', 'string', 'max:100', 'distinct', 'unique:product_variants,sku'],
            'variants.*.name' => ['required', 'string'],
            'variants.*.price' => ['required', 'numeric', 'min:0'],
            'variants.*.stock_quantity' => ['required', 'integer', 'min:0'],
            'variants.*.attributes' => ['nullable', 'array'],
            'variants.*.image_url' => ['nullable', 'string', 'url:http,https'],
        ]);

        $product = DB::transaction(function () use ($store, $validated, $request) {
            $slugBase = Str::slug($validated['name']);
            $slug = $slugBase;
            $counter = 1;
            while (Product::where('store_id', $store->id)->where('slug', $slug)->exists()) {
                $slug = $slugBase.'-'.$counter++;
            }

            $product = Product::create(array_merge($validated, [
                'store_id' => $store->id,
                'slug' => $slug,
                'low_stock_threshold' => $validated['low_stock_threshold'] ?? 5,
            ]));

            if (! empty($validated['images'])) {
                $this->syncProductImages($product, $validated['images'], $request->user());
            }

            if (! empty($validated['attributes'])) {
                foreach ($validated['attributes'] as $attr) {
                    ProductAttribute::create([
                        'product_id' => $product->id,
                        'name' => $attr['name'],
                        'values' => $attr['values'],
                    ]);
                }
            }

            if (! empty($validated['variants'])) {
                foreach ($validated['variants'] as $var) {
                    ProductVariant::create([
                        'product_id' => $product->id,
                        'sku' => $var['sku'],
                        'name' => $var['name'],
                        'price' => $var['price'],
                        'stock_quantity' => $var['stock_quantity'],
                        'attributes' => $var['attributes'] ?? null,
                        'image_url' => $var['image_url'] ?? null,
                    ]);
                }
            }

            if ($product->stock_quantity > 0) {
                InventoryMovement::create([
                    'store_id' => $store->id,
                    'product_id' => $product->id,
                    'quantity_change' => $product->stock_quantity,
                    'type' => 'restock',
                    'notes' => 'Initial stock on creation',
                ]);
            }

            AuditLog::log('product_created', Product::class, $product->id, $store->id, null, ['sku' => $product->sku], $request->user()->id);

            return $product;
        });

        return $this->createdResponse(
            $product->load(['images', 'attributes', 'variants']),
            'Product created successfully.'
        );
    }

    public function show(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $product = Product::where('store_id', $store->id)
            ->with(['images', 'attributes', 'variants', 'category', 'subcategory'])
            ->withAvg('reviews', 'rating')
            ->withCount('reviews')
            ->findOrFail($id);

        return $this->successResponse($product);
    }

    public function update(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $product = Product::where('store_id', $store->id)->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'sku' => ['sometimes', 'string', 'max:100', "unique:products,sku,{$product->id}"],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'subcategory_id' => ['nullable', 'integer', 'exists:categories,id'],
            'description' => ['nullable', 'string'],
            'short_description' => ['nullable', 'string', 'max:500'],
            'regular_price' => ['sometimes', 'numeric', 'min:0'],
            'discount_price' => ['nullable', 'numeric', 'min:0'],
            'stock_quantity' => ['sometimes', 'integer', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'dimensions' => ['nullable', 'array'],
            'status' => ['sometimes', 'string', 'in:draft,published,archived'],
            'is_featured' => ['nullable', 'boolean'],
            'free_shipping' => ['nullable', 'boolean'],
            'video_url' => ['nullable', 'url:http,https'],
            'specifications' => ['nullable', 'array'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
            'seo_keywords' => ['nullable', 'string', 'max:255'],

            'images' => ['sometimes', 'array', 'max:8'],
            'images.*.id' => ['nullable', 'integer'],
            'images.*.image_url' => ['required', 'string', 'url:http,https'],
            'images.*.media_id' => ['nullable', 'integer'],
            'images.*.sort_order' => ['nullable', 'integer'],
            'images.*.is_primary' => ['nullable', 'boolean'],
        ]);

        $effectiveRegularPrice = array_key_exists('regular_price', $validated)
            ? (float) $validated['regular_price']
            : (float) $product->regular_price;

        if (isset($validated['discount_price']) && (float) $validated['discount_price'] >= $effectiveRegularPrice) {
            return $this->errorResponse('Discount price must be less than regular price.', [
                'discount_price' => ['The discount price must be less than the regular price.'],
            ], 422);
        }

        $removedImages = [];

        DB::transaction(function () use ($product, $validated, $request, &$removedImages) {
            $product->update(Arr::except($validated, ['images']));

            if (array_key_exists('images', $validated)) {
                $removedImages = $this->syncProductImages($product, $validated['images'] ?? [], $request->user());
            }
        });

        if (! empty($removedImages)) {
            $this->mediaService->scheduleBulkDeleteForUser(
                $request->user(),
                array_map(static fn (array $oldImg) => [
                    'url' => $oldImg['image_url'] ?? null,
                    'media_id' => $oldImg['media_id'] ?? null,
                    'public_id' => $oldImg['public_id'] ?? null,
                ], $removedImages)
            );
        }

        return $this->successResponse(
            $product->fresh(['primaryImage', 'images', 'attributes', 'variants']),
            'Product updated successfully.'
        );
    }

    protected function syncProductImages(Product $product, array $images, ?User $user = null): array
    {
        $normalizedImages = array_values($images);
        $validatedMediaById = [];

        foreach ($normalizedImages as $idx => $img) {
            if (! isset($img['media_id']) || $img['media_id'] === null) {
                continue;
            }

            $mediaId = (int) $img['media_id'];
            $media = Media::find($mediaId);
            if (! $media) {
                throw ValidationException::withMessages([
                    "images.{$idx}.media_id" => ['The selected media asset does not exist.'],
                ]);
            }

            $belongsToStore = $media->store_id !== null && (int) $media->store_id === (int) $product->store_id;
            $belongsToUser = $user !== null
                ? (int) $media->user_id === (int) $user->id
                : ($product->store && (int) $media->user_id === (int) $product->store->user_id);

            if (! $belongsToStore && ! $belongsToUser) {
                throw new AuthorizationException('You are not authorized to attach this media asset.');
            }

            $validatedMediaById[$mediaId] = $media;
        }

        $existingImages = $product->images()->get();
        $existingById = $existingImages->keyBy('id');

        $keptUrls = collect($normalizedImages)
            ->pluck('image_url')
            ->filter()
            ->values()
            ->all();

        $removedImages = $existingImages
            ->filter(fn (ProductImage $old) => ! in_array($old->image_url, $keptUrls, true))
            ->map(fn (ProductImage $old) => [
                'image_url' => $old->image_url,
                'media_id' => $old->media_id,
                'public_id' => $old->public_id,
            ])
            ->values()
            ->all();

        $product->images()->delete();

        if (empty($normalizedImages)) {
            return $removedImages;
        }

        $primaryIdx = 0;
        foreach ($normalizedImages as $idx => $img) {
            if (! empty($img['is_primary'])) {
                $primaryIdx = $idx;
                break;
            }
        }

        foreach ($normalizedImages as $idx => $img) {
            $existing = isset($img['id']) ? $existingById->get((int) $img['id']) : null;
            $mediaId = isset($img['media_id']) ? (int) $img['media_id'] : $existing?->media_id;
            $publicId = $existing?->public_id;
            if (! $publicId && $mediaId && isset($validatedMediaById[$mediaId])) {
                $publicId = $validatedMediaById[$mediaId]->public_id;
            }

            ProductImage::create([
                'product_id' => $product->id,
                'media_id' => $mediaId,
                'image_url' => $img['image_url'],
                'public_id' => $publicId,
                'sort_order' => $img['sort_order'] ?? $idx,
                'is_primary' => $idx === $primaryIdx,
            ]);
        }

        return $removedImages;
    }

    public function destroy(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $product = Product::where('store_id', $store->id)
            ->with(['images', 'variants'])
            ->findOrFail($id);

        $imagesToClean = $product->images->map(fn (ProductImage $img) => [
            'image_url' => $img->image_url,
            'media_id' => $img->media_id,
            'public_id' => $img->public_id,
        ])->all();

        $variantUrls = $product->variants
            ->pluck('image_url')
            ->filter()
            ->values()
            ->all();

        DB::transaction(function () use ($product) {
            $product->images()->delete();
            $product->delete();
        });

        $cleanupTargets = array_map(static fn (array $img) => [
            'url' => $img['image_url'],
            'media_id' => $img['media_id'],
            'public_id' => $img['public_id'],
        ], $imagesToClean);

        foreach ($variantUrls as $url) {
            $cleanupTargets[] = ['url' => $url];
        }

        if (! empty($cleanupTargets)) {
            $this->mediaService->scheduleBulkDeleteForUser($request->user(), $cleanupTargets);
        }

        return $this->successResponse(null, 'Product deleted.');
    }
}
