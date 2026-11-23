<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminUserController extends Controller
{
    /**
     * List users with role and status filtering.
     */
    public function index(Request $request): JsonResponse
    {
        $query = User::with(['roles', 'store']);

        if ($request->filled('role')) {
            $roleSlug = $request->input('role');
            $query->whereHas('roles', fn ($q) => $q->where('slug', $roleSlug));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $users = $query->latest()->paginate($request->input('per_page', 15));

        return $this->successResponse($users);
    }

    /**
     * View user details.
     */
    public function show(int $id): JsonResponse
    {
        $user = User::with(['roles', 'store', 'addresses', 'orders' => fn ($q) => $q->latest()->limit(5)])
            ->findOrFail($id);

        return $this->successResponse($user);
    }

    /**
     * Toggle user status (active / suspended).
     */
    public function toggleStatus(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['required', 'string', 'in:active,suspended'],
        ]);

        $user = User::findOrFail($id);

        if ($user->isAdmin()) {
            return $this->errorResponse('Cannot modify status of root administrator.', null, 403);
        }

        $oldStatus = $user->status;
        $user->status = $request->input('status');
        $user->save();

        if ($user->status === 'suspended') {
            $user->tokens()->delete(); // Revoke all active sessions
        }

        AuditLog::log('user_status_changed', User::class, $user->id, null, ['status' => $oldStatus], ['status' => $user->status], $request->user()->id);

        return $this->successResponse($user, "User status updated to {$user->status}.");
    }

    /**
     * Update user role (strict single primary role: admin > store_owner > customer).
     */
    public function updateRoles(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'exists:roles,slug'],
        ]);

        $user = User::findOrFail($id);
        $requested = collect($request->input('roles'))
            ->map(fn ($r) => strtolower(trim((string) $r)))
            ->unique()
            ->values();

        // Enforce single mutually exclusive primary workspace role
        if ($requested->contains('admin')) {
            $primarySlug = 'admin';
        } elseif ($requested->contains('store_owner')) {
            $primarySlug = 'store_owner';
        } else {
            $primarySlug = 'customer';
        }

        $roleIds = Role::where('slug', $primarySlug)->pluck('id');
        $user->roles()->sync($roleIds);

        return $this->successResponse($user->load('roles'), 'User role updated.');
    }
}
