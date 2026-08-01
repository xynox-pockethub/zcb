<?php
// bootstrap/app.php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web:      __DIR__ . '/../routes/web.php',
        api:      __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health:   '/up',
        then: function () {
            // Register merchant routes
            \Illuminate\Support\Facades\Route::middleware('web')
                ->group(base_path('routes/merchant.php'));

            // Register admin routes
            \Illuminate\Support\Facades\Route::middleware('web')
                ->group(base_path('routes/admin.php'));
        }
    )
    ->withMiddleware(function (Middleware $middleware) {

        // ── Aliases ───────────────────────────────────────────
        $middleware->alias([
            'api.auth'     => \App\Http\Middleware\ApiAuthentication::class,
            'merchant.auth'=> \App\Http\Middleware\MerchantAuthentication::class,
            'admin.auth'   => \App\Http\Middleware\AdminAuthentication::class,
        ]);

        // ── Global API Middleware ─────────────────────────────
        $middleware->api(prepend: [
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);

        // ── Merchant Guard Config ─────────────────────────────
        $middleware->redirectGuestsTo(fn() => route('merchant.login'));
    })
    ->withExceptions(function (Exceptions $exceptions) {

        // JSON response for API errors
        $exceptions->render(function (\Illuminate\Validation\ValidationException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'VALIDATION_ERROR',
                        'message' => 'The given data was invalid',
                        'errors'  => $e->errors(),
                    ],
                ], 422);
            }
        });

        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'UNAUTHENTICATED',
                        'message' => 'Authentication required',
                    ],
                ], 401);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'NOT_FOUND',
                        'message' => 'Resource not found',
                    ],
                ], 404);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'RATE_LIMIT_EXCEEDED',
                        'message' => 'Too many requests',
                    ],
                ], 429);
            }
        });

        $exceptions->render(function (\Exception $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                $statusCode = method_exists($e, 'getStatusCode')
                    ? $e->getStatusCode()
                    : 500;

                return response()->json([
                    'success' => false,
                    'error'   => [
                        'code'    => 'SERVER_ERROR',
                        'message' => app()->isProduction()
                            ? 'An unexpected error occurred'
                            : $e->getMessage(),
                    ],
                ], $statusCode);
            }
        });
    })
    ->create();