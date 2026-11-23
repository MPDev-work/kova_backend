<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApprovedStoreMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Please sign in to continue.',
            ], 401);
        }

        // Root administrators bypass store approval check
        if ($user->isAdmin()) {
            return $next($request);
        }

        $store = $user->store;

        if (! $store) {
            return response()->json([
                'success' => false,
                'message' => 'No store is linked to your account yet. Please apply to open a store first.',
            ], 404);
        }

        if ($store->status !== 'approved') {
            return response()->json([
                'success' => false,
                'message' => 'Your store is not approved yet. You can access Seller Center once it is approved.',
                'store_status' => $store->status,
            ], 403);
        }

        return $next($request);
    }
}
