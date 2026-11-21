<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StoreApplicationController extends Controller
{
    public function __construct(
        protected TelegramNotificationService $notificationService
    ) {}

    public function myApplication(Request $request): JsonResponse
    {
        $application = $request->user()->storeApplication;

        return $this->successResponse($application);
    }

    public function apply(Request $request): JsonResponse
    {
        $user = $request->user();

        // Check if user already has an active or suspended store or pending application
        if ($user->store && $user->store->isApproved()) {
            return $this->errorResponse('You already own an active store.', null, 422);
        }

        if ($user->store && $user->store->status === 'suspended') {
            return $this->errorResponse('Your store is currently suspended. Please contact support.', null, 403);
        }

        $pending = StoreApplication::where('user_id', $user->id)
            ->where('status', 'pending')
            ->first();

        if ($pending) {
            return $this->errorResponse('You already have a pending store application under review.', $pending, 422);
        }

        $validated = $request->validate([
            'store_name' => ['required', 'string', 'max:255'],
            'store_description' => ['nullable', 'string', 'max:1000'],
            'store_address' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20'],
            'email' => ['required', 'email', 'max:255'],
            'business_registration_number' => ['nullable', 'string', 'max:100'],
            'tax_id' => ['nullable', 'string', 'max:100'],
            'documents' => ['nullable', 'array'],
        ]);

        $application = StoreApplication::create([
            'user_id' => $user->id,
            'store_name' => $validated['store_name'],
            'store_description' => $validated['store_description'] ?? null,
            'store_address' => $validated['store_address'],
            'phone' => $validated['phone'],
            'email' => $validated['email'],
            'business_registration_number' => $validated['business_registration_number'] ?? null,
            'tax_id' => $validated['tax_id'] ?? null,
            'documents' => $validated['documents'] ?? null,
            'status' => 'pending',
        ]);

        // Ensure a store record exists in pending status
        $store = Store::firstOrNew(['user_id' => $user->id]);
        $store->name = $validated['store_name'];
        if (empty($store->slug)) {
            $store->slug = Str::slug($validated['store_name']).'-'.Str::random(4);
        }
        $store->description = $validated['store_description'] ?? null;
        $store->address = $validated['store_address'];
        $store->phone = $validated['phone'];
        $store->email = $validated['email'];
        $store->status = 'pending';
        $store->save();

        // Attach store_owner role to user if not already attached
        $storeOwnerRole = Role::where('slug', 'store_owner')->first();
        if ($storeOwnerRole) {
            $user->roles()->syncWithoutDetaching([$storeOwnerRole->id]);
        }

        $this->notificationService->notifyAdminNewStoreApplication($application);
        AuditLog::log('store_application_submitted', StoreApplication::class, $application->id, $store->id, null, null, $user->id);

        return $this->createdResponse($application, 'Store application submitted successfully. It is now pending review.');
    }
}
