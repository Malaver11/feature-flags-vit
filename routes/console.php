<?php

use App\Models\ErrorReport;
use App\Services\BackupSettings;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Cambios programados de flags (encender/apagar a una fecha y hora).
// Necesita el scheduler: "php artisan schedule:work" en local (lo arranca
// "composer run dev") o un cron con "php artisan schedule:run" en el servidor.
Schedule::command('flags:run-scheduled')->everyMinute()->withoutOverlapping();

// Copia de seguridad diaria de la base del portal (ver BackupDatabase). La hora la elige el
// Admin en "Copias de seguridad" y está en la base, así que se pregunta cada minuto
// (BackupSettings::isDue) en vez de leerla al arrancar.
Schedule::command('flags:backup')->everyMinute()->when(fn () => app(BackupSettings::class)->isDue())->withoutOverlapping();

// Reporte de errores: borra los que no se repiten desde hace ErrorReport::KEEP_DAYS días.
Schedule::command('model:prune', ['--model' => [ErrorReport::class]])->daily();
