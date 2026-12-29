<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    public const DEFAULT_NOTIFICATION_PREFERENCES = [
        'order_updates' => true,
        'payment_receipts' => true,
        'chat_messages' => true,
        'store_promotions' => true,
        'wishlist_price_drops' => true,
        'live_toast_alerts' => true,
    ];

    public const DEFAULT_PRIVACY_PREFERENCES = [
        'personalized_recs' => true,
        'share_reviews_publicly' => true,
        'browsing_history' => true,
    ];

    protected $attributes = [
        'status' => 'active',
    ];

    protected $fillable = [
        'name',
        'email',
        'phone',
        'phone_e164',
        'password',
        'google_id',
        'facebook_id',
        'avatar',
        'status',
        'deactivated_at',
        'deletion_scheduled_at',
        'email_verified_at',
        'phone_verified_at',
        'last_active_at',
        'notification_preferences',
        'privacy_preferences',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_active_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'deletion_scheduled_at' => 'datetime',
            'notification_preferences' => 'array',
            'privacy_preferences' => 'array',
            'password' => 'hashed',
        ];
    }

    /**
     * @return array<string, bool>
     */
    public function resolvedNotificationPreferences(): array
    {
        $stored = is_array($this->notification_preferences) ? $this->notification_preferences : [];
        $resolved = [];
        foreach (self::DEFAULT_NOTIFICATION_PREFERENCES as $key => $default) {
            $resolved[$key] = array_key_exists($key, $stored) ? (bool) $stored[$key] : $default;
        }

        return $resolved;
    }

    /**
     * @return array<string, bool>
     */
    public function resolvedPrivacyPreferences(): array
    {
        $stored = is_array($this->privacy_preferences) ? $this->privacy_preferences : [];
        $resolved = [];
        foreach (self::DEFAULT_PRIVACY_PREFERENCES as $key => $default) {
            $resolved[$key] = array_key_exists($key, $stored) ? (bool) $stored[$key] : $default;
        }

        return $resolved;
    }

    public function allowsNotification(string $key): bool
    {
        return $this->resolvedNotificationPreferences()[$key] ?? true;
    }

    public function allowsPublicReviewName(): bool
    {
        return $this->resolvedPrivacyPreferences()['share_reviews_publicly'] ?? true;
    }

    public function isOnline(): bool
    {
        return $this->last_active_at !== null && $this->last_active_at->gt(now()->subMinutes(2));
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')->withTimestamps();
    }

    public function hasRole(string|array $roles): bool
    {
        $roleList = is_array($roles) ? $roles : [$roles];

        return $this->roles->pluck('slug')->intersect($roleList)->isNotEmpty();
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        $this->loadMissing('roles.permissions');

        return $this->roles
            ->flatMap(fn ($role) => $role->permissions)
            ->pluck('slug')
            ->contains($permission);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(['admin', 'root_admin']);
    }

    public function isStoreOwner(): bool
    {
        return $this->hasRole('store_owner');
    }

    public function isCustomer(): bool
    {
        return $this->hasRole('customer');
    }

    public function store(): HasOne
    {
        return $this->hasOne(Store::class);
    }

    public function followedStores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'store_followers')->withTimestamps();
    }

    public function storeApplications(): HasMany
    {
        return $this->hasMany(StoreApplication::class);
    }

    public function storeApplication(): HasOne
    {
        return $this->hasOne(StoreApplication::class)->latestOfMany();
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }

    public function wishlist(): HasOne
    {
        return $this->hasOne(Wishlist::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    public function telegramConnection(): HasOne
    {
        return $this->hasOne(TelegramConnection::class);
    }

    public function canUseTelegramBot(): bool
    {
        if ($this->isAdmin() || $this->isStoreOwner()) {
            return true;
        }

        if ($this->store()->where('status', 'approved')->exists()) {
            return true;
        }

        return false;
    }
}
