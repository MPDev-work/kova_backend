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
use App\Models\UserNotification;
use App\Models\WishlistItem;
use App\Services\Cloudinary\MediaService;
use App\Services\Product\SkuGeneratorService;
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
        protected MediaService $mediaService,
        protected SkuGeneratorService $skuGenerator
    ) {}

    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $query = Product::where('store_id', $store->id)
            ->with(['primaryImage', 'category', 'variants', 'attributes'])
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
        $isDraft = $request->input('status') === 'draft';

        $validated = $request->validate([
            'name' => $isDraft ? ['nullable', 'string', 'max:255'] : ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:100', 'unique:products,sku'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'subcategory_id' => ['nullable', 'integer', 'exists:categories,id'],
            'description' => ['nullable', 'string'],
            'regular_price' => ['nullable', 'numeric', 'min:0'],
            'discount_price' => ['nullable', 'numeric', 'min:0'],
            'stock_quantity' => ['nullable', 'integer', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'dimensions' => ['nullable', 'array'],
            'status' => ['required', 'string', 'in:draft,published,archived'],
            'is_featured' => ['nullable', 'boolean'],
            'free_shipping' => ['nullable', 'boolean'],
            'video_url' => ['nullable', 'url:http,https'],
            'specifications' => ['nullable', 'array'],
            'support_media' => ['nullable', 'array', 'max:8'],
            'support_media.*' => ['required', 'string', 'url:http,https'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
            'seo_keywords' => ['nullable', 'string', 'max:255'],

            'images' => ['nullable', 'array'],
            'images.*.image_url' => ['required', 'string', 'url:http,https'],
            'images.*.media_id' => ['nullable', 'integer'],
            'images.*.sort_order' => ['nullable', 'integer'],
            'images.*.is_primary' => ['nullable', 'boolean'],

            'attributes' => ['nullable', 'array', 'max:5'],
            'attributes.*.name' => ['required', 'string', 'max:60'],
            'attributes.*.values' => ['required', 'array', 'min:1', 'max:30'],
            'attributes.*.values.*' => ['required', 'string', 'max:60'],

            'variants' => ['nullable', 'array', 'max:100'],
            'variants.*.sku' => ['nullable', 'string', 'max:100'],
            'variants.*.name' => $isDraft ? ['nullable', 'string', 'max:150'] : ['required', 'string', 'max:150'],
            'variants.*.price' => $isDraft ? ['nullable', 'numeric', 'min:0'] : ['required', 'numeric', 'min:0.01'],
            'variants.*.compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.stock_quantity' => $isDraft ? ['nullable', 'integer', 'min:0'] : ['required', 'integer', 'min:0'],
            'variants.*.attributes' => ['nullable', 'array'],
            'variants.*.image_url' => ['nullable', 'string', 'url:http,https'],
            'variants.*.is_active' => ['nullable', 'boolean'],
            'variants.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $resolvedName = trim((string) ($validated['name'] ?? ''));
        if ($resolvedName === '') {
            $resolvedName = 'Untitled Draft';
        }
        $validated['name'] = $resolvedName;

        $incomingVariants = array_values($validated['variants'] ?? []);
        $hasVariants = count($incomingVariants) > 0;

        if (! $hasVariants) {
            $regularPrice = $validated['regular_price'] ?? null;
            $stockQuantity = $validated['stock_quantity'] ?? null;
            $errors = [];

            if ($isDraft) {
                $regularNum = $regularPrice !== null ? (float) $regularPrice : 0.0;
                $validated['regular_price'] = $regularNum;
                $validated['stock_quantity'] = $stockQuantity !== null ? (int) $stockQuantity : 0;

                if (
                    isset($validated['discount_price'])
                    && $regularNum > 0
                    && (float) $validated['discount_price'] >= $regularNum
                ) {
                    $errors['discount_price'] = ['The discount price must be less than the regular price.'];
                }
            } else {
                if ($regularPrice === null || (float) $regularPrice <= 0) {
                    $errors['regular_price'] = ['Regular price is required and must be greater than 0.'];
                }
                if ($stockQuantity === null) {
                    $errors['stock_quantity'] = ['Stock quantity is required.'];
                }
                if (
                    isset($validated['discount_price'])
                    && $regularPrice !== null
                    && (float) $validated['discount_price'] >= (float) $regularPrice
                ) {
                    $errors['discount_price'] = ['The discount price must be less than the regular price.'];
                }
            }
            if (! empty($errors)) {
                throw ValidationException::withMessages($errors);
            }
        } else {
            $this->validateVariantPayload($incomingVariants, null, $isDraft);
        }

        $productSku = trim((string) ($validated['sku'] ?? ''));
        if ($productSku === '') {
            $productSku = $this->skuGenerator->generateProductSku($validated['name'], (int) $store->id, $store->slug);
        }

        $sanitizedSpecs = $this->sanitizeSpecifications($validated['specifications'] ?? null);
        $sanitizedSupportMedia = $this->sanitizeSupportMedia($validated['support_media'] ?? null);

        $product = DB::transaction(function () use ($store, $validated, $request, $incomingVariants, $hasVariants, $productSku, $sanitizedSpecs, $sanitizedSupportMedia) {
            $slugBase = Str::slug($validated['name']) ?: 'product';
            $slug = $slugBase;
            $counter = 1;
            while (Product::where('store_id', $store->id)->where('slug', $slug)->exists()) {
                $slug = $slugBase.'-'.$counter++;
            }

            $productData = Arr::except($validated, ['images', 'attributes', 'variants']);
            $productData['store_id'] = $store->id;
            $productData['slug'] = $slug;
            $productData['sku'] = $productSku;
            $productData['low_stock_threshold'] = $validated['low_stock_threshold'] ?? 5;
            $productData['specifications'] = $sanitizedSpecs;
            $productData['support_media'] = $sanitizedSupportMedia;

            if ($hasVariants) {
                $productData['regular_price'] = (float) ($incomingVariants[0]['price'] ?? 0);
                $productData['discount_price'] = null;
                $productData['stock_quantity'] = 0;
            }

            $product = Product::create($productData);

            if (! empty($validated['images'])) {
                $this->syncProductImages($product, $validated['images'], $request->user());
            }

            if (! empty($validated['attributes'])) {
                foreach ($validated['attributes'] as $attr) {
                    ProductAttribute::create([
                        'product_id' => $product->id,
                        'name' => trim($attr['name']),
                        'values' => array_values(array_unique(array_map('trim', $attr['values']))),
                    ]);
                }
            }

            if ($hasVariants) {
                $reservedSkus = [];
                foreach ($incomingVariants as $idx => $var) {
                    $manualSku = trim((string) ($var['sku'] ?? ''));
                    if ($manualSku !== '') {
                        $reservedSkus[] = $manualSku;
                    }
                }

                foreach ($incomingVariants as $idx => $var) {
                    $attrs = is_array($var['attributes'] ?? null) ? $var['attributes'] : [];
                    $varName = trim((string) ($var['name'] ?? '')) ?: 'Variant '.($idx + 1);
                    $varPrice = (float) ($var['price'] ?? 0);
                    $varStock = (int) ($var['stock_quantity'] ?? 0);
                    $variantSku = trim((string) ($var['sku'] ?? ''));
                    if ($variantSku === '') {
                        $variantSku = $this->skuGenerator->generateVariantSku(
                            $product->sku,
                            $varName,
                            $attrs,
                            $reservedSkus
                        );
                    }

                    $variant = ProductVariant::create([
                        'product_id' => $product->id,
                        'sku' => $variantSku,
                        'name' => $varName,
                        'price' => $varPrice,
                        'compare_at_price' => $var['compare_at_price'] ?? null,
                        'stock_quantity' => $varStock,
                        'attributes' => ! empty($attrs) ? $attrs : null,
                        'image_url' => $var['image_url'] ?? null,
                        'is_active' => array_key_exists('is_active', $var) ? (bool) $var['is_active'] : true,
                        'sort_order' => $var['sort_order'] ?? $idx,
                    ]);

                    if ($variant->stock_quantity > 0) {
                        InventoryMovement::create([
                            'store_id' => $store->id,
                            'product_id' => $product->id,
                            'product_variant_id' => $variant->id,
                            'quantity_change' => $variant->stock_quantity,
                            'type' => 'restock',
                            'notes' => "Initial stock for {$variant->name}",
                        ]);
                    }
                }

                $product->syncFromVariants();

                if (empty($validated['images'])) {
                    $derivedImages = [];
                    $seenVariantUrls = [];
                    foreach ($product->variants()->orderByDesc('is_active')->orderBy('sort_order')->orderBy('id')->get() as $v) {
                        $url = trim((string) ($v->image_url ?? ''));
                        if ($url === '' || in_array($url, $seenVariantUrls, true)) {
                            continue;
                        }
                        $seenVariantUrls[] = $url;
                        $derivedImages[] = [
                            'image_url' => $url,
                            'sort_order' => count($derivedImages),
                            'is_primary' => count($derivedImages) === 0,
                        ];
                        if (count($derivedImages) >= 8) {
                            break;
                        }
                    }
                    if (! empty($derivedImages)) {
                        $this->syncProductImages($product, $derivedImages, $request->user());
                    }
                }
            } elseif ($product->stock_quantity > 0) {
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
        $targetStatus = (string) ($request->input('status') ?? $product->status);
        $isDraft = $targetStatus === 'draft';

        $validated = $request->validate([
            'name' => $isDraft ? ['sometimes', 'nullable', 'string', 'max:255'] : ['sometimes', 'required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:100', "unique:products,sku,{$product->id}"],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'subcategory_id' => ['nullable', 'integer', 'exists:categories,id'],
            'description' => ['nullable', 'string'],
            'regular_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'discount_price' => ['nullable', 'numeric', 'min:0'],
            'stock_quantity' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'weight' => ['nullable', 'numeric', 'min:0'],
            'dimensions' => ['nullable', 'array'],
            'status' => ['sometimes', 'string', 'in:draft,published,archived'],
            'is_featured' => ['nullable', 'boolean'],
            'free_shipping' => ['nullable', 'boolean'],
            'video_url' => ['nullable', 'url:http,https'],
            'specifications' => ['nullable', 'array'],
            'support_media' => ['sometimes', 'nullable', 'array', 'max:8'],
            'support_media.*' => ['required', 'string', 'url:http,https'],
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'],
            'seo_keywords' => ['nullable', 'string', 'max:255'],

            'images' => ['sometimes', 'array', 'max:8'],
            'images.*.id' => ['nullable', 'integer'],
            'images.*.image_url' => ['required', 'string', 'url:http,https'],
            'images.*.media_id' => ['nullable', 'integer'],
            'images.*.sort_order' => ['nullable', 'integer'],
            'images.*.is_primary' => ['nullable', 'boolean'],

            'attributes' => ['sometimes', 'nullable', 'array', 'max:5'],
            'attributes.*.name' => ['required', 'string', 'max:60'],
            'attributes.*.values' => ['required', 'array', 'min:1', 'max:30'],
            'attributes.*.values.*' => ['required', 'string', 'max:60'],

            'variants' => ['sometimes', 'nullable', 'array', 'max:100'],
            'variants.*.id' => ['nullable', 'integer'],
            'variants.*.sku' => ['nullable', 'string', 'max:100'],
            'variants.*.name' => $isDraft ? ['nullable', 'string', 'max:150'] : ['required', 'string', 'max:150'],
            'variants.*.price' => $isDraft ? ['nullable', 'numeric', 'min:0'] : ['required', 'numeric', 'min:0.01'],
            'variants.*.compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.stock_quantity' => $isDraft ? ['nullable', 'integer', 'min:0'] : ['required', 'integer', 'min:0'],
            'variants.*.attributes' => ['nullable', 'array'],
            'variants.*.image_url' => ['nullable', 'string', 'url:http,https'],
            'variants.*.is_active' => ['nullable', 'boolean'],
            'variants.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $hasVariantsPayload = array_key_exists('variants', $validated);
        $incomingVariants = $hasVariantsPayload ? array_values($validated['variants'] ?? []) : [];
        $hadVariantsBefore = $product->variants()->exists();
        $willHaveVariants = $hasVariantsPayload
            ? count($incomingVariants) > 0
            : $hadVariantsBefore;
        $convertingStandardToVariant = ! $hadVariantsBefore && $hasVariantsPayload && count($incomingVariants) > 0;

        if ($hasVariantsPayload && count($incomingVariants) > 0) {
            $this->validateVariantPayload($incomingVariants, $product->id, $isDraft);
        }

        $effectiveRegularPrice = array_key_exists('regular_price', $validated) && $validated['regular_price'] !== null
            ? (float) $validated['regular_price']
            : ($isDraft && array_key_exists('regular_price', $validated) ? 0.0 : (float) $product->regular_price);

        if (! $isDraft) {
            $effectiveName = trim((string) (array_key_exists('name', $validated) ? ($validated['name'] ?? '') : $product->name));
            if ($effectiveName === '') {
                throw ValidationException::withMessages([
                    'name' => ['Product title is required.'],
                ]);
            }

            if (! $willHaveVariants) {
                if ($effectiveRegularPrice <= 0) {
                    throw ValidationException::withMessages([
                        'regular_price' => ['Regular price is required and must be greater than 0.'],
                    ]);
                }
                if (isset($validated['discount_price']) && (float) $validated['discount_price'] >= $effectiveRegularPrice) {
                    return $this->errorResponse('Discount price must be less than regular price.', [
                        'discount_price' => ['The discount price must be less than the regular price.'],
                    ], 422);
                }
            } elseif (! $hasVariantsPayload) {
                $existingActiveVariants = $product->variants()->where('is_active', true)->get();
                if ($existingActiveVariants->isEmpty() || $existingActiveVariants->contains(static fn (ProductVariant $v) => (float) $v->price <= 0)) {
                    throw ValidationException::withMessages([
                        'variants' => ['Add at least one active variant with a price greater than 0 before publishing.'],
                    ]);
                }
            }
        } elseif (! $willHaveVariants && isset($validated['discount_price']) && $effectiveRegularPrice > 0 && (float) $validated['discount_price'] >= $effectiveRegularPrice) {
            return $this->errorResponse('Discount price must be less than regular price.', [
                'discount_price' => ['The discount price must be less than the regular price.'],
            ], 422);
        }

        $removedImages = [];
        $removedVariantImageUrls = [];
        $oldSupportMediaUrls = is_array($product->support_media) ? $product->support_media : [];
        $hasSupportMediaPayload = array_key_exists('support_media', $validated);
        $oldEffectivePrice = ($product->discount_price !== null && (float) $product->discount_price > 0)
            ? (float) $product->discount_price
            : (float) $product->regular_price;

        DB::transaction(function () use (
            $store,
            $product,
            $validated,
            $request,
            $isDraft,
            $hasVariantsPayload,
            $incomingVariants,
            $convertingStandardToVariant,
            $hasSupportMediaPayload,
            &$removedImages,
            &$removedVariantImageUrls
        ) {
            $updateData = Arr::except($validated, ['images', 'attributes', 'variants']);

            if (array_key_exists('name', $updateData)) {
                $trimmedName = trim((string) ($updateData['name'] ?? ''));
                if ($trimmedName === '') {
                    $updateData['name'] = 'Untitled Draft';
                } else {
                    $updateData['name'] = $trimmedName;
                }
            }

            if (array_key_exists('sku', $updateData)) {
                $trimmedSku = trim((string) ($updateData['sku'] ?? ''));
                if ($trimmedSku === '') {
                    $updateData['sku'] = $product->sku ?: $this->skuGenerator->generateProductSku(
                        $updateData['name'] ?? $product->name,
                        (int) $store->id,
                        $store->slug
                    );
                } else {
                    $updateData['sku'] = $trimmedSku;
                }
            }

            if (array_key_exists('specifications', $validated)) {
                $updateData['specifications'] = $this->sanitizeSpecifications($validated['specifications']);
            }

            if ($hasSupportMediaPayload) {
                $updateData['support_media'] = $this->sanitizeSupportMedia($validated['support_media']);
            }

            if ($hasVariantsPayload && count($incomingVariants) > 0) {
                unset($updateData['regular_price'], $updateData['discount_price'], $updateData['stock_quantity']);
            } else {
                if (array_key_exists('regular_price', $updateData) && $updateData['regular_price'] === null) {
                    if ($isDraft) {
                        $updateData['regular_price'] = 0;
                    } else {
                        unset($updateData['regular_price']);
                    }
                }
                if (array_key_exists('stock_quantity', $updateData) && $updateData['stock_quantity'] === null) {
                    if ($isDraft) {
                        $updateData['stock_quantity'] = 0;
                    } else {
                        unset($updateData['stock_quantity']);
                    }
                }
            }

            $product->update($updateData);

            if ($convertingStandardToVariant) {
                $derivedImages = [];
                $seenVariantUrls = [];
                $orderedForImages = array_merge(
                    array_values(array_filter($incomingVariants, static fn (array $v) => ! array_key_exists('is_active', $v) || (bool) $v['is_active'])),
                    array_values(array_filter($incomingVariants, static fn (array $v) => array_key_exists('is_active', $v) && ! (bool) $v['is_active']))
                );
                foreach ($orderedForImages as $v) {
                    $url = trim((string) ($v['image_url'] ?? ''));
                    if ($url === '' || in_array($url, $seenVariantUrls, true)) {
                        continue;
                    }
                    $seenVariantUrls[] = $url;
                    $derivedImages[] = [
                        'image_url' => $url,
                        'sort_order' => count($derivedImages),
                        'is_primary' => count($derivedImages) === 0,
                    ];
                    if (count($derivedImages) >= 8) {
                        break;
                    }
                }
                $removedImages = $this->syncProductImages($product, $derivedImages, $request->user());
            } elseif (array_key_exists('images', $validated)) {
                $removedImages = $this->syncProductImages($product, $validated['images'] ?? [], $request->user());
            }

            if (array_key_exists('attributes', $validated)) {
                $product->attributes()->delete();
                foreach ($validated['attributes'] ?? [] as $attr) {
                    ProductAttribute::create([
                        'product_id' => $product->id,
                        'name' => trim($attr['name']),
                        'values' => array_values(array_unique(array_map('trim', $attr['values']))),
                    ]);
                }
            }

            if ($hasVariantsPayload) {
                $existingVariants = $product->variants()->get()->keyBy('id');
                $oldVariantImageUrls = $existingVariants->pluck('image_url')->filter()->values()->all();

                if (empty($incomingVariants)) {
                    foreach ($existingVariants as $existing) {
                        $existing->delete();
                    }
                    if (! array_key_exists('attributes', $validated)) {
                        $product->attributes()->delete();
                    }
                } else {
                    $reservedSkus = [];
                    foreach ($incomingVariants as $var) {
                        $manualSku = trim((string) ($var['sku'] ?? ''));
                        if ($manualSku !== '') {
                            $reservedSkus[] = $manualSku;
                        }
                    }

                    $keptIds = [];
                    foreach ($incomingVariants as $idx => $var) {
                        $variantId = isset($var['id']) ? (int) $var['id'] : null;
                        $existing = $variantId ? $existingVariants->get($variantId) : null;
                        $attrs = is_array($var['attributes'] ?? null) ? $var['attributes'] : [];
                        $manualSku = trim((string) ($var['sku'] ?? ''));
                        $varName = trim((string) ($var['name'] ?? '')) ?: 'Variant '.($idx + 1);
                        $varPrice = (float) ($var['price'] ?? 0);
                        $isActive = array_key_exists('is_active', $var) ? (bool) $var['is_active'] : true;
                        $newStock = (int) ($var['stock_quantity'] ?? 0);

                        if ($existing) {
                            $resolvedSku = $manualSku !== ''
                                ? $manualSku
                                : ($existing->sku ?: $this->skuGenerator->generateVariantSku(
                                    $product->sku,
                                    $varName,
                                    $attrs,
                                    $reservedSkus
                                ));

                            $stockDiff = $newStock - (int) $existing->stock_quantity;

                            $existing->update([
                                'sku' => $resolvedSku,
                                'name' => $varName,
                                'price' => $varPrice,
                                'compare_at_price' => $var['compare_at_price'] ?? null,
                                'stock_quantity' => $newStock,
                                'attributes' => ! empty($attrs) ? $attrs : null,
                                'image_url' => $var['image_url'] ?? null,
                                'is_active' => $isActive,
                                'sort_order' => $var['sort_order'] ?? $idx,
                            ]);

                            if ($stockDiff !== 0) {
                                InventoryMovement::create([
                                    'store_id' => $store->id,
                                    'product_id' => $product->id,
                                    'product_variant_id' => $existing->id,
                                    'quantity_change' => $stockDiff,
                                    'type' => 'adjustment',
                                    'notes' => "Variant {$existing->name} stock updated on product edit",
                                ]);
                            }

                            $keptIds[] = $existing->id;
                        } else {
                            $resolvedSku = $manualSku !== ''
                                ? $manualSku
                                : $this->skuGenerator->generateVariantSku(
                                    $product->sku,
                                    $varName,
                                    $attrs,
                                    $reservedSkus
                                );

                            $created = ProductVariant::create([
                                'product_id' => $product->id,
                                'sku' => $resolvedSku,
                                'name' => $varName,
                                'price' => $varPrice,
                                'compare_at_price' => $var['compare_at_price'] ?? null,
                                'stock_quantity' => $newStock,
                                'attributes' => ! empty($attrs) ? $attrs : null,
                                'image_url' => $var['image_url'] ?? null,
                                'is_active' => $isActive,
                                'sort_order' => $var['sort_order'] ?? $idx,
                            ]);

                            if ($created->stock_quantity > 0) {
                                InventoryMovement::create([
                                    'store_id' => $store->id,
                                    'product_id' => $product->id,
                                    'product_variant_id' => $created->id,
                                    'quantity_change' => $created->stock_quantity,
                                    'type' => 'restock',
                                    'notes' => "Initial stock for {$created->name}",
                                ]);
                            }

                            $keptIds[] = $created->id;
                        }
                    }

                    foreach ($existingVariants as $existing) {
                        if (! in_array($existing->id, $keptIds, true)) {
                            $existing->delete();
                        }
                    }

                    $product->syncFromVariants();
                }

                $currentGalleryUrls = $product->images()->pluck('image_url')->all();
                $currentVariantUrls = $product->variants()->pluck('image_url')->filter()->all();
                $stillUsedUrls = array_unique(array_merge($currentGalleryUrls, $currentVariantUrls));

                $removedVariantImageUrls = array_values(array_filter(
                    array_unique($oldVariantImageUrls),
                    static fn (string $url) => ! in_array($url, $stillUsedUrls, true)
                ));
            }
        });

        $cleanupTargets = array_map(static fn (array $oldImg) => [
            'url' => $oldImg['image_url'] ?? null,
            'media_id' => $oldImg['media_id'] ?? null,
            'public_id' => $oldImg['public_id'] ?? null,
        ], $removedImages);

        $product->refresh();
        $activeSupportMediaUrls = is_array($product->support_media) ? $product->support_media : [];

        $activeUrlsAfterSave = array_unique(array_merge(
            $product->images()->pluck('image_url')->all(),
            $product->variants()->pluck('image_url')->filter()->all(),
            $activeSupportMediaUrls
        ));

        $cleanupTargets = array_values(array_filter(
            $cleanupTargets,
            static fn (array $target) => empty($target['url']) || ! in_array($target['url'], $activeUrlsAfterSave, true)
        ));

        foreach ($removedVariantImageUrls as $removedUrl) {
            if (! in_array($removedUrl, $activeUrlsAfterSave, true)) {
                $cleanupTargets[] = ['url' => $removedUrl];
            }
        }

        if ($hasSupportMediaPayload) {
            foreach ($oldSupportMediaUrls as $oldSupportUrl) {
                $trimmed = trim((string) $oldSupportUrl);
                if ($trimmed !== '' && ! in_array($trimmed, $activeUrlsAfterSave, true)) {
                    $cleanupTargets[] = ['url' => $trimmed];
                }
            }
        }

        if (! empty($cleanupTargets)) {
            $this->mediaService->scheduleBulkDeleteForUser($request->user(), $cleanupTargets);
        }

        $newEffectivePrice = ($product->discount_price !== null && (float) $product->discount_price > 0)
            ? (float) $product->discount_price
            : (float) $product->regular_price;

        if (
            $product->status === 'published'
            && $oldEffectivePrice > 0
            && $newEffectivePrice > 0
            && $newEffectivePrice < $oldEffectivePrice
        ) {
            $product->loadMissing('primaryImage');
            $oldFormatted = number_format($oldEffectivePrice, 2);
            $newFormatted = number_format($newEffectivePrice, 2);
            $thumbUrl = $product->primaryImage?->image_url ?? $store->logo;

            WishlistItem::where('product_id', $product->id)
                ->with(['wishlist.user:id,notification_preferences'])
                ->chunkById(200, function ($items) use ($product, $store, $oldEffectivePrice, $newEffectivePrice, $oldFormatted, $newFormatted, $thumbUrl, $request): void {
                    foreach ($items as $wishlistItem) {
                        $recipient = $wishlistItem->wishlist?->user;
                        if (
                            ! $recipient instanceof User
                            || $recipient->id === $request->user()->id
                            || ! $recipient->allowsNotification('wishlist_price_drops')
                        ) {
                            continue;
                        }

                        UserNotification::create([
                            'user_id' => $recipient->id,
                            'type' => 'price_drop',
                            'title' => "Price drop on {$product->name}",
                            'body' => "Now \${$newFormatted} (was \${$oldFormatted}) · {$store->name}",
                            'avatar_url' => $thumbUrl,
                            'action_url' => "/product/{$product->slug}",
                            'data' => [
                                'product_id' => $product->id,
                                'product_slug' => $product->slug,
                                'store_id' => $store->id,
                                'old_price' => $oldEffectivePrice,
                                'new_price' => $newEffectivePrice,
                                'sender_name' => $store->name,
                            ],
                        ]);
                    }
                });
        }

        return $this->successResponse(
            $product->fresh(['primaryImage', 'images', 'attributes', 'variants', 'category', 'subcategory']),
            'Product updated successfully.'
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $variants
     */
    protected function validateVariantPayload(array $variants, ?int $productId = null, bool $isDraft = false): void
    {
        $errors = [];
        $activeCount = 0;
        $seenManualSkus = [];

        foreach ($variants as $idx => $var) {
            $isActive = array_key_exists('is_active', $var) ? (bool) $var['is_active'] : true;
            if ($isActive) {
                $activeCount++;
            }

            $price = isset($var['price']) && $var['price'] !== null ? (float) $var['price'] : 0.0;
            $compareAt = isset($var['compare_at_price']) && $var['compare_at_price'] !== null
                ? (float) $var['compare_at_price']
                : null;

            if (! $isDraft && $price <= 0) {
                $errors["variants.{$idx}.price"] = [
                    'Variant price must be greater than 0.',
                ];
            }

            if ($compareAt !== null && ($price > 0 || ! $isDraft) && $compareAt <= $price) {
                $errors["variants.{$idx}.compare_at_price"] = [
                    'Compare-at price must be greater than the variant price.',
                ];
            }

            $manualSku = trim((string) ($var['sku'] ?? ''));
            if ($manualSku !== '') {
                $skuLower = strtolower($manualSku);
                if (isset($seenManualSkus[$skuLower])) {
                    $errors["variants.{$idx}.sku"] = [
                        "Duplicate variant SKU '{$manualSku}' in request.",
                    ];
                } else {
                    $seenManualSkus[$skuLower] = true;
                    $variantId = isset($var['id']) ? (int) $var['id'] : null;
                    $exists = ProductVariant::query()
                        ->where('sku', $manualSku)
                        ->when($variantId !== null && $productId !== null, function ($q) use ($variantId, $productId) {
                            $q->where(function ($sub) use ($variantId, $productId) {
                                $sub->where('id', '!=', $variantId)
                                    ->orWhere('product_id', '!=', $productId);
                            });
                        })
                        ->exists();

                    if ($exists) {
                        $errors["variants.{$idx}.sku"] = [
                            "The variant SKU '{$manualSku}' is already in use.",
                        ];
                    }
                }
            }
        }

        if (! $isDraft && $activeCount === 0) {
            $errors['variants'] = ['At least one variant must remain active.'];
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<string, mixed>|null  $specifications
     * @return array<string, string>|null
     */
    protected function sanitizeSpecifications(?array $specifications): ?array
    {
        if (! is_array($specifications)) {
            return null;
        }

        $clean = [];
        foreach ($specifications as $key => $value) {
            $k = trim((string) $key);
            $v = trim((string) $value);
            if ($k !== '' && $v !== '') {
                $clean[$k] = $v;
            }
        }

        return empty($clean) ? null : $clean;
    }

    /**
     * @param  array<int, mixed>|null  $media
     * @return array<int, string>|null
     */
    protected function sanitizeSupportMedia(?array $media): ?array
    {
        if (! is_array($media)) {
            return null;
        }

        $clean = [];
        foreach ($media as $url) {
            $trimmed = trim((string) $url);
            if ($trimmed !== '' && ! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
                if (count($clean) >= 8) {
                    break;
                }
            }
        }

        return empty($clean) ? null : $clean;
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

        $supportMediaUrls = is_array($product->support_media)
            ? array_values(array_filter(array_map(static fn ($u) => trim((string) $u), $product->support_media)))
            : [];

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

        foreach ($supportMediaUrls as $url) {
            $cleanupTargets[] = ['url' => $url];
        }

        if (! empty($cleanupTargets)) {
            $this->mediaService->scheduleBulkDeleteForUser($request->user(), $cleanupTargets);
        }

        return $this->successResponse(null, 'Product deleted.');
    }
}
