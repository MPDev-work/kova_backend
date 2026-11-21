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
                'message' => "Your account is currently {$user->status}. Please contact support.",
                'errors' => (object) [],
            ], 403);
        }

        return $next($request);
    }
}
