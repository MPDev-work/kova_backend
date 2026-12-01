<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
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
    }
};
