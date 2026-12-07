<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $adminRole = Role::firstOrCreate(
            ['slug' => 'admin'],
            ['name' => 'Root Administrator', 'description' => 'Full marketplace access and administration.']
        );

        $storeOwnerRole = Role::firstOrCreate(
            ['slug' => 'store_owner'],
            ['name' => 'Store Owner', 'description' => 'Can manage own store, products, inventory, payments, and orders.']
        );

        $customerRole = Role::firstOrCreate(
            ['slug' => 'customer'],
            ['name' => 'Customer', 'description' => 'Can browse products, place orders, and submit reviews.']
        );

        $permissions = [
            ['slug' => 'manage-platform', 'name' => 'Manage Platform Settings', 'group' => 'admin'],
            ['slug' => 'manage-stores', 'name' => 'Manage Store Applications & Stores', 'group' => 'admin'],
            ['slug' => 'manage-users', 'name' => 'Manage Users', 'group' => 'admin'],
            ['slug' => 'manage-categories', 'name' => 'Manage Global Categories', 'group' => 'admin'],
            ['slug' => 'manage-brands', 'name' => 'Manage Global Brands', 'group' => 'admin'],
            ['slug' => 'manage-commissions', 'name' => 'Manage Commissions & Payouts', 'group' => 'admin'],
            ['slug' => 'view-admin-reports', 'name' => 'View Admin Reports & Audit Logs', 'group' => 'admin'],
            ['slug' => 'manage-disputes', 'name' => 'Manage Customer & Store Disputes', 'group' => 'admin'],

            ['slug' => 'manage-own-store', 'name' => 'Manage Store Profile & Settings', 'group' => 'store'],
            ['slug' => 'manage-own-products', 'name' => 'Manage Store Products & Variants', 'group' => 'store'],
            ['slug' => 'manage-own-inventory', 'name' => 'Manage Inventory Movements', 'group' => 'store'],
            ['slug' => 'manage-own-orders', 'name' => 'Manage Store Orders', 'group' => 'store'],
            ['slug' => 'manage-own-payments', 'name' => 'Manage Bakong & Payment Credentials', 'group' => 'store'],
            ['slug' => 'manage-own-shipping', 'name' => 'Manage Shipping Methods & Rates', 'group' => 'store'],
            ['slug' => 'manage-own-promotions', 'name' => 'Manage Store Promotions', 'group' => 'store'],
            ['slug' => 'view-own-analytics', 'name' => 'View Store Analytics & Revenue', 'group' => 'store'],

            ['slug' => 'place-orders', 'name' => 'Place Orders', 'group' => 'customer'],
            ['slug' => 'write-reviews', 'name' => 'Submit Verified Reviews', 'group' => 'customer'],
            ['slug' => 'apply-store', 'name' => 'Apply for Store Owner', 'group' => 'customer'],
        ];

        foreach ($permissions as $permData) {
            $permission = Permission::firstOrCreate(['slug' => $permData['slug']], $permData);
            if ($permData['group'] === 'admin') {
                $adminRole->permissions()->syncWithoutDetaching([$permission->id]);
            } elseif ($permData['group'] === 'store') {
                $storeOwnerRole->permissions()->syncWithoutDetaching([$permission->id]);
            } elseif ($permData['group'] === 'customer') {
                $customerRole->permissions()->syncWithoutDetaching([$permission->id]);
            }
        }

        $adminPassword = env('ADMIN_INITIAL_PASSWORD', app()->environment('production') ? null : 'Password@123');
        if (empty($adminPassword)) {
            if (app()->environment('production')) {
                throw new RuntimeException('ADMIN_INITIAL_PASSWORD must be configured when seeding in production.');
            }
            $adminPassword = 'Password@123';
        }

        $admin = User::firstOrCreate(
            ['email' => 'admin@kovaglobal.com'],
            [
                'name' => 'Root Administrator',
                'password' => Hash::make((string) $adminPassword),
                'email_verified_at' => now(),
                'status' => 'active',
            ]
        );
        $admin->roles()->syncWithoutDetaching([$adminRole->id]);
    }
}
