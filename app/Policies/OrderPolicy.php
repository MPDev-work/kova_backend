<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

class OrderPolicy
{
    public function view(User $user, Order $order): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Customer can view their own orders
        if ($order->user_id === $user->id) {
            return true;
        }

        // Store owner can only view orders containing items from their store
        if ($user->store) {
            if ($order->isChild() && $order->store_id === $user->store->id) {
                return true;
            }
            if ($order->isParent() && $order->children()->where('store_id', $user->store->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    public function update(User $user, Order $order): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Store owner can update their own child order
        if ($user->store && $order->isChild() && $order->store_id === $user->store->id) {
            return true;
        }

        return false;
    }
}
