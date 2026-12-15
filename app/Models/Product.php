<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $appends = ['has_free_delivery'];

    protected $fillable = [
        'store_id',
        'category_id',
        'subcategory_id',
        'name',
        'slug',
        'sku',
        'description',
        'regular_price',
        'discount_price',
        'stock_quantity',
        'low_stock_threshold',
        'weight',
        'dimensions',
        'status',
        'is_featured',
        'free_shipping',
        'video_url',
        'specifications',
        'support_media',
        'seo_title',
        'seo_description',
        'seo_keywords',
    ];

    protected function casts(): array
    {
        return [
            'regular_price' => 'decimal:2',
            'discount_price' => 'decimal:2',
            'weight' => 'decimal:2',
            'stock_quantity' => 'integer',
            'low_stock_threshold' => 'integer',
            'dimensions' => 'array',
            'specifications' => 'array',
            'support_media' => 'array',
            'is_featured' => 'boolean',
            'free_shipping' => 'boolean',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'subcategory_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    public function primaryImage(): HasOne
    {
        return $this->hasOne(ProductImage::class)->ofMany([
            'is_primary' => 'max',
            'id' => 'min',
        ]);
    }

    public function attributes(): HasMany
    {
        return $this->hasMany(ProductAttribute::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('sort_order')->orderBy('id');
    }

    public function activeVariants(): HasMany
    {
        return $this->variants()->where('is_active', true);
    }

    public function syncFromVariants(): void
    {
        $activeVariants = $this->variants()->where('is_active', true)->get();

        if ($activeVariants->isEmpty()) {
            return;
        }

        $this->stock_quantity = (int) $activeVariants->sum('stock_quantity');

        $cheapest = $activeVariants->sortBy(static fn (ProductVariant $variant): float => (float) $variant->price)->first();
        if ($cheapest) {
            $minPrice = (float) $cheapest->price;
            $compareAt = $cheapest->compare_at_price !== null ? (float) $cheapest->compare_at_price : null;

            if ($minPrice > 0 && $compareAt !== null && $compareAt > $minPrice) {
                $this->regular_price = $compareAt;
                $this->discount_price = $minPrice;
            } else {
                $this->regular_price = $minPrice;
                $this->discount_price = null;
            }
        }

        $this->save();
    }

    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function getEffectivePriceAttribute(): float
    {
        if ($this->discount_price !== null && $this->discount_price > 0 && $this->discount_price < $this->regular_price) {
            return (float) $this->discount_price;
        }

        return (float) $this->regular_price;
    }

    protected static ?array $cachedGlobalShippingMethods = null;

    public static function clearGlobalShippingCache(): void
    {
        self::$cachedGlobalShippingMethods = null;
        Cache::forget('global_active_shipping_methods');
    }

    public function getHasFreeDeliveryAttribute(): bool
    {
        if ((bool) $this->free_shipping) {
            return true;
        }

        $effectivePrice = $this->effective_price;

        $loadMethods = static fn (): array => ShippingMethod::whereNull('store_id')
            ->where('is_active', true)
            ->get(['id', 'calculation_type', 'free_shipping_threshold', 'is_active'])
            ->map(static fn (ShippingMethod $method): array => [
                'calculation_type' => $method->calculation_type,
                'free_shipping_threshold' => $method->free_shipping_threshold !== null
                    ? (float) $method->free_shipping_threshold
                    : null,
            ])
            ->all();

        if (self::$cachedGlobalShippingMethods === null) {
            $cached = Cache::remember('global_active_shipping_methods', 300, $loadMethods);
            if (! is_array($cached)) {
                Cache::forget('global_active_shipping_methods');
                $cached = $loadMethods();
                Cache::put('global_active_shipping_methods', $cached, 300);
            }
            self::$cachedGlobalShippingMethods = $cached;
        }

        foreach (self::$cachedGlobalShippingMethods as $method) {
            if (! is_array($method)) {
                continue;
            }
            if (($method['calculation_type'] ?? null) === 'free') {
                return true;
            }
            if (
                ($method['free_shipping_threshold'] ?? null) !== null
                && (float) $method['free_shipping_threshold'] > 0
                && $effectivePrice >= (float) $method['free_shipping_threshold']
            ) {
                return true;
            }
        }

        if (
            $this->relationLoaded('store')
            && $this->store
            && $this->store->relationLoaded('shippingMethods')
        ) {
            foreach ($this->store->shippingMethods as $method) {
                if (! $method->is_active) {
                    continue;
                }
                if ($method->calculation_type === 'free') {
                    return true;
                }
                if (
                    $method->free_shipping_threshold !== null
                    && (float) $method->free_shipping_threshold > 0
                    && $effectivePrice >= (float) $method->free_shipping_threshold
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    public function scopeInStock($query)
    {
        return $query->where('stock_quantity', '>', 0);
    }
}
