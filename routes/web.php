<?php

use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BoardController;
use App\Http\Controllers\BoardMoveController;
use App\Http\Controllers\ChangeRequestController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ErrorReportController;
use App\Http\Controllers\FeatureFlagController;
use App\Http\Controllers\FlagMapController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\ScheduledChangeController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Sin portada: la raíz lleva al Dashboard (o al login si no hay sesión).
// GET y no Route::redirect: en Laravel 13 ese registra también el método QUERY,
// que los tipos generados por Wayfinder no admiten (npm run types:check fallaba).
Route::get('/', fn () => redirect('/dashboard'))->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // --- Feature flags ---
    // {feature:key} le dice a Laravel que busque el Feature por la columna "key"
    // en vez del id. Así la URL queda legible: /flags/tienda/new-checkout/production
    // Con claves personalizadas Laravel además "encadena" la búsqueda: el flag se
    // busca DENTRO de esa aplicación ($application->features()), así que dos
    // aplicaciones pueden tener un flag con la misma key.
    Route::get('flags', [FeatureFlagController::class, 'index'])->name('flags.index');

    // Ciclo de vida: caducidad, archivar, restaurar y eliminar. Van antes que "update":
    // si no, "expiry" se tomaría por un ambiente.
    Route::patch('flags/{application:key}/{feature:key}/expiry', [FeatureFlagController::class, 'updateExpiry'])
        ->name('flags.expiry');
    Route::post('flags/{application:key}/{feature:key}/archive', [FeatureFlagController::class, 'archive'])
        ->name('flags.archive');
    Route::post('flags/{application:key}/{feature:key}/restore', [FeatureFlagController::class, 'restore'])
        ->name('flags.restore');
    Route::delete('flags/{application:key}/{feature:key}', [FeatureFlagController::class, 'destroy'])
        ->name('flags.destroy');

    // Editor del mapa: renombrar y mover a otro módulo (antes que "update", por lo mismo),
    // y crear grupos que no están en el código.
    Route::patch('flags/{application:key}/{feature:key}/map', [FlagMapController::class, 'update'])
        ->name('flags.map');
    Route::post('flags/{application:key}/groups', [FlagMapController::class, 'storeGroup'])
        ->name('flags.groups');

    Route::patch('flags/{application:key}/{feature:key}/{environment:key}', [FeatureFlagController::class, 'update'])
        ->name('flags.update');

    // Apagar o encender varios flags de un ambiente a la vez.
    // (Los ambientes son de todas las aplicaciones: no se buscan "dentro" de ella.)
    // "Editar" de una fila o de una columna: mismo encendido, porcentaje y roles en varias celdas.
    Route::post('flags/{application:key}/edit-many', [FeatureFlagController::class, 'updateMany'])
        ->name('flags.many');

    Route::post('flags/{application:key}/bulk/{environment:key}', [FeatureFlagController::class, 'bulkUpdate'])
        ->withoutScopedBindings()
        ->name('flags.bulk');

    // Apagar o encender un flag o módulo en varios ambientes a la vez.
    Route::post('flags/{application:key}/{feature:key}/environments', [FeatureFlagController::class, 'updateEverywhere'])
        ->name('flags.everywhere');

    // Qué hace el flag o módulo (igual en todos los ambientes).
    Route::patch('flags/{application:key}/{feature:key}', [FeatureFlagController::class, 'updateDescription'])
        ->name('flags.description');

    // Fase 4: reservar / liberar un flag para editarlo (responden JSON).
    Route::post('flags/{application:key}/{feature:key}/{environment:key}/lock', [FeatureFlagController::class, 'lock'])
        ->name('flags.lock');
    Route::delete('flags/{application:key}/{feature:key}/{environment:key}/lock', [FeatureFlagController::class, 'unlock'])
        ->name('flags.unlock');

    // Buscador de usuarios concretos (los que ya consultaron sus flags en ese ambiente). JSON.
    Route::get('flags/{application:key}/{feature:key}/{environment:key}/users', [FeatureFlagController::class, 'users'])
        ->name('flags.users');

    // Cambios programados: encender o apagar a una fecha y hora.
    // (Los de grupo van antes: si no, "bulk" y "environments" se tomarían por un flag y un ambiente.)
    Route::post('flags/{application:key}/bulk/{environment:key}/schedule', [ScheduledChangeController::class, 'storeBulk'])
        ->withoutScopedBindings()
        ->name('flags.bulk.schedule');
    Route::post('flags/{application:key}/{feature:key}/environments/schedule', [ScheduledChangeController::class, 'storeEverywhere'])
        ->name('flags.everywhere.schedule');
    Route::post('flags/{application:key}/{feature:key}/{environment:key}/schedule', [ScheduledChangeController::class, 'store'])
        ->name('flags.schedule');
    Route::delete('scheduled-changes/{scheduledChange}', [ScheduledChangeController::class, 'destroy'])
        ->name('scheduled-changes.destroy');

    // --- Aprobación en producción (punto 6) ---
    // Un Developer propone; un Release Manager o Admin aprueba o rechaza.
    Route::post('flags/{application:key}/{feature:key}/{environment:key}/propose', [ChangeRequestController::class, 'store'])
        ->name('flags.propose');
    Route::get('approvals', [ChangeRequestController::class, 'index'])->name('approvals.index');
    Route::post('approvals/{changeRequest}/approve', [ChangeRequestController::class, 'approve'])->name('approvals.approve');
    Route::post('approvals/{changeRequest}/reject', [ChangeRequestController::class, 'reject'])->name('approvals.reject');
    Route::delete('approvals/{changeRequest}', [ChangeRequestController::class, 'cancel'])->name('approvals.cancel');

    // --- Pasar de un ambiente a otro (punto 5) ---
    Route::get('promote', [PromotionController::class, 'show'])->name('promote.show');
    Route::post('promote/{application:key}/{from:key}/{to:key}', [PromotionController::class, 'store'])
        ->withoutScopedBindings()
        ->name('promote.store');

    // --- Aplicaciones conectadas ---
    // Todos las ven; Admin y Developer las crean; solo el Admin aprueba, desconecta o elimina.
    // Tokens, uno por ambiente: el Developer genera los de desarrollo y pruebas; el resto, el Admin.
    Route::get('applications', [ApplicationController::class, 'index'])->name('applications.index');
    Route::post('applications', [ApplicationController::class, 'store'])->name('applications.store');
    Route::patch('applications/settings', [ApplicationController::class, 'updateSettings'])->name('applications.settings');
    Route::post('applications/{application:key}/token', [ApplicationController::class, 'issueToken'])
        ->name('applications.token');
    Route::get('applications/{application:key}/connection', [ApplicationController::class, 'connection'])
        ->name('applications.connection');
    Route::post('applications/{application:key}/package', [ApplicationController::class, 'package'])
        ->name('applications.package');
    Route::post('applications/{application:key}/approve', [ApplicationController::class, 'approve'])
        ->name('applications.approve');
    Route::post('applications/{application:key}/revoke', [ApplicationController::class, 'revoke'])
        ->name('applications.revoke');
    Route::delete('applications/{application:key}', [ApplicationController::class, 'destroy'])
        ->name('applications.destroy');

    // --- Historial de auditoría (Fase 3) ---
    // Solo GET: a propósito no hay rutas para editar ni borrar.
    Route::get('audit', [AuditLogController::class, 'index'])->name('audit.index');
    // Volver atrás: no modifica el registro, cambia el flag y crea uno nuevo.
    Route::post('audit/{auditLog}/revert', [AuditLogController::class, 'revert'])->name('audit.revert');

    // --- Reporte de errores ---
    // Fallos del portal, llamadas rechazadas de los sistemas y problemas que reporta
    // cualquier usuario. Todo lo ven Admin y Developer; los demás, lo suyo. Resolver no borra nada.
    Route::get('errors', [ErrorReportController::class, 'index'])->name('errors.index');
    Route::post('errors', [ErrorReportController::class, 'store'])->name('errors.store');
    Route::get('errors/export', [ErrorReportController::class, 'export'])->name('errors.export');
    Route::get('errors/print', [ErrorReportController::class, 'print'])->name('errors.print');
    Route::post('errors/resolve-all', [ErrorReportController::class, 'resolveAll'])->name('errors.resolve-all');
    Route::post('errors/{errorReport}/resolve', [ErrorReportController::class, 'resolve'])->name('errors.resolve');
    Route::post('errors/{errorReport}/reopen', [ErrorReportController::class, 'reopen'])->name('errors.reopen');

    // --- Tablero Kanban ---
    // Solo lectura: Propuesto → Programado → Aplicado, Rechazado y Revertido.
    Route::get('board', BoardController::class)->name('board.index');
    // Lo que se hace desde el Tablero además de los atajos de siempre (ver BoardMoveController).
    Route::get('board/catalog', [BoardMoveController::class, 'catalog'])->name('board.catalog');
    Route::patch('board/proposals/{changeRequest}', [BoardMoveController::class, 'updateProposal'])->name('board.proposals.update');
    Route::post('board/proposals/{changeRequest}/schedule', [BoardMoveController::class, 'scheduleProposal'])->name('board.proposals.schedule');
    Route::post('board/proposals/{changeRequest}/resubmit', [BoardMoveController::class, 'resubmit'])->name('board.proposals.resubmit');
    Route::patch('board/scheduled/{scheduledChange}', [BoardMoveController::class, 'updateScheduled'])->name('board.scheduled.update');
    Route::post('board/scheduled/{scheduledChange}/run', [BoardMoveController::class, 'runScheduled'])->name('board.scheduled.run');
    Route::post('board/history/{auditLog}/redo', [BoardMoveController::class, 'redo'])->name('board.history.redo');
    Route::post('board/history/{auditLog}/propose', [BoardMoveController::class, 'proposeFromHistory'])->name('board.history.propose');
    Route::post('board/history/{auditLog}/schedule', [BoardMoveController::class, 'scheduleFromHistory'])->name('board.history.schedule');

    // --- Usuarios (solo Admin) ---
    // No hay registro público: los crea el Admin con su rol y les llega un enlace para la contraseña.
    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::post('users', [UserController::class, 'store'])->name('users.store');
    Route::patch('users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::post('users/{user}/invite', [UserController::class, 'resendInvite'])->name('users.invite');
    Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
    Route::post('users/{user}/activate', [UserController::class, 'activate'])->name('users.activate');
    Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');

    // --- Copias de seguridad (solo Admin) ---
    // Hora de la copia diaria, hacer una ahora y descargarlas. Restaurar, a mano (GUIA.md).
    Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
    Route::patch('backups/settings', [BackupController::class, 'update'])->name('backups.update');
    Route::post('backups', [BackupController::class, 'store'])->name('backups.store');
    Route::get('backups/{name}', [BackupController::class, 'download'])
        ->where('name', '[A-Za-z0-9_.-]+\.sql\.gz')
        ->name('backups.download');
});

require __DIR__.'/settings.php';
