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

    protected static function booted(): void
    {
        static::updating(function (BakongTransaction $transaction): void {
            $lockedFields = [
                'bill_number',
                'transaction_reference',
                'amount',
                'currency',
                'khqr_payload',
                'qr_md5',
            ];

            foreach ($lockedFields as $field) {
                if ($transaction->isDirty($field)) {
                    throw new \LogicException("Bakong transaction {$field} is locked after KHQR generation.");
                }
            }
        });
    }

    public function toArray(): array
    {
        $array = parent::toArray();

        // Never expose a scannable KHQR payload in API responses once paid, expired, or cancelled.
        if (array_key_exists('khqr_payload', $array) && $this->payment_status !== 'pending') {
            $array['khqr_payload'] = null;
        }

        return $array;
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function isWithinLateRecoveryWindow(): bool
    {
        if (! $this->expires_at) {
            return false;
        }

        $windowMinutes = max(1, (int) config('bakong.late_payment_recovery_window_minutes', 60));

        return now()->lessThanOrEqualTo($this->expires_at->copy()->addMinutes($windowMinutes));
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
