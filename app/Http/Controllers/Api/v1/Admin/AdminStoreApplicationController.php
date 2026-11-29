<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Mail\StoreApplicationRejectedMail;
use App\Mail\StoreApprovedWelcomeMail;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AdminStoreApplicationController extends Controller
{
    /**
     * List store applications with status filtering.
     */
    public function index(Request $request): JsonResponse
    {
        $query = StoreApplication::with(['user', 'reviewer'])
            ->where('status', '!=', 'rejected');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $applications = $query->latest()->paginate($request->input('per_page', 15));

        return $this->successResponse($applications);
    }

    /**
     * Show single store application details.
     */
    public function show(int $id): JsonResponse
    {
        $application = StoreApplication::with(['user', 'reviewer'])->findOrFail($id);

        return $this->successResponse($application);
    }

    /**
     * Approve store application.
     */
    public function approve(int $id, Request $request): JsonResponse
    {
        $application = StoreApplication::findOrFail($id);

        if ($application->status === 'approved') {
            return $this->errorResponse('This application has already been approved.', null, 422);
        }

        $admin = $request->user();

        $approvedStore = null;

        DB::transaction(function () use ($application, $admin, &$approvedStore) {
            $application->update([
                'status' => 'approved',
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);

            // Update or create active store
            $store = Store::firstOrNew(['user_id' => $application->user_id]);
            $store->name = $application->store_name;
            if (empty($store->slug)) {
                $store->slug = Str::slug($application->store_name).'-'.Str::random(4);
            }
            if ($application->store_description && empty($store->description)) {
                $store->description = $application->store_description;
            }
            $store->status = 'approved';
            // Keep verified badge separate from store approval so Root Admin grants verification explicitly
            if (! $store->exists) {
                $store->is_verified = false;
            }
            $store->address = $application->store_address;
            if ($application->province) {
                $store->province = $application->province;
            }
            if ($application->district) {
                $store->district = $application->district;
            }
            if ($application->commune) {
                $store->commune = $application->commune;
            }
            if ($application->google_maps_url) {
                $store->google_maps_url = $application->google_maps_url;
            }
            $store->phone = $application->phone;
            $store->email = $application->email;
            $store->save();
            $approvedStore = $store;

            // Permanently switch user account from customer to store_owner (single role)
            $storeOwnerRole = Role::where('slug', 'store_owner')->first();
            if ($storeOwnerRole) {
                $targetUser = $application->user;
                if ($targetUser && ! $targetUser->isAdmin()) {
                    $targetUser->roles()->sync([$storeOwnerRole->id]);
                } elseif ($targetUser) {
                    $customerRoleId = Role::where('slug', 'customer')->value('id');
                    if ($customerRoleId) {
                        $targetUser->roles()->detach($customerRoleId);
                    }
                    $targetUser->roles()->syncWithoutDetaching([$storeOwnerRole->id]);
                }
            }

            UserNotification::create([
                'user_id' => $application->user_id,
                'type' => 'store_approved',
                'title' => 'Welcome to Kova Seller Center!',
                'body' => "Your store \"{$store->name}\" has been approved. Visit your Seller Dashboard to start selling.",
                'action_url' => '/seller',
                'data' => [
                    'store_id' => $store->id,
                    'store_slug' => $store->slug,
                ],
            ]);

            AuditLog::log('store_application_approved', StoreApplication::class, $application->id, $store->id, null, ['status' => 'approved'], $admin->id);
        });

        // Send welcome email with "Visit Your Store" button
        $sellerUser = $application->user;
        if ($sellerUser && $approvedStore) {
            try {
                $mail = Mail::to($sellerUser->email);
                if (! empty($application->email) && strtolower($application->email) !== strtolower($sellerUser->email)) {
                    $mail->cc($application->email);
                }
                $mail->send(new StoreApprovedWelcomeMail($sellerUser, $approvedStore));
            } catch (\Throwable $e) {
                Log::warning('Store approval welcome email failed: '.$e->getMessage(), [
                    'application_id' => $application->id,
                    'user_id' => $sellerUser->id,
                ]);
            }
        }

        return $this->successResponse($application->fresh(), 'Store application approved. Welcome email sent and store is now active.');
    }

    /**
     * Reject store application: alert applicant via in-app notification & email,
     * and remove the rejected application & pending store records so no rejected records remain.
     */
    public function reject(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'rejection_reason' => ['required', 'string', 'max:1000'],
        ]);

        $application = StoreApplication::with('user')->findOrFail($id);

        if ($application->status === 'approved') {
            return $this->errorResponse('Cannot reject an already approved store application.', null, 422);
        }

        $admin = $request->user();
        $applicantUser = $application->user;
        $applicantUserId = (int) $application->user_id;
        $applicationId = (int) $application->id;
        $storeName = (string) $application->store_name;
        $applicationEmail = (string) $application->email;
        $reason = (string) $request->input('rejection_reason');

        DB::transaction(function () use ($application, $applicantUser, $applicantUserId, $applicationId, $storeName, $reason, $admin) {
            // Ensure rejected applicant remains a customer (not store_owner)
            if ($applicantUser) {
                $storeOwnerRole = Role::where('slug', 'store_owner')->first();
                if ($storeOwnerRole) {
                    $applicantUser->roles()->detach($storeOwnerRole->id);
                }
                $customerRole = Role::where('slug', 'customer')->first();
                if ($customerRole) {
                    $applicantUser->roles()->syncWithoutDetaching([$customerRole->id]);
                }
            }

            UserNotification::create([
                'user_id' => $applicantUserId,
                'type' => 'store_rejected',
                'title' => 'Store application update',
                'body' => "Your store application \"{$storeName}\" was not approved: {$reason}",
                'action_url' => '/become-a-seller',
                'data' => [
                    'store_name' => $storeName,
                    'rejection_reason' => $reason,
                ],
            ]);

            AuditLog::log(
                'store_application_rejected',
                StoreApplication::class,
                $applicationId,
                null,
                null,
                ['store_name' => $storeName, 'reason' => $reason],
                $admin->id
            );

            // Permanently remove any unapproved store record and the rejected application record
            Store::withTrashed()
                ->where('user_id', $applicantUserId)
                ->where('status', '!=', 'approved')
                ->forceDelete();

            $application->delete();
        });

        // Send rejection notification email to the applicant
        if ($applicantUser) {
            try {
                $mail = Mail::to($applicantUser->email);
                if ($applicationEmail !== '' && strtolower($applicationEmail) !== strtolower($applicantUser->email)) {
                    $mail->cc($applicationEmail);
                }
                $mail->send(new StoreApplicationRejectedMail($applicantUser, $storeName, $reason));
            } catch (\Throwable $e) {
                Log::warning('Store application rejection email failed: '.$e->getMessage(), [
                    'application_id' => $applicationId,
                    'user_id' => $applicantUser->id,
                ]);
            }
        }

        return $this->successResponse([
            'deleted' => true,
            'store_name' => $storeName,
        ], 'Store application rejected, records removed, and applicant notified.');
    }
}
