<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Review;
use App\Models\ShippingMethod;
use App\Models\Store;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Cloudinary\MediaService;
use App\Services\Notification\PhoneNumberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CustomerDashboardController extends Controller
{
    private function addressShippingMethodEagerLoad(): array
    {
        return [
            'shippingMethod' => fn ($q) => $q
                ->select('id', 'store_id', 'name', 'description', 'calculation_type', 'base_cost', 'cost_per_kg', 'free_shipping_threshold', 'estimated_delivery_days', 'is_active')
                ->with(['rates' => fn ($r) => $r->where('is_active', true)]),
        ];
    }

    public function addresses(Request $request): JsonResponse
    {
        $addresses = $request->user()
            ->addresses()
            ->with($this->addressShippingMethodEagerLoad())
            ->orderBy('is_default', 'desc')
            ->get();

        return $this->successResponse($addresses);
    }

    public function storeAddress(Request $request): JsonResponse
    {
        $phoneService = app(PhoneNumberService::class);
        $hasActiveMethods = ShippingMethod::where('is_active', true)->whereNull('store_id')->exists();

        $validated = $request->validate([
            'type' => ['nullable', 'string', 'in:shipping,billing,both'],
            'full_name' => ['required', 'string', 'max:100'],
            'phone' => [
                'required',
                'string',
                'max:20',
                function (string $attribute, mixed $value, \Closure $fail) use ($phoneService): void {
                    if ($phoneService->normalize((string) $value) === null) {
                        $fail('Please enter a valid phone number (e.g. 012 345 678 or +855 12 345 678).');
                    }
                },
            ],
            'address_line_1' => ['required', 'string', 'min:3', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'province' => ['required', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'commune' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'shipping_method_id' => [
                $hasActiveMethods ? 'required' : 'nullable',
                'integer',
                Rule::exists('shipping_methods', 'id')->where(fn ($q) => $q->where('is_active', true)),
            ],
            'is_default' => ['nullable', 'boolean'],
        ]);

        $validated['phone'] = trim((string) $validated['phone']);

        $user = $request->user();

        if (! empty($validated['is_default'])) {
            $user->addresses()->update(['is_default' => false]);
        }

        $address = $user->addresses()->create($validated);
        $address->load($this->addressShippingMethodEagerLoad());

        return $this->createdResponse($address, 'Address saved successfully.');
    }

    public function updateAddress(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $address = $user->addresses()->findOrFail($id);
        $phoneService = app(PhoneNumberService::class);
        $hasActiveMethods = ShippingMethod::where('is_active', true)->whereNull('store_id')->exists();

        $validated = $request->validate([
            'type' => ['nullable', 'string', 'in:shipping,billing,both'],
            'full_name' => ['required', 'string', 'max:100'],
            'phone' => [
                'required',
                'string',
                'max:20',
                function (string $attribute, mixed $value, \Closure $fail) use ($phoneService): void {
                    if ($phoneService->normalize((string) $value) === null) {
                        $fail('Please enter a valid phone number (e.g. 012 345 678 or +855 12 345 678).');
                    }
                },
            ],
            'address_line_1' => ['required', 'string', 'min:3', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'province' => ['required', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'commune' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'shipping_method_id' => [
                $hasActiveMethods ? 'required' : 'nullable',
                'integer',
                Rule::exists('shipping_methods', 'id')->where(fn ($q) => $q->where('is_active', true)),
            ],
            'is_default' => ['nullable', 'boolean'],
        ]);

        $validated['phone'] = trim((string) $validated['phone']);

        if (! empty($validated['is_default'])) {
            $user->addresses()->where('id', '!=', $address->id)->update(['is_default' => false]);
        }

        $address->update($validated);

        return $this->successResponse(
            $address->fresh()->load($this->addressShippingMethodEagerLoad()),
            'Address updated successfully.'
        );
    }

    public function setDefaultAddress(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $address = $user->addresses()->findOrFail($id);

        $user->addresses()->update(['is_default' => false]);
        $address->update(['is_default' => true]);

        return $this->successResponse(
            $address->fresh()->load($this->addressShippingMethodEagerLoad()),
            'Default address updated.'
        );
    }

    public function deleteAddress(int $id, Request $request): JsonResponse
    {
        $address = $request->user()->addresses()->findOrFail($id);
        $address->delete();

        return $this->successResponse(null, 'Address deleted.');
    }

    public function reviews(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->input('per_page', 10), 1), 100);
        $reviews = Review::where('user_id', $request->user()->id)
            ->with(['product.primaryImage', 'images'])
            ->latest()
            ->paginate($perPage);

        return $this->successResponse($reviews);
    }

    public function tickets(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $storeId = $user->store?->id;

        $query = SupportTicket::with([
            'user:id,name,email,avatar,last_active_at',
            'store:id,user_id,name,slug,logo,is_verified',
            'store.owner:id,last_active_at',
            'order:id,order_number',
            'latestMessage',
        ])->withCount('messages');

        $query->where(function ($q) use ($user, $isAdmin, $storeId) {
            $q->where(function ($own) use ($user) {
                $own->where('user_id', $user->id)
                    ->whereNull('customer_deleted_at');
            });
            if ($storeId) {
                $q->orWhere(function ($storeQ) use ($storeId, $user) {
                    $storeQ->where('store_id', $storeId)
                        ->where('user_id', '!=', $user->id)
                        ->whereNull('staff_deleted_at');
                });
            }
            if ($isAdmin) {
                $q->orWhere(function ($adminQ) use ($user) {
                    $adminQ->whereNull('store_id')
                        ->where('user_id', '!=', $user->id)
                        ->whereNull('staff_deleted_at');
                });
            }
        });

        $perPage = min(max((int) $request->input('per_page', 30), 1), 100);
        $tickets = $query->latest('updated_at')
            ->paginate($perPage);

        SupportTicket::attachViewerStateForCollection($tickets->getCollection(), $user);

        return $this->successResponse($tickets);
    }

    public function createTicket(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'required_without:attachments', 'string', 'max:5000'],
            'attachments' => ['nullable', 'array', 'max:6'],
            'attachments.*' => ['string', 'url:http,https', 'max:1000'],
            'metadata' => $this->metadataValidationRules(),
            'priority' => ['nullable', 'string', 'in:low,medium,high'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
        ]);

        $user = $request->user();
        $store = ! empty($validated['store_id']) ? Store::find($validated['store_id']) : null;

        $ownedOrder = null;
        if (! empty($validated['order_id'])) {
            $ownedOrder = Order::where('id', $validated['order_id'])
                ->where('user_id', $user->id)
                ->first();
        }

        $subject = trim((string) ($validated['subject'] ?? ''));
        if ($subject === '') {
            $subject = $ownedOrder
                ? "Order #{$ownedOrder->order_number}"
                : ($store ? "Message to {$store->name}" : 'Support message');
        }

        $attachments = array_values(array_filter($validated['attachments'] ?? []));
        $messageText = trim((string) ($validated['message'] ?? ''));

        $ticket = SupportTicket::create([
            'user_id' => $user->id,
            'store_id' => $store?->id,
            'order_id' => $ownedOrder?->id,
            'ticket_number' => 'TCK-'.date('Ymd').'-'.strtoupper(Str::random(4)),
            'subject' => $subject,
            'message' => $messageText,
            'attachments' => count($attachments) > 0 ? $attachments : null,
            'priority' => $validated['priority'] ?? 'medium',
            'status' => 'open',
        ]);

        $ticket->load([
            'user:id,name,email,avatar',
            'store:id,name,slug,logo,is_verified',
            'order:id,order_number',
        ]);

        $preview = $messageText !== ''
            ? Str::limit($messageText, 120)
            : (count($attachments) === 1 ? 'Sent a photo' : 'Sent '.count($attachments).' photos');
        $actionUrl = "/help/tickets/{$ticket->id}";

        if ($store && $store->user_id && $store->user_id !== $user->id) {
            UserNotification::notifyUser(
                $store->user_id,
                'message',
                "New message from {$user->name}",
                $preview,
                $actionUrl,
                $user->avatar,
                [
                    'ticket_id' => $ticket->id,
                    'store_id' => $store->id,
                    'order_number' => $ownedOrder?->order_number,
                    'sender_name' => $user->name,
                ]
            );
        } else {
            $adminIds = User::whereHas('roles', fn ($q) => $q->whereIn('slug', ['admin', 'root_admin']))
                ->where('id', '!=', $user->id)
                ->pluck('id');
            foreach ($adminIds as $adminId) {
                UserNotification::notifyUser(
                    (int) $adminId,
                    'message',
                    "New support message from {$user->name}",
                    $preview,
                    $actionUrl,
                    $user->avatar,
                    [
                        'ticket_id' => $ticket->id,
                        'order_number' => $ownedOrder?->order_number,
                        'sender_name' => $user->name,
                    ]
                );
            }
        }

        return $this->createdResponse($ticket, 'Message sent successfully.');
    }

    public function startConversation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
        ]);

        $user = $request->user();
        $store = ! empty($validated['store_id']) ? Store::find($validated['store_id']) : null;

        $ownedOrder = null;
        if (! empty($validated['order_id'])) {
            $ownedOrder = Order::where('id', $validated['order_id'])
                ->where('user_id', $user->id)
                ->first();
        }

        $query = SupportTicket::where('user_id', $user->id);
        if ($store) {
            $query->where('store_id', $store->id);
        } else {
            $query->whereNull('store_id');
        }

        $ticket = $query->latest('updated_at')->first();

        if ($ticket) {
            $dirty = false;
            if ($ticket->customer_deleted_at !== null) {
                $ticket->customer_deleted_at = null;
                $dirty = true;
            }
            if ($ownedOrder && $ticket->order_id === null) {
                $ticket->order_id = $ownedOrder->id;
                $dirty = true;
            }
            if ($dirty) {
                $ticket->save();
            }
        } else {
            $now = now();
            $ticket = SupportTicket::create([
                'user_id' => $user->id,
                'store_id' => $store?->id,
                'order_id' => $ownedOrder?->id,
                'ticket_number' => 'TCK-'.date('Ymd').'-'.strtoupper(Str::random(4)),
                'subject' => $ownedOrder
                    ? "Order #{$ownedOrder->order_number}"
                    : ($store ? "Message to {$store->name}" : 'Kova Support'),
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

    public function showTicket(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $storeId = $user->store?->id;

        $query = SupportTicket::with([
            'user:id,name,email,avatar,last_active_at',
            'store:id,user_id,name,slug,logo,is_verified',
            'store.owner:id,last_active_at',
            'order:id,order_number',
            'messages.user:id,name,avatar',
        ]);

        $query->where(function ($q) use ($user, $isAdmin, $storeId) {
            $q->where('user_id', $user->id);
            if ($storeId) {
                $q->orWhere('store_id', $storeId);
            }
            if ($isAdmin) {
                $q->orWhereNull('store_id');
            }
        });

        $ticket = $query->findOrFail($id);
        $ticket->markReadFor($user);
        $ticket->attachViewerState($user);

        return $this->successResponse($ticket);
    }

    public function replyTicket(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['nullable', 'required_without_all:attachments,metadata', 'string', 'max:5000'],
            'attachments' => ['nullable', 'array', 'max:6'],
            'attachments.*' => ['string', 'url:http,https', 'max:1000'],
            'metadata' => $this->metadataValidationRules(),
        ]);

        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $storeId = $user->store?->id;

        $query = SupportTicket::with(['store:id,user_id,name,logo', 'user:id,name,avatar', 'order:id,order_number']);
        $query->where(function ($q) use ($user, $isAdmin, $storeId) {
            $q->where('user_id', $user->id);
            if ($storeId) {
                $q->orWhere('store_id', $storeId);
            }
            if ($isAdmin) {
                $q->orWhereNull('store_id');
            }
        });

        $ticket = $query->findOrFail($id);

        if ($ticket->blocked_by_user_id !== null) {
            return $this->errorResponse('This conversation is blocked.', null, 403);
        }

        $isStaffReply = $ticket->user_id !== $user->id;
        $attachments = array_values(array_filter($validated['attachments'] ?? []));
        $messageText = trim((string) ($validated['message'] ?? ''));
        $metadata = ! empty($validated['metadata']) ? $validated['metadata'] : null;

        $msg = SupportTicketMessage::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'message' => $messageText,
            'attachments' => count($attachments) > 0 ? $attachments : null,
            'metadata' => $metadata,
            'is_admin_reply' => $isStaffReply,
        ]);

        $ticket->status = $isStaffReply ? 'in_progress' : 'open';
        if ($isStaffReply) {
            $ticket->staff_last_read_at = now();
            $ticket->staff_deleted_at = null;
            $ticket->customer_deleted_at = null;
        } else {
            $ticket->customer_last_read_at = now();
            $ticket->customer_deleted_at = null;
            $ticket->staff_deleted_at = null;
        }
        $ticket->touch();
        $ticket->save();

        $card = is_array($metadata['context_card'] ?? null) ? $metadata['context_card'] : null;
        $hasVoice = is_array($metadata['voice'] ?? null) && ! empty($metadata['voice']['url']);
        $cardFallback = $card
            ? (! empty($card['order_number'])
                ? "Order #{$card['order_number']}: ".($card['product_name'] ?? 'Order inquiry')
                : 'Product: '.($card['product_name'] ?? 'Product inquiry'))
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
        $actionUrl = "/help/tickets/{$ticket->id}";

        if ($isStaffReply) {
            $senderLabel = ($storeId && $ticket->store_id === $storeId && $ticket->store)
                ? $ticket->store->name
                : 'Kova Support';
            $senderAvatar = ($storeId && $ticket->store_id === $storeId && $ticket->store)
                ? $ticket->store->logo
                : $user->avatar;

            UserNotification::notifyUser(
                $ticket->user_id,
                'message',
                "New reply from {$senderLabel}",
                $preview,
                $actionUrl,
                $senderAvatar,
                [
                    'ticket_id' => $ticket->id,
                    'store_id' => $ticket->store_id,
                    'sender_name' => $senderLabel,
                ]
            );
        } else {
            if ($ticket->store && $ticket->store->user_id && $ticket->store->user_id !== $user->id) {
                UserNotification::notifyUser(
                    $ticket->store->user_id,
                    'message',
                    "New reply from {$user->name}",
                    $preview,
                    $actionUrl,
                    $user->avatar,
                    [
                        'ticket_id' => $ticket->id,
                        'store_id' => $ticket->store_id,
                        'sender_name' => $user->name,
                    ]
                );
            } else {
                $adminIds = User::whereHas('roles', fn ($q) => $q->whereIn('slug', ['admin', 'root_admin']))
                    ->where('id', '!=', $user->id)
                    ->pluck('id');
                foreach ($adminIds as $adminId) {
                    UserNotification::notifyUser(
                        (int) $adminId,
                        'message',
                        "New reply from {$user->name}",
                        $preview,
                        $actionUrl,
                        $user->avatar,
                        [
                            'ticket_id' => $ticket->id,
                            'sender_name' => $user->name,
                        ]
                    );
                }
            }
        }

        return $this->createdResponse($msg->load('user:id,name,avatar'), 'Reply sent.');
    }

    public function bulkTicketAction(Request $request, MediaService $mediaService): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', 'in:mark_read,delete,block,unblock'],
            'ticket_ids' => ['required', 'array', 'min:1', 'max:100'],
            'ticket_ids.*' => ['integer'],
        ]);

        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $storeId = $user->store?->id;

        $tickets = SupportTicket::whereIn('id', $validated['ticket_ids'])
            ->where(function ($q) use ($user, $isAdmin, $storeId) {
                $q->where('user_id', $user->id);
                if ($storeId) {
                    $q->orWhere('store_id', $storeId);
                }
                if ($isAdmin) {
                    $q->orWhereNull('store_id');
                }
            })
            ->get();

        $action = $validated['action'];
        $affectedIds = [];

        foreach ($tickets as $ticket) {
            $isStaff = $ticket->isStaffViewer($user);
            $affectedIds[] = $ticket->id;

            if ($action === 'mark_read') {
                $ticket->markReadFor($user);
            } elseif ($action === 'delete') {
                $ticket->timestamps = false;
                if ($isStaff) {
                    $ticket->staff_deleted_at = now();
                    $ticket->staff_last_read_at = now();
                } else {
                    $ticket->customer_deleted_at = now();
                    $ticket->customer_last_read_at = now();
                }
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
                if ((int) $ticket->blocked_by_user_id === (int) $user->id || $isAdmin) {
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

    public function markAllTicketsRead(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $storeId = $user->store?->id;
        $now = now();

        SupportTicket::where('user_id', $user->id)
            ->whereNull('customer_deleted_at')
            ->update(['customer_last_read_at' => $now]);

        if ($storeId) {
            SupportTicket::where('store_id', $storeId)
                ->where('user_id', '!=', $user->id)
                ->whereNull('staff_deleted_at')
                ->update(['staff_last_read_at' => $now]);
        }

        if ($isAdmin) {
            SupportTicket::whereNull('store_id')
                ->where('user_id', '!=', $user->id)
                ->whereNull('staff_deleted_at')
                ->update(['staff_last_read_at' => $now]);
        }

        UserNotification::where('user_id', $user->id)
            ->where('type', 'message')
            ->whereNull('read_at')
            ->update(['read_at' => $now]);

        return $this->successResponse(null, 'All conversations marked as read.');
    }

    /**
     * @return array<int, mixed>
     */
    private function metadataValidationRules(): array
    {
        return [
            'nullable',
            'array',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_array($value)) {
                    return;
                }
                $encoded = json_encode($value);
                if ($encoded === false || strlen($encoded) > 16384) {
                    $fail('The metadata payload must not exceed 16 KB.');
                }
            },
        ];
    }
}
