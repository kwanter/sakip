<?php

use App\Http\Middleware\SecureFileUploadMiddleware;
use App\Http\Middleware\SecurityHeadersMiddleware;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Redirect authenticated users away from guest pages to SAKIP dashboard
        RedirectIfAuthenticated::redirectUsing(
            fn () => route('sakip.dashboard'),
        );

        // Security Headers Middleware (applied globally)
        $middleware->append(
            SecurityHeadersMiddleware::class,
        );

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'secure.file.upload' => SecureFileUploadMiddleware::class,
            'throttle.login' => ThrottleRequests::class.
                ':login',
            'throttle.api.strict' => ThrottleRequests::class.
                ':api_strict',
            // SECURITY: the limiters below were defined but never bound, so
            // the heavy routes they describe ran unmetered (audit run-3).
            'throttle.upload' => ThrottleRequests::class.
                ':upload',
            'throttle.report_generation' => ThrottleRequests::class.
                ':report_generation',
            'throttle.export' => ThrottleRequests::class.
                ':export',
            'throttle.bulk_operations' => ThrottleRequests::class.
                ':bulk_operations',
        ]);

        // API Rate Limiting
        $middleware->api(
            prepend: [
                ThrottleRequests::class.':api',
            ],
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->create();
