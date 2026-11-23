<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Permanently enforce a single primary role per user:
     * - Users with `admin` keep only `admin` (detach `store_owner` and `customer`)
     * - Users with `store_owner` keep only `store_owner` (detach `customer`)
     */
    public function up(): void
    {
        $roles = DB::table('roles')->pluck('id', 'slug');
        $adminRoleId = $roles['admin'] ?? null;
        $storeOwnerRoleId = $roles['store_owner'] ?? null;
        $customerRoleId = $roles['customer'] ?? null;

        if ($storeOwnerRoleId && $customerRoleId) {
            $sellerUserIds = DB::table('user_roles')
                ->where('role_id', $storeOwnerRoleId)
                ->pluck('user_id');

            if ($sellerUserIds->isNotEmpty()) {
                DB::table('user_roles')
                    ->whereIn('user_id', $sellerUserIds)
                    ->where('role_id', $customerRoleId)
                    ->delete();
            }
        }

        if ($adminRoleId) {
            $adminUserIds = DB::table('user_roles')
                ->where('role_id', $adminRoleId)
                ->pluck('user_id');

            if ($adminUserIds->isNotEmpty()) {
                DB::table('user_roles')
                    ->whereIn('user_id', $adminUserIds)
                    ->where('role_id', '!=', $adminRoleId)
                    ->delete();
            }
        }
    }

    public function down(): void
    {
        // Data cleanup migration; intentionally irreversible.
    }
};
