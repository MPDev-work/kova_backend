<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserNotification extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'type',
        'title',
        'body',
        'avatar_url',
        'action_url',
        'data',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public const TYPE_PREFERENCE_MAP = [
        'order' => 'order_updates',
        'payment' => 'payment_receipts',
        'message' => 'chat_messages',
        'promotion' => 'store_promotions',
        'price_drop' => 'wishlist_price_drops',
    ];

    public static function notifyUser(
        int $userId,
        string $type,
        string $title,
        ?string $body = null,
        ?string $actionUrl = null,
        ?string $avatarUrl = null,
        ?array $data = null,
        ?string $preferenceKey = null
    ): ?self {
        $resolvedPrefKey = $preferenceKey ?? (self::TYPE_PREFERENCE_MAP[$type] ?? null);
        if ($resolvedPrefKey !== null) {
            $recipient = User::select(['id', 'notification_preferences'])->find($userId);
            if ($recipient && ! $recipient->allowsNotification($resolvedPrefKey)) {
                return null;
            }
        }

        return self::create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'avatar_url' => $avatarUrl,
            'action_url' => $actionUrl,
            'data' => $data,
        ]);
    }
}
