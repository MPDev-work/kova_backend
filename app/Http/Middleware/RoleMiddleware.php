<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Please sign in to continue.',
            ], 401);
        }

        if ($user->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Your account is currently unavailable. Please contact support for help.',
            ], 403);
        }

        if (! empty($roles) && ! $user->hasRole($roles)) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to access this area.',
            ], 403);
        }

        return $next($request);
    }
}
