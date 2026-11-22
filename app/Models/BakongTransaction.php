<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BakongTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'parent_order_id',
        'child_order_id',
        'checkout_session_id',
        'bill_number',
        'transaction_reference',
        'amount',
        'currency',
        'khqr_payload',
        'qr_md5',
        'payment_status',
        'bakong_hash',
        'verified_at',
        'expires_at',
        'raw_response',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'verified_at' => 'datetime',
            'expires_at' => 'datetime',
            'raw_response' => 'array',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function parentOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'parent_order_id');
    }

    public function childOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'child_order_id');
    }

    public function checkoutSession(): BelongsTo
    {
        return $this->belongsTo(CheckoutSession::class, 'checkout_session_id');
    }
}
