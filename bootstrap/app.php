<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RecordApiErrors;
use App\Http\Middleware\RequireTwoFactor;
use App\Models\ErrorReport;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // Fase 5: rutas de API sin sesión (prefijo /api). Las registramos a mano
        // en lugar de "php artisan install:api" para no instalar Sanctum.
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            EnsureUserIsActive::class,
            RequireTwoFactor::class,
        ]);

        // Reporte de errores: las llamadas de los sistemas que la API rechaza.
        $middleware->api(prepend: [RecordApiErrors::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Reporte de errores: cada fallo interno queda también en la pantalla "Errores"
        // (además del log). Los 404, validaciones, etc. no llegan aquí: no son fallos.
        $exceptions->report(fn (Throwable $e) => ErrorReport::recordException($e));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
