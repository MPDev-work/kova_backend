<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\UserNotification;
use App\Services\Cloudinary\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StoreTicketController extends Controller
{
    /**
     * List customer support messages addressed to this seller's store.
     */
    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $hasContent = function ($q) {
            $q->where('message', '!=', '')
                ->orWhereNotNull('attachments')
                ->orWhereHas('messages');
        };

        $baseQuery = SupportTicket::where('store_id', $store->id)
            ->whereNull('staff_deleted_at')
            ->where($hasContent);

        $stats = [
            'total' => (clone $baseQuery)->count(),
            'open' => (clone $baseQuery)->where('status', 'open')->count(),
            'in_progress' => (clone $baseQuery)->where('status', 'in_progress')->count(),
            'resolved' => (clone $baseQuery)->where('status', 'resolved')->count(),
            'closed' => (clone $baseQuery)->where('status', 'closed')->count(),
        ];

        $query = SupportTicket::where('store_id', $store->id)
            ->whereNull('staff_deleted_at')
            ->where($hasContent)
            ->with([
                'user:id,name,email,avatar,last_active_at',
                'store:id,user_id,name,slug,logo,is_verified',
                'order:id,order_number',
                'latestMessage',
            ])
            ->withCount('messages');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $cleanSearch = ltrim($search, '#');
            if ($search !== '') {
                $ticketPattern = stripos($cleanSearch, 'TCK-') === 0 ? "{$cleanSearch}%" : "%{$cleanSearch}%";
                $orderPattern = stripos($cleanSearch, 'ORD-') === 0 ? "{$cleanSearch}%" : "%{$cleanSearch}%";
                $query->where(function ($q) use ($search, $ticketPattern, $orderPattern) {
                    $q->where('ticket_number', 'like', $ticketPattern)
                        ->orWhere('subject', 'like', "%{$search}%")
                        ->orWhere('message', 'like', "%{$search}%")
                        ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                        ->orWhereHas('order', fn ($oq) => $oq->where('order_number', 'like', $orderPattern));
                });
            }
        }

        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);
        $tickets = $query->latest('updated_at')->paginate($perPage);
        $tickets->getCollection()->each(fn (SupportTicket $ticket) => $ticket->attachViewerState($request->user()));

        return $this->successResponse([
            'stats' => $stats,
            'tickets' => $tickets,
        ]);
    }

    /**
     * Find an existing conversation with an order's customer or create a new one so the seller can send a receipt or message.
     */
    public function startConversation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => ['required', 'integer'],
        ]);

        $user = $request->user();
        $store = $user->store;
        $order = Order::where('store_id', $store->id)
            ->children()
            ->with('parent:id,order_number')
            ->findOrFail($validated['order_id']);

        $customerUserId = (int) $order->user_id;
        if (! $customerUserId) {
            return $this->errorResponse('This order does not have a linked customer account.', null, 422);
        }

        $displayOrderNumber = $order->parent?->order_number
            ?? preg_replace('/-S\d+$/', '', (string) $order->order_number);

        $ticket = SupportTicket::where('user_id', $customerUserId)
            ->where('store_id', $store->id)
            ->latest('updated_at')
            ->first();

        if ($ticket) {
            $dirty = false;
            if ($ticket->staff_deleted_at !== null) {
                $ticket->staff_deleted_at = null;
                $dirty = true;
            }
            if ($ticket->customer_deleted_at !== null) {
                $ticket->customer_deleted_at = null;
                $dirty = true;
            }
            if ($ticket->order_id === null) {
                $ticket->order_id = $order->parent_id ?: $order->id;
                $dirty = true;
            }
            if ($dirty) {
                $ticket->save();
            }
        } else {
            $now = now();
            $ticket = SupportTicket::create([
                'user_id' => $customerUserId,
                'store_id' => $store->id,
                'order_id' => $order->parent_id ?: $order->id,
                'ticket_number' => 'TCK-'.date('Ymd').'-'.strtoupper(Str::random(4)),
                'subject' => "Order #{$displayOrderNumber}",
                'message' => '',
                'attachments' => null,
                'priority' => 'medium',
                'status' => 'open',
                'customer_last_read_at' => $now,
                'staff_last_read_at' => $now,
            ]);
        }

        $ticket->load([
            'user:id,name,email,avatar,last_active_at',
            'store:id,user_id,name,slug,logo,is_verified',
            'store.owner:id,last_active_at',
            'order:id,order_number',
            'latestMessage',
            'messages.user:id,name,avatar',
        ]);
        $ticket->attachViewerState($user);

        return $this->successResponse($ticket, 'Conversation ready.');
    }

    /**
     * View a single customer message thread for this store.
     */
    public function show(int $id, Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $ticket = SupportTicket::where('store_id', $store->id)
            ->with([
                'user:id,name,email,avatar,last_active_at',
                'store:id,user_id,name,slug,logo,is_verified',
                'order:id,order_number',
                'messages.user:id,name,avatar',
            ])
            ->findOrFail($id);

        $ticket->markReadFor($request->user());
        $ticket->attachViewerState($request->user());

        return $this->successResponse($ticket);
    }

    /**
     * Post a seller reply to a customer message thread.
     */
    public function reply(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['nullable', 'required_without_all:attachments,metadata', 'string', 'max:5000'],
            'attachments' => ['nullable', 'array', 'max:6'],
            'attachments.*' => ['string', 'url', 'max:1000'],
            'metadata' => ['nullable', 'array'],
        ]);

        $store = $request->user()->store;
        $ticket = SupportTicket::where('store_id', $store->id)->findOrFail($id);

        if ($ticket->blocked_by_user_id !== null) {
            return $this->errorResponse('This conversation is blocked.', 403);
        }

        $attachments = array_values(array_filter($validated['attachments'] ?? []));
        $messageText = trim((string) ($validated['message'] ?? ''));
        $metadata = ! empty($validated['metadata']) ? $validated['metadata'] : null;

        $msg = SupportTicketMessage::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'message' => $messageText,
            'attachments' => count($attachments) > 0 ? $attachments : null,
            'metadata' => $metadata,
            'is_admin_reply' => true,
        ]);

        if ($ticket->status === 'open') {
            $ticket->status = 'in_progress';
        }
        $ticket->staff_last_read_at = now();
        $ticket->staff_deleted_at = null;
        $ticket->customer_deleted_at = null;
        $ticket->touch();
        $ticket->save();

        if ($ticket->user_id !== $request->user()->id) {
            $hasVoice = is_array($metadata['voice'] ?? null) && ! empty($metadata['voice']['url']);
            $card = is_array($metadata['context_card'] ?? null) ? $metadata['context_card'] : null;
            $cardFallback = $card
                ? (! empty($card['order_number'])
                    ? "Order #{$card['order_number']}: ".($card['product_name'] ?? 'Order update')
                    : 'Product: '.($card['product_name'] ?? 'Product update'))
                : null;
            $preview = $messageText !== ''
                ? Str::limit($messageText, 120)
                : ($hasVoice
                    ? 'Sent a voice message'
                    : ($cardFallback
                        ? Str::limit($cardFallback, 120)
                        : (count($attachments) > 0
                            ? (count($attachments) === 1 ? 'Sent a photo' : 'Sent '.count($attachments).' photos')
                            : 'New message')));
            UserNotification::notifyUser(
                $ticket->user_id,
                'message',
                "New reply from {$store->name}",
                $preview,
                "/help/tickets/{$ticket->id}",
                $store->logo,
                [
                    'ticket_id' => $ticket->id,
                    'store_id' => $store->id,
                    'sender_name' => $store->name,
                ]
            );
        }

        $ticket->load([
            'user:id,name,email,avatar,last_active_at',
            'store:id,user_id,name,slug,logo,is_verified',
            'order:id,order_number',
            'messages.user:id,name,avatar',
        ]);
        $ticket->attachViewerState($request->user());

        return $this->createdResponse([
            'message' => $msg->load('user:id,name,avatar'),
            'ticket' => $ticket,
        ], 'Reply sent to customer.');
    }

    /**
     * Update ticket status (open, in_progress, resolved, closed).
     */
    public function updateStatus(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:open,in_progress,resolved,closed'],
        ]);

        $store = $request->user()->store;
        $ticket = SupportTicket::where('store_id', $store->id)->findOrFail($id);
        $ticket->update(['status' => $validated['status']]);

        $ticket->load([
            'user:id,name,email,avatar,last_active_at',
            'store:id,user_id,name,slug,logo,is_verified',
            'order:id,order_number',
            'messages.user:id,name,avatar',
        ]);
        $ticket->attachViewerState($request->user());

        return $this->successResponse($ticket, 'Conversation status updated.');
    }

    /**
     * Perform bulk chat management actions (mark_read, delete, block, unblock) on store conversations.
     */
    public function bulkAction(Request $request, MediaService $mediaService): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', 'in:mark_read,delete,block,unblock'],
            'ticket_ids' => ['required', 'array', 'min:1'],
            'ticket_ids.*' => ['integer'],
        ]);

        $user = $request->user();
        $store = $user->store;
        $tickets = SupportTicket::where('store_id', $store->id)
            ->whereIn('id', $validated['ticket_ids'])
            ->get();

        $action = $validated['action'];
        $affectedIds = [];

        foreach ($tickets as $ticket) {
            $affectedIds[] = $ticket->id;

            if ($action === 'mark_read') {
                $ticket->markReadFor($user);
            } elseif ($action === 'delete') {
                $ticket->timestamps = false;
                $ticket->staff_deleted_at = now();
                $ticket->staff_last_read_at = now();
                $ticket->save();
                $ticket->timestamps = true;

                if ($ticket->customer_deleted_at !== null && $ticket->staff_deleted_at !== null) {
                    $ticket->cleanupAttachments($mediaService);
                    $ticket->delete();
                }
            } elseif ($action === 'block') {
                $ticket->timestamps = false;
                $ticket->blocked_by_user_id = $user->id;
                $ticket->blocked_at = now();
                $ticket->save();
                $ticket->timestamps = true;
            } elseif ($action === 'unblock') {
                if ((int) $ticket->blocked_by_user_id === (int) $user->id) {
                    $ticket->timestamps = false;
                    $ticket->blocked_by_user_id = null;
                    $ticket->blocked_at = null;
                    $ticket->save();
                    $ticket->timestamps = true;
                }
            }
        }

        if ($action === 'delete' && ! empty($affectedIds)) {
            SupportTicket::markNotificationsReadForUser((int) $user->id, $affectedIds);
        }

        $message = match ($action) {
            'mark_read' => 'Selected conversations marked as read.',
            'delete' => 'Selected conversations deleted.',
            'block' => 'Selected conversations blocked.',
            'unblock' => 'Selected conversations unblocked.',
        };

        return $this->successResponse(['affected_ids' => $affectedIds], $message);
    }

    /**
     * Mark all store customer conversations and message notifications as read.
     */
    public function markAllRead(Request $request): JsonResponse
    {
        $user = $request->user();
        $store = $user->store;
        $now = now();

        SupportTicket::where('store_id', $store->id)
            ->whereNull('staff_deleted_at')
            ->update(['staff_last_read_at' => $now]);

        UserNotification::where('user_id', $user->id)
            ->where('type', 'message')
            ->whereNull('read_at')
            ->update(['read_at' => $now]);

        return $this->successResponse(null, 'All conversations marked as read.');
    }
}
