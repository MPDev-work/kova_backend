<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TenantIsolationMiddleware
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

        // Admin can inspect all stores
        if ($user->isAdmin()) {
            return $next($request);
        }

        $store = $user->store;
        if (! $store) {
            return response()->json([
                'success' => false,
                'message' => 'No store is linked to your account.',
            ], 403);
        }

        // Attach authenticated tenant store to request
        $request->attributes->set('tenant_store', $store);

        // If the request specifies a store_id parameter, verify it matches
        $requestedStoreId = $request->route('store') ?? $request->input('store_id');
        if ($requestedStoreId) {
            $id = is_object($requestedStoreId) ? $requestedStoreId->id : (int) $requestedStoreId;
            if ($id !== $store->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'You can only manage your own store.',
                ], 403);
            }
        }

        return $next($request);
    }
}
