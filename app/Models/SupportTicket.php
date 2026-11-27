<?php

namespace App\Models;

use App\Services\Cloudinary\MediaService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SupportTicket extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'store_id',
        'order_id',
        'ticket_number',
        'subject',
        'message',
        'attachments',
        'priority',
        'status',
        'customer_last_read_at',
        'staff_last_read_at',
        'customer_deleted_at',
        'staff_deleted_at',
        'blocked_by_user_id',
        'blocked_at',
    ];

    protected function casts(): array
    {
        return [
            'attachments' => 'array',
            'customer_last_read_at' => 'datetime',
            'staff_last_read_at' => 'datetime',
            'customer_deleted_at' => 'datetime',
            'staff_deleted_at' => 'datetime',
            'blocked_by_user_id' => 'integer',
            'blocked_at' => 'datetime',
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

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportTicketMessage::class, 'ticket_id');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(SupportTicketMessage::class, 'ticket_id')->latestOfMany();
    }

    public function isStaffViewer(User $viewer): bool
    {
        return (int) $this->user_id !== (int) $viewer->id;
    }

    public function isUnreadFor(User $viewer): bool
    {
        $isStaff = $this->isStaffViewer($viewer);
        $latest = $this->relationLoaded('latestMessage')
            ? $this->latestMessage
            : ($this->relationLoaded('messages') ? $this->messages->last() : $this->latestMessage()->first());

        if ($isStaff) {
            if ($latest) {
                if ($latest->is_admin_reply) {
                    return false;
                }
                return $this->staff_last_read_at === null || $latest->created_at->gt($this->staff_last_read_at);
            }

            return $this->staff_last_read_at === null || $this->created_at->gt($this->staff_last_read_at);
        }

        // Customer viewer: only unread when staff sent the latest reply
        if (! $latest || ! $latest->is_admin_reply) {
            return false;
        }

        return $this->customer_last_read_at === null || $latest->created_at->gt($this->customer_last_read_at);
    }

    public function attachViewerState(User $viewer): self
    {
        $this->setAttribute('is_unread', $this->isUnreadFor($viewer));
        $this->setAttribute('is_blocked', $this->blocked_by_user_id !== null);
        $this->setAttribute('blocked_by_me', $this->blocked_by_user_id !== null && (int) $this->blocked_by_user_id === (int) $viewer->id);

        $peerOnline = false;
        $peerLastActive = null;

        if ($this->isStaffViewer($viewer)) {
            $customer = $this->relationLoaded('user') ? $this->user : $this->user()->first(['id', 'last_active_at']);
            if ($customer) {
                $peerOnline = $customer->isOnline();
                $peerLastActive = $customer->last_active_at?->toISOString();
            }
        } elseif ($this->store_id !== null) {
            $store = $this->relationLoaded('store') ? $this->store : $this->store()->with('owner:id,last_active_at')->first(['id', 'user_id']);
            $owner = $store?->relationLoaded('owner')
                ? $store->owner
                : ($store?->user_id ? User::find($store->user_id, ['id', 'last_active_at']) : null);
            if ($owner) {
                $peerOnline = $owner->isOnline();
                $peerLastActive = $owner->last_active_at?->toISOString();
            }
        } else {
            // Platform support (Kova Support): active if any admin is currently online
            $latestAdminActive = User::whereHas('roles', fn ($q) => $q->whereIn('slug', ['admin', 'root_admin']))
                ->max('last_active_at');
            if ($latestAdminActive) {
                $parsed = \Illuminate\Support\Carbon::parse($latestAdminActive);
                $peerOnline = $parsed->gt(now()->subMinutes(2));
                $peerLastActive = $parsed->toISOString();
            }
        }

        $this->setAttribute('peer_is_online', $peerOnline);
        $this->setAttribute('peer_last_active_at', $peerLastActive);

        return $this;
    }

    public function markReadFor(User $viewer): void
    {
        $column = $this->isStaffViewer($viewer) ? 'staff_last_read_at' : 'customer_last_read_at';
        $this->timestamps = false;
        $this->forceFill([$column => now()])->save();
        $this->timestamps = true;

        self::markNotificationsReadForUser((int) $viewer->id, [$this->id]);
    }

    /**
     * Mark unread message notifications for specific ticket IDs as read for a user.
     *
     * @param  array<int, int>  $ticketIds
     */
    public static function markNotificationsReadForUser(int $userId, array $ticketIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $ticketIds)));
        if (empty($ids)) {
            return;
        }

        $unread = UserNotification::where('user_id', $userId)
            ->where('type', 'message')
            ->whereNull('read_at')
            ->get(['id', 'data']);

        $matchingIds = [];
        foreach ($unread as $notification) {
            $ticketId = isset($notification->data['ticket_id']) ? (int) $notification->data['ticket_id'] : null;
            if ($ticketId !== null && in_array($ticketId, $ids, true)) {
                $matchingIds[] = $notification->id;
            }
        }

        if (! empty($matchingIds)) {
            UserNotification::whereIn('id', $matchingIds)->update(['read_at' => now()]);
        }
    }

    /**
     * Delete all Cloudinary media attachments associated with this conversation before hard deletion.
     */
    public function cleanupAttachments(MediaService $mediaService): void
    {
        $urls = [];
        if (is_array($this->attachments)) {
            $urls = array_merge($urls, $this->attachments);
        }

        $messages = $this->messages()->get(['attachments', 'metadata']);
        foreach ($messages as $msg) {
            if (is_array($msg->attachments)) {
                $urls = array_merge($urls, $msg->attachments);
            }
            if (is_array($msg->metadata)) {
                if (! empty($msg->metadata['voice']['url'])) {
                    $urls[] = (string) $msg->metadata['voice']['url'];
                }
                if (! empty($msg->metadata['receipt']['image_url'])) {
                    $urls[] = (string) $msg->metadata['receipt']['image_url'];
                }
            }
        }

        $targets = array_map(
            static fn ($url) => ['url' => (string) $url],
            array_values(array_unique(array_filter($urls)))
        );

        if (! empty($targets)) {
            $mediaService->scheduleBulkDelete($targets);
        }
    }
}
