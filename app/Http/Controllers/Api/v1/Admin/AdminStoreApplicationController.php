<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Store;
use App\Models\StoreApplication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminStoreApplicationController extends Controller
{
    /**
     * List store applications with status filtering.
     */
    public function index(Request $request): JsonResponse
    {
        $query = StoreApplication::with(['user', 'reviewer']);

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

        DB::transaction(function () use ($application, $admin) {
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
            $store->status = 'approved';
            $store->is_verified = true;
            $store->address = $application->store_address;
            $store->phone = $application->phone;
            $store->email = $application->email;
            $store->save();

            // Grant store_owner role
            $role = Role::where('slug', 'store_owner')->first();
            if ($role) {
                $application->user->roles()->syncWithoutDetaching([$role->id]);
            }

            AuditLog::log('store_application_approved', StoreApplication::class, $application->id, $store->id, null, ['status' => 'approved'], $admin->id);
        });

        return $this->successResponse($application->fresh(), 'Store application approved. Store is now active.');
    }

    /**
     * Reject store application.
     */
    public function reject(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'rejection_reason' => ['required', 'string', 'max:1000'],
        ]);

        $application = StoreApplication::findOrFail($id);

        if ($application->status === 'approved') {
            return $this->errorResponse('Cannot reject an already approved store application.', null, 422);
        }

        $admin = $request->user();

        DB::transaction(function () use ($application, $request, $admin) {
            $application->update([
                'status' => 'rejected',
                'rejection_reason' => $request->input('rejection_reason'),
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);

            Store::where('user_id', $application->user_id)->update(['status' => 'rejected']);

            AuditLog::log('store_application_rejected', StoreApplication::class, $application->id, null, null, ['reason' => $request->input('rejection_reason')], $admin->id);
        });

        return $this->successResponse($application->fresh(), 'Store application has been rejected.');
    }
}
