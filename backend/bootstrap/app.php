<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: function () {
            // Outside the web/api groups: no session, no cookies, no database-backed middleware.
            \Illuminate\Support\Facades\Route::get('/up', \App\Http\Controllers\HealthController::class);
            \Illuminate\Support\Facades\Route::get('/api/health', \App\Http\Controllers\HealthController::class);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'verified.mobile' => \App\Http\Middleware\EnsureVerifiedMobile::class,
            'audit' => \App\Http\Middleware\AuditLogMiddleware::class,
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);

        // The web app signs in with a first-party session cookie (see LoginController); API clients keep bearer tokens.
        $middleware->statefulApi();

        // The API sits behind the web app's proxy / a load balancer on a private network.
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') === '*' ? '*' : (env('TRUSTED_PROXIES') ? explode(',', env('TRUSTED_PROXIES')) : null));

        $middleware->appendToGroup('api', \App\Http\Middleware\AuditLogMiddleware::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\ThrottleWrites::class);
        $middleware->prepend(\App\Http\Middleware\LimitRequestBody::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('up') || $request->expectsJson(),
        );

        // A friendly, stable answer for every rate limit (the UI shows `message`).
        $exceptions->render(function (\Illuminate\Http\Exceptions\ThrottleRequestsException $e, Request $request) {
            return response()->json([
                'success' => false,
                'code' => 'rate_limited',
                'message' => 'Too many requests. Please wait a minute and try again.',
            ], 429, $e->getHeaders());
        });

        // Never a stack trace, file path or exception message in production (APP_DEBUG=false); the request id
        // lets an operator find the full error in the logs.
        $exceptions->render(function (\Throwable $e, Request $request) {
            if (config('app.debug') || ! ($request->is('api/*') || $request->expectsJson())) {
                return null;
            }
            if ($e instanceof \Illuminate\Validation\ValidationException
                || $e instanceof \Illuminate\Auth\AuthenticationException
                || $e instanceof \Illuminate\Auth\Access\AuthorizationException
                || $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                || $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException
                || method_exists($e, 'render')) {
                return null; // these already render a safe, specific response
            }

            return response()->json([
                'success' => false,
                'code' => 'server_error',
                'message' => 'Something went wrong on the server. Please try again.',
            ], 500);
        });
    })->create();
