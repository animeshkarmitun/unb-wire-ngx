<?php

use App\Http\Middleware\EnsureActiveStaff;
use App\Http\Middleware\EnsureClientApiKey;
use App\Http\Middleware\EnsurePortalSession;
use App\Http\Middleware\EnsureRbac;
use App\Http\Middleware\ResolveClient;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            SecurityHeaders::class,
            EnsureActiveStaff::class,
        ]);
        $middleware->api(append: [
            SecurityHeaders::class,
        ]);
        $middleware->alias([
            'active.staff' => EnsureActiveStaff::class,
            'rbac' => EnsureRbac::class,
            'client.api' => EnsureClientApiKey::class,
            'portal.session' => EnsurePortalSession::class,
            'resolve.client' => ResolveClient::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->context(fn () => array_filter([
            'user_id' => auth()->id(),
            'path' => request()?->path(),
            'method' => request()?->method(),
        ]));
    })->create();
