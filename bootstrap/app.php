<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [
            \App\Http\Middleware\EnsureRequestTimeout::class,
        ]);
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);

        $middleware->alias([
            'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
            'ensure.organization' => \App\Http\Middleware\EnsureUserHasOrganization::class,
            'root' => \App\Http\Middleware\EnsureUserIsRoot::class,
            'can.manage.asaci_connection' => \App\Http\Middleware\EnsureUserCanManageAsaciConnection::class,
            'can.manage.utilisateurs' => \App\Http\Middleware\EnsureUserCanManageUtilisateurs::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
