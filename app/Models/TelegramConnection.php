<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelegramConnection extends Model
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_SELLER = 'seller';

    protected $fillable = [
        'user_id',
        'chat_id',
        'telegram_user_id',
        'telegram_username',
        'telegram_first_name',
        'role_scope',
        'is_active',
        'connected_at',
        'disconnected_at',
        'last_notified_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'connected_at' => 'datetime',
            'disconnected_at' => 'datetime',
            'last_notified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function disconnect(): void
    {
        $this->forceFill([
            'is_active' => false,
            'disconnected_at' => now(),
        ])->save();
    }
}
