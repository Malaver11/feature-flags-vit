<?php

use App\Http\Controllers\Api\ApplicationController;
use App\Http\Controllers\Api\FlagEvaluationController;
use App\Http\Middleware\EnsureFlagsApiToken;
use Illuminate\Support\Facades\Route;

/*
 * Rutas de API.
 * Laravel les antepone "/api" y usa el grupo de middleware "api"
 * (sin sesión, sin cookies, sin CSRF). Se registran en bootstrap/app.php.
 */

// Cada aplicación se autentica con el token que le generó el portal
// (Aplicaciones → Nueva aplicación).

// La aplicación informa los flags y roles nuevos que ve. Funciona aunque esté pendiente.
Route::post('sync', [ApplicationController::class, 'sync'])
    ->middleware([EnsureFlagsApiToken::class, 'throttle:30,1'])
    ->name('api.applications.sync');

Route::get('flags/{environment:key}', FlagEvaluationController::class)
    ->middleware([
        EnsureFlagsApiToken::class.':approved', // solo aplicaciones aprobadas
        'throttle:120,1', // máximo 120 peticiones por minuto por IP
    ])
    ->name('api.flags.evaluate');
