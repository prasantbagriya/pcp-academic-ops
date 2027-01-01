<?php

use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckRole;
use App\Http\Middleware\EnsureActiveUser;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $rawProxies = trim((string) env('TRUSTED_PROXIES', ''));
        $trustedProxies = $rawProxies !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $rawProxies))))
            : ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];
        $middleware->trustProxies(at: $trustedProxies);
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('api/*') ? null : '/login/');
        $middleware->alias([
            'role' => CheckRole::class,
            'perm' => CheckPermission::class,
            'active' => EnsureActiveUser::class,
        ]);
        // Reject deactivated / must_change_password accounts before route-model binding to avoid 404-vs-403 ID probing.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureActiveUser::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
