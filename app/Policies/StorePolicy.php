<?php

namespace App\Policies;

use App\Models\Store;
use App\Models\User;

class StorePolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, Store $store): bool
    {
        if ($store->isApproved()) {
            return true;
        }

        if (! $user) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        return $store->user_id === $user->id;
    }

    public function update(User $user, Store $store): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $store->user_id === $user->id;
    }

    public function manageAdmin(User $user): bool
    {
        return $user->isAdmin();
    }
}
