<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUserMiddleware
{
    /**
     * Ensure the authenticated user's account is active.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Your account is currently unavailable. Please contact support for help.',
                'errors' => (object) [],
            ], 403);
        }

        if ($user && ($user->last_active_at === null || $user->last_active_at->lt(now()->subSeconds(20)))) {
            $user->timestamps = false;
            $user->forceFill(['last_active_at' => now()])->save();
            $user->timestamps = true;
        }

        return $next($request);
    }
}
