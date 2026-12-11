<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShippingMethod extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(fn () => Product::clearGlobalShippingCache());
        static::deleted(fn () => Product::clearGlobalShippingCache());
    }

    protected $fillable = [
        'store_id',
        'name',
        'description',
        'calculation_type',
        'base_cost',
        'cost_per_kg',
        'free_shipping_threshold',
        'estimated_delivery_days',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'base_cost' => 'decimal:2',
            'cost_per_kg' => 'decimal:2',
            'free_shipping_threshold' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function rates(): HasMany
    {
        return $this->hasMany(ShippingRate::class);
    }
}
