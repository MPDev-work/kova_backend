<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AcledaTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'store_id',
        'parent_order_id',
        'child_order_id',
        'checkout_session_id',
        'bakong_transaction_id',
        'order_reference',
        'transaction_id',
        'gateway_transaction_id',
        'gateway_mode',
        'amount',
        'currency',
        'deeplink',
        'qr_string',
        'return_url',
        'callback_url',
        'status',
        'failure_reason',
        'paid_at',
        'expires_at',
        'gateway_request',
        'gateway_response',
        'webhook_payload',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'gateway_request' => 'array',
            'gateway_response' => 'array',
            'webhook_payload' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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

    public function bakongTransaction(): BelongsTo
    {
        return $this->belongsTo(BakongTransaction::class, 'bakong_transaction_id');
    }
}
