<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\SecurityHeaders;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(SecurityHeaders::class);
        $middleware->trustProxies(at: '*');
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureRole::class,
            'aktif' => \App\Http\Middleware\EnsureAkunAktif::class,
            'izin' => \App\Http\Middleware\EnsureIzin::class,
            'admin' => \App\Http\Middleware\EnsureAdmin::class,
            'sandi.ulang' => \App\Http\Middleware\EnsureSandiUlang::class,
            'sandi.baru' => \App\Http\Middleware\EnsureSandiBaru::class,
            ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
