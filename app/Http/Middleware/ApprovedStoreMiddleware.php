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
                'message' => 'Unauthenticated.',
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
                'message' => 'No store found associated with your account. Please submit a store application.',
            ], 404);
        }

        if ($store->status !== 'approved') {
            return response()->json([
                'success' => false,
                'message' => "Your store access is currently '{$store->status}'. Only approved stores may access store management.",
                'store_status' => $store->status,
            ], 403);
        }

        return $next($request);
    }
}
