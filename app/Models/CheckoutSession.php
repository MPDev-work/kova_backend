<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CheckoutSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'session_token',
        'parent_order_id',
        'payment_method',
        'coupon_code',
        'notes',
        'shipping_address',
        'billing_address',
        'shipping_methods',
        'checkout_snapshot',
        'status',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'shipping_address' => 'array',
            'billing_address' => 'array',
            'shipping_methods' => 'array',
            'checkout_snapshot' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parentOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'parent_order_id');
    }

    public function bakongTransactions(): HasMany
    {
        return $this->hasMany(BakongTransaction::class, 'checkout_session_id');
    }
}
