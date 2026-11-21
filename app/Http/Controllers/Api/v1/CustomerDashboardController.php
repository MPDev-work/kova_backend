<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Models\Review;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CustomerDashboardController extends Controller
{
    /**
     * List customer saved addresses.
     */
    public function addresses(Request $request): JsonResponse
    {
        $addresses = $request->user()->addresses()->orderBy('is_default', 'desc')->get();

        return $this->successResponse($addresses);
    }

    /**
     * Add new address.
     */
    public function storeAddress(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', 'string', 'in:shipping,billing,both'],
            'full_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20'],
            'address_line_1' => ['required', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'province' => ['required', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'commune' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        $user = $request->user();

        if (! empty($validated['is_default'])) {
            $user->addresses()->update(['is_default' => false]);
        }

        $address = $user->addresses()->create($validated);

        return $this->createdResponse($address, 'Address saved successfully.');
    }

    /**
     * Update an existing address.
     */
    public function updateAddress(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $address = $user->addresses()->findOrFail($id);

        $validated = $request->validate([
            'type' => ['nullable', 'string', 'in:shipping,billing,both'],
            'full_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20'],
            'address_line_1' => ['required', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'province' => ['required', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'commune' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        if (! empty($validated['is_default'])) {
            $user->addresses()->where('id', '!=', $address->id)->update(['is_default' => false]);
        }

        $address->update($validated);

        return $this->successResponse($address->fresh(), 'Address updated successfully.');
    }

    /**
     * Set an address as default.
     */
    public function setDefaultAddress(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $address = $user->addresses()->findOrFail($id);

        $user->addresses()->update(['is_default' => false]);
        $address->update(['is_default' => true]);

        return $this->successResponse($address->fresh(), 'Default address updated.');
    }

    /**
     * Delete an address.
     */
    public function deleteAddress(int $id, Request $request): JsonResponse
    {
        $address = $request->user()->addresses()->findOrFail($id);
        $address->delete();

        return $this->successResponse(null, 'Address deleted.');
    }

    /**
     * Customer reviews history.
     */
    public function reviews(Request $request): JsonResponse
    {
        $reviews = Review::where('user_id', $request->user()->id)
            ->with(['product.primaryImage', 'images'])
            ->latest()
            ->paginate($request->input('per_page', 10));

        return $this->successResponse($reviews);
    }

    /**
     * Customer support tickets list.
     */
    public function tickets(Request $request): JsonResponse
    {
        $tickets = SupportTicket::where('user_id', $request->user()->id)
            ->latest()
            ->paginate($request->input('per_page', 10));

        return $this->successResponse($tickets);
    }

    /**
     * Create a support ticket.
     */
    public function createTicket(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
            'priority' => ['nullable', 'string', 'in:low,medium,high'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
        ]);

        $user = $request->user();
        $ticket = SupportTicket::create([
            'user_id' => $user->id,
            'store_id' => $validated['store_id'] ?? null,
            'ticket_number' => 'TCK-'.date('Ymd').'-'.strtoupper(Str::random(4)),
            'subject' => $validated['subject'],
            'message' => $validated['message'],
            'priority' => $validated['priority'] ?? 'medium',
            'status' => 'open',
        ]);

        return $this->createdResponse($ticket, 'Support ticket created.');
    }

    /**
     * View support ticket with conversation thread.
     */
    public function showTicket(int $id, Request $request): JsonResponse
    {
        $ticket = SupportTicket::where('user_id', $request->user()->id)
            ->with(['messages.user:id,name,avatar'])
            ->findOrFail($id);

        return $this->successResponse($ticket);
    }

    /**
     * Reply to a support ticket.
     */
    public function replyTicket(int $id, Request $request): JsonResponse
    {
        $request->validate(['message' => ['required', 'string']]);

        $ticket = SupportTicket::where('user_id', $request->user()->id)->findOrFail($id);

        $msg = SupportTicketMessage::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'message' => $request->input('message'),
            'is_admin_reply' => false,
        ]);

        $ticket->update(['status' => 'open']);

        return $this->createdResponse($msg, 'Reply posted.');
    }
}
