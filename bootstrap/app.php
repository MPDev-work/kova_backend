<?php

use App\Http\Middleware\ApiPerformanceMiddleware;
use App\Http\Middleware\ApprovedStoreMiddleware;
use App\Http\Middleware\EnsureActiveUserMiddleware;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\TenantIsolationMiddleware;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', '*'));
        $middleware->api(append: [
            ApiPerformanceMiddleware::class,
        ]);
        $middleware->alias([
            'active.user' => EnsureActiveUserMiddleware::class,
            'role' => RoleMiddleware::class,
            'store.approved' => ApprovedStoreMiddleware::class,
            'tenant.isolate' => TenantIsolationMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                $firstError = collect($e->errors())->flatten()->first();

                return response()->json([
                    'success' => false,
                    'message' => is_string($firstError) && $firstError !== ''
                        ? $firstError
                        : 'Please check your information and try again.',
                    'errors' => $e->errors(),
                ], $e->status);
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please sign in to continue.',
                    'errors' => (object) [],
                ], 401);
            }
        });

        $exceptions->render(function (AuthorizationException|AccessDeniedHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                $msg = trim((string) $e->getMessage());
                if ($msg === '' || strcasecmp($msg, 'This action is unauthorized.') === 0 || strcasecmp($msg, 'Forbidden.') === 0) {
                    $msg = 'You do not have permission to do that.';
                }

                return response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => (object) [],
                ], 403);
            }
        });

        $exceptions->render(function (ModelNotFoundException|NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'We could not find what you were looking for.',
                    'errors' => (object) [],
                ], 404);
            }
        });

        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'That action is not available right now.',
                    'errors' => (object) [],
                ], 405);
            }
        });

        $exceptions->render(function (PostTooLargeException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'File exceeds the 20MB maximum size limit and was ignored.',
                    'errors' => ['file' => ['File exceeds the 20MB maximum size limit.']],
                ], 413);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => "You've tried too many times. Please wait a minute and try again.",
                    'errors' => (object) [],
                ], 429);
            }
        });
    })->create();
