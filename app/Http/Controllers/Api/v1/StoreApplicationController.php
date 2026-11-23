<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Mail\StoreApprovedWelcomeMail;
use App\Models\AuditLog;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\UserNotification;
use App\Services\Notification\TelegramNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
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
            'province' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'commune' => ['nullable', 'string', 'max:100'],
            'google_maps_url' => ['nullable', 'url', 'max:1000'],
            'phone' => ['required', 'string', 'max:20'],
            'email' => ['required', 'email', 'max:255'],
            'business_registration_number' => ['nullable', 'string', 'max:100'],
            'tax_id' => ['nullable', 'string', 'max:100'],
            'documents' => ['nullable', 'array'],
        ]);

        $autoApprove = (bool) PlatformSetting::get('auto_approve_stores', false);

        $application = StoreApplication::create([
            'user_id' => $user->id,
            'store_name' => $validated['store_name'],
            'store_description' => $validated['store_description'] ?? null,
            'store_address' => $validated['store_address'],
            'province' => $validated['province'] ?? null,
            'district' => $validated['district'] ?? null,
            'commune' => $validated['commune'] ?? null,
            'google_maps_url' => $validated['google_maps_url'] ?? null,
            'phone' => $validated['phone'],
            'email' => $validated['email'],
            'business_registration_number' => $validated['business_registration_number'] ?? null,
            'tax_id' => $validated['tax_id'] ?? null,
            'documents' => $validated['documents'] ?? null,
            'status' => $autoApprove ? 'approved' : 'pending',
            'reviewed_at' => $autoApprove ? now() : null,
        ]);

        // Ensure a store record exists; keep user as customer until approved!
        $store = Store::firstOrNew(['user_id' => $user->id]);
        $store->name = $validated['store_name'];
        if (empty($store->slug)) {
            $store->slug = Str::slug($validated['store_name']).'-'.Str::random(4);
        }
        $store->description = $validated['store_description'] ?? null;
        $store->address = $validated['store_address'];
        $store->province = $validated['province'] ?? null;
        $store->district = $validated['district'] ?? null;
        $store->commune = $validated['commune'] ?? null;
        $store->google_maps_url = $validated['google_maps_url'] ?? null;
        $store->phone = $validated['phone'];
        $store->email = $validated['email'];
        $store->status = $autoApprove ? 'approved' : 'pending';
        if (! $store->exists) {
            $store->is_verified = false;
        }
        $store->save();

        if ($autoApprove) {
            // Permanently switch customer role to store_owner (single role)
            $storeOwnerRole = Role::where('slug', 'store_owner')->first();
            if ($storeOwnerRole) {
                if (! $user->isAdmin()) {
                    $user->roles()->sync([$storeOwnerRole->id]);
                } else {
                    $customerRoleId = Role::where('slug', 'customer')->value('id');
                    if ($customerRoleId) {
                        $user->roles()->detach($customerRoleId);
                    }
                    $user->roles()->syncWithoutDetaching([$storeOwnerRole->id]);
                }
            }

            UserNotification::create([
                'user_id' => $user->id,
                'type' => 'store_approved',
                'title' => 'Welcome to Kova Seller Center!',
                'body' => "Your store \"{$store->name}\" has been approved. Visit your Seller Dashboard to start selling.",
                'action_url' => '/seller',
                'data' => ['store_id' => $store->id],
            ]);

            try {
                Mail::to($user->email)->send(new StoreApprovedWelcomeMail($user, $store));
            } catch (\Throwable $e) {
                Log::warning('Auto-approved store welcome email failed: '.$e->getMessage());
            }
        } else {
            // Keep applicant strictly as a customer until Root Admin approves
            $customerRole = Role::where('slug', 'customer')->first();
            if ($customerRole) {
                $user->roles()->syncWithoutDetaching([$customerRole->id]);
            }
        }

        $this->notificationService->notifyAdminNewStoreApplication($application);
        AuditLog::log('store_application_submitted', StoreApplication::class, $application->id, $store->id, null, null, $user->id);

        return $this->createdResponse(
            $application,
            $autoApprove
                ? 'Your store has been approved! Welcome to Kova Seller Center.'
                : 'Store application submitted successfully. You can continue shopping as a customer while we review it.'
        );
    }
}
