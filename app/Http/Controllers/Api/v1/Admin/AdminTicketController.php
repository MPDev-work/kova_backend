<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\UserNotification;
use App\Services\Cloudinary\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminTicketController extends Controller
{
    /**
     * List platform support tickets addressed to Kova Support (strictly excluding private customer-seller chats).
     */
    public function index(Request $request): JsonResponse
    {
        $hasContent = function ($q) {
            $q->where('message', '!=', '')
                ->orWhereNotNull('attachments')
                ->orWhereHas('messages');
        };

        $baseQuery = SupportTicket::whereNull('store_id')
            ->whereNull('staff_deleted_at')
            ->where($hasContent);

        $stats = [
            'total' => (clone $baseQuery)->count(),
            'open' => (clone $baseQuery)->where('status', 'open')->count(),
            'in_progress' => (clone $baseQuery)->where('status', 'in_progress')->count(),
            'resolved' => (clone $baseQuery)->where('status', 'resolved')->count(),
            'closed' => (clone $baseQuery)->where('status', 'closed')->count(),
            'platform_count' => (clone $baseQuery)->count(),
            'store_count' => 0,
        ];

        $query = SupportTicket::whereNull('store_id')
            ->whereNull('staff_deleted_at')
            ->where($hasContent)
            ->with([
                'user:id,name,email,avatar,last_active_at',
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
     * Show single platform support ticket thread for Root Admin.
     */
    public function show(int $id, Request $request): JsonResponse
    {
        $ticket = SupportTicket::whereNull('store_id')
            ->with([
                'user:id,name,email,avatar,last_active_at',
                'order:id,order_number',
                'messages.user:id,name,avatar',
            ])
            ->findOrFail($id);

        $ticket->markReadFor($request->user());
        $ticket->attachViewerState($request->user());

        return $this->successResponse($ticket);
    }

    /**
     * Reply to a customer platform support ticket as Root Admin.
     */
    public function reply(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['nullable', 'required_without_all:attachments,metadata', 'string', 'max:5000'],
            'attachments' => ['nullable', 'array', 'max:6'],
            'attachments.*' => ['string', 'url', 'max:1000'],
            'metadata' => ['nullable', 'array'],
        ]);

        $ticket = SupportTicket::whereNull('store_id')->findOrFail($id);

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
                'New reply from Kova Support',
                $preview,
                "/help/tickets/{$ticket->id}",
                $request->user()->avatar,
                [
                    'ticket_id' => $ticket->id,
                    'sender_name' => 'Kova Support',
                ]
            );
        }

        $ticket->load([
            'user:id,name,email,avatar,last_active_at',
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
     * Update platform ticket status (open, in_progress, resolved, closed).
     */
    public function updateStatus(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:open,in_progress,resolved,closed'],
        ]);

        $ticket = SupportTicket::whereNull('store_id')->findOrFail($id);
        $ticket->update(['status' => $validated['status']]);

        $ticket->load([
            'user:id,name,email,avatar,last_active_at',
            'order:id,order_number',
            'messages.user:id,name,avatar',
        ]);
        $ticket->attachViewerState($request->user());

        return $this->successResponse($ticket, 'Ticket status updated.');
    }

    /**
     * Perform bulk chat management actions (mark_read, delete, block, unblock) on platform support tickets.
     */
    public function bulkAction(Request $request, MediaService $mediaService): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', 'in:mark_read,delete,block,unblock'],
            'ticket_ids' => ['required', 'array', 'min:1'],
            'ticket_ids.*' => ['integer'],
        ]);

        $user = $request->user();
        $tickets = SupportTicket::whereNull('store_id')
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
                $ticket->timestamps = false;
                $ticket->blocked_by_user_id = null;
                $ticket->blocked_at = null;
                $ticket->save();
                $ticket->timestamps = true;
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
     * Mark all platform support conversations and message notifications as read.
     */
    public function markAllRead(Request $request): JsonResponse
    {
        $user = $request->user();
        $now = now();

        SupportTicket::whereNull('store_id')
            ->whereNull('staff_deleted_at')
            ->update(['staff_last_read_at' => $now]);

        UserNotification::where('user_id', $user->id)
            ->where('type', 'message')
            ->whereNull('read_at')
            ->update(['read_at' => $now]);

        return $this->successResponse(null, 'All conversations marked as read.');
    }
}
